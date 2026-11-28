<?php
// ============================================================
// 価格の自動収集（shops.json の設定に従って各店の価格表を読む）
// ============================================================
require_once __DIR__ . '/app.php';

function http_get(string $url): ?string {
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
    CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_ENCODING => '',
    CURLOPT_USERAGENT => (string)cfg('user_agent'), CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
  ]);
  $body = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  return ($body !== false && $code >= 200 && $code < 300) ? $body : null;
}

/** robots.txt の「User-agent: *」で禁止されているパスは取得しない */
function robots_allows(string $url): bool {
  static $cache = [];
  $u = parse_url($url);
  if (empty($u['host'])) return false;
  $origin = ($u['scheme'] ?? 'https') . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
  if (!isset($cache[$origin])) {
    $rules = []; $active = false;
    foreach (preg_split('/\R/', (string)http_get($origin . '/robots.txt')) as $line) {
      $line = trim(preg_replace('/#.*/', '', $line));
      if (preg_match('/^user-agent:\s*(.+)$/i', $line, $m)) $active = trim($m[1]) === '*';
      elseif ($active && preg_match('/^disallow:\s*(\S+)/i', $line, $m)) $rules[] = $m[1];
    }
    $cache[$origin] = $rules;
  }
  $path = ($u['path'] ?? '/') . (isset($u['query']) ? '?' . $u['query'] : '');
  foreach ($cache[$origin] as $rule) {
    $re = '#^' . str_replace(['\*', '\$'], ['.*', '$'], preg_quote($rule, '#')) . '#';
    if (preg_match($re, $path)) return false;
  }
  return true;
}

function abs_url(?string $href, string $base): ?string {
  $href = trim((string)$href);
  if ($href === '') return null;
  if (preg_match('#^https?://#i', $href)) return $href;
  $b = parse_url($base);
  $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
  if (str_starts_with($href, '//')) return $b['scheme'] . ':' . $href;
  if ($href[0] === '/') return $origin . $href;
  if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) return null;
  return $origin . preg_replace('#[^/]*$#', '', $b['path'] ?? '/') . $href;
}

function first_jan(string $s): ?string {
  return preg_match('/(?<!\d)(\d{13}|\d{12}|\d{8})(?!\d)/', mb_convert_kana($s, 'n'), $m) ? norm_jan($m[1]) : null;
}
function to_price($s): int {
  $s = mb_convert_kana((string)$s, 'n');
  if (preg_match('/([\d,]+(?:\.\d+)?)\s*万/u', $s, $m)) return (int)round((float)str_replace(',', '', $m[1]) * 10000);
  return preg_match('/\d[\d,]*/', $s, $m) ? (int)str_replace(',', '', $m[0]) : 0;
}
function dig($a, string $path) {
  if ($path === '') return $a;
  foreach (explode('.', $path) as $k) { if (!is_array($a) || !array_key_exists($k, $a)) return null; $a = $a[$k]; }
  return $a;
}

