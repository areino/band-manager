<?php
require_once __DIR__ . '/config.php';   // all settings and secrets live in data/config.json
date_default_timezone_set(TZ);



$dir = __DIR__ . '/data';
$life = 60 * 60 * 24 * 365;                    // stay logged in for a year
if (!is_dir("$dir/sessions")) mkdir("$dir/sessions", 0700, true);
ini_set('session.save_path', "$dir/sessions"); // your own folder, so the host's cleanup can't delete it
ini_set('session.gc_maxlifetime', $life);
session_set_cookie_params([
  'lifetime' => $life,
  'path'     => '/',
  'secure'   => !empty($_SERVER['HTTPS']),
  'httponly' => true,
  'samesite' => 'Lax',
]);
session_start();


if (!is_dir($dir)) { mkdir($dir, 0750); file_put_contents("$dir/.htaccess", "Require all denied\nDeny from all\n"); }
define('DATA', "$dir/data.json");

function ld() { $d = is_file(DATA) ? json_decode(file_get_contents(DATA), true) : null; return array_merge(['bands'=>[], 'practices'=>[], 'gigs'=>[]], $d ?: []); }
function sv($d) { file_put_contents(DATA, json_encode($d, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE), LOCK_EX); }
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }
function url($s) { $s = trim((string)$s); return preg_match('#^https?://#i', $s) ? $s : ''; }
function fmt($date, $time) { return date('D j M', strtotime($date)) . ' · ' . $time; }
function fnd($list, $id) { foreach ($list as $x) if ($x['id'] === $id) return $x; return null; }
function smap($band) { $m = []; foreach ($band['songs'] ?? [] as $s) $m[$s['id']] = $s; return $m; }

// ---------- ICS feed (token protected) ----------
function esc($s) { return str_replace(['\\',';',',',"\r","\n"], ['\\\\','\\;','\\,','','\\n'], (string)$s); }
function fold($l) { return rtrim(chunk_split($l, 73, "\r\n ")); }
function ics($d, $only = null) {
  $o = ["BEGIN:VCALENDAR","VERSION:2.0","PRODID:-//Band Manager//EN","CALSCALE:GREGORIAN","X-WR-CALNAME:Bands","X-WR-TIMEZONE:".TZ];
  $ev = function($uid,$date,$time,$dur,$sum,$loc,$desc,$rr=false) use (&$o) {
    $s = strtotime("$date $time"); $e = $s + max(15,(int)$dur)*60;
    $o[]="BEGIN:VEVENT"; $o[]="UID:$uid@bandmanager"; $o[]="DTSTAMP:".gmdate('Ymd\THis\Z');
    $o[]="DTSTART;TZID=".TZ.":".date('Ymd\THis',$s); $o[]="DTEND;TZID=".TZ.":".date('Ymd\THis',$e);
    if ($rr) $o[]="RRULE:FREQ=WEEKLY";
    $o[]="SUMMARY:".esc($sum); if ($loc) $o[]="LOCATION:".esc($loc); if ($desc) $o[]="DESCRIPTION:".esc($desc);
    $o[]="END:VEVENT";
  };
  foreach ($d['practices'] as $p) { if ($only && $p['band']!==$only) continue; $b = fnd($d['bands'],$p['band']);
    $ev($p['id'],$p['date'],$p['time'],$p['dur'],($b['name']??'Band').' practice',$p['place'],$p['notes'],!empty($p['weekly'])); }
  foreach ($d['gigs'] as $g) { if ($only && $g['band']!==$only) continue; $b = fnd($d['bands'],$g['band']); $sm = smap($b);
    $desc = $g['notes']; $n = 0;
    foreach ($g['songs'] as $sid) if (isset($sm[$sid])) { $desc .= ($n++ ? "\n" : ($desc ? "\n\n" : '')."Set list:\n").$n.'. '.$sm[$sid]['title'].($sm[$sid]['key']?' ('.$sm[$sid]['key'].')':''); }
    $ev($g['id'],$g['date'],$g['time'],$g['dur'],($b['name']??'Band').' gig: '.$g['place'],$g['place'],$desc); }
  $o[]="END:VCALENDAR";
  return implode("\r\n", array_map('fold',$o))."\r\n";
}
if (isset($_GET['feed'])) {
  if (!hash_equals(FEED_TOKEN, $_GET['feed'])) { http_response_code(403); exit('Forbidden'); }
  header('Content-Type: text/calendar; charset=utf-8');
  if (isset($_GET['dl'])) header('Content-Disposition: attachment; filename="band.ics"');
  echo ics(ld(), $_GET['b'] ?? null); exit;
}

