<?php
// ============================================================
// 買取価格比較サイト 共通ライブラリ（DB・ヘルパー・取り込み処理）
// ============================================================
date_default_timezone_set('Asia/Tokyo');

const CATS = [
  'smartphone' => 'スマホ・携帯', 'tablet' => 'タブレット', 'pc' => 'パソコン・PCパーツ',
  'camera' => 'カメラ・レンズ', 'tv' => 'テレビ・映像', 'audio' => 'オーディオ',
  'wearable' => 'ウェアラブル・時計', 'game' => 'ゲーム', 'hobby' => 'トレカ・ホビー',
  'kitchen' => 'キッチン家電', 'home-appliance' => '生活家電', 'beauty-health' => '美容・健康',
  'pc-peripherals' => 'PC周辺・ネットワーク', 'car-outdoor' => 'カー・アウトドア・工具', 'other' => 'その他',
];

function cfg(string $k) {
  static $c = null;
  if ($c === null) {
    $c = [
      'site_name' => '買取プライスナビ',
      'tagline' => 'いちばん高く売れる店が、ひと目でわかる。',
      'admin_key' => '',
      'user_agent' => 'KaitoriPriceBot/1.0',
      'fetch_delay_sec' => 2,
    ];
    $f = __DIR__ . '/../config.php';
    if (is_file($f)) $c = array_merge($c, (array)require $f);
  }
  return $c[$k] ?? null;
}

