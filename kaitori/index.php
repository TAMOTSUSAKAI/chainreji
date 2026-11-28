<?php
// ============================================================
// 買取価格比較サイト 画面本体（ルーター＋各ページ）
// ============================================================
if (PHP_SAPI === 'cli-server') {
  $f = __DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
  if (preg_match('#^/(lib|data)/|^/(config\.php|shops\.json)$#', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) { http_response_code(403); exit; }
  if (is_file($f) && !str_ends_with($f, '.php')) return false;
  if (is_file($f) && basename($f) !== 'index.php') { require $f; return; }
}
require __DIR__ . '/lib/app.php';

$BASE = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
function url(string $p = ''): string { global $BASE; return $BASE . '/' . ltrim($p, '/'); }

$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
if ($BASE !== '' && str_starts_with($path, $BASE)) $path = substr($path, strlen($BASE));
$path = trim($path, '/');
if ($path === 'index.php') $path = '';
$seg = $path === '' ? [] : explode('/', $path);

const PSEL = 'SELECT p.*, s.name AS shop FROM products p LEFT JOIN shops s ON s.id=p.max_shop';

// ---------- 部品 ----------
function layout(string $title, string $body, string $desc = '', string $extraHead = ''): void {
  $site = cfg('site_name');
  $full = $title === '' ? $site . ' — 買取価格の比較と推移' : $title . ' — ' . $site;
  $up = (int)meta_get('updated_at', 0);
  header('Content-Type: text/html; charset=utf-8');
  ?><!DOCTYPE html>
<html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= h($full) ?></title>
<meta name="description" content="<?= h($desc ?: '新品買取価格を複数の買取店で比較。最高価格と価格の推移がひと目でわかります。') ?>">
<meta property="og:site_name" content="<?= h($site) ?>"><meta property="og:title" content="<?= h($full) ?>">
<link rel="icon" href="<?= h(url('assets/favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= h(url('assets/style.css')) ?>?v=1">
<?= $extraHead ?>
</head><body data-base="<?= h(url()) ?>">
<header class="top"><div class="wrap top-in">
  <a class="brand" href="<?= h(url()) ?>"><span class="mark" aria-hidden="true"></span><?= h($site) ?></a>
  <form class="search" action="<?= h(url('search')) ?>" role="search">
    <input type="search" name="q" placeholder="商品名・型番・JANで検索" aria-label="検索" value="<?= h($_GET['q'] ?? '') ?>">
    <button type="submit" aria-label="検索する"><svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="7" cy="7" r="5"/><path d="M11 11l3.5 3.5"/></svg></button>
  </form>
  <nav class="icons">
    <button type="button" id="scanBtn" class="icon" aria-label="バーコードで検索" title="バーコードで検索"><svg width="18" height="18" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.3"><path d="M1.5 3v10M4 3v10M6.5 3v10M8.5 3v10M10 3v10M12.5 3v10M14.5 3v10"/></svg></button>
    <a class="icon" href="<?= h(url('history')) ?>" aria-label="閲覧履歴" title="閲覧履歴"><svg width="18" height="18" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6"><circle cx="8" cy="8" r="6"/><path d="M8 4.5V8l2.5 1.5"/></svg></a>
  </nav>
</div></header>
<dialog id="scanDlg" class="scan"><button type="button" class="close" aria-label="閉じる">×</button>
  <video playsinline muted></video><p role="status">バーコードをカメラに映してください</p>
  <form method="get" action="<?= h(url('search')) ?>"><input name="q" inputmode="numeric" placeholder="またはJANコードを入力"><button>検索</button></form>
</dialog>
<main class="wrap"><?= $body ?></main>
<footer class="wrap foot">
  <p><?= $up ? h(date('Y/m/d H:i', $up)) . ' 時点 · ' : '' ?>掲載価格は各店の公開情報をもとにした参考値です。実際の買取価格・条件は必ず各店舗でご確認ください。</p>
  <p><a href="<?= h(url('about')) ?>">このサイトについて</a> · <a href="<?= h(url('gap')) ?>">差額チェック</a> · <a href="<?= h(url('history')) ?>">閲覧履歴</a></p>
</footer>
<script src="<?= h(url('assets/app.js')) ?>?v=1" defer></script>
</body></html><?php
}

function chg_badge(array $p): string {
  if ($p['chg7'] === null || !$p['base7']) return '<span class="chg flat">― 7日</span>';
  $c = (int)$p['chg7']; $pct = $c / $p['base7'] * 100;
  if ($c === 0) return '<span class="chg flat">― ±¥0</span>';
  $cls = $c > 0 ? 'up' : 'down'; $sign = $c > 0 ? '+' : '−';
  return sprintf('<span class="chg %s">%s %s¥%s <small>%s%.1f%%</small></span>',
    $cls, $c > 0 ? '▲' : '▼', $sign, number_format(abs($c)), $sign, abs($pct));
}

function item_list(array $rows, bool $rank = false, bool $badge = true): string {
  if (!$rows) return '<p class="empty">該当する商品がありません。</p>';
  $o = '<ol class="items' . ($rank ? ' ranked' : '') . '">';
  foreach ($rows as $i => $p) {
    $o .= '<li><a href="' . h(url('dp/' . $p['jan'])) . '">'
      . ($rank ? '<span class="rank">' . ($i + 1) . '</span>' : '')
      . '<span class="body"><span class="name">' . h($p['name']) . '</span>'
      . '<span class="sub"><b>' . yen($p['max_price']) . '</b> · ' . h($p['shop'] ?? '') . ' · ' . (int)$p['shop_count'] . '店</span></span>'
      . ($badge ? chg_badge($p) : '') . '</a></li>';
  }
  return $o . '</ol>';
}

function not_found(): void {
  http_response_code(404);
  layout('ページが見つかりません', '<section class="card"><h1>ページが見つかりません</h1><p>URLをご確認いただくか、<a href="' . h(url()) . '">トップページ</a>から探してください。</p></section>');
}

// ---------- ルーティング ----------
$r0 = $seg[0] ?? '';

if ($r0 === '') {
  $stat = q('SELECT (SELECT COUNT(*) FROM products WHERE shop_count>0) p, (SELECT COUNT(*) FROM quotes) q, (SELECT COUNT(DISTINCT shop_id) FROM quotes) s')->fetch();
  $cats = q('SELECT category, COUNT(*) n FROM products WHERE shop_count>0 GROUP BY category')->fetchAll(PDO::FETCH_KEY_PAIR);
  $popular = q(PSEL . ' WHERE p.shop_count>0 ORDER BY p.views DESC, p.shop_count DESC LIMIT 12')->fetchAll();
  $up = q(PSEL . ' WHERE p.chg7>0 AND p.shop_count>=2 ORDER BY p.chg7*1.0/p.base7 DESC LIMIT 10')->fetchAll();
  $down = q(PSEL . ' WHERE p.chg7<0 AND p.shop_count>=2 ORDER BY p.chg7*1.0/p.base7 ASC LIMIT 10')->fetchAll();
  $many = q(PSEL . ' WHERE p.shop_count>0 ORDER BY p.shop_count DESC, p.views DESC LIMIT 10')->fetchAll();
  $gap = q(PSEL . ' WHERE p.ref_price>0 AND p.max_price>p.ref_price ORDER BY p.max_price-p.ref_price DESC LIMIT 5')->fetchAll();
  ob_start(); ?>
  <section class="hero">
    <p class="eyebrow">買取価格の比較と推移</p>
    <h1><?= h(cfg('tagline')) ?></h1>
    <form class="search big" action="<?= h(url('search')) ?>" role="search">
      <input type="search" name="q" placeholder="商品名・型番・JANコード" aria-label="検索">
      <button type="submit">検索</button>
    </form>
    <dl class="stats">
      <div><dt>商品</dt><dd><?= number_format($stat['p']) ?></dd></div>
      <div><dt>買取価格</dt><dd><?= number_format($stat['q']) ?><small>件</small></dd></div>
      <div><dt>比較店舗</dt><dd><?= number_format($stat['s']) ?><small>店</small></dd></div>
    </dl>
  </section>
  <?php if (!$stat['p']): ?>
  <section class="card"><h2>まだデータがありません</h2><p>管理画面（<a href="<?= h(url('admin.php')) ?>">admin.php</a>）からCSVを取り込むか、デモデータを投入してください。手順は同梱の README.txt にあります。</p></section>
  <?php else: ?>
  <?php if ($popular): ?><section><h2>よく見られている商品</h2><div class="chips">
    <?php foreach ($popular as $p): ?><a href="<?= h(url('dp/' . $p['jan'])) ?>"><span><?= h($p['name']) ?></span><b><?= yen($p['max_price']) ?></b></a><?php endforeach ?>
  </div></section><?php endif ?>
  <section><h2>カテゴリから探す</h2><div class="cats">
    <?php foreach (CATS as $slug => $label): if (empty($cats[$slug])) continue; ?>
      <a href="<?= h(url('c/' . $slug)) ?>"><?= h($label) ?><small><?= number_format($cats[$slug]) ?></small></a>
    <?php endforeach ?>
  </div></section>
  <?php if ($gap): ?><section><h2>差額チェック <a class="more" href="<?= h(url('gap')) ?>">もっと見る ›</a></h2><?= gap_list($gap) ?></section><?php endif ?>
  <div class="cols">
    <section><h2>値上がり <small>7日</small></h2><?= item_list($up, true) ?></section>
    <section><h2>値下がり <small>7日</small></h2><?= item_list($down, true) ?></section>
  </div>
  <section><h2>掲載店が多い商品 <small>店数順</small></h2><?= item_list($many, true) ?></section>
  <?php endif;
  layout('', ob_get_clean());
  exit;
}

function gap_list(array $rows): string {
  $o = '<ol class="items">';
  foreach ($rows as $p) {
    $o .= '<li><a href="' . h(url('dp/' . $p['jan'])) . '"><span class="body"><span class="name">' . h($p['name']) . '</span>'
      . '<span class="sub">参考販売価格 ' . yen($p['ref_price']) . ' → <b>' . yen($p['max_price']) . '</b> · ' . h($p['shop'] ?? '') . '</span></span>'
      . '<span class="chg up">+¥' . number_format($p['max_price'] - $p['ref_price']) . '</span></a></li>';
  }
  return $o . '</ol>';
}

if ($r0 === 'c' && isset($seg[1], CATS[$seg[1]])) {
  $slug = $seg[1]; $label = CATS[$slug];
  $sort = ($_GET['sort'] ?? '') === 'high' ? 'high' : 'pop';
  $per = 50; $page = max(1, (int)($_GET['p'] ?? 1));
  $total = (int)q('SELECT COUNT(*) FROM products WHERE category=? AND shop_count>0', [$slug])->fetchColumn();
  $order = $sort === 'high' ? 'p.max_price DESC' : 'p.views DESC, p.shop_count DESC';
  $rows = q(PSEL . " WHERE p.category=? AND p.shop_count>0 ORDER BY $order LIMIT $per OFFSET " . (($page - 1) * $per), [$slug])->fetchAll();
  $qs = fn($a) => h(url('c/' . $slug) . '?' . http_build_query($a));
  ob_start(); ?>
  <nav class="crumb"><a href="<?= h(url()) ?>">ホーム</a> › <?= h($label) ?></nav>
  <h1><?= h($label) ?>の買取価格</h1>
  <div class="toolbar"><span><?= number_format($total) ?>件</span>
    <span class="seg"><a class="<?= $sort === 'pop' ? 'on' : '' ?>" href="<?= $qs(['sort' => 'pop']) ?>">人気順</a><a class="<?= $sort === 'high' ? 'on' : '' ?>" href="<?= $qs(['sort' => 'high']) ?>">高い順</a></span></div>
  <?= item_list($rows) ?>
  <nav class="pager">
    <?php if ($page > 1): ?><a href="<?= $qs(['sort' => $sort, 'p' => $page - 1]) ?>">‹ 前へ</a><?php endif ?>
    <?php if ($page * $per < $total): ?><a href="<?= $qs(['sort' => $sort, 'p' => $page + 1]) ?>">次へ ›</a><?php endif ?>
  </nav>
  <?php layout($label . 'の買取価格', ob_get_clean(), $label . 'の新品買取価格を店舗横断で比較。');
  exit;
}

if ($r0 === 'dp' && isset($seg[1]) && ($jan = norm_jan($seg[1]))) {
  $p = q(PSEL . ' WHERE p.jan=?', [$jan])->fetch();
  if (!$p) { not_found(); exit; }
  if (!preg_match('/bot|crawl|spider/i', $_SERVER['HTTP_USER_AGENT'] ?? 'bot')) q('UPDATE products SET views=views+1 WHERE jan=?', [$jan]);
  $quotes = q('SELECT q.*, s.name AS shop FROM quotes q JOIN shops s ON s.id=q.shop_id WHERE q.jan=? ORDER BY q.price DESC, s.name', [$jan])->fetchAll();
  $max = $quotes ? (int)$quotes[0]['price'] : null;
  ob_start(); ?>
  <nav class="crumb"><a href="<?= h(url()) ?>">ホーム</a> › <a href="<?= h(url('c/' . $p['category'])) ?>"><?= h(CATS[$p['category']] ?? 'その他') ?></a></nav>
  <article class="product" data-jan="<?= h($jan) ?>" data-name="<?= h($p['name']) ?>">
    <div class="phead">
      <?php if ($p['image']): ?><img src="<?= h($p['image']) ?>" alt="" loading="lazy" referrerpolicy="no-referrer"><?php endif ?>
      <div><h1><?= h($p['name']) ?></h1>
        <p class="jan">JAN <button type="button" id="copyJan" title="コピー"><?= h($jan) ?> ⧉</button></p></div>
    </div>
    <?php if ($max !== null): ?>
    <div class="best"><span class="lbl">最高買取価格 · 新品</span>
      <strong><?= yen($max) ?></strong> <?= chg_badge($p) ?>
      <span class="at"><?= h($quotes[0]['shop']) ?>ほか <?= count($quotes) ?>店</span>
      <?php if ($p['ref_price']): ?><span class="ref">参考販売価格 <?= yen($p['ref_price']) ?>
        <?php if ($p['ref_url']): ?><a href="<?= h($p['ref_url']) ?>" target="_blank" rel="noopener nofollow">確認する</a><?php endif ?>
        （差額 <?= ($max >= $p['ref_price'] ? '+' : '−') . '¥' . number_format(abs($max - $p['ref_price'])) ?>）</span><?php endif ?>
    </div>
    <section class="card chartbox" id="chart" data-api="<?= h(url('api/h/' . $jan)) ?>">
      <div class="toolbar">
        <span class="seg" id="rng"><button data-d="7">7日</button><button data-d="30" class="on">30日</button><button data-d="90">90日</button><button data-d="180">180日</button></span>
        <span class="seg" id="mode"><button data-m="max" class="on">最高値</button><button data-m="shops">上位6店</button></span>
      </div>
      <div class="plot"><p class="loading">読み込み中…</p></div>
      <dl class="pstats"></dl><div class="legend"></div>
    </section>
    <section><h2>店舗ごとの買取価格 <small><?= count($quotes) ?>店</small></h2>
      <div class="tablewrap"><table class="quotes"><thead><tr><th>#</th><th>店舗</th><th>価格</th><th>最高値との差</th><th>更新</th></tr></thead><tbody>
      <?php $rank = 0; $prev = null; foreach ($quotes as $i => $qt): if ($qt['price'] !== $prev) { $rank = $i + 1; $prev = $qt['price']; } $diff = $max - $qt['price']; ?>
        <tr class="<?= $diff === 0 ? 'top' : '' ?>"><td><?= $rank ?></td>
          <td><?php if ($qt['url']): ?><a href="<?= h($qt['url']) ?>" target="_blank" rel="noopener nofollow"><?= h($qt['shop']) ?> ↗</a><?php else: ?><?= h($qt['shop']) ?><?php endif ?></td>
          <td class="num"><?= yen($qt['price']) ?></td>
          <td class="num"><?= $diff === 0 ? '<span class="tag">最高</span>' : '−¥' . number_format($diff) ?></td>
          <td class="muted"><?= h(ago((int)$qt['updated_at'])) ?></td></tr>
      <?php endforeach ?></tbody></table></div>
    </section>
    <?php else: ?><section class="card"><p>現在、この商品の買取価格を掲載している店舗はありません。</p></section><?php endif ?>
  </article>
  <?php layout($p['name'] . ' の買取価格比較', ob_get_clean(), $p['name'] . ' の買取価格を' . count($quotes) . '店で比較。最高' . ($max ? yen($max) : '—') . '。');
  exit;
}

if ($r0 === 'api' && ($seg[1] ?? '') === 'h' && isset($seg[2]) && ($jan = norm_jan($seg[2]))) {
  $days = min(180, max(1, (int)($_GET['d'] ?? 30)));
  $now = time(); $since = $now - $days * 86400;
  $ev = q('SELECT shop_id, at, price FROM history WHERE jan=? ORDER BY at, rowid', [$jan])->fetchAll();
  $cur = []; $maxSeries = []; $per = []; $last = false; $started = false;
  $emit = function (int $t) use (&$cur, &$maxSeries, &$last) {
    $m = $cur ? max($cur) : null;
    if ($m !== $last || !$maxSeries) { $maxSeries[] = [$t, $m]; $last = $m; }
  };
  foreach ($ev as $e) {
    $at = (int)$e['at']; $sid = (int)$e['shop_id'];
    if ($at >= $since && !$started) {            // 期間開始時点の状態を起点にする
      $started = true;
      if ($cur) { $emit($since); foreach ($cur as $s => $pr) $per[$s][] = [$since, $pr]; }
    }
    if ($e['price'] === null) unset($cur[$sid]); else $cur[$sid] = (int)$e['price'];
    if ($at >= $since) { $emit($at); $per[$sid][] = [$at, $e['price'] === null ? null : (int)$e['price']]; }
  }
  if (!$started && $cur) { $emit($since); foreach ($cur as $s => $pr) $per[$s][] = [$since, $pr]; }
  arsort($cur);
  $names = q('SELECT id, name FROM shops')->fetchAll(PDO::FETCH_KEY_PAIR);
  $shops = [];
  foreach (array_slice(array_keys($cur), 0, 6) as $sid) $shops[] = ['name' => $names[$sid] ?? '?', 'pts' => $per[$sid] ?? []];
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: public, max-age=300');
  echo json_encode(['from' => $since, 'to' => $now, 'max' => $maxSeries, 'shops' => $shops], JSON_UNESCAPED_UNICODE);
  exit;
}

if ($r0 === 'search') {
  $qs = trim((string)($_GET['q'] ?? ''));
  $digits = preg_replace('/[\s-]/', '', mb_convert_kana($qs, 'n'));
  if (preg_match('/^\d{8}$|^\d{12,13}$/', $digits) && ($jan = norm_jan($digits)) && q('SELECT 1 FROM products WHERE jan=?', [$jan])->fetchColumn()) {
    header('Location: ' . url('dp/' . $jan)); exit;
  }
  $rows = [];
  if ($qs !== '') {
    $where = []; $args = [];
    foreach (array_slice(array_filter(explode(' ', norm($qs)), 'strlen'), 0, 6) as $t) {
      $where[] = "(p.sname LIKE ? ESCAPE '\\' OR p.jan LIKE ? ESCAPE '\\')";
      $like = '%' . addcslashes($t, '%_\\') . '%'; $args[] = $like; $args[] = $like;
    }
    if ($where) $rows = q(PSEL . ' WHERE p.shop_count>0 AND ' . implode(' AND ', $where) . ' ORDER BY p.views DESC, p.shop_count DESC LIMIT 100', $args)->fetchAll();
  }
  $body = '<h1>「' . h($qs) . '」の検索結果</h1><div class="toolbar"><span>' . count($rows) . '件' . (count($rows) === 100 ? '（上位100件）' : '') . '</span></div>' . item_list($rows);
  layout('「' . $qs . '」の検索結果', $body);
  exit;
}

if ($r0 === 'gap') {
  $rows = q(PSEL . ' WHERE p.ref_price>0 AND p.max_price>p.ref_price ORDER BY p.max_price-p.ref_price DESC LIMIT 100')->fetchAll();
  $body = '<nav class="crumb"><a href="' . h(url()) . '">ホーム</a> › 差額チェック</nav><h1>差額チェック</h1>'
    . '<p class="lead">登録されている参考販売価格より、買取価格のほうが高い商品です。送料・手数料・買取条件（未開封、台数制限など）は含みません。</p>'
    . ($rows ? gap_list($rows) : '<p class="empty">該当する商品はありません。（CSVの ref_price 列で参考販売価格を登録すると表示されます）</p>');
  layout('差額チェック', $body);
  exit;
}

if ($r0 === 'history') {
  layout('閲覧履歴', '<h1>閲覧履歴</h1><p class="lead">この端末で最近見た商品です（端末内にのみ保存されます）。</p><ol class="items" id="hist"></ol><p><button type="button" id="histClear" class="btn">履歴を消去</button></p>');
  exit;
}

if ($r0 === 'about') {
  $n = (int)q('SELECT COUNT(DISTINCT shop_id) FROM quotes')->fetchColumn();
  $shops = q('SELECT name, url FROM shops WHERE id IN (SELECT DISTINCT shop_id FROM quotes) ORDER BY name')->fetchAll();
  ob_start(); ?>
  <h1>このサイトについて</h1>
  <section class="card prose">
    <p><?= h(cfg('site_name')) ?>は、買取店が公開している新品買取価格を商品（JANコード）ごとにまとめ、最高価格と価格の推移を確認できるサイトです。</p>
    <ul><li>掲載価格は取得時点の参考値で、正確性・最新性を保証するものではありません。</li>
      <li>実際の買取価格、減額条件、台数制限、本人確認などは必ず各店舗の公式サイトでご確認ください。</li>
      <li>当サイトは各店舗・メーカーとは関係のない非公式サイトです。</li></ul>
    <h2>掲載店舗（<?= $n ?>店）</h2>
    <p><?php foreach ($shops as $s): ?><?= $s['url'] && safe_url($s['url']) ? '<a href="' . h($s['url']) . '" target="_blank" rel="noopener nofollow">' . h($s['name']) . '</a>' : h($s['name']) ?>　<?php endforeach ?></p>
  </section>
  <?php layout('このサイトについて', ob_get_clean());
  exit;
}

not_found();