// ---------- Auth + POST actions ----------
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$auth = !empty($_SESSION['ok']);
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $a = $_POST['a'] ?? '';
  if ($a === 'login') {
    if (hash_equals(PASSWORD, $_POST['pw'] ?? '')) { $_SESSION['ok'] = true; session_regenerate_id(true); header('Location: ./'); exit; }
    $err = 'Wrong password';
  } elseif ($auth && hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
    $d = ld(); $id = $_POST['id'] ?: bin2hex(random_bytes(6)); $bid = $_POST['band'] ?? ''; $back = './';
    $up = function($k,$item) use (&$d,$id) { foreach ($d[$k] as $i=>$x) if ($x['id']===$id) { $d[$k][$i]=$item; return; } $d[$k][]=$item; };
    $dt = fn($k)=>preg_match('/^\d{4}-\d\d-\d\d$/',$_POST[$k]??'') ? $_POST[$k] : date('Y-m-d');
    $tm = fn($k)=>preg_match('/^\d\d:\d\d$/',$_POST[$k]??'') ? $_POST[$k] : '20:00';
    switch ($a) {
      case 'save_band':
        $b = fnd($d['bands'],$id) ?: ['songs'=>[]]; $b['id']=$id; $b['name']=trim($_POST['name'])?:'Band'; $b['link']=url($_POST['link'] ?? '');
        $up('bands',$b); $_SESSION['b']=$id; $back='?v=songs'; break;
      case 'save_practice':
        $up('practices',['id'=>$id,'band'=>$bid,'place'=>trim($_POST['place']),'date'=>$dt('date'),'time'=>$tm('time'),'dur'=>(int)$_POST['dur']?:120,'weekly'=>!empty($_POST['weekly']),'notes'=>trim($_POST['notes'])]); $back='?v=practices'; break;
      case 'save_gig':
        $sm = smap(fnd($d['bands'],$bid)); $songs = [];
        foreach ($_POST['s'] ?? [] as $sid) if (isset($sm[$sid]) && !in_array($sid,$songs)) $songs[] = $sid;
        $up('gigs',['id'=>$id,'band'=>$bid,'place'=>trim($_POST['place']),'date'=>$dt('date'),'time'=>$tm('time'),'dur'=>(int)$_POST['dur']?:90,'songs'=>$songs,'notes'=>trim($_POST['notes'])]); $back='?v=gigs'; break;
      case 'save_song':
        $song = ['id'=>$id,'title'=>trim($_POST['title'])?:'Untitled','key'=>trim($_POST['key']),'spotify'=>url($_POST['sp']),'youtube'=>url($_POST['yt']),'moises'=>url($_POST['mo']),'songsterr'=>url($_POST['ss']),'notes'=>trim($_POST['notes'])];
        $old = fnd(fnd($d['bands'],$bid)['songs'] ?? [], $id) ?: [];                       // bpm/chords may come from the local analyser
        $bpm = isset($_POST['bpm']) ? (int)$_POST['bpm'] : (int)($old['bpm'] ?? 0);
        if ($bpm >= 20 && $bpm <= 300) $song['bpm'] = $bpm;
        $ch = isset($_POST['chords']) ? str_replace(["\r\n","\r"], "\n", trim($_POST['chords'])) : (string)($old['chords'] ?? '');
        if ($ch !== '') $song['chords'] = mb_substr($ch, 0, 20000);
        foreach ($d['bands'] as &$b) if ($b['id']===$bid) { $f = false;
          foreach ($b['songs'] as $i=>$x) if ($x['id']===$id) { $b['songs'][$i]=$song; $f=true; }
          if (!$f) $b['songs'][] = $song; }
        unset($b); $back='?v=songs'; break;
      case 'del':
        $k = $_POST['k']; $id = $_POST['id'];
        if ($k==='practice') { $d['practices']=array_values(array_filter($d['practices'],fn($x)=>$x['id']!==$id)); $back='?v=practices'; }
        if ($k==='gig') { $d['gigs']=array_values(array_filter($d['gigs'],fn($x)=>$x['id']!==$id)); $back='?v=gigs'; }
        if ($k==='song') { foreach ($d['bands'] as &$b) $b['songs']=array_values(array_filter($b['songs'],fn($x)=>$x['id']!==$id)); unset($b);
          foreach ($d['gigs'] as &$g) $g['songs']=array_values(array_diff($g['songs'],[$id])); unset($g); $back='?v=songs'; }
        if ($k==='band') { $d['bands']=array_values(array_filter($d['bands'],fn($x)=>$x['id']!==$id));
          $d['practices']=array_values(array_filter($d['practices'],fn($x)=>$x['band']!==$id));
          $d['gigs']=array_values(array_filter($d['gigs'],fn($x)=>$x['band']!==$id)); $back='?v=bands'; }
        break;
    }
    sv($d); header("Location: $back"); exit;
  }
}
if (isset($_GET['logout'])) { session_destroy(); header('Location: ./'); exit; }

