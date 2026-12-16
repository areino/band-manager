<?php
// api.php: small JSON API for local tools (e.g. bm_analyze.py) to push data into Band Manager.
//
//   GET  api.php?action=bands            list bands (id, name, songs)
//   POST api.php  {"action":"song", ...} create or update ONE song in a band's repertoire
//
// Auth: header  Authorization: Bearer <API_TOKEN>   (or  X-Api-Token: <API_TOKEN>)
// API_TOKEN lives in data/config.json, like the other settings.
//
// POST body for action "song":
//   band        band name or id (optional if there is only one band)
//   title       song title (matched case-insensitively inside the band)  } one of these
//   song_id     existing song id                                         } is required
//   artist      stored in "notes" (the app's convention), only if notes is empty or overwrite=true
//   notes       explicit notes (wins over artist)
//   key         e.g. "Am", "F#", "Bb"
//   bpm         number, 20-300
//   chords      chord chart as plain text (multi-line)
//   spotify, youtube, moises, songsterr   URLs
//   overwrite   true = replace values that already exist; default false = only fill empty fields
//   create      false = fail instead of creating a missing song; default true

require_once __DIR__ . '/config.php';
date_default_timezone_set(TZ);
define('DATA', __DIR__ . '/data/data.json');

// ---------- storage (same locking as mcp.php, so both can run at once) ----------
function ld() { $d = is_file(DATA) ? json_decode(file_get_contents(DATA), true) : null; return array_merge(['bands'=>[], 'practices'=>[], 'gigs'=>[]], $d ?: []); }
function mutate(callable $fn) {
  $fp = fopen(DATA . '.lock', 'c'); flock($fp, LOCK_EX);
  $d = ld(); $r = $fn($d);
  file_put_contents(DATA, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
  flock($fp, LOCK_UN); fclose($fp); return $r;
}
function fail($m, $code = 400) { throw new Exception($m, $code); }
function url($s) { $s = trim((string)$s); return preg_match('#^https?://#i', $s) ? $s : ''; }
function newid() { return bin2hex(random_bytes(6)); }
function band(&$d, $ref) {
  $ref = trim((string)$ref);
  if ($ref === '') { if (count($d['bands']) === 1) return $d['bands'][0]['id']; fail('Specify "band" (name or id).'); }
  foreach ($d['bands'] as $b) if ($b['id'] === $ref || strcasecmp($b['name'], $ref) === 0) return $b['id'];
  fail("Unknown band: $ref", 404);
}
function &bandref(&$d, $id) { foreach ($d['bands'] as &$b) if ($b['id'] === $id) return $b; fail('Band not found', 404); }

function out($o, $code = 200) {
  http_response_code($code); header('Content-Type: application/json');
  echo json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit;
}

// ---------- validation ----------
function clean_key($k) {
  $k = trim((string)$k);
  if (!preg_match('/^([A-Ga-g])([#b]?)\s*(m|min|minor|maj|major)?$/', $k, $m)) fail("Invalid key: $k");
  return strtoupper($m[1]) . $m[2] . (in_array($m[3] ?? '', ['m', 'min', 'minor'], true) ? 'm' : '');
}
function clean_bpm($v) {
  if (!is_numeric($v)) fail('bpm must be a number');
  $v = (int) round((float)$v); if ($v < 20 || $v > 300) fail('bpm must be between 20 and 300');
  return $v;
}
function clean_chords($s) {
  $s = str_replace(["\r\n", "\r"], "\n", (string)$s);
  $s = preg_replace('/[^\P{C}\n\t]/u', '', $s);          // drop control characters except newline/tab
  $s = trim($s);
  if (strlen($s) > 20000) fail('chords too long (max 20000 bytes)');
  return $s;
}

// ---------- action: song (upsert) ----------
function upsert_song($in) {
  $title = trim((string)($in['title'] ?? ''));
  $sid = trim((string)($in['song_id'] ?? ''));
  if ($title === '' && $sid === '') fail('title or song_id required');
  $ow = !empty($in['overwrite']);
  $create = $in['create'] ?? true;

  // validate everything first, so nothing is written if any field is bad
  $new = [];
  if (isset($in['key'])    && trim((string)$in['key']) !== '')    $new['key']    = clean_key($in['key']);
  if (isset($in['bpm'])    && $in['bpm'] !== '' && $in['bpm'] !== null) $new['bpm'] = clean_bpm($in['bpm']);
  if (isset($in['chords']) && trim((string)$in['chords']) !== '') $new['chords'] = clean_chords($in['chords']);
  if (isset($in['notes'])  && trim((string)$in['notes']) !== '')  $new['notes']  = mb_substr(trim((string)$in['notes']), 0, 300);
  elseif (isset($in['artist']) && trim((string)$in['artist']) !== '') $new['notes'] = mb_substr(trim((string)$in['artist']), 0, 300);
  foreach (['spotify', 'youtube', 'moises', 'songsterr'] as $k)
    if (!empty($in[$k])) { $u = url($in[$k]); if ($u === '') fail("$k must be an http(s) URL"); $new[$k] = $u; }

  return mutate(function (&$d) use ($in, $title, $sid, $ow, $create, $new) {
    $b = &bandref($d, band($d, $in['band'] ?? ''));
    $idx = null;
    foreach ($b['songs'] as $i => $s) {
      if ($sid !== '' ? $s['id'] === $sid : mb_strtolower(trim($s['title'])) === mb_strtolower($title)) { $idx = $i; break; }
    }
    $created = false;
    if ($idx === null) {
      if ($sid !== '') fail("Song id not found: $sid", 404);
      if (!$create) fail("Song not found: $title", 404);
      $b['songs'][] = ['id' => newid(), 'title' => $title, 'key' => '', 'spotify' => '', 'youtube' => '',
                       'moises' => '', 'songsterr' => '', 'notes' => ''];
      $idx = count($b['songs']) - 1; $created = true;
    }
    $s = &$b['songs'][$idx];
    $changed = []; $kept = [];
    foreach ($new as $k => $v) {
      $cur = $s[$k] ?? '';
      if ((string)$cur === (string)$v) continue;                 // already identical
      if ($cur === '' || $cur === null || $ow) { $s[$k] = $v; $changed[] = $k; }
      else $kept[] = $k;                                         // has a value and overwrite is off
    }
    return ['ok' => true, 'result' => $created ? 'created' : ($changed ? 'updated' : 'unchanged'),
            'changed' => $changed, 'kept_existing' => $kept,
            'song' => ['id' => $s['id'], 'title' => $s['title'], 'band' => $b['name'], 'key' => $s['key'] ?? '',
                       'bpm' => $s['bpm'] ?? '', 'notes' => $s['notes'] ?? '', 'has_chords' => ($s['chords'] ?? '') !== '']];
  });
}

// ---------- request handling ----------
try {
  if (!defined('API_TOKEN') || API_TOKEN === '') fail('API_TOKEN is not set in data/config.json', 500);
  $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
  $alt = $_SERVER['HTTP_X_API_TOKEN'] ?? '';
  if (!hash_equals('Bearer ' . API_TOKEN, $hdr) && !hash_equals(API_TOKEN, $alt)) fail('unauthorized', 401);

  $method = $_SERVER['REQUEST_METHOD'];
  if ($method === 'GET' && ($_GET['action'] ?? '') === 'bands') {
    $d = ld();
    out(['ok' => true, 'bands' => array_map(fn($b) => ['id' => $b['id'], 'name' => $b['name'], 'songs' => count($b['songs'])], $d['bands'])]);
  }
  if ($method !== 'POST') { header('Allow: GET, POST'); fail('Use GET ?action=bands or POST', 405); }

  $in = json_decode(file_get_contents('php://input'), true);
  if (!is_array($in)) fail('Body must be valid JSON');
  switch ($in['action'] ?? '') {
    case 'song': out(upsert_song($in));
  }
  fail('Unknown action. Supported: song');
} catch (Exception $e) {
  $c = (int)$e->getCode();
  out(['ok' => false, 'error' => $e->getMessage()], ($c >= 400 && $c < 600) ? $c : 400);
}
