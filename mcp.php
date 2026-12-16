<?php
// Minimal MCP server (Streamable HTTP, stateless) for the band manager.

require_once __DIR__ . '/config.php';   // all settings and secrets live in data/config.json
date_default_timezone_set(TZ);
if (!is_dir(__DIR__.'/data')) mkdir(__DIR__.'/data', 0750);
define('DATA', __DIR__.'/data/data.json');
require __DIR__.'/spotify.php';   // Spotify integration (create playlists / import playlists)

// ---------- storage (locked read-modify-write) ----------
function ld() { $d = is_file(DATA) ? json_decode(file_get_contents(DATA), true) : null; return array_merge(['bands'=>[], 'practices'=>[], 'gigs'=>[]], $d ?: []); }
function mutate(callable $fn) {
  $fp = fopen(DATA.'.lock', 'c'); flock($fp, LOCK_EX);
  $d = ld(); $r = $fn($d);
  file_put_contents(DATA, json_encode($d, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
  flock($fp, LOCK_UN); fclose($fp); return $r;
}
function url($s) { $s = trim((string)$s); return preg_match('#^https?://#i', $s) ? $s : ''; }
function fail($m) { throw new Exception($m); }
function band(&$d, $ref) {
  $ref = trim((string)$ref);
  if ($ref === '') { if (count($d['bands']) === 1) return $d['bands'][0]['id']; fail('Specify "band" (name or id). Use list_bands.'); }
  foreach ($d['bands'] as $b) if ($b['id'] === $ref || strcasecmp($b['name'], $ref) === 0) return $b['id'];
  fail("Unknown band: $ref");
}
function &bandref(&$d, $id) { foreach ($d['bands'] as &$b) if ($b['id'] === $id) return $b; fail('Band not found'); }
function resolve_songs($b, $list) { // ids or exact titles -> ids
  $out = [];
  foreach ((array)$list as $x) { $f = null;
    foreach ($b['songs'] as $s) if ($s['id'] === $x || strcasecmp($s['title'], (string)$x) === 0) { $f = $s['id']; break; }
    if (!$f) fail("Song not in repertoire: $x");
    if (!in_array($f, $out)) $out[] = $f; }
  return $out;
}
function chk_date($s) { if (!preg_match('/^\d{4}-\d\d-\d\d$/', (string)$s) || !strtotime($s)) fail('date must be YYYY-MM-DD'); return $s; }
function chk_time($s) { if (!preg_match('/^\d\d:\d\d$/', (string)$s)) fail('time must be HH:MM (24h)'); return $s; }
function newid() { return bin2hex(random_bytes(6)); }
function song_out($s) { return array_filter(['id'=>$s['id'],'title'=>$s['title'],'key'=>$s['key'],'notes'=>$s['notes'],'spotify'=>$s['spotify'],'youtube'=>$s['youtube'],'moises'=>$s['moises'],'songsterr'=>$s['songsterr'],'bpm'=>$s['bpm'] ?? '','has_chords'=>!empty($s['chords']) ? true : ''], fn($v)=>$v!==''); }


function log_call($name, $args, $err, $ms) {
  if (!LOG_CALLS) return;
  $f = __DIR__.'/data/mcp.log';
  if (is_file($f) && filesize($f) > 1048576) rename($f, $f.'.1');   // keep roughly the last 1-2 MB
  $line = json_encode(['t'=>date('c'),'tool'=>$name,'args'=>$args,'error'=>$err,'ms'=>$ms,
                       'ip'=>$_SERVER['REMOTE_ADDR'] ?? ''], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
  file_put_contents($f, $line."\n", FILE_APPEND|LOCK_EX);
}

// ---------- tools ----------
function S($props, $req = []) { return ['type'=>'object','properties'=>$props ?: new stdClass,'required'=>$req]; }
$str = fn($d)=>['type'=>'string','description'=>$d];
$TOOLS = [
  ['name'=>'list_bands','description'=>'List bands with ids and repertoire sizes.','inputSchema'=>S([]),'w'=>false],
  ['name'=>'list_upcoming','description'=>'Upcoming practices (weekly ones expanded) and gigs in date order, with ids.','inputSchema'=>S(['band'=>$str('Band name or id (optional)'),'days'=>['type'=>'integer','description'=>'Look-ahead window, default 60']]),'w'=>false],
  ['name'=>'list_songs','description'=>"List a band's full repertoire (ids, keys, notes, links).",'inputSchema'=>S(['band'=>$str('Band name or id')]),'w'=>false],
  ['name'=>'get_gig','description'=>'Full gig details including the ordered set list with keys and links.','inputSchema'=>S(['gig_id'=>$str('Gig id from list_upcoming')],['gig_id']),'w'=>false],
  ['name'=>'add_practice','description'=>'Add a practice. weekly=true repeats every week on the same weekday and time.','inputSchema'=>S(['band'=>$str('Band name or id'),'place'=>$str('Place'),'date'=>$str('YYYY-MM-DD'),'time'=>$str('HH:MM 24h'),'duration_min'=>['type'=>'integer'],'weekly'=>['type'=>'boolean'],'notes'=>$str('Notes')],['place','date','time']),'w'=>true],
  ['name'=>'add_gig','description'=>'Add a gig, optionally with an ordered set list (song ids or exact titles from the repertoire).','inputSchema'=>S(['band'=>$str('Band name or id'),'place'=>$str('Venue'),'date'=>$str('YYYY-MM-DD'),'time'=>$str('HH:MM 24h'),'duration_min'=>['type'=>'integer'],'notes'=>$str('Notes'),'songs'=>['type'=>'array','items'=>['type'=>'string'],'description'=>'Ordered song ids or titles']],['place','date','time']),'w'=>true],
  ['name'=>'add_song','description'=>"Add a song to a band's repertoire.",'inputSchema'=>S(['band'=>$str('Band name or id'),'title'=>$str('Title'),'key'=>$str('Key, e.g. Am'),'notes'=>$str('Notes'),'spotify'=>$str('URL'),'youtube'=>$str('URL'),'moises'=>$str('URL'),'songsterr'=>$str('URL')],['title']),'w'=>true],
  ['name'=>'set_gig_setlist','description'=>"Replace a gig's set list with an ordered list of repertoire songs (ids or exact titles).",'inputSchema'=>S(['gig_id'=>$str('Gig id'),'songs'=>['type'=>'array','items'=>['type'=>'string']]],['gig_id','songs']),'w'=>true],
  ['name'=>'spotify_create_playlist','description'=>"Create a private Spotify playlist from a gig's set list (gig_id) or a band's whole repertoire (band). Does everything server-side in one call: uses stored Spotify links, searches Spotify for the rest. Returns the playlist URL, the songs matched by search (to double-check) and any not found. Do NOT look up songs one by one.",'inputSchema'=>S(['gig_id'=>$str('Gig id from list_upcoming; if given, the gig set list is used'),'band'=>$str('Band name or id (whole repertoire) when no gig_id'),'name'=>$str('Playlist name (optional)'),'public'=>['type'=>'boolean','description'=>'Default false (private)'],'save_links'=>['type'=>'boolean','description'=>'If true, store the Spotify links found by search into the songs that have none']]),'w'=>false],
  ['name'=>'spotify_import_playlist','description'=>"Import all tracks of a Spotify playlist into a band's repertoire in one call (title, artist in notes, Spotify link). Skips songs already in the repertoire. Do NOT add songs one by one.",'inputSchema'=>S(['playlist'=>$str('Spotify playlist URL, URI or id'),'band'=>$str('Band name or id'),'skip_same_title'=>['type'=>'boolean','description'=>'Default true: skip tracks whose title already exists in the repertoire']],['playlist']),'w'=>true],
];

function run_tool($name, $a) {
  $writes = ['add_practice','add_gig','add_song','set_gig_setlist','spotify_import_playlist'];
  if (in_array($name, $writes) && !ALLOW_WRITES) fail('Writes are disabled on this server (ALLOW_WRITES=false).');
  switch ($name) {
    case 'list_bands':
      $d = ld(); return array_map(fn($b)=>['id'=>$b['id'],'name'=>$b['name'],'songs'=>count($b['songs'])], $d['bands']);
    case 'list_upcoming':
      $d = ld(); $bid = !empty($a['band']) ? band($d, $a['band']) : null;
      $from = strtotime('today'); $to = strtotime('+'.max(1,(int)($a['days'] ?? 60)).' days', $from); $out = [];
      $names = array_column($d['bands'], 'name', 'id');
      foreach ($d['practices'] as $p) { if ($bid && $p['band'] !== $bid) continue;
        $t = strtotime($p['date']);
        do { if ($t >= $from && $t <= $to) $out[] = ['ts'=>strtotime(date('Y-m-d',$t).' '.$p['time']),'type'=>'practice','id'=>$p['id'],'band'=>$names[$p['band']]??'','date'=>date('Y-m-d',$t),'time'=>$p['time'],'place'=>$p['place'],'weekly'=>!empty($p['weekly']),'notes'=>$p['notes']];
          $t = strtotime('+1 week', $t); } while (!empty($p['weekly']) && $t <= $to); }
      foreach ($d['gigs'] as $g) { if ($bid && $g['band'] !== $bid) continue;
        $t = strtotime($g['date']); if ($t < $from || $t > $to) continue;
        $out[] = ['ts'=>strtotime($g['date'].' '.$g['time']),'type'=>'gig','id'=>$g['id'],'band'=>$names[$g['band']]??'','date'=>$g['date'],'time'=>$g['time'],'place'=>$g['place'],'songs_in_set'=>count($g['songs']),'notes'=>$g['notes']]; }
      usort($out, fn($x,$y)=>$x['ts']<=>$y['ts']);
      return array_map(function($x){ unset($x['ts']); return $x; }, $out);
    case 'list_songs':
      $d = ld(); $b = bandref($d, band($d, $a['band'] ?? ''));
      return ['band'=>$b['name'],'songs'=>array_map('song_out', $b['songs'])];
    case 'get_gig':
      $d = ld();
      foreach ($d['gigs'] as $g) if ($g['id'] === ($a['gig_id'] ?? '')) {
        $b = bandref($d, $g['band']); $sm = []; foreach ($b['songs'] as $s) $sm[$s['id']] = $s; $set = []; $n = 0;
        foreach ($g['songs'] as $sid) if (isset($sm[$sid])) $set[] = ['position'=>++$n] + song_out($sm[$sid]);
        return ['id'=>$g['id'],'band'=>$b['name'],'place'=>$g['place'],'date'=>$g['date'],'time'=>$g['time'],'duration_min'=>$g['dur'],'notes'=>$g['notes'],'setlist'=>$set];
      }
      fail('Gig not found');
    case 'add_practice':
      return mutate(function(&$d) use ($a) {
        $bid = band($d, $a['band'] ?? ''); if (trim($a['place'] ?? '') === '') fail('place required');
        $p = ['id'=>newid(),'band'=>$bid,'place'=>trim($a['place']),'date'=>chk_date($a['date'] ?? ''),'time'=>chk_time($a['time'] ?? ''),'dur'=>(int)($a['duration_min'] ?? 120) ?: 120,'weekly'=>!empty($a['weekly']),'notes'=>trim($a['notes'] ?? '')];
        $d['practices'][] = $p; return ['added'=>'practice','id'=>$p['id']]; });
    case 'add_gig':
      return mutate(function(&$d) use ($a) {
        $bid = band($d, $a['band'] ?? ''); $b = bandref($d, $bid); if (trim($a['place'] ?? '') === '') fail('place required');
        $g = ['id'=>newid(),'band'=>$bid,'place'=>trim($a['place']),'date'=>chk_date($a['date'] ?? ''),'time'=>chk_time($a['time'] ?? ''),'dur'=>(int)($a['duration_min'] ?? 90) ?: 90,'songs'=>resolve_songs($b, $a['songs'] ?? []),'notes'=>trim($a['notes'] ?? '')];
        $d['gigs'][] = $g; return ['added'=>'gig','id'=>$g['id'],'songs'=>count($g['songs'])]; });
    case 'add_song':
      return mutate(function(&$d) use ($a) {
        $b = &bandref($d, band($d, $a['band'] ?? '')); if (trim($a['title'] ?? '') === '') fail('title required');
        $s = ['id'=>newid(),'title'=>trim($a['title']),'key'=>trim($a['key'] ?? ''),'spotify'=>url($a['spotify'] ?? ''),'youtube'=>url($a['youtube'] ?? ''),'moises'=>url($a['moises'] ?? ''),'songsterr'=>url($a['songsterr'] ?? ''),'notes'=>trim($a['notes'] ?? '')];
        $b['songs'][] = $s; return ['added'=>'song','id'=>$s['id']]; });
    case 'set_gig_setlist':
      return mutate(function(&$d) use ($a) {
        foreach ($d['gigs'] as &$g) if ($g['id'] === ($a['gig_id'] ?? '')) {
          $g['songs'] = resolve_songs(bandref($d, $g['band']), $a['songs'] ?? []); return ['updated'=>$g['id'],'songs'=>count($g['songs'])]; }
        fail('Gig not found'); });
    case 'spotify_create_playlist': return tool_spotify_create($a);
    case 'spotify_import_playlist': return tool_spotify_import($a);
  }
  fail("Unknown tool: $name");
}

// ---------- JSON-RPC over HTTP ----------
function out($o, $code = 200) { http_response_code($code); header('Content-Type: application/json'); echo json_encode($o, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if (!hash_equals('Bearer '.MCP_TOKEN, $auth)) out(['error'=>'unauthorized'], 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Allow: POST'); out(['error'=>'POST only'], 405); }

function handle($r) {
  global $TOOLS;
  $id = $r['id'] ?? null; $m = $r['method'] ?? ''; $p = $r['params'] ?? [];
  if (!array_key_exists('id', $r)) return null; // notification
  $ok = fn($res)=>['jsonrpc'=>'2.0','id'=>$id,'result'=>$res];
  switch ($m) {
    case 'initialize':
      return $ok(['protocolVersion'=>$p['protocolVersion'] ?? '2025-06-18','capabilities'=>['tools'=>new stdClass],'serverInfo'=>['name'=>'band-manager','version'=>'1.0.0']]);
    case 'ping': return $ok(new stdClass);
    case 'tools/list':
      return $ok(['tools'=>array_values(array_map(function($t){ unset($t['w']); return $t; }, array_filter($TOOLS, fn($t)=>ALLOW_WRITES || !$t['w'])))]);
    case 'tools/call':
      $t0 = microtime(true); $err = null;
      try { $res = run_tool($p['name'] ?? '', $p['arguments'] ?? []);
        return $ok(['content'=>[['type'=>'text','text'=>json_encode($res, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]]]);
      } catch (Exception $e) { $err = $e->getMessage(); return $ok(['content'=>[['type'=>'text','text'=>$err]],'isError'=>true]);
      } finally { log_call($p['name'] ?? '', $p['arguments'] ?? [], $err, (int)((microtime(true)-$t0)*1000)); }
  }
  return ['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>-32601,'message'=>"Method not found: $m"]];
}
$req = json_decode(file_get_contents('php://input'), true);
if (!is_array($req)) out(['jsonrpc'=>'2.0','id'=>null,'error'=>['code'=>-32700,'message'=>'Parse error']], 400);
if (array_is_list($req)) { $res = array_values(array_filter(array_map('handle', $req))); if (!$res) { http_response_code(202); exit; } out($res); }
$res = handle($req);
if ($res === null) { http_response_code(202); exit; }
out($res);

