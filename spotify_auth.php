<?php
// One-time Spotify login. Open  https://areino.eu/bands/spotify_auth.php?key=<SP_AUTH_KEY>  in a browser.
require __DIR__ . '/spotify.php';
session_start();

if (isset($_GET['error'])) die('Spotify said: ' . htmlspecialchars($_GET['error']));

if (isset($_GET['code'])) {                       // Spotify redirected back here
  $st = $_SESSION['sp_state'] ?? '';
  if ($st === '' || !hash_equals($st, $_GET['state'] ?? '')) { http_response_code(400); die('Bad state'); }
  unset($_SESSION['sp_state']);
  sp_exchange_code($_GET['code']);
  die('Spotify connected. You can close this page.');
}

if (!hash_equals(SP_AUTH_KEY, $_GET['key'] ?? '')) { http_response_code(403); die('Forbidden'); }
$_SESSION['sp_state'] = bin2hex(random_bytes(8));
header('Location: ' . sp_auth_url($_SESSION['sp_state']));
