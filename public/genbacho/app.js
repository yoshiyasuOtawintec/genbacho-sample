'use strict';

const CSRF = document.querySelector('meta[name="csrf"]')?.content || '';

/** JSON POST。失敗時は Error を throw（401ならログイン画面へ） */
async function api(url, data) {
  let res;
  try {
    res = await fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': CSRF,
        'X-Requested-With': 'fetch',
      },
      body: JSON.stringify(data),
    });
  } catch (e) {
    throw new Error('通信に失敗しました。ネットワークをご確認ください。');
  }
  let json = null;
  try { json = await res.json(); } catch (e) { /* noop */ }
  if (res.status === 401) {
    alert(json?.message || 'ログインの有効期限が切れました。');
    location.href = 'login.php';
    throw new Error('unauthorized');
  }
  if (!json || !json.ok) {
    throw new Error(json?.message || 'エラーが発生しました。');
  }
  return json;
}

/* ---------- 共通ヘルパー（スケジュール／タスク／マスタ画面用） ---------- */
const $ = (sel, root = document) => root.querySelector(sel);
const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

/** HTMLエスケープ（innerHTMLに差し込む文字列は必ず通す） */
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

/** 背景色に対して読みやすい文字色 */
function inkOn(hex) {
  const m = /^#?([0-9a-f]{6})$/i.exec(hex || '');
  if (!m) return '#fff';
  const n = parseInt(m[1], 16);
  const lum = (0.299 * (n >> 16) + 0.587 * ((n >> 8) & 255) + 0.114 * (n & 255));
  return lum > 165 ? '#1b1b1b' : '#fff';
}

const yen = (n) => (n === null || n === undefined || n === '' ? '' : '¥' + Number(n).toLocaleString('ja-JP'));
const hhmm = (t) => (t ? String(t).slice(0, 5) : '');
const bootData = () => { try { return JSON.parse($('#boot').textContent); } catch (e) { return {}; } };
const mapUrl = (addr) => 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(addr);
const telHref = (tel) => 'tel:' + String(tel).replace(/[^0-9+]/g, '');
const WD = ['日', '月', '火', '水', '木', '金', '土'];
const ymd = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const parseYmd = (s) => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d); };
const dateLabel = (s) => { const d = parseYmd(s); return `${d.getMonth() + 1}月${d.getDate()}日（${WD[d.getDay()]}）`; };

/** チェックボックス式の選択チップHTML。items: [{id,name,color?}] */
function pickHtml(name, items, selected = []) {
  const sel = new Set(selected.map(Number));
  return items.map((it) => {
    const c = it.color_code ? ` style="--c:${esc(it.color_code)};--ink-on:${inkOn(it.color_code)}"` : '';
    return `<label${c}><input type="checkbox" name="${name}" value="${it.id}"${sel.has(Number(it.id)) ? ' checked' : ''}><span>${esc(it.name)}</span></label>`;
  }).join('');
}
const checkedValues = (root, name) => $$(`input[name="${name}"]:checked`, root).map((i) => Number(i.value));

/** ダイアログの背景タップで閉じる */
document.addEventListener('click', (ev) => {
  const d = ev.target;
  if (d instanceof HTMLDialogElement && d.open && d.dataset.backdrop !== 'off') {
    const r = d.getBoundingClientRect();
    if (ev.clientX < r.left || ev.clientX > r.right || ev.clientY < r.top || ev.clientY > r.bottom) d.close();
  }
});


/* ---------- 天気（ヘッダー表示・スケジュール登録の初期値） ---------- */
// 位置情報が使えないとき（未許可・非HTTPSなど）の代替地点。拠点に合わせて変更してください（既定：東京）
const WX_DEFAULT_LOC = { lat: 35.6895, lon: 139.6917 };

/** 現在地（ブラウザの位置情報）。1時間は保存した値を使い、取得できなければ既定地点 */
function wxLocation() {
  return new Promise((resolve) => {
    try {
      const c = JSON.parse(localStorage.getItem('wxLoc') || 'null');
      if (c && Date.now() - c.t < 3600 * 1000) { resolve(c); return; }
    } catch (_) { /* noop */ }
    const fallback = () => resolve({ ...WX_DEFAULT_LOC, fallback: true });
    if (!navigator.geolocation) { fallback(); return; }
    navigator.geolocation.getCurrentPosition(
      (p) => {
        const loc = { lat: p.coords.latitude, lon: p.coords.longitude, t: Date.now() };
        try { localStorage.setItem('wxLoc', JSON.stringify(loc)); } catch (_) { /* noop */ }
        resolve(loc);
      },
      fallback,
      { timeout: 8000, maximumAge: 3600 * 1000 }
    );
  });
}

/** 指定日の天気予報を取得 → { icon, label, tmax, tmin, weather_id }（失敗時は Error） */
async function wxFetch(date) {
  const loc = await wxLocation();
  let res;
  try {
    res = await fetch(`weather_api.php?date=${encodeURIComponent(date)}&lat=${loc.lat}&lon=${loc.lon}`, {
      credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' },
    });
  } catch (e) { throw new Error('通信に失敗しました。'); }
  let json = null;
  try { json = await res.json(); } catch (_) { /* noop */ }
  if (!json || !json.ok) throw new Error(json?.message || '天気予報を取得できませんでした。');
  return json;
}

// const wxTemp = (w) => `${w.tmax === null ? '--' : Math.round(w.tmax)}°<small> / ${w.tmin === null ? '--' : Math.round(w.tmin)}°</small>`;
const wxTemp = (w) => {
  if (w.tmax == null || w.tmin == null) return '--°';

  const avg = Math.round((Number(w.tmax) + Number(w.tmin)) / 2);
  return `${avg}°`;
};


// ヘッダー：今日の天気 / 気温（失敗したら表示しない）
document.addEventListener('DOMContentLoaded', async () => {
  const el = document.getElementById('hdrWx');
  if (!el) return;
  // 天気はスケジュール画面だけ、「今日」ボタンの右に表示する（他の画面では出さない・取得もしない）
  const today = document.querySelector('.cal-head .btn.today');
  if (!today) { el.remove(); return; }
  today.after(el);
  try {
    const w = await wxFetch(ymd(new Date()));
    el.innerHTML = `<span class="wx-l">今日</span><span class="wx-i" aria-hidden="true">${w.icon}</span><span class="wx-n">${esc(w.label)}</span><span class="wx-t">${wxTemp(w)}</span>`;
    el.title = `今日の天気：${w.label}　最高 ${w.tmax ?? '--'}℃ / 最低 ${w.tmin ?? '--'}℃`;
    el.hidden = false;
  } catch (_) { /* ヘッダーは黙って非表示 */ }
});
