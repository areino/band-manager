<?php
// spotify.php: Spotify integration for mcp.php (PHP 8+, curl, mbstring).
// All the work happens here in PHP, so one tool call from Claude does a whole job
// (hundreds of songs, zero extra LLM round trips).

require_once __DIR__ . '/config.php';   // all settings and secrets live in data/config.json
define('SP_TOKEN_FILE', __DIR__ . '/data/spotify_token.json');   // same protection as data.json (deny web access)

// ---------- HTTP ----------

function sp_http($method, $url, $headers = [], $body = null) {
  $retry = 0;
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_CUSTOMREQUEST  => $method,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => $headers,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$retry) {
      if (stripos($h, 'retry-after:') === 0) $retry = (int) trim(substr($h, 12));
      return strlen($h);
    },
  ]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
  $raw  = curl_exec($ch);
  $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  return [$code, $raw ? json_decode($raw, true) : null, $retry];
}

// ---------- OAuth (used by spotify_auth.php, then silently by the tools) ----------

function sp_auth_url($state) {
  return 'https://accounts.spotify.com/authorize?' . http_build_query([
    'client_id' => SP_CLIENT_ID, 'response_type' => 'code', 'redirect_uri' => SP_REDIRECT,
    'scope' => SP_SCOPES, 'state' => $state,
  ]);
}

function sp_token_request($fields) {
  [$code, $res] = sp_http('POST', 'https://accounts.spotify.com/api/token', [
    'Authorization: Basic ' . base64_encode(SP_CLIENT_ID . ':' . SP_CLIENT_SECRET),
    'Content-Type: application/x-www-form-urlencoded',
  ], http_build_query($fields));
  if ($code !== 200 || empty($res['access_token'])) throw new Exception("Spotify token error ($code): " . json_encode($res));
  return $res;
}

function sp_save_token($res, $oldRefresh = null) {
  if (!is_dir(dirname(SP_TOKEN_FILE))) mkdir(dirname(SP_TOKEN_FILE), 0750, true);
  file_put_contents(SP_TOKEN_FILE, json_encode([
    'access_token'  => $res['access_token'],
    'refresh_token' => $res['refresh_token'] ?? $oldRefresh,   // refresh responses may omit it
    'expires_at'    => time() + (int) $res['expires_in'],
  ]), LOCK_EX);
  @chmod(SP_TOKEN_FILE, 0600);
}

function sp_exchange_code($code) {
  sp_save_token(sp_token_request(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => SP_REDIRECT]));
}

function sp_access_token() {
  if (!is_file(SP_TOKEN_FILE)) fail('Spotify is not connected yet: open spotify_auth.php?key=... once in a browser.');
  $t = json_decode(file_get_contents(SP_TOKEN_FILE), true);
  if ($t['expires_at'] < time() + 60) {
    sp_save_token(sp_token_request(['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token']]), $t['refresh_token']);
    $t = json_decode(file_get_contents(SP_TOKEN_FILE), true);
  }
  return $t['access_token'];
}

// ---------- API ----------

function sp_api($method, $path, $body = null, $try = 0) {
  $h = ['Authorization: Bearer ' . sp_access_token()];
  if ($body !== null) $h[] = 'Content-Type: application/json';
  [$code, $res, $retry] = sp_http($method, 'https://api.spotify.com/v1' . $path, $h, $body !== null ? json_encode($body) : null);
  if ($code === 429 && $try < 2) { sleep(min(max($retry, 1), 10)); return sp_api($method, $path, $body, $try + 1); }
  if ($code >= 400) fail("Spotify $method $path failed ($code): " . substr(json_encode($res), 0, 300));
  return $res ?? [];
}

function sp_track_id($s) { return preg_match('~track[/:]([A-Za-z0-9]{10,})~', (string)$s, $m) ? $m[1] : ''; }
function sp_playlist_id($s) { return preg_match('~playlist[/:]([A-Za-z0-9]+)~', (string)$s, $m) ? $m[1] : trim((string)$s); }
function sp_track_url($id) { return 'https://open.spotify.com/track/' . $id; }
function sp_clean_title($t) { return trim(preg_replace('/\s+-\s+(\d{4}\s+)?(Digital\s+)?Remaster(ed)?(\s+(Version|\d{4}))*$/i', '', $t)); }

function sp_playlist_tracks($playlist) {
  $id = sp_playlist_id($playlist);
  $meta = sp_api('GET', "/playlists/$id?fields=name");
  $out = [];
  for ($off = 0; ; $off += 50) {
    $page = sp_api('GET', "/playlists/$id/items?limit=50&offset=$off");
    foreach ($page['items'] ?? [] as $row) {
      $t = $row['item'] ?? $row['track'] ?? null;          // Feb 2026 API renamed "track" to "item"
      if (!$t || !empty($t['is_local']) || ($t['type'] ?? 'track') !== 'track' || empty($t['id'])) continue;
      $out[] = ['id' => $t['id'], 'title' => sp_clean_title($t['name']),
                'artists' => implode(', ', array_column($t['artists'] ?? [], 'name')), 'url' => sp_track_url($t['id'])];
    }
    if (empty($page['next'])) break;
  }
  return ['name' => $meta['name'] ?? 'Playlist', 'tracks' => $out];
}

