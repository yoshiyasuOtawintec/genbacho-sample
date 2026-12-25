'use strict';

(() => {
  const B = bootData();
  const me = B.me;
  // 権限（サーバー側でも判定している。ここは使えない操作を画面に出さないための表示制御）
  // role: 1=管理者 2=予定確認のみ 3=予定作成のみ
  const canEdit = (e) => B.role === 1 || (B.role === 3 && e.users.some((u) => u.id === me));
  const events = B.events;
  let selected = B.selected;
  let filter = 'all';
  try { filter = sessionStorage.getItem('calFilter') || 'all'; } catch (_) { /* noop */ }

  const grid = $('#calGrid');
  const dayTitle = $('#dayTitle');
  const dayList = $('#dayList');
  const detailDlg = $('#detailDlg');
  const memberFilter = $('#memberFilter');
  memberFilter.value = filter;

  const colorOf = (ev) => (ev.works[0] ? ev.works[0].color : '#757575');
  const visible = () => events.filter((e) => filter === 'all' || e.users.some((u) => u.id === me));
  // 期間(work_date〜work_date_end)に date が含まれる予定。単日は work_date_end = work_date
  const endOf = (e) => e.work_date_end || e.work_date;
  const inDay = (e, date) => e.work_date <= date && date <= endOf(e);
  const byDate = (date) => visible().filter((e) => inDay(e, date));
  const isMulti = (e) => endOf(e) !== e.work_date;
  const md = (s) => { const d = parseYmd(s); return `${d.getMonth() + 1}/${d.getDate()}`; };
  const periodText = (e) => (isMulti(e) ? `${md(e.work_date)}〜${md(endOf(e))}` : '');
  const dayCount = (a, b) => Math.round((parseYmd(b) - parseYmd(a)) / 86400000) + 1;   // a〜b の日数（両端を含む）
  const find = (id) => events.find((e) => e.id === id);
  // 顧客なしの予定は、作業場所（なければ「（顧客なし）」）を見出しにする
  const custLabel = (e) => e.customer_name || e.work_place || '（顧客なし）';
  const timeText = (e) => (e.start_time ? e.start_time + (e.end_time ? '–' + e.end_time : '') : '時間未定');

  /* ---------- 天気アイコン（今日から2週間分） ---------- */
  let wxDays = {};   // { 'YYYY-MM-DD': { icon, label, tmax, tmin } }
  async function loadWeather() {
    try {
      const loc = await wxLocation();
      const res = await fetch(`weather_range.php?lat=${loc.lat}&lon=${loc.lon}`, {
        credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' },
      });
      const json = await res.json();
      if (!json || !json.ok) return;          // 取得できなければアイコンなし（カレンダー自体は通常どおり）
      wxDays = json.days || {};
      renderGrid();
    } catch (_) { /* noop */ }
  }

  /* ---------- カレンダー ---------- */
  function renderGrid() {
    const vis = visible();
    const html = [];
    for (let d = parseYmd(B.from), end = parseYmd(B.to); d <= end; d.setDate(d.getDate() + 1)) {
      const key = ymd(d);
      const list = vis.filter((e) => inDay(e, key));   // 複数日の予定は期間内のどの日にも出す（1件のまま）
      const cls = ['cal-day'];
      if (d.getDay() === 0) cls.push('sun');
      if (d.getDay() === 6) cls.push('sat');
      if (key.slice(0, 7) !== B.ym) cls.push('out');
      if (key === B.today) cls.push('today');
      if (key === selected) cls.push('sel');
      const evs = list.slice(0, 3).map((e) =>
        `<span class="ev${String(e.status) === '2' ? ' done' : ''}" data-id="${e.id}" ${canEdit(e) ? 'data-drag="1"' : ''} style="background:${esc(colorOf(e))};color:${inkOn(colorOf(e))}"><b>${String(e.status) === '2' ? '✓ ' : ''}${esc(e.start_time)} ${esc(custLabel(e))}</b><small>${periodText(e) ? esc(periodText(e)) + '　' : ''}${esc(e.works.map((w) => w.name).join('・'))}／${esc(e.users.map((u) => u.name).join('・'))}</small></span>`).join('');
      const more = list.length > 3 ? `<span class="ev-more">他${list.length - 3}件</span>` : '';
      const dots = list.length
        ? `<span class="dots">${list.slice(0, 4).map((e) => `<i style="background:${esc(colorOf(e))}"></i>`).join('')}${list.length > 4 ? `<em>+${list.length - 4}</em>` : ''}</span>` : '';
      html.push(`<button type="button" class="${cls.join(' ')}" data-date="${key}" aria-label="${dateLabel(key)} ${list.length}件"><span class="dn">${d.getDate()}</span>${wxIcon(key)}${evs}${more}${dots}</button>`);
    }
    grid.innerHTML = html.join('');
  }

  const wxIcon = (key) => {
    const w = wxDays[key];
    return w ? `<span class="wxi" title="${esc(w.label)}　最高 ${w.tmax ?? '--'}℃ / 最低 ${w.tmin ?? '--'}℃" aria-hidden="true">${w.icon}</span>` : '';
  };

  /* ---------- 選択日の予定一覧 ---------- */
  const weatherOf = (e) => (B.weathers || []).find((w) => w.id === e.weather_id);

  function renderDay() {
    const isToday = selected === B.today;
    dayTitle.textContent = (isToday ? '今日の予定 ' : '') + dateLabel(selected);
    const list = byDate(selected);
    if (!list.length) {
      dayList.innerHTML = '<p class="empty">この日の予定はありません</p>';
      return;
    }
    dayList.innerHTML = list.map((e) => {
      const done = String(e.status) === '2';       // 2: 完了
      const working = String(e.status) === '1';    // 1: 作業中
      const addr = e.work_place || e.address;
      const works = e.works.map((w) => `<span class="chip" style="background:${esc(w.color)};color:${inkOn(w.color)}">${esc(w.name)}</span>`).join('');
      const staff = e.users.map((u) => esc(u.name)).join('・');
      const stCls = done ? 'green' : (working ? 'amber' : 'blue');
      return `<article class="sc-card${done ? ' done' : ''}" data-id="${e.id}" ${canEdit(e) ? 'data-drag="1"' : ''} style="--c:${esc(colorOf(e))}">
        <div class="sc-top">
          <button type="button" class="chk${done ? ' on' : ''}" data-act="done"${canEdit(e) ? '' : ' disabled'} aria-label="${done ? '完了を取り消す' : '完了にする'}" aria-pressed="${done}">${done ? '✓' : ''}</button>
          <span class="sc-time">${esc(timeText(e))}</span>
          <span class="sc-cust">${esc(custLabel(e))}</span>
          <span class="badge ${stCls}">${esc(B.statuses[e.status] || e.status)}</span>
        </div>
        <div class="sc-meta"><span class="chips">${works}</span><span>担当：${staff || '未設定'}</span>${weatherOf(e) ? `<span>天気：${esc(weatherOf(e).name)}</span>` : ''}${isMulti(e) ? `<span>期間：${esc(periodText(e))}（${dayCount(e.work_date, selected)}/${dayCount(e.work_date, endOf(e))}日目）</span>` : ''}</div>
        ${(e.tel || addr) ? `<div class="sc-actions">
          ${e.tel ? `<a class="btn" data-act="link" href="${esc(telHref(e.tel))}">電話</a>` : ''}
          ${addr ? `<a class="btn" data-act="link" target="_blank" rel="noopener" href="${esc(mapUrl(addr))}">地図</a>` : ''}
        </div>` : ''}
      </article>`;
    }).join('');
  }

  function select(date) {
    selected = date;
    renderGrid();
    renderDay();
    const u = new URL(location.href);
    u.searchParams.set('ym', B.ym);
    u.searchParams.set('d', date);
    history.replaceState(null, '', u);
  }

  grid.addEventListener('click', (ev) => {
    const b = ev.target.closest('.cal-day');
    if (!b) return;
    const date = b.dataset.date;
    if (date.slice(0, 7) !== B.ym) { location.href = `index.php?ym=${date.slice(0, 7)}&d=${date}`; return; }
    select(date);
    if (matchMedia('(max-width:700px)').matches) $('.day-panel').scrollIntoView({ behavior: 'smooth', block: 'start' });
  });

  memberFilter.addEventListener('change', () => {
    filter = memberFilter.value;
    try { sessionStorage.setItem('calFilter', filter); } catch (_) { /* noop */ }
    renderGrid();
    renderDay();
  });

  /* ---------- 一覧カード：完了チェック／詳細 ---------- */
  dayList.addEventListener('click', async (ev) => {
    const card = ev.target.closest('.sc-card');
    if (!card) return;
    const id = Number(card.dataset.id);
    const act = ev.target.closest('[data-act]');
    if (act && act.dataset.act === 'link') return;   // 電話・地図はそのままリンク
    if (act && act.dataset.act === 'done') {
      const e = find(id);
      // '2'(完了) なら '0'(予定) に戻し、それ以外なら '2'(完了) にする
      const next = String(e.status) === '2' ? '0' : '2';
      try {
        await api('schedule_api.php', { action: 'status', id, status: next });
        e.status = next;
        renderGrid(); renderDay();
      } catch (er) { alert(er.message); }
      return;
    }
    openDetail(id);
  });

  /* ---------- 詳細モーダル ---------- */
  let detailId = 0;
  function openDetail(id) {
    const e = find(id);
    if (!e) return;
    detailId = id;
    const addr = e.work_place || e.address;
    const pay = B.payment_methods.find((p) => p.id === e.payment_method_id);
    const weather = (B.weathers || []).find((w) => w.id === e.weather_id);
    const photos = e.pics.map((t, i) => t ? `<a href="photo.php?id=${e.id}&n=${i + 1}&v=${esc(t)}" target="_blank" rel="noopener"><img loading="lazy" alt="現場写真${i + 1}" src="photo.php?id=${e.id}&n=${i + 1}&v=${esc(t)}"></a>` : '').join('');
    // 金額・支払方法・入金：予定確認のみの人には出さない（データ自体もサーバーから渡していない）
    const moneyRows = B.show_money && e.customer_id ? `<dt>金額</dt><dd>${e.amount === null ? '—' : esc(yen(e.amount))}</dd>
      <dt>支払方法</dt><dd>${pay ? esc(pay.name) : '—'}</dd>
      <dt>入金</dt><dd>${e.payment_status ? '<span class="badge green">入金済</span>' : '<span class="badge red">未入金</span>'}
        ${canEdit(e) ? `<button type="button" class="btn small" id="dtPaid">${e.payment_status ? '未入金に戻す' : '入金済にする'}</button>` : ''}</dd>` : '';
    $('#dtTitle').textContent = custLabel(e);
    $('#dtBody').innerHTML = `<dl class="dl">
      <dt>作業日</dt><dd>${esc(dateLabel(e.work_date))}${isMulti(e) ? ' 〜 ' + esc(dateLabel(endOf(e))) : ''} ${esc(timeText(e))}</dd>
      <dt>進捗</dt><dd>${esc(B.statuses[e.status] || e.status)}</dd>
      <dt>作業内容</dt><dd><span class="chips">${e.works.map((w) => `<span class="chip" style="background:${esc(w.color)};color:${inkOn(w.color)}">${esc(w.name)}</span>`).join('')}</span></dd>
      <dt>担当</dt><dd>${esc(e.users.map((u) => u.name).join('・'))}</dd>
      <dt>電話</dt><dd>${e.tel ? `<a href="${esc(telHref(e.tel))}">${esc(e.tel)}</a>` : '—'}</dd>
      <dt>天気予報</dt><dd>${weather ? esc(weather.name) : '—'}</dd>
      <dt>場所</dt><dd>${addr ? `<a href="${esc(mapUrl(addr))}" target="_blank" rel="noopener">${esc(addr)}</a>` : '—'}</dd>
      ${moneyRows}
      <dt>受付日</dt><dd>${e.recieve_date ? esc(dateLabel(e.recieve_date)) : '—'}</dd>
      <dt>備考</dt><dd style="white-space:pre-wrap">${esc(e.memo) || '—'}</dd>
    </dl>${photos ? `<p class="sec">現場写真</p><div class="photos">${photos}</div>` : ''}`;
    $('#dtEdit').hidden = !canEdit(e);
    $('#dtDelete').hidden = !canEdit(e);
    detailDlg.showModal();
    if (document.activeElement && document.activeElement !== document.body) document.activeElement.blur();
  }

  $('#dtBody').addEventListener('click', async (ev) => {
    if (ev.target.id !== 'dtPaid') return;
    const e = find(detailId);
    try {
      await api('schedule_api.php', { action: 'paid', id: e.id, paid: e.payment_status ? 0 : 1 });
      e.payment_status = e.payment_status ? 0 : 1;
      openDetailRefresh();
    } catch (er) { alert(er.message); }
  });
  const openDetailRefresh = () => { detailDlg.close(); openDetail(detailId); };

  $('#dtClose').addEventListener('click', () => detailDlg.close());
  
  // 編集ボタンを押したら別画面（schedule_edit.php）へ遷移
  $('#dtEdit').addEventListener('click', () => {
    location.href = `schedule_edit.php?id=${detailId}`;
  });

  $('#dtDelete').addEventListener('click', async () => {
    if (!confirm('この予定を削除します。よろしいですか？')) return;
    try {
      await api('schedule_api.php', { action: 'delete', id: detailId });
      location.reload();
    } catch (er) { alert(er.message); }
  });

  /* ---------- 追加ボタン（別画面へ遷移）。予定確認のみの人には出さない ---------- */
  if (B.can_create) {
    $('#btnAdd').addEventListener('click', () => {
      location.href = `schedule_edit.php?date=${selected}`;
    });
    $('#fabAdd').addEventListener('click', () => {
      location.href = `schedule_edit.php?date=${selected}`;
    });
  } else {
    $('#btnAdd').remove();
    $('#fabAdd').remove();
  }

  /* ---------- ドラッグ＆ドロップで作業日を移動 ----------
     ・カレンダー内の予定／下の一覧カードを、カレンダーの日付へドラッグすると作業日を変更する
     ・期間（複数日）の予定は、つかんだ日→落とした日の差だけ、期間全体を同じ日数ずらす（日数は変わらない）
     ・マウスは少し動かすとドラッグ開始。スマホ・タブレットは「長押し」してからドラッグ（普通のスクロールと区別するため） */
  const addDays = (s, n) => { const d = parseYmd(s); d.setDate(d.getDate() + n); return ymd(d); };
  const daysBetween = (a, b) => Math.round((parseYmd(b) - parseYmd(a)) / 86400000);
  const LONG_PRESS = 380;
  let dnd = null;          // 押下中の状態 { id, from, el, x, y, active, timer, ghost, target }
  let lastDragAt = 0;      // ドラッグ直後のクリック（詳細が開く等）を無視するため

  document.addEventListener('click', (ev) => {
    if (Date.now() - lastDragAt < 400) { ev.stopPropagation(); ev.preventDefault(); }
  }, true);
  document.addEventListener('dragstart', (ev) => { if (ev.target.closest && ev.target.closest('[data-drag]')) ev.preventDefault(); });
  document.addEventListener('contextmenu', (ev) => { if (dnd && (dnd.active || dnd.timer)) ev.preventDefault(); });
  // ドラッグ中だけスクロールを止める（passive:false が必要）
  document.addEventListener('touchmove', (ev) => { if (dnd && dnd.active) ev.preventDefault(); }, { passive: false });

  function dndStart() {
    dnd.active = true;
    dnd.timer = null;
    const r = dnd.el.getBoundingClientRect();
    const g = dnd.el.cloneNode(true);
    g.className += ' dnd-ghost';
    g.style.width = Math.min(r.width, 260) + 'px';
    document.body.appendChild(g);
    dnd.ghost = g;
    document.body.classList.add('dnd-on');
    dnd.el.classList.add('dnd-src');
    if (navigator.vibrate) navigator.vibrate(12);
    dndMove(dnd.x, dnd.y);
    dndScrollLoop();
  }

  function dndTargetAt(x, y) {
    const t = document.elementFromPoint(x, y);
    return t && t.closest ? t.closest('.cal-day') : null;
  }

  function dndMove(x, y) {
    dnd.x = x; dnd.y = y;
    dnd.ghost.style.left = (x + 10) + 'px';
    dnd.ghost.style.top = (y + 10) + 'px';
    const t = dndTargetAt(x, y);
    if (t !== dnd.target) {
      if (dnd.target) dnd.target.classList.remove('drop');
      dnd.target = t;
      if (t) t.classList.add('drop');
    }
  }

  // 画面の上端・下端にポインターを近づけたら自動スクロール（一覧→カレンダーへ運ぶときに便利）
  function dndScrollLoop() {
    if (!dnd || !dnd.active) return;
    const m = 70;
    if (dnd.y < m) window.scrollBy(0, -12);
    else if (dnd.y > window.innerHeight - m) window.scrollBy(0, 12);
    requestAnimationFrame(dndScrollLoop);
  }

  function dndCleanup() {
    if (!dnd) return;
    clearTimeout(dnd.timer);
    if (dnd.ghost) dnd.ghost.remove();
    if (dnd.target) dnd.target.classList.remove('drop');
    if (dnd.el) dnd.el.classList.remove('dnd-src');
    document.body.classList.remove('dnd-on');
    dnd = null;
  }

  async function dndDrop() {
    const { id, from, target } = dnd;
    const date = target ? target.dataset.date : '';
    dndCleanup();
    lastDragAt = Date.now();
    if (!date || date === from) return;
    const e = find(id);
    if (!e) return;
    const delta = daysBetween(from, date);
    const newStart = addDays(e.work_date, delta);
    const newEnd = addDays(endOf(e), delta);
    if (isMulti(e) && !confirm(`期間の予定を移動します。\n${md(e.work_date)}〜${md(endOf(e))} → ${md(newStart)}〜${md(newEnd)}\nよろしいですか？`)) return;
    try {
      const r = await api('schedule_api.php', { action: 'move', id, date: newStart });
      e.work_date = r.work_date;
      e.work_date_end = r.work_date_end;
      if (date.slice(0, 7) !== B.ym) { location.href = `index.php?ym=${date.slice(0, 7)}&d=${date}`; return; }   // 別の月へ移動したらその月を開く
      select(date);
    } catch (er) { alert(er.message); }
  }

  document.addEventListener('pointerdown', (ev) => {
    if (dnd || (ev.pointerType === 'mouse' && ev.button !== 0)) return;
    const el = ev.target.closest && ev.target.closest('[data-drag]');
    if (!el || ev.target.closest('a,input,select,textarea') || ev.target.closest('.chk')) return;
    const id = Number(el.dataset.id);
    const from = el.classList.contains('ev') ? (el.closest('.cal-day') || {}).dataset.date : selected;   // つかんだ日
    dnd = { id, from, el, x: ev.clientX, y: ev.clientY, sx: ev.clientX, sy: ev.clientY, active: false, timer: null, ghost: null, target: null, type: ev.pointerType };
    if (ev.pointerType !== 'mouse') dnd.timer = setTimeout(dndStart, LONG_PRESS);   // タッチ：長押しでドラッグ開始
  });

  document.addEventListener('pointermove', (ev) => {
    if (!dnd) return;
    if (dnd.active) { dndMove(ev.clientX, ev.clientY); return; }
    const moved = Math.hypot(ev.clientX - dnd.sx, ev.clientY - dnd.sy);
    if (dnd.type === 'mouse') { if (moved > 6) { dnd.x = ev.clientX; dnd.y = ev.clientY; dndStart(); } }
    else if (moved > 10) dndCleanup();   // 長押しの前に指が動いた＝普通のスクロール
  });

  document.addEventListener('pointerup', () => {
    if (!dnd) return;
    if (dnd.active) dndDrop(); else dndCleanup();
  });
  document.addEventListener('pointercancel', () => { if (dnd) dndCleanup(); });
  document.addEventListener('keydown', (ev) => { if (ev.key === 'Escape' && dnd) dndCleanup(); });

  /* ---------- 初期表示 ---------- */
  renderGrid();
  renderDay();
  loadWeather();   // 天気アイコンは後から追加で表示（取得できなくてもカレンダーは通常どおり）
})();