function db(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;
  $dir = __DIR__ . '/../data';
  if (!is_dir($dir)) {
    mkdir($dir, 0755, true);
    @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
  }
  $pdo = new PDO('sqlite:' . $dir . '/kaitori.sqlite', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
  $pdo->exec('PRAGMA busy_timeout=10000');
  $pdo->exec("
    CREATE TABLE IF NOT EXISTS shops(id INTEGER PRIMARY KEY, name TEXT UNIQUE NOT NULL, url TEXT);
    CREATE TABLE IF NOT EXISTS products(
      jan TEXT PRIMARY KEY, name TEXT NOT NULL, sname TEXT NOT NULL, category TEXT NOT NULL DEFAULT 'other',
      image TEXT, ref_price INTEGER, ref_url TEXT, views INTEGER NOT NULL DEFAULT 0,
      max_price INTEGER, max_shop INTEGER, shop_count INTEGER NOT NULL DEFAULT 0,
      base7 INTEGER, chg7 INTEGER, updated_at INTEGER);
    CREATE TABLE IF NOT EXISTS quotes(
      jan TEXT NOT NULL, shop_id INTEGER NOT NULL, price INTEGER NOT NULL, url TEXT, updated_at INTEGER NOT NULL,
      PRIMARY KEY(jan, shop_id)) WITHOUT ROWID;
    CREATE TABLE IF NOT EXISTS history(jan TEXT NOT NULL, shop_id INTEGER NOT NULL, at INTEGER NOT NULL, price INTEGER);
    CREATE INDEX IF NOT EXISTS history_jan_at ON history(jan, at);
    CREATE TABLE IF NOT EXISTS daily(jan TEXT NOT NULL, day TEXT NOT NULL, max_price INTEGER NOT NULL,
      PRIMARY KEY(jan, day)) WITHOUT ROWID;
    CREATE TABLE IF NOT EXISTS meta(k TEXT PRIMARY KEY, v TEXT);
    CREATE INDEX IF NOT EXISTS products_cat ON products(category, views);
    CREATE INDEX IF NOT EXISTS quotes_shop ON quotes(shop_id, updated_at);
  ");
  return $pdo;
}

function q(string $sql, array $args = []): PDOStatement {
  $st = db()->prepare($sql);
  $st->execute($args);
  return $st;
}
function meta_get(string $k, $default = null) {
  $v = q('SELECT v FROM meta WHERE k=?', [$k])->fetchColumn();
  return $v === false ? $default : $v;
}
function meta_set(string $k, string $v): void {
  q('INSERT INTO meta(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v', [$k, $v]);
}

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function yen($n): string { return '¥' . number_format((int)$n); }
function ago(int $t): string {
  $d = time() - $t;
  if ($d < 60) return 'たった今';
  if ($d < 3600) return floor($d / 60) . '分前';
  if ($d < 86400) return floor($d / 3600) . '時間前';
  return floor($d / 86400) . '日前';
}

/** 検索用に正規化（全角英数→半角、カタカナ統一、小文字化） */
function norm(string $s): string {
  return mb_strtolower(trim(preg_replace('/\s+/u', ' ', mb_convert_kana($s, 'asKVC'))));
}

/** JANコード（8/12/13桁）を13桁文字列に正規化。不正ならnull */
function norm_jan(string $s): ?string {
  $d = preg_replace('/\D/', '', mb_convert_kana($s, 'n'));
  if (strlen($d) === 12) $d = '0' . $d;
  return (strlen($d) === 13 || strlen($d) === 8) ? $d : null;
}

/** 商品名からカテゴリを推定（CSVでcategoryを指定すればそちらが優先） */
function guess_cat(string $name): string {
  $n = norm($name);
  $rules = [
    'hobby' => 'ポケモンカード|トレカ|遊戯王|ワンピースカード|フィギュア|プラモ|レゴ|lego',
    'game' => 'switch|playstation|ps5|ps4|xbox|dualsense|quest|ゲーム',
    'smartphone' => 'iphone|pixel|galaxy s|galaxy z|xperia|aquos|スマートフォン|スマホ',
    'tablet' => 'ipad|タブレット|kindle|galaxy tab|lavie tab',
    'wearable' => 'watch|ウォッチ|fitbit|garmin|腕時計',
    'camera' => 'カメラ|レンズ|eos|lumix|gopro|instax|powershot|cyber-shot|ミラーレス',
    'audio' => 'イヤホン|ヘッドホン|スピーカー|airpods|wf-|wh-|linkbuds|jbl|bose|サウンドバー',
    'tv' => 'テレビ|bravia|regza|プロジェクター|レコーダー|fire tv|chromecast',
    'pc-peripherals' => 'ルーター|wi-fi|ssd|hdd|マウス|キーボード|モニター|プリンタ|スキャナ|usb|nas',
    'pc' => 'macbook|imac|mac mini|ノートpc|パソコン|surface|thinkpad|geforce|radeon|ryzen|core i',
    'kitchen' => '炊飯|レンジ|オーブン|トースター|ケトル|コーヒー|ミキサー|冷蔵|ホットプレート|調理',
    'beauty-health' => 'ドライヤー|シェーバー|美顔|脱毛|体重計|血圧|電動歯ブラシ|ヘアアイロン|マッサージ',
    'home-appliance' => '掃除機|洗濯|空気清浄|加湿|除湿|扇風機|ヒーター|エアコン|アイロン|照明|dyson|ダイソン',
    'car-outdoor' => 'ドライブレコーダー|カーナビ|電動工具|ドリル|インパクト|ポータブル電源|テント|makita|マキタ',
  ];
  foreach ($rules as $cat => $re) if (preg_match('/' . $re . '/u', $n)) return $cat;
  return 'other';
}

function shop_id(string $name, ?string $url = null): int {
  static $cache = [];
  $name = trim($name);
  if (isset($cache[$name])) return $cache[$name];
  $id = q('SELECT id FROM shops WHERE name=?', [$name])->fetchColumn();
  if ($id === false) {
    q('INSERT INTO shops(name,url) VALUES(?,?)', [$name, $url]);
    $id = db()->lastInsertId();
  } elseif ($url) {
    q('UPDATE shops SET url=? WHERE id=?', [$url, $id]);
  }
  return $cache[$name] = (int)$id;
}

/**
 * 商品を登録／更新する。$overwrite=true（CSV取り込み）は与えた値で上書き、
 * false（自動収集）は未登録の商品だけ追加する。
 */
function upsert_product(string $jan, array $f, bool $overwrite): void {
  $cur = q('SELECT jan FROM products WHERE jan=?', [$jan])->fetchColumn();
  $name = trim((string)($f['name'] ?? ''));
  if ($cur === false) {
    if ($name === '') $name = 'JAN ' . $jan;
    $cat = $f['category'] ?? '';
    if (!isset(CATS[$cat])) $cat = guess_cat($name);
    q('INSERT INTO products(jan,name,sname,category,image,ref_price,ref_url) VALUES(?,?,?,?,?,?,?)',
      [$jan, $name, norm($name), $cat, $f['image'] ?? null, $f['ref_price'] ?? null, $f['ref_url'] ?? null]);
    return;
  }
  if (!$overwrite) return;
  if ($name !== '') q('UPDATE products SET name=?, sname=? WHERE jan=?', [$name, norm($name), $jan]);
  if (isset(CATS[$f['category'] ?? ''])) q('UPDATE products SET category=? WHERE jan=?', [$f['category'], $jan]);
  foreach (['image', 'ref_price', 'ref_url'] as $k)
    if (($f[$k] ?? '') !== '' && $f[$k] !== null) q("UPDATE products SET $k=? WHERE jan=?", [$f[$k], $jan]);
}

/** 買取価格を1件記録。価格が変わった時だけ履歴に追記する */
function upsert_quote(string $jan, int $shopId, int $price, ?string $url, int $now): void {
  $old = q('SELECT price FROM quotes WHERE jan=? AND shop_id=?', [$jan, $shopId])->fetchColumn();
  if ($old === false || (int)$old !== $price)
    q('INSERT INTO history(jan,shop_id,at,price) VALUES(?,?,?,?)', [$jan, $shopId, $now, $price]);
  q('INSERT INTO quotes(jan,shop_id,price,url,updated_at) VALUES(?,?,?,?,?)
     ON CONFLICT(jan,shop_id) DO UPDATE SET price=excluded.price, url=excluded.url, updated_at=excluded.updated_at',
    [$jan, $shopId, $price, $url, $now]);
}

/** その店で今回見つからなかった（掲載が終わった）価格を取り下げる */
function drop_stale_quotes(int $shopId, int $runStart): int {
  $rows = q('SELECT jan FROM quotes WHERE shop_id=? AND updated_at<?', [$shopId, $runStart])->fetchAll(PDO::FETCH_COLUMN);
  foreach ($rows as $jan) q('INSERT INTO history(jan,shop_id,at,price) VALUES(?,?,?,NULL)', [$jan, $shopId, $runStart]);
  q('DELETE FROM quotes WHERE shop_id=? AND updated_at<?', [$shopId, $runStart]);
  return count($rows);
}

/** 最高価格・店数・7日変動などの集計値を作り直す（取り込み・収集のあとに呼ぶ） */
function refresh_stats(): void {
  $pdo = db();
  $today = date('Y-m-d');
  $d7 = date('Y-m-d', time() - 7 * 86400);
  $pdo->beginTransaction();
  $pdo->exec('UPDATE products SET
    shop_count=(SELECT COUNT(*) FROM quotes q WHERE q.jan=products.jan),
    max_price=(SELECT MAX(price) FROM quotes q WHERE q.jan=products.jan),
    max_shop=(SELECT shop_id FROM quotes q WHERE q.jan=products.jan ORDER BY price DESC, updated_at DESC LIMIT 1),
    updated_at=(SELECT MAX(updated_at) FROM quotes q WHERE q.jan=products.jan)');
  q('INSERT OR REPLACE INTO daily(jan,day,max_price) SELECT jan, ?, MAX(price) FROM quotes GROUP BY jan', [$today]);
  q('UPDATE products SET base7=(SELECT max_price FROM daily d WHERE d.jan=products.jan AND d.day<=? ORDER BY d.day DESC LIMIT 1)', [$d7]);
  $pdo->exec('UPDATE products SET chg7=CASE WHEN base7 IS NULL OR max_price IS NULL THEN NULL ELSE max_price-base7 END');
  q('DELETE FROM daily WHERE day<?', [date('Y-m-d', time() - 400 * 86400)]);
  q('DELETE FROM history WHERE at<?', [time() - 200 * 86400]);
  $pdo->commit();
  meta_set('updated_at', (string)time());
}

/**
 * CSV取り込み。1行目は見出し。必須: jan, shop, price
 * 任意: name, category, url, image, ref_price, ref_url
 */
function import_csv(string $path): array {
  $fh = fopen($path, 'r');
  if (!$fh) throw new RuntimeException('CSVを開けません');
  $head = fgetcsv($fh, null, ',', '"', '');
  if (!$head) throw new RuntimeException('CSVが空です');
  $head[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$head[0]);
  $head = array_map(fn($x) => strtolower(trim((string)$x)), $head);
  foreach (['jan', 'shop', 'price'] as $need)
    if (!in_array($need, $head, true)) throw new RuntimeException("見出しに {$need} 列がありません");
  $now = time(); $ok = 0; $skip = 0;
  db()->beginTransaction();
  while (($row = fgetcsv($fh, null, ',', '"', '')) !== false) {
    if (count($row) < count($head)) $row = array_pad($row, count($head), '');
    $r = array_combine($head, array_slice($row, 0, count($head)));
    $jan = norm_jan((string)$r['jan']);
    $price = (int)preg_replace('/\D/', '', mb_convert_kana((string)$r['price'], 'n'));
    $shop = trim((string)$r['shop']);
    if (!$jan || $price <= 0 || $shop === '') { $skip++; continue; }
    $ref = (int)preg_replace('/\D/', '', (string)($r['ref_price'] ?? ''));
    upsert_product($jan, [
      'name' => $r['name'] ?? '', 'category' => trim((string)($r['category'] ?? '')),
      'image' => safe_url($r['image'] ?? ''), 'ref_price' => $ref > 0 ? $ref : null, 'ref_url' => safe_url($r['ref_url'] ?? ''),
    ], true);
    upsert_quote($jan, shop_id($shop), $price, safe_url($r['url'] ?? ''), $now);
    $ok++;
  }
  db()->commit();
  fclose($fh);
  refresh_stats();
  return ['ok' => $ok, 'skip' => $skip];
}

/** http(s) のURLだけ通す（javascript: などを排除） */
function safe_url($u): ?string {
  $u = trim((string)$u);
  return preg_match('#^https?://#i', $u) ? $u : null;
}
