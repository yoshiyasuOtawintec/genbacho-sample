'use strict';
(() => {
  const B = bootData();
  const me = B.me;
  const e = B.event;           // 編集対象（編集のときだけ）
  const cp = B.copy;           // コピー元（コピーのときだけ。新規登録として扱う）
  const s = e || cp;           // 初期値の元データ
  const form = $('#editForm');
  const fCust = $('#fCust');
  const err = $('#edErr');
  const showErr = (t) => { err.textContent = t; err.hidden = !t; };

  const custOptions = (sel) => '<option value="">選択してください</option>'
    + `<option value="none"${sel === 'none' ? ' selected' : ''}>顧客なし（金額・請求なし）</option>`
    + B.customers.map((c) => `<option value="${c.id}"${Number(sel) === c.id ? ' selected' : ''}>${esc(c.name)}</option>`).join('')
    + '<option value="new">＋ 新規顧客を登録</option>';

  function syncNewCust() {
    const isNew = fCust.value === 'new';
    $('#newCust').hidden = !isNew;
    $('#ncName').required = isNew;
    // 顧客なしの予定は金額・入金を扱わない
    if (B.show_money) $('#moneySec').hidden = fCust.value === 'none';
  }

  fCust.addEventListener('change', () => {
    syncNewCust();
    const c = B.customers.find((x) => String(x.id) === fCust.value);
    if (c && !$('#fPlace').value.trim()) $('#fPlace').value = [c.address_1, c.address_2].filter(Boolean).join(' ');
  });

  function updateAmountHint() {
    if (!B.show_money) return;   // 金額関係は管理者だけ
    const ids = checkedValues($('#fWorks'), 'work');
    const sum = B.work_types.filter((w) => ids.includes(w.id)).reduce((a, w) => a + Number(w.unit_price || 0), 0);
    const hint = $('#amountHint');
    if (sum > 0) {
      hint.hidden = false;
      hint.innerHTML = `作業内容の単価合計：${esc(yen(sum))} <button type="button" class="btn small" id="useSum" data-sum="${sum}">金額に反映</button>`;
    } else {
      hint.hidden = true;
    }
  }
  $('#fWorks').addEventListener('change', updateAmountHint);
  if (B.show_money) $('#amountHint').addEventListener('click', (ev) => {
    if (ev.target.id === 'useSum') $('#fAmount').value = ev.target.dataset.sum;
  });

  // 初期値のセット
  fCust.innerHTML = custOptions(s ? (s.customer_id ? s.customer_id : 'none') : '');
  syncNewCust();
  $('#fDate').value = e ? e.work_date : (cp ? '' : B.preset_date);   // コピーは日付を選び直す
  // 日程の種類：編集時に開始日と終了日が異なれば「期間指定」を既定にする
  const fDate = $('#fDate');
  const fDateEnd = $('#fDateEnd');
  const rdSingle = $('#rdSingle');
  const rdRange = $('#rdRange');
  const isRange = () => rdRange.checked;
  function syncDateMode() {
    $('#dateEndWrap').hidden = !isRange();
    $('#lblDate').textContent = isRange() ? '開始日' : '作業日';
    fDateEnd.min = fDate.value || '';
    if (isRange() && !fDateEnd.value) fDateEnd.value = fDate.value;   // 切り替え直後は開始日と同じ日を入れておく
  }
  fDateEnd.value = e && e.work_date_end ? e.work_date_end : '';
  const multi = !!(e && e.work_date_end && e.work_date_end !== e.work_date) || !!(cp && cp.span > 0);
  rdRange.checked = multi;
  rdSingle.checked = !multi;
  syncDateMode();
  rdSingle.addEventListener('change', syncDateMode);
  rdRange.addEventListener('change', syncDateMode);
  let endTouched = false;
  fDateEnd.addEventListener('change', () => { endTouched = true; });
  fDate.addEventListener('change', () => {
    // コピー（期間予定）：開始日を選んだら、コピー元と同じ日数で終了日を入れる
    if (cp && cp.span > 0 && isRange() && fDate.value && !endTouched) {
      const d = parseYmd(fDate.value); d.setDate(d.getDate() + cp.span); fDateEnd.value = ymd(d);
    }
    if (fDateEnd.value && fDateEnd.value < fDate.value) fDateEnd.value = fDate.value;   // 開始日を後ろにずらしたら終了日も追従
    fDateEnd.min = fDate.value || '';
  });
  $('#fRecv').value = s ? (s.recieve_date || '') : B.today;
  $('#fStart').value = s ? s.start_time : '';
  $('#fEnd').value = s ? s.end_time : '';
  $('#fPlace').value = s ? s.work_place : '';
  $('#fWeather').innerHTML = '<option value="">未設定</option>' + B.weathers.map((w) => `<option value="${w.id}"${s && s.weather_id === w.id ? ' selected' : ''}>${esc(w.name)}</option>`).join('');
  
  // 天気予報の初期設定：作業日の予報から天気マスタの値を自動で選ぶ（手動で変更したら上書きしない）
  const fWeather = $('#fWeather');
  const wxHint = $('#wxHint');
  let wxTouched = !!(e && e.weather_id);       // 保存済みの天気がある編集は、そのまま尊重する
  fWeather.addEventListener('change', () => { wxTouched = true; });
  let wxSeq = 0;
  async function autoWeather() {
    const date = $('#fDate').value;
    if (wxTouched || !date) return;
    const seq = ++wxSeq;
    try {
      const w = await wxFetch(date);
      if (seq !== wxSeq || wxTouched) return;
      if (w.weather_id) fWeather.value = String(w.weather_id);
      wxHint.innerHTML = `予報：${esc(w.label)} ${esc(w.icon)}　最高 ${w.tmax ?? '--'}℃ / 最低 ${w.tmin ?? '--'}`;
      wxHint.hidden = false;
    } catch (er) {
      wxHint.textContent = er.message;
      wxHint.hidden = false;
    }
  }
  $('#fDate').addEventListener('change', autoWeather);

  // 作業内容・担当者・進捗などの初期化
  $('#fWorks').innerHTML = pickHtml('work', B.work_types, s ? s.works.map((w) => w.id) : []);
  $('#fUsers').innerHTML = pickHtml('user', B.users, s ? s.users.map((u) => u.id) : [me]);
  $('#fStatus').innerHTML = Object.entries(B.statuses).map(([k, v]) => 
    `<option value="${k}"${s && String(s.status) === String(k) ? ' selected' : ''}>${esc(v)}</option>`
  ).join('');
  
  if (B.show_money) {
  $('#fAmount').value = s && s.amount !== null ? s.amount : '';
  $('#fPay').innerHTML = '<option value="">未設定</option>' + B.payment_methods.map((p) => `<option value="${p.id}"${s && s.payment_method_id === p.id ? ' selected' : ''}>${esc(p.name)}</option>`).join('');
  $('#fPaid').value = s ? String(s.payment_status) : '0';
  }
  $('#fMemo').value = s ? s.memo : '';
  
  // 写真セクションは編集時（idがある場合）のみ表示
  $('#photoSec').hidden = !e;
  if (e) renderPhotos();
  updateAmountHint();
  autoWeather();

  // 請求済み：請求書に載る項目は変更できない（サーバー側でも止める）
  if (e && e.invoice_id) {
    ['#fCust', '#rdSingle', '#rdRange', '#fDate', '#fDateEnd', '#fStatus', '#fAmount'].forEach((q) => { const el = $(q); if (el) el.disabled = true; });
  }

  // フォーム送信
  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    showErr('');
    const isNew = fCust.value === 'new';
    const noCust = fCust.value === 'none';
    const payload = {
      action: 'save',
      id: e ? e.id : 0,
      customer_id: isNew || noCust ? 0 : Number(fCust.value || 0),
      no_customer: noCust ? 1 : 0,
      new_customer_name: $('#ncName').value, new_customer_tel: $('#ncTel').value,
      new_customer_zip_code: $('#ncZip').value, new_customer_mail: $('#ncMail').value,
      new_customer_address_1: $('#ncAddr1').value, new_customer_address_2: $('#ncAddr2').value,
      work_date: $('#fDate').value,
      // 単日、または終了日が空なら開始日と同じ日を送る
      work_date_end: isRange() && fDateEnd.value ? fDateEnd.value : $('#fDate').value,
      recieve_date: $('#fRecv').value,
      start_time: $('#fStart').value, end_time: $('#fEnd').value,
      work_place: $('#fPlace').value,
      weather_id: Number($('#fWeather').value || 0),
      work_ids: checkedValues($('#fWorks'), 'work'), user_ids: checkedValues($('#fUsers'), 'user'),
      status: $('#fStatus').value,
      ...(B.show_money && !noCust ? { amount: $('#fAmount').value, payment_method_id: Number($('#fPay').value || 0), payment_status: Number($('#fPaid').value) } : {}),
      memo: $('#fMemo').value,
    };
    if (!isNew && !noCust && !payload.customer_id) { showErr('顧客を選択してください。'); return; }
    if (payload.work_date_end < payload.work_date) { showErr('終了日は開始日以降の日付にしてください。'); return; }
    if (isNew && !$('#fPlace').value.trim()) {
      payload.work_place = [$('#ncAddr1').value, $('#ncAddr2').value].filter(Boolean).join(' ');
    }
    $('#edSave').disabled = true;
    try {
      const r = await api('schedule_api.php', payload);
      location.href = `index.php?ym=${r.work_date.slice(0, 7)}&d=${r.work_date}`;
    } catch (er) {
      showErr(er.message);
      $('#edSave').disabled = false;
    }
  });

  /* ---------- 写真ロジック ---------- */
  function renderPhotos() {
    let addShown = false;
    $('#photos').innerHTML = e.pics.map((t, i) => {
      if (t) {
        return `<div class="ph"><a href="photo.php?id=${e.id}&n=${i + 1}&v=${esc(t)}" target="_blank" rel="noopener"><img alt="現場写真${i + 1}" src="photo.php?id=${e.id}&n=${i + 1}&v=${esc(t)}"></a><button type="button" class="x" data-del="${i + 1}" aria-label="写真${i + 1}を削除">×</button></div>`;
      }
      if (!addShown) { addShown = true; return `<button type="button" class="add" data-add="${i + 1}">＋<br>写真を追加</button>`; }
      return '';
    }).join('');
  }

  async function shrink(file) {
    try {
      const bmp = await createImageBitmap(file, { imageOrientation: 'from-image' });
      const r = Math.min(1, 1600 / Math.max(bmp.width, bmp.height));
      const c = document.createElement('canvas');
      c.width = Math.round(bmp.width * r); c.height = Math.round(bmp.height * r);
      c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height);
      const blob = await new Promise((res) => c.toBlob(res, 'image/jpeg', 0.82));
      return blob || file;
    } catch (_) { return file; }
  }

  async function sendPhoto(fd) {
    const res = await fetch('photo.php', {
      method: 'POST', credentials: 'same-origin', body: fd,
      headers: { 'X-CSRF-Token': CSRF, 'X-Requested-With': 'fetch' },
    });
    let j = null;
    try { j = await res.json(); } catch (_) { /* noop */ }
    if (res.status === 401) { location.href = 'login.php'; throw new Error('unauthorized'); }
    if (!j || !j.ok) throw new Error(j?.message || '写真の処理に失敗しました。');
  }

  let photoSlot = 0;
  $('#photos').addEventListener('click', async (ev) => {
    const add = ev.target.closest('[data-add]');
    const del = ev.target.closest('[data-del]');
    if (add) { photoSlot = Number(add.dataset.add); $('#photoInput').value = ''; $('#photoInput').click(); }
    if (del) {
      if (!confirm('この写真を削除します。よろしいですか？')) return;
      const fd = new FormData();
      fd.set('action', 'delete'); fd.set('id', e.id); fd.set('n', del.dataset.del);
      try { await sendPhoto(fd); e.pics[Number(del.dataset.del) - 1] = ''; renderPhotos(); }
      catch (er) { showErr(er.message); }
    }
  });

  $('#photoInput').addEventListener('change', async (ev) => {
    const f = ev.target.files[0];
    if (!f) return;
    showErr('');
    const blob = await shrink(f);
    const fd = new FormData();
    fd.set('action', 'upload'); fd.set('id', e.id); fd.set('n', photoSlot);
    fd.set('file', blob, 'photo.jpg');
    try {
      await sendPhoto(fd);
      e.pics[photoSlot - 1] = String(Date.now());
      renderPhotos();
    } catch (er) { showErr(er.message); }
  });
})();