function sp_search_track($title, $artist) {
  $t = str_replace('"', '', $title); $ar = str_replace('"', '', trim($artist));
  $qs = [];
  if ($ar !== '') $qs[] = 'track:"' . $t . '" artist:"' . $ar . '"';
  $qs[] = trim($t . ' ' . $ar);                             // looser fallback (notes may not be an artist)
  foreach ($qs as $q) {
    $res = sp_api('GET', '/search?type=track&limit=5&q=' . rawurlencode($q));
    if (!empty($res['tracks']['items'][0])) return $res['tracks']['items'][0];
  }
  return null;
}

// ---------- Tool: spotify_create_playlist ----------

function tool_spotify_create($a) {
  set_time_limit(120);
  $d = ld();
  if (!empty($a['gig_id'])) {
    $g = null; foreach ($d['gigs'] as $x) if ($x['id'] === $a['gig_id']) $g = $x;
    if (!$g) fail('Gig not found');
    $b = bandref($d, $g['band']); $ids = $g['songs'];
    $default = $b['name'] . ' - ' . $g['place'] . ' ' . $g['date'];
  } else {
    $b = bandref($d, band($d, $a['band'] ?? '')); $ids = array_column($b['songs'], 'id');
    $default = $b['name'] . ' repertoire';
  }
  $map = []; foreach ($b['songs'] as $s) $map[$s['id']] = $s;

  $uris = []; $seen = []; $searched = []; $missing = []; $found = [];
  foreach ($ids as $id) {
    $s = $map[$id] ?? null; if (!$s) continue;
    $tid = sp_track_id($s['spotify']);
    if (!$tid) {
      $h = sp_search_track($s['title'], $s['notes']);
      if (!$h) { $missing[] = $s['title']; continue; }
      $tid = $h['id'];
      $found[$s['id']] = sp_track_url($tid);
      $searched[] = $s['title'] . ' => ' . $h['name'] . ' - ' . implode(', ', array_column($h['artists'], 'name'));
    }
    if (isset($seen[$tid])) continue;
    $seen[$tid] = 1; $uris[] = 'spotify:track:' . $tid;
  }
  if (!$uris) fail('None of the songs could be matched on Spotify.');

  $name = trim($a['name'] ?? '') ?: $default;
  $pl = sp_api('POST', '/me/playlists', ['name' => $name, 'public' => !empty($a['public']), 'description' => 'Created from the band manager']);
  foreach (array_chunk($uris, 100) as $chunk) sp_api('POST', '/playlists/' . $pl['id'] . '/items', ['uris' => $chunk]);

  $saved = false;
  if (!empty($a['save_links']) && $found) {                 // optional: remember matches so next time needs no search
    mutate(function (&$d) use ($found) {
      foreach ($d['bands'] as &$bb) foreach ($bb['songs'] as &$ss)
        if (isset($found[$ss['id']]) && $ss['spotify'] === '') $ss['spotify'] = $found[$ss['id']];
      unset($ss, $bb);
    });
    $saved = true;
  }
  return ['playlist' => $pl['external_urls']['spotify'] ?? '', 'name' => $name, 'tracks_added' => count($uris),
          'matched_by_search_check_these' => $searched, 'not_found' => $missing, 'links_saved' => $saved];
}

// ---------- Tool: spotify_import_playlist ----------

function tool_spotify_import($a) {
  set_time_limit(120);
  if (trim($a['playlist'] ?? '') === '') fail('playlist required');
  $pl = sp_playlist_tracks($a['playlist']);                  // network first, outside the data lock
  if (!$pl['tracks']) fail('No importable tracks (empty, local files only, or the playlist is not readable with the connected account).');
  $byTitle = $a['skip_same_title'] ?? true;
  return mutate(function (&$d) use ($a, $pl, $byTitle) {
    $b = &bandref($d, band($d, $a['band'] ?? ''));
    $haveIds = []; $haveTitles = [];
    foreach ($b['songs'] as $s) {
      if ($i = sp_track_id($s['spotify'])) $haveIds[$i] = 1;
      $haveTitles[mb_strtolower($s['title'])] = 1;
    }
    $added = 0; $skipped = [];
    foreach ($pl['tracks'] as $t) {
      $k = mb_strtolower($t['title']);
      if (isset($haveIds[$t['id']]) || ($byTitle && isset($haveTitles[$k]))) { $skipped[] = $t['title']; continue; }
      $b['songs'][] = ['id' => newid(), 'title' => $t['title'], 'key' => '', 'spotify' => $t['url'],
                       'youtube' => '', 'moises' => '', 'songsterr' => '', 'notes' => $t['artists']];
      $haveIds[$t['id']] = 1; $haveTitles[$k] = 1; $added++;
    }
    return ['playlist' => $pl['name'], 'band' => $b['name'], 'added' => $added,
            'skipped_already_in_repertoire' => count($skipped), 'skipped_titles' => array_slice($skipped, 0, 10)];
  });
}