// ---------- View ----------
$v = $_GET['v'] ?? 'home';
$d = $auth ? ld() : null;
$edit = $_GET['edit'] ?? null; $new = isset($_GET['new']);
if ($auth) {
  if (isset($_GET['b']) && fnd($d['bands'],$_GET['b'])) $_SESSION['b'] = $_GET['b'];
  $cb = fnd($d['bands'], $_SESSION['b'] ?? '') ?: ($d['bands'][0] ?? null);
  if (!$cb && $v !== 'bands') { $v = 'bands'; $new = true; }
  if (in_array($v,['practices','gigs','songs']) && !$cb) { $v = 'bands'; }
}
$csrf = $_SESSION['csrf'];
$base = (($_SERVER['HTTPS']??'')?'https':'http').'://'.($_SERVER['HTTP_HOST']??'').strtok($_SERVER['REQUEST_URI'],'?');
$feed = $base.'?feed='.FEED_TOKEN;
$multi = $auth && count($d['bands']) > 1;

function links($s) {
  $o=''; foreach (['spotify'=>'Spotify','youtube'=>'YouTube','moises'=>'Moises','songsterr'=>'Songsterr'] as $k=>$n)
    if (!empty($s[$k])) $o.='<a class="chip" href="'.h($s[$k]).'" target="_blank" rel="noopener">'.$n.'</a>';
  return $o;
}
function bpmtag($s) { return !empty($s['bpm']) ? ' <span class="mu">· '.(int)$s['bpm'].' BPM</span>' : ''; }
function chordbox($s) {
  return !empty($s['chords']) ? '<details><summary class="mu">Chords</summary><pre style="white-space:pre-wrap;font-size:13px;margin:6px 0">'.h($s['chords']).'</pre></details>' : '';
}
function delform($k,$id,$csrf) {
  return '<form method="post" onsubmit="return confirm(\'Delete?\')" style="display:inline"><input type="hidden" name="a" value="del"><input type="hidden" name="k" value="'.$k.'"><input type="hidden" name="id" value="'.h($id).'"><input type="hidden" name="csrf" value="'.$csrf.'"><button class="link danger">Delete</button></form>';
}
function upcoming($d) {
  $today = strtotime('today'); $out = [];
  foreach ($d['practices'] as $p) {
    $t = strtotime($p['date']);
    if (!empty($p['weekly'])) { while ($t < $today) $t = strtotime('+1 week', $t); }
    if ($t >= $today) $out[] = ['ts'=>strtotime(date('Y-m-d',$t).' '.$p['time']),'type'=>'practice','item'=>$p,'date'=>date('Y-m-d',$t)];
  }
  foreach ($d['gigs'] as $g) if (strtotime($g['date']) >= $today) $out[] = ['ts'=>strtotime($g['date'].' '.$g['time']),'type'=>'gig','item'=>$g,'date'=>$g['date']];
  usort($out, fn($a,$b)=>$a['ts']<=>$b['ts']);
  return $out;
}
function setlist($g, $band) { // ordered song list html
  $sm = smap($band); $o = '<ol class="songs">';
  foreach ($g['songs'] as $sid) if (isset($sm[$sid])) { $x = $sm[$sid];
    $o .= '<li>'.h($x['title']).($x['key']?' <span class="mu">· '.h($x['key']).'</span>':'').bpmtag($x).($x['notes']?'<div class="mu">'.h($x['notes']).'</div>':'').'<div>'.links($x).'</div>'.chordbox($x).'</li>'; }
  return $o.'</ol>';
}
$J = JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT;
?>



