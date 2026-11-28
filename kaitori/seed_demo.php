<?php
// デモデータ投入（架空の店・架空の商品）。見た目と動作の確認用です。
// 実行: php seed_demo.php  または管理画面のボタンから。
require_once __DIR__ . '/lib/app.php';

function seed_demo(): int {
  mt_srand(20261128);
  $shops = [];
  foreach (['あおば', 'みなと', 'ひかり', 'さくら', 'つばめ', 'こだま', 'かえで', 'すばる', 'なぎさ', 'ほたる', 'いろは', 'やまと'] as $s)
    $shops[] = shop_id("デモ買取 {$s}店", 'https://example.com/');
  $defs = [
    'smartphone' => [['デモフォン 17 %s 256GB', 128000], ['デモフォン 17 Pro %s 512GB', 198000], ['デモフォン SE %s 128GB', 52000]],
    'tablet' => [['デモタブ Air 11インチ %s', 78000], ['デモタブ mini %s', 58000]],
    'pc' => [['デモブック Pro 14 %s', 228000], ['デモブック Air 13 %s', 128000]],
    'camera' => [['デモカム Z5 ボディ %s', 168000], ['デモカム コンパクト G9 %s', 82000]],
    'tv' => [['デモビジョン 4K 55型 %s', 96000]],
    'audio' => [['デモバッズ Pro 3 %s', 26000], ['デモヘッドホン NC900 %s', 38000]],
    'wearable' => [['デモウォッチ 11 45mm %s', 48000], ['デモバンド Fit %s', 9800]],
    'game' => [['デモステーション 6 %s', 62000], ['デモスイッチ ネオ %s', 46000], ['デモコントローラー %s', 7800]],
    'hobby' => [['デモカード 拡張パック BOX %s', 9200]],
    'kitchen' => [['デモ炊飯器 5.5合 %s', 42000]],
    'home-appliance' => [['デモクリーナー V20 %s', 56000], ['デモ空気清浄機 %s', 31000]],
    'beauty-health' => [['デモドライヤー ナノ %s', 29000]],
    'pc-peripherals' => [['デモルーター AX7 %s', 12800], ['デモSSD 2TB %s', 19800]],
    'car-outdoor' => [['デモポータブル電源 1000 %s', 72000]],
  ];
  $colors = ['ブラック', 'ホワイト', 'ブルー'];
  $now = time(); $n = 0; $seq = 1;
  $pdo = db(); $pdo->beginTransaction();
  foreach ($defs as $cat => $list) foreach ($list as [$tpl, $base]) foreach ($colors as $ci => $color) {
    if ($ci > 0 && mt_rand(0, 2) === 0) continue;
    $jan = '49' . str_pad((string)(99000000000 + $seq++), 11, '0', STR_PAD_LEFT);
    $name = sprintf($tpl, $color);
    q('INSERT OR REPLACE INTO products(jan,name,sname,category,views,ref_price,ref_url) VALUES(?,?,?,?,?,?,?)',
      [$jan, $name, norm($name), $cat, mt_rand(0, 400), mt_rand(0, 4) === 0 ? (int)round($base * mt_rand(90, 99) / 100, -2) : null, null]);
    q('DELETE FROM quotes WHERE jan=?', [$jan]); q('DELETE FROM history WHERE jan=?', [$jan]); q('DELETE FROM daily WHERE jan=?', [$jan]);
    // 市場全体の値動き（日次のランダムウォーク）＋店ごとの差
    $trend = mt_rand(-20, 20) / 10000; $level = 1.0; $market = [];
    for ($d = 120; $d >= 0; $d--) { $level *= 1 + $trend + mt_rand(-8, 8) / 1000; $market[$d] = $level; }
    $pick = $shops; shuffle($pick); $pick = array_slice($pick, 0, mt_rand(4, count($shops)));
    $state = [];
    foreach ($pick as $sid) {
      $bias = mt_rand(930, 1000) / 1000; $last = null;
      for ($d = 120; $d >= 0; $d--) {
        if ($last !== null && mt_rand(0, 2) !== 0) continue;        // 毎日は変えない
        $price = (int)round($base * $market[$d] * $bias * mt_rand(990, 1010) / 1000, -2);
        if ($price === $last) continue;
        $at = $now - $d * 86400 - ($d ? mt_rand(0, 80000) : mt_rand(60, 3500));
        q('INSERT INTO history(jan,shop_id,at,price) VALUES(?,?,?,?)', [$jan, $sid, $at, $price]);
        $last = $price; $state[$sid][$d] = $price;
      }
      q('INSERT INTO quotes(jan,shop_id,price,url,updated_at) VALUES(?,?,?,?,?)', [$jan, $sid, $last, 'https://example.com/', $now - mt_rand(30, 3500)]);
      $n++;
    }
    // 日次の最高値を履歴から再構成
    $cur = [];
    for ($d = 120; $d >= 1; $d--) {
      foreach ($state as $sid => $byDay) if (isset($byDay[$d])) $cur[$sid] = $byDay[$d];
      if ($cur) q('INSERT OR REPLACE INTO daily(jan,day,max_price) VALUES(?,?,?)', [$jan, date('Y-m-d', $now - $d * 86400), max($cur)]);
    }
  }
  $pdo->commit();
  refresh_stats();
  meta_set('demo', '1');
  return $n;
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) echo seed_demo() . " 件のデモ価格を投入しました\n";
