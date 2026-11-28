(() => {
  const BASE = document.body.dataset.base || '/';
  const yen = n => '¥' + Math.round(n).toLocaleString('ja-JP');
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const store = {
    get() { try { return JSON.parse(localStorage.getItem('kaitoriHistory') || '[]'); } catch { return []; } },
    set(v) { try { localStorage.setItem('kaitoriHistory', JSON.stringify(v)); } catch {} },
  };

  // ---- 閲覧履歴（端末内のみ） ----
  const prod = document.querySelector('.product');
  if (prod) {
    const jan = prod.dataset.jan;
    const list = store.get().filter(x => x.jan !== jan);
    list.unshift({ jan, name: prod.dataset.name, at: Date.now() });
    store.set(list.slice(0, 50));
    const cp = document.getElementById('copyJan');
    cp && cp.addEventListener('click', async () => {
      try { await navigator.clipboard.writeText(jan); cp.textContent = 'コピーしました'; setTimeout(() => (cp.textContent = jan + ' ⧉'), 1500); } catch {}
    });
  }
  const hist = document.getElementById('hist');
  if (hist) {
    const render = () => {
      const l = store.get();
      hist.innerHTML = l.length
        ? l.map(x => `<li><a href="${BASE}dp/${encodeURIComponent(x.jan)}"><span class="body"><span class="name">${esc(x.name)}</span><span class="sub">JAN ${esc(x.jan)}</span></span></a></li>`).join('')
        : '<li><a><span class="body"><span class="sub">まだ履歴がありません。</span></span></a></li>';
    };
    render();
    document.getElementById('histClear').addEventListener('click', () => { store.set([]); render(); });
  }

  // ---- バーコード検索 ----
  const dlg = document.getElementById('scanDlg'), scanBtn = document.getElementById('scanBtn');
  if (dlg && scanBtn) {
    const video = dlg.querySelector('video'), status = dlg.querySelector('p');
    let stream = null, timer = null;
    const stop = () => { clearInterval(timer); stream && stream.getTracks().forEach(t => t.stop()); stream = null; };
    scanBtn.addEventListener('click', async () => {
      dlg.showModal();
      if (!('BarcodeDetector' in window) || !navigator.mediaDevices) {
        video.hidden = true; status.textContent = 'このブラウザはカメラ読み取りに未対応です。JANコードを入力してください。'; return;
      }
      try {
        stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
        video.srcObject = stream; await video.play();
        const det = new BarcodeDetector({ formats: ['ean_13', 'ean_8', 'upc_a'] });
        timer = setInterval(async () => {
          try {
            const r = await det.detect(video);
            if (r[0]) { stop(); location.href = BASE + 'search?q=' + encodeURIComponent(r[0].rawValue); }
          } catch {}
        }, 300);
      } catch { video.hidden = true; status.textContent = 'カメラを使用できません。JANコードを入力してください。'; }
    });
    dlg.querySelector('.close').addEventListener('click', () => dlg.close());
    dlg.addEventListener('close', stop);
  }

  // ---- 価格推移チャート ----
  const box = document.getElementById('chart');
  if (!box) return;
  const plot = box.querySelector('.plot'), pstats = box.querySelector('.pstats'), legend = box.querySelector('.legend');
  const COLORS = ['#0f766e', '#d97706', '#7c3aed', '#db2777', '#2563eb', '#65a30d'];
  let days = 30, mode = 'max', data = null;

  // 階段状（次の変更まで同じ価格）の時刻tでの値
  const valueAt = (pts, t) => { let v = null; for (const [pt, pv] of pts) { if (pt > t) break; v = pv; } return v; };

  function draw() {
    const W = Math.max(300, plot.clientWidth || 720), H = W < 500 ? 220 : 260, L = 62, R = 10, T = 12, B = 26;
    const series = mode === 'shops' && data.shops.length
      ? data.shops.map((s, i) => ({ name: s.name, pts: s.pts, color: COLORS[i % COLORS.length], w: 1.8 }))
      : [{ name: '全店の最高値', pts: data.max, color: 'var(--accent)', w: 2.4 }];
    const vals = series.flatMap(s => s.pts.map(p => p[1])).filter(v => v != null);
    if (!vals.length) { plot.innerHTML = '<p class="loading">この期間の価格データはまだありません。</p>'; pstats.innerHTML = legend.innerHTML = ''; return; }
    let lo = Math.min(...vals), hi = Math.max(...vals);
    const pad = Math.max((hi - lo) * 0.12, hi * 0.01, 1); lo -= pad; hi += pad;
    const x = t => L + (t - data.from) / (data.to - data.from) * (W - L - R);
    const y = v => T + (hi - v) / (hi - lo) * (H - T - B);
    let g = '';
    for (let i = 0; i <= 4; i++) {
      const v = lo + (hi - lo) * i / 4, yy = y(v).toFixed(1);
      g += `<line class="grid" x1="${L}" x2="${W - R}" y1="${yy}" y2="${yy}"/><text x="${L - 6}" y="${+yy + 4}" text-anchor="end">${yen(v)}</text>`;
    }
    for (let i = 0; i <= 4; i++) {
      const t = data.from + (data.to - data.from) * i / 4, d = new Date(t * 1000);
      g += `<text x="${x(t).toFixed(1)}" y="${H - 8}" text-anchor="${i === 0 ? 'start' : i === 4 ? 'end' : 'middle'}">${d.getMonth() + 1}/${d.getDate()}</text>`;
    }
    for (const s of series) {
      let d = '', pen = false, last = null;
      for (const [t, v] of s.pts) {
        if (v == null) { if (pen) d += `H${x(t).toFixed(1)}`; pen = false; last = null; continue; }
        d += pen ? `H${x(t).toFixed(1)}V${y(v).toFixed(1)}` : `M${x(t).toFixed(1)},${y(v).toFixed(1)}`;
        pen = true; last = v;
      }
      if (pen) d += `H${x(data.to).toFixed(1)}`;
      g += `<path d="${d}" fill="none" stroke="${s.color}" stroke-width="${s.w}" stroke-linejoin="round"/>`;
    }
    plot.innerHTML = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="買取価格の推移">${g}<line class="grid cursor" y1="${T}" y2="${H - B}" style="display:none;stroke:var(--muted)"/></svg><div class="tip" hidden></div>`;
    const svg = plot.querySelector('svg'), cur = plot.querySelector('.cursor'), tip = plot.querySelector('.tip');
    const move = e => {
      const r = svg.getBoundingClientRect(), px = (e.clientX - r.left) / r.width * W;
      if (px < L || px > W - R) return leave();
      const t = data.from + (px - L) / (W - L - R) * (data.to - data.from), v = valueAt(data.max, t), dt = new Date(t * 1000);
      cur.setAttribute('x1', px); cur.setAttribute('x2', px); cur.style.display = '';
      tip.hidden = false; tip.style.left = (px / W * r.width) + 'px'; tip.style.top = ((v == null ? T : y(Math.min(Math.max(v, lo), hi))) / H * r.height) + 'px';
      tip.textContent = `${dt.getMonth() + 1}/${dt.getDate()} ${String(dt.getHours()).padStart(2, '0')}時 · 最高 ${v == null ? '—' : yen(v)}`;
    };
    const leave = () => { cur.style.display = 'none'; tip.hidden = true; };
    svg.addEventListener('pointermove', move); svg.addEventListener('pointerleave', leave);

    // 期間の最高・最低・平均（最高値系列・時間で重み付け）
    let mx = -Infinity, mn = Infinity, sum = 0, dur = 0;
    data.max.forEach(([t, v], i) => {
      if (v == null) return;
      const end = i + 1 < data.max.length ? data.max[i + 1][0] : data.to;
      mx = Math.max(mx, v); mn = Math.min(mn, v); sum += v * (end - t); dur += end - t;
    });
    pstats.innerHTML = dur ? `<div><dt>期間の最高</dt><dd>${yen(mx)}</dd></div><div><dt>期間の最低</dt><dd>${yen(mn)}</dd></div><div><dt>期間の平均</dt><dd>${yen(sum / dur)}</dd></div>` : '';
    legend.innerHTML = series.map(s => `<span><i style="background:${s.color}"></i>${esc(s.name)}</span>`).join('');
  }

  async function load() {
    try {
      const r = await fetch(box.dataset.api + '?d=' + days);
      data = await r.json(); draw();
    } catch { plot.innerHTML = '<p class="loading">チャートを読み込めませんでした。</p>'; }
  }
  const seg = (id, fn) => box.querySelector(id).addEventListener('click', e => {
    const b = e.target.closest('button'); if (!b) return;
    b.parentNode.querySelectorAll('button').forEach(x => x.classList.toggle('on', x === b)); fn(b);
  });
  seg('#rng', b => { days = +b.dataset.d; load(); });
  seg('#mode', b => { mode = b.dataset.m; data && draw(); });
  let rt; window.addEventListener('resize', () => { clearTimeout(rt); rt = setTimeout(() => data && draw(), 150); });
  load();
})();