<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title>Band Manager</title>

<style>
:root{--bg:#f6f6f4;--card:#fff;--tx:#1b1b1b;--mu:#6b6b6b;--ac:#2d5be3;--bd:#e2e2de;--dg:#c0392b}
@media(prefers-color-scheme:dark){:root{--bg:#141416;--card:#1f1f23;--tx:#eee;--mu:#9a9aa0;--ac:#7c9cff;--bd:#33333a;--dg:#ff7b6b}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--tx);font:16px/1.4 system-ui,sans-serif;padding:0 0 80px;padding-top:env(safe-area-inset-top)}
main{max-width:640px;margin:0 auto;padding:12px}
h1{font-size:1.3rem;margin:8px 0 12px;display:flex;justify-content:space-between;align-items:center}
.top{display:flex;gap:8px;align-items:center;margin-bottom:4px}.top select{flex:1}
.card{background:var(--card);border:1px solid var(--bd);border-radius:12px;padding:12px;margin-bottom:10px}
.row{display:flex;justify-content:space-between;gap:8px;align-items:flex-start}
.mu{color:var(--mu);font-size:.9rem}.tag{font-size:.7rem;padding:2px 7px;border-radius:99px;background:var(--ac);color:#fff;margin-left:6px;vertical-align:middle}
.tag.g{background:#c27a00}.tag.b{background:var(--mu)}
a{color:var(--ac);text-decoration:none}
.chip{display:inline-block;border:1px solid var(--bd);border-radius:99px;padding:3px 10px;margin:4px 4px 0 0;font-size:.85rem}
nav{position:fixed;bottom:0;left:0;right:0;display:flex;background:var(--card);border-top:1px solid var(--bd);padding-bottom:env(safe-area-inset-bottom)}
nav a{flex:1;text-align:center;padding:14px 0;color:var(--mu);font-size:.9rem}nav a.on{color:var(--ac);font-weight:600}
label{display:block;font-size:.85rem;color:var(--mu);margin:10px 0 3px}
input,select,textarea{width:100%;font:inherit;padding:10px;border:1px solid var(--bd);border-radius:8px;background:var(--bg);color:var(--tx)}
input[type=checkbox]{width:auto;margin-right:8px}
.g2{display:grid;grid-template-columns:1fr 1fr;gap:8px}
button{font:inherit;padding:11px 16px;border:0;border-radius:8px;background:var(--ac);color:#fff}
button.link{background:none;color:var(--ac);padding:0}button.danger,.danger{color:var(--dg)}
button.sec{background:var(--bd);color:var(--tx)}button.sm{padding:6px 10px}
.sel{display:flex;align-items:center;gap:6px;border:1px solid var(--bd);border-radius:10px;padding:6px 8px;margin:6px 0}.sel span{flex:1}
ol.songs{padding-left:22px;margin:8px 0 0}ol.songs li{margin-bottom:6px}
details summary{cursor:pointer;color:var(--ac);margin-top:6px}
code{word-break:break-all;font-size:.8rem}.err{color:var(--dg)}

select:disabled {
  background-color: #eee;
  color: #777;
  opacity: 1;
}

</style></head>

<body><main>

<?php if (!$auth): ?>
  <h1>🎸 Band Manager</h1>
  <form method="post" class="card"><input type="hidden" name="a" value="login">
    <label>Password</label><input type="password" name="pw" autofocus>
    <?php if ($err) echo '<p class="err">'.h($err).'</p>'; ?>
    <p><button>Log in</button></p>
  </form>
<?php else:
if ($cb): ?>
  <div class="top"><select <?= in_array($v, ['home','cal']) ? 'disabled' : '' ?> onchange="location='?v=<?=h($v)?>&b='+this.value">
    <?php foreach ($d['bands'] as $b) echo '<option value="'.h($b['id']).'" '.($b['id']===$cb['id']?'selected':'').'>'.h($b['name']).'</option>'; ?></select>
    <a href="?v=bands" title="Bands">⚙ Bands</a> <a href="?logout=1" class="mu">Out</a></div>
<?php endif;

if ($v === 'home'): $up = upcoming($d); ?>
  <h1>Upcoming</h1>
  <?php if (!$up) echo '<p class="mu">Nothing scheduled yet.</p>';
  foreach (array_slice($up,0,15) as $u): $i=$u['item']; $ub = fnd($d['bands'],$i['band']); ?>
    <div class="card">
      <b><?=h(date('D j M',strtotime($u['date'])))?> · <?=h($i['time'])?></b>
      <span class="tag <?=$u['type']==='gig'?'g':''?>"><?=$u['type']?></span><?=$multi?'<span class="tag b">'.h($ub['name']??'').'</span>':''?>
      <div><?=h($i['place'])?></div>
      <?php if ($i['notes']) echo '<div class="mu">'.h($i['notes']).'</div>';
      if ($u['type']==='gig' && $i['songs']) echo '<details><summary>Set list ('.count($i['songs']).' songs)</summary>'.setlist($i,$ub).'</details>'; ?>
    </div>
  <?php endforeach; ?>

<?php elseif ($v === 'bands'):
  if ($new || $edit): $b = $edit ? fnd($d['bands'],$edit) : null; ?>
    <h1><?=$b?'Edit':'New'?> band</h1>
    <form method="post" class="card"><input type="hidden" name="a" value="save_band"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="id" value="<?=h($b['id']??'')?>">
      <label>Name</label><input name="name" required value="<?=h($b['name']??'')?>">
      <label>Link (optional, e.g. Instagram)</label><input name="link" type="url" placeholder="https://instagram.com/..." value="<?=h($b['link']??'')?>">
      <p><button>Save</button> <?php if ($d['bands']) echo '<a href="?v=bands" class="mu">Cancel</a>'; ?></p>
    </form>
  <?php else: ?>
    <h1>Bands <a href="?v=bands&new=1">+ New</a></h1>
    <?php foreach ($d['bands'] as $b): ?>
      <div class="card"><div class="row"><div><b><?=h($b['name'])?></b><div class="mu"><?=count($b['songs'])?> songs in repertoire</div>
        <?php if (!empty($b['link'])): ?><div class="mu"><a href="<?=h($b['link'])?>" target="_blank" rel="noopener noreferrer"><?=h(preg_replace('#^https?://(www\.)?#i','',rtrim($b['link'],'/')))?></a></div><?php endif; ?></div>
        <div><a href="?v=bands&edit=<?=h($b['id'])?>">Edit</a> <?=delform('band',$b['id'],$csrf)?></div></div></div>
    <?php endforeach; ?>
    <p class="mu">Deleting a band also deletes its practices, gigs and songs.</p>
  <?php endif; ?>

<?php elseif ($v === 'songs'):
  if ($new || $edit): $s = $edit ? fnd($cb['songs'],$edit) : null; ?>
    <h1><?=$s?'Edit':'New'?> song</h1>
    <form method="post" class="card"><input type="hidden" name="a" value="save_song"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="id" value="<?=h($s['id']??'')?>"><input type="hidden" name="band" value="<?=h($cb['id'])?>">
      <div class="g2"><div><label>Title</label><input name="title" required value="<?=h($s['title']??'')?>"></div>
      <div><label>Key</label><input name="key" placeholder="Am" value="<?=h($s['key']??'')?>"></div></div>
      <div class="g2"><div><label>BPM</label><input name="bpm" type="number" min="20" max="300" value="<?=h($s['bpm']??'')?>"></div><div></div></div>
      <label>Spotify URL</label><input name="sp" value="<?=h($s['spotify']??'')?>">
      <label>YouTube URL</label><input name="yt" value="<?=h($s['youtube']??'')?>">
      <label>Moises URL</label><input name="mo" value="<?=h($s['moises']??'')?>">
      <label>Songsterr URL</label><input name="ss" value="<?=h($s['songsterr']??'')?>">
      <label>Notes (tempo, intro, capo…)</label><textarea name="notes" rows="2"><?=h($s['notes']??'')?></textarea>
      <label>Chords</label><textarea name="chords" rows="8" style="font-family:monospace" placeholder=""><?=h($s['chords']??'')?></textarea>
      <p><button>Save</button> <a href="?v=songs" class="mu">Cancel</a></p>
    </form>
  <?php else: $ss = $cb['songs']; usort($ss,fn($a,$b)=>strcasecmp($a['title'],$b['title'])); ?>
    <h1>Repertoire <a href="?v=songs&new=1">+ New song</a></h1>
    <p class="mu">All the songs <?=h($cb['name'])?> can play. Gigs pick an ordered subset from here.</p>
    <?php foreach ($ss as $s): ?>
      <div class="card"><div class="row"><div><b><?=h($s['title'])?></b><?=$s['key']?' <span class="mu">· '.h($s['key']).'</span>':''?><?=bpmtag($s)?>
        <?=$s['notes']?'<div class="mu">'.h($s['notes']).'</div>':''?><div><?=links($s)?></div><?=chordbox($s)?></div>
        <div><a href="?v=songs&edit=<?=h($s['id'])?>">Edit</a> <?=delform('song',$s['id'],$csrf)?></div></div></div>
    <?php endforeach; endif; ?>

<?php elseif ($v === 'practices'):
  if ($new || $edit): $p = $edit ? fnd($d['practices'],$edit) : null; ?>
    <h1><?=$p?'Edit':'New'?> practice</h1>
    <form method="post" class="card"><input type="hidden" name="a" value="save_practice"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="id" value="<?=h($p['id']??'')?>"><input type="hidden" name="band" value="<?=h($p['band']??$cb['id'])?>">
      <label>Place</label><input name="place" required value="<?=h($p['place']??'')?>">
      <div class="g2"><div><label>Date (first / this one)</label><input type="date" name="date" required value="<?=h($p['date']??date('Y-m-d'))?>"></div>
      <div><label>Time</label><input type="time" name="time" required value="<?=h($p['time']??'20:00')?>"></div></div>
      <label>Duration (minutes)</label><input type="number" name="dur" value="<?=h($p['dur']??120)?>">
      <label><input type="checkbox" name="weekly" <?=!empty($p['weekly'])?'checked':''?>>Same slot every week</label>
      <label>Notes</label><textarea name="notes" rows="2"><?=h($p['notes']??'')?></textarea>
      <p><button>Save</button> <a href="?v=practices" class="mu">Cancel</a></p>
    </form>
  <?php else: ?>
    <h1>Practices <a href="?v=practices&new=1">+ New</a></h1>
    <p class="mu">For a changing schedule, add one entry per session. For a fixed slot, add one entry and tick “every week”.</p>
    <?php $ps=array_filter($d['practices'],fn($x)=>$x['band']===$cb['id']); usort($ps,fn($a,$b)=>strcmp($a['date'].$a['time'],$b['date'].$b['time']));
    foreach ($ps as $p): ?>
      <div class="card"><div class="row"><div>
        <b><?=h(!empty($p['weekly']) ? 'Every '.date('l',strtotime($p['date'])).' · '.$p['time'] : fmt($p['date'],$p['time']))?></b>
        <?=!empty($p['weekly'])?'<span class="tag">weekly</span>':''?>
        <div><?=h($p['place'])?></div><?php if ($p['notes']) echo '<div class="mu">'.h($p['notes']).'</div>'; ?>
      </div><div><a href="?v=practices&edit=<?=h($p['id'])?>">Edit</a> <?=delform('practice',$p['id'],$csrf)?></div></div></div>
    <?php endforeach; endif; ?>

<?php elseif ($v === 'gigs'):
  if ($new || $edit): $g = $edit ? fnd($d['gigs'],$edit) : null;
    $rep = []; foreach ($cb['songs'] as $s) $rep[$s['id']] = $s['title'].($s['key']?' ('.$s['key'].')':''); ?>
    <h1><?=$g?'Edit':'New'?> gig</h1>
    <form method="post" class="card"><input type="hidden" name="a" value="save_gig"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="id" value="<?=h($g['id']??'')?>"><input type="hidden" name="band" value="<?=h($cb['id'])?>">
      <label>Venue / place</label><input name="place" required value="<?=h($g['place']??'')?>">
      <div class="g2"><div><label>Date</label><input type="date" name="date" required value="<?=h($g['date']??date('Y-m-d'))?>"></div>
      <div><label>Start time</label><input type="time" name="time" required value="<?=h($g['time']??'21:00')?>"></div></div>
      <label>Duration (minutes)</label><input type="number" name="dur" value="<?=h($g['dur']??90)?>">
      <label>Notes (soundcheck, pay, contact…)</label><textarea name="notes" rows="3"><?=h($g['notes']??'')?></textarea>
      <label>Set list (in playing order)</label>
      <div id="sel"></div>
      <div class="top"><select id="pick"></select><button type="button" class="sec sm" onclick="addOne()">Add</button><button type="button" class="sec sm" onclick="addAll()">All</button></div>
      <p><button>Save</button> <a href="?v=gigs" class="mu">Cancel</a></p>
    </form>
    <script>
    var REP=<?=json_encode($rep?:new stdClass,$J)?>, SEL=<?=json_encode(array_values(array_filter($g['songs']??[],fn($x)=>isset($rep[$x]))),$J)?>;
    function draw(){
      var box=document.getElementById('sel'),pk=document.getElementById('pick');box.innerHTML='';pk.innerHTML='';
      SEL.forEach(function(id,i){
        var r=document.createElement('div');r.className='sel';
        var n=document.createElement('span');n.textContent=(i+1)+'. '+REP[id];
        var hi=document.createElement('input');hi.type='hidden';hi.name='s[]';hi.value=id;
        r.append(n,hi,btn('▲',function(){mv(i,-1)}),btn('▼',function(){mv(i,1)}),btn('✕',function(){SEL.splice(i,1);draw()}));
        box.appendChild(r)});
      Object.keys(REP).forEach(function(id){if(SEL.indexOf(id)<0){var o=document.createElement('option');o.value=id;o.textContent=REP[id];pk.appendChild(o)}});
    }
    function btn(t,f){var b=document.createElement('button');b.type='button';b.className='sec sm';b.textContent=t;b.onclick=f;return b}
    function mv(i,d){var j=i+d;if(j<0||j>=SEL.length)return;var t=SEL[i];SEL[i]=SEL[j];SEL[j]=t;draw()}
    function addOne(){var v=document.getElementById('pick').value;if(v){SEL.push(v);draw()}}
    function addAll(){Object.keys(REP).forEach(function(id){if(SEL.indexOf(id)<0)SEL.push(id)});draw()}
    draw();
    </script>
  <?php else: ?>
    <h1>Gigs <a href="?v=gigs&new=1">+ New</a></h1>
    <?php $gs=array_filter($d['gigs'],fn($x)=>$x['band']===$cb['id']); usort($gs,fn($a,$b)=>strcmp($a['date'].$a['time'],$b['date'].$b['time']));
    foreach ($gs as $g): $past=strtotime($g['date'])<strtotime('today'); ?>
      <div class="card" style="<?=$past?'opacity:.55':''?>"><div class="row"><div>
        <b><?=h(fmt($g['date'],$g['time']))?></b><div><?=h($g['place'])?></div>
        <?php if ($g['notes']) echo '<div class="mu">'.nl2br(h($g['notes'])).'</div>';
        if ($g['songs']) echo '<details><summary>Set list ('.count($g['songs']).' songs)</summary>'.setlist($g,$cb).'</details>'; ?>
      </div><div><a href="?v=gigs&edit=<?=h($g['id'])?>">Edit</a> <?=delform('gig',$g['id'],$csrf)?></div></div></div>
    <?php endforeach; endif; ?>

<?php elseif ($v === 'cal'): ?>
  <h1>Integrations</h1>

  <div class="card">
    <b>Subscribe from Proton Calendar</b>
    <p class="mu">Proton Calendar (web) → “+” next to My calendars → Add calendar from URL. Paste a link below. It is read-only and refreshes on Proton’s schedule, not instantly. Your site must be reachable over HTTPS.</p>
    <p class="mu">All bands:</p><code><?=h($feed)?></code>
    <?php foreach ($d['bands'] as $b) echo '<p class="mu">'.h($b['name']).' only:</p><code>'.h($feed.'&b='.$b['id']).'</code>'; ?>
    <p><a class="chip" href="<?=h($feed)?>&dl=1">Download .ics (all)</a></p>
  </div>

  <div class="card">
    <b>MCP server (for Claude)</b>
    <p class="mu">Lets Claude read and change your bands, practices, gigs and repertoire. Anyone with the token has full access, so keep it private.</p>
    <p class="mu">Server address:</p><code><?=h(MCP_URL)?></code>
    <p class="mu">Auth token (sent as “Authorization: Bearer …”):</p><code><?=h(MCP_TOKEN)?></code>
  </div>

<?php endif; ?>
<?php if ($cb): ?><nav>
  <?php foreach (['home'=>'Upcoming','practices'=>'Practice','gigs'=>'Gigs','songs'=>'Songs','cal'=>'Integrations'] as $k=>$n) echo '<a href="?v='.$k.'" class="'.($v===$k?'on':'').'">'.$n.'</a>'; ?>
</nav><?php endif; ?>
<?php endif; ?>
</main></body></html>
