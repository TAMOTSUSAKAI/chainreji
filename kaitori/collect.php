<?php
// 価格の自動収集。cron から「php collect.php」で毎時実行します。
// SSH/cronでPHPを直接動かせないサーバーでは
//   https://あなたのサイト/collect.php?key=管理用の合言葉
// を「URLを定期実行する」cron機能で呼び出してください。
require __DIR__ . '/lib/collect.php';
if (PHP_SAPI !== 'cli') {
  header('Content-Type: text/plain; charset=utf-8');
  $key = (string)cfg('admin_key');
  if ($key === '' || !hash_equals($key, (string)($_GET['key'] ?? ''))) { http_response_code(403); exit("forbidden\n"); }
  set_time_limit(0); ignore_user_abort(true);
}
run_collect(function (string $m) { echo date('H:i:s ') . $m . "\n"; @ob_flush(); flush(); });