/** 1ページ分を [jan,name,price,link] の配列にする */
function parse_page(array $shop, string $body, string $pageUrl): array {
  $f = $shop['fields'] ?? []; $out = [];
  $fmt = $shop['format'] ?? 'html';
  if ($fmt === 'json') {
    $items = dig(json_decode($body, true), (string)($shop['items'] ?? ''));
    foreach ((array)$items as $it) {
      if (!is_array($it)) continue;
      $out[] = ['jan' => (string)dig($it, $f['jan'] ?? 'jan'), 'name' => (string)dig($it, $f['name'] ?? 'name'),
        'price' => dig($it, $f['price'] ?? 'price'), 'link' => isset($f['link']) ? (string)dig($it, $f['link']) : ''];
    }
  } elseif ($fmt === 'csv') {
    $body = preg_replace('/^\xEF\xBB\xBF/', '', mb_convert_encoding($body, 'UTF-8', $shop['encoding'] ?? 'UTF-8'));
    $lines = array_values(array_filter(preg_split('/\R/', $body), 'strlen'));
    $head = array_map('trim', str_getcsv((string)array_shift($lines), ',', '"', ''));
    foreach ($lines as $l) {
      $row = str_getcsv($l, ',', '"', '');
      $r = array_combine($head, array_pad(array_slice($row, 0, count($head)), count($head), ''));
      $out[] = ['jan' => $r[$f['jan'] ?? 'jan'] ?? '', 'name' => $r[$f['name'] ?? 'name'] ?? '',
        'price' => $r[$f['price'] ?? 'price'] ?? '', 'link' => $r[$f['link'] ?? 'url'] ?? ''];
    }
  } else {
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . mb_convert_encoding($body, 'UTF-8', $shop['encoding'] ?? 'UTF-8'), LIBXML_NOERROR | LIBXML_NOWARNING);
    $xp = new DOMXPath($dom);
    $get = function (?string $expr, DOMNode $ctx) use ($xp): string {
      if (!$expr) return '';
      $r = @$xp->evaluate($expr, $ctx);
      if ($r instanceof DOMNodeList) return $r->length ? trim($r->item(0)->textContent) : '';
      return trim((string)$r);
    };
    foreach ($xp->query((string)($shop['row'] ?? '//tr')) ?: [] as $row) {
      $out[] = ['jan' => $get($f['jan'] ?? null, $row), 'name' => $get($f['name'] ?? null, $row),
        'price' => $get($f['price'] ?? null, $row), 'link' => $get($f['link'] ?? null, $row)];
    }
  }
  return $out;
}

/** 全店を巡回。$log は進行メッセージの受け取り口 */
function run_collect(callable $log): void {
  $file = __DIR__ . '/../shops.json';
  if (!is_file($file)) { $log('shops.json がありません（shops.sample.json をコピーして作成してください）'); return; }
  $shops = json_decode((string)file_get_contents($file), true);
  if (!is_array($shops)) { $log('shops.json の書式が不正です: ' . json_last_error_msg()); return; }
  $lock = fopen(__DIR__ . '/../data/collect.lock', 'c');
  if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { $log('別の収集が実行中のため中止しました'); return; }
  $delay = max(1, (int)cfg('fetch_delay_sec'));
  foreach ($shops as $shop) {
    $name = trim((string)($shop['name'] ?? ''));
    if ($name === '' || empty($shop['enabled'])) continue;
    $start = time(); $n = 0; $failed = false;
    $sid = shop_id($name, safe_url($shop['url'] ?? ''));
    foreach ((array)($shop['pages'] ?? []) as $pageUrl) {
      if (!safe_url($pageUrl)) { $log("[$name] URLが不正: $pageUrl"); $failed = true; continue; }
      if (!robots_allows($pageUrl)) { $log("[$name] robots.txt で禁止されているため取得しません: $pageUrl"); $failed = true; continue; }
      $body = http_get($pageUrl);
      sleep($delay);
      if ($body === null) { $log("[$name] 取得失敗: $pageUrl"); $failed = true; continue; }
      db()->beginTransaction();
      foreach (parse_page($shop, $body, $pageUrl) as $it) {
        $jan = first_jan((string)$it['jan']); $price = to_price($it['price']);
        if (!$jan || $price <= 0) continue;
        upsert_product($jan, ['name' => $it['name']], false);
        upsert_quote($jan, $sid, $price, abs_url($it['link'], $pageUrl) ?? $pageUrl, time());
        $n++;
      }
      db()->commit();
    }
    // 全ページを正常に読めた時だけ、掲載が消えた商品を取り下げる
    $dropped = (!$failed && $n > 0) ? drop_stale_quotes($sid, $start) : 0;
    $log("[$name] {$n}件を記録" . ($dropped ? "、{$dropped}件を取り下げ" : '') . ($n === 0 ? '（0件：設定を確認してください）' : ''));
  }
  refresh_stats();
  flock($lock, LOCK_UN);
  $log('集計を更新しました');
}
