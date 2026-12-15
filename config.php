<?php
// Loads data/config.json and defines each key as a constant (PASSWORD, MCP_TOKEN, SP_CLIENT_ID, ...).
// Safe to include from several files; it only runs once per request. Contains no secrets itself.
if (!defined('CONFIG_LOADED')) {
  define('CONFIG_LOADED', true);
  $f = __DIR__ . '/data/config.json';
  $c = is_file($f) ? json_decode(file_get_contents($f), true) : null;
  if (!is_array($c)) { http_response_code(500); exit('Server config missing or invalid (data/config.json)'); }
  foreach ($c as $k => $v) if (!defined($k)) define($k, $v);
  unset($f, $c, $k, $v);
}
