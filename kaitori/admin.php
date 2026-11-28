<?php
// ============================================================
// 管理画面：CSV取り込み／収集の手動実行／デモデータ
// config.php の admin_key（合言葉）でログインします。
// ============================================================
require __DIR__ . '/lib/collect.php';
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict']);
session_start();
$BASE = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
$key = (string)cfg('admin_key');
$msg = ''; $log = '';
$post = $_SERVER['REQUEST_METHOD'] === 'POST';

if ($post && isset($_POST['login'])) {
  if ($key !== '' && hash_equals($key, (string)($_POST['key'] ?? ''))) {
    session_regenerate_id(true);
    $_SESSION['admin'] = true; $_SESSION['csrf'] = bin2hex(random_bytes(16));
  } else { sleep(1); $msg = '合言葉が違います。'; }
}
$authed = $key !== '' && !empty($_SESSION['admin']);

if ($post && $authed && !isset($_POST['login'])) {
  if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('不正なリクエストです'); }
  $act = $_POST['act'] ?? '';
  try {
    if ($act === 'logout') { $_SESSION = []; session_destroy(); header('Location: ' . $BASE . '/admin.php'); exit; }
    if ($act === 'import') {
      if (($_FILES['csv']['error'] ?? 1) !== UPLOAD_ERR_OK) throw new RuntimeException('ファイルを選択してください');
      $r = import_csv($_FILES['csv']['tmp_name']);
      $msg = "{$r['ok']}件を取り込みました（スキップ {$r['skip']}件）。";
    } elseif ($act === 'collect') {
      set_time_limit(0);
      run_collect(function (string $m) use (&$log) { $log .= date('H:i:s ') . $m . "\n"; });
      $msg = '収集を実行しました。';
    } elseif ($act === 'demo') {
      require __DIR__ . '/seed_demo.php';
      $msg = seed_demo() . '件のデモ価格を投入しました。';
    } elseif ($act === 'reset') {
      foreach (['quotes', 'history', 'daily', 'products', 'shops', 'meta'] as $t) db()->exec("DELETE FROM $t");
      $msg = 'すべてのデータを削除しました。';
    }
  } catch (Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    $msg = 'エラー: ' . $e->getMessage();
  }
}
$csrf = $_SESSION['csrf'] ?? '';
$stat = q('SELECT (SELECT COUNT(*) FROM products) p, (SELECT COUNT(*) FROM quotes) q, (SELECT COUNT(*) FROM shops) s')->fetch();
$form = fn(string $act, string $label, string $cls = '', string $confirm = '') =>
  '<form method="post" style="display:inline"' . ($confirm ? ' onsubmit="return confirm(\'' . h($confirm) . '\')"' : '') . '><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="act" value="' . $act . '"><button class="btn ' . $cls . '">' . $label . '</button></form>';
?><!DOCTYPE html>
<html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>管理画面 — <?= h(cfg('site_name')) ?></title>
<link rel="stylesheet" href="<?= h($BASE) ?>/assets/style.css?v=1"></head>
<body><main class="wrap admin">
<h1>管理画面</h1>
<?php if ($msg): ?><p class="msg"><?= h($msg) ?></p><?php endif ?>
<?php if ($key === ''): ?>
  <section class="card"><h2>はじめに合言葉を設定してください</h2>
    <p><code>config.sample.php</code> を <code>config.php</code> という名前でコピーし、<code>admin_key</code> に自分だけの合言葉を入れて保存すると、この画面が使えるようになります。</p></section>
<?php elseif (!$authed): ?>
  <section class="card"><form method="post"><label for="k">管理用の合言葉</label>
    <input id="k" type="password" name="key" autocomplete="current-password" required>
    <p><button class="btn primary" name="login" value="1">ログイン</button></p></form></section>
<?php else: ?>
  <section class="card"><h2>現在のデータ</h2>
    <p>商品 <?= number_format($stat['p']) ?> ／ 買取価格 <?= number_format($stat['q']) ?>件 ／ 店舗 <?= number_format($stat['s']) ?>
      <?= meta_get('demo') ? '　<b>※デモデータが入っています</b>' : '' ?></p>
    <p><a class="btn" href="<?= h($BASE) ?>/">サイトを見る</a> <?= $form('logout', 'ログアウト') ?></p></section>
  <section class="card"><h2>CSVで価格を取り込む</h2>
    <p>1行目は見出し。必須列は <code>jan, shop, price</code>、任意列は <code>name, category, url, ref_price, ref_url, image</code> です（<code>sample.csv</code> を参照）。同じ商品・同じ店の行は最新の価格で上書きされ、価格が変わった時だけ推移に記録されます。</p>
    <form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="act" value="import">
      <input type="file" name="csv" accept=".csv,text/csv" required>
      <p><button class="btn primary">取り込む</button></p></form></section>
  <section class="card"><h2>自動収集を今すぐ実行</h2>
    <p><code>shops.json</code> で <code>"enabled": true</code> にした店の価格表を読みに行きます。店数が多いと時間がかかるため、ふだんは cron で <code>collect.php</code> を毎時実行してください。</p>
    <?= $form('collect', '収集を実行', 'primary') ?>
    <?php if ($log): ?><pre><?= h($log) ?></pre><?php endif ?></section>
  <section class="card"><h2>デモデータ</h2>
    <p>架空の店と商品で、画面の見た目を確認できます。公開前に必ず「全データを削除」してください。</p>
    <?= $form('demo', 'デモデータを投入') ?> <?= $form('reset', '全データを削除', 'danger', 'すべての商品・価格・推移を削除します。よろしいですか？') ?></section>
<?php endif ?>
</main></body></html>
