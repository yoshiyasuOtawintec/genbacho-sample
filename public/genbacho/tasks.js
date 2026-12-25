'use strict';

(() => {
  const B = bootData();
  const tasks = B.tasks;
  const list = $('#taskList');
  const dlg = $('#taskDlg');
  const expDlg = $('#expDlg');
  const find = (id) => tasks.find((t) => t.id === id);
  const prioLabel = (p) => B.priorities[p] || '中';

  /* ---------- 一覧 ---------- */
  function render() {
    if (!tasks.length) {
      list.innerHTML = '<p class="empty">該当するタスクはありません</p>';
      return;
    }
    list.innerHTML = tasks.map((t) => {
      const done = String(t.status) === '3'; // '3'が完了
      const stCls = done ? 'green' : (String(t.status) === '1' ? 'amber' : (String(t.status) === '2' ? 'blue' : ''));
      const limit = t.limit
        ? `<span class="${t.overdue ? 'late' : ''}">期限 ${esc(dateLabel(t.limit))}${t.overdue ? '（超過）' : ''}</span>` : '<span>期限なし</span>';
      return `<article class="task p${t.priority}${done ? ' done' : ''}" data-id="${t.id}">
        <div class="task-top">
          <button type="button" class="chk${done ? ' on' : ''}" data-act="done" aria-pressed="${done}" aria-label="${done ? '未完了に戻す' : '完了にする'}">${done ? '✓' : ''}</button>
          <span class="task-name">${esc(t.name)}</span>
          <span class="badge ${t.priority === 1 ? 'red' : ''}">優先度 ${esc(prioLabel(t.priority))}</span>
          <span class="badge ${stCls}">${esc(B.statuses[t.status] || t.status)}</span>
        </div>
        <div class="task-meta">
          ${limit}
          ${t.customer_name ? `<span>顧客：${esc(t.customer_name)}</span>` : ''}
          <span>担当：${t.users.length ? esc(t.users.map((u) => u.name).join('・')) : '未設定'}</span>
          ${t.external ? `<span>社外：${esc(t.external)}</span>` : ''}
          ${t.schedule_id ? '<span class="badge green">スケジュール展開済</span>' : ''}
        </div>
      </article>`;
    }).join('');
  }

  list.addEventListener('click', async (ev) => {
    const card = ev.target.closest('.task');
    if (!card) return;
    const id = Number(card.dataset.id);
    const t = find(id);
    if (ev.target.closest('[data-act="done"]')) {
      try {
        // '3'(完了) なら '0'(未着手) に戻し、それ以外なら '3'(完了) にする
        const nextStatus = String(t.status) === '3' ? '0' : '3';
        await api('task_api.php', { action: 'status', id, status: nextStatus });
        location.reload();
      } catch (e) { alert(e.message); }
      return;
    }
    openEdit(id);
  });

  /* ---------- 登録・編集 ---------- */
  const err = $('#tdErr');
  const showErr = (m) => { err.textContent = m; err.hidden = !m; };
  let editing = null;

  const custOptions = (sel) => '<option value="">未設定</option>'
    + B.customers.map((c) => `<option value="${c.id}"${Number(sel) === c.id ? ' selected' : ''}>${esc(c.name)}</option>`).join('')
    + `<option value="new"${sel === 'new' ? ' selected' : ''}>＋ 新規顧客（手入力）</option>`;

  function syncCust() {
    const v = $('#tCust').value;
    $('#tNewCust').hidden = v !== 'new';
    const info = $('#tCustInfo');
    const c = B.customers.find((x) => String(x.id) === v);
    info.hidden = !c;
    if (c) info.textContent = [c.tel, [c.address_1, c.address_2].filter(Boolean).join(' ')].filter(Boolean).join(' ／ ') || '連絡先は未登録です';
  }
  $('#tCust').addEventListener('change', syncCust);

  function openEdit(id) {
    const t = id ? find(id) : null;
    editing = t;
    showErr('');
    $('#tdTitle').textContent = t ? 'タスクの編集' : 'タスクの登録';
    $('#tName').value = t ? t.name : '';
    const manual = t && !t.customer_id && t.customer_name;
    $('#tCust').innerHTML = custOptions(t ? (t.customer_id || (manual ? 'new' : '')) : '');
    $('#tcName').value = manual ? t.customer_name : '';
    $('#tcTel').value = manual ? t.customer_tel : '';
    $('#tcZip').value = manual ? t.customer_zip_code : '';
    $('#tcMail').value = manual ? t.customer_mail : '';
    $('#tcAddr1').value = manual ? t.customer_address_1 : '';
    $('#tcAddr2').value = manual ? t.customer_address_2 : '';
    syncCust();
    $('#tLimit').value = t ? (t.limit || '') : '';
    $('#tPrio').innerHTML = Object.entries(B.priorities).map(([k, v]) => `<option value="${k}"${(t ? t.priority : 2) === Number(k) ? ' selected' : ''}>${esc(v)}</option>`).join('');
    $('#tStatus').innerHTML = Object.entries(B.statuses).map(([k, v]) => 
      `<option value="${k}"${t && String(t.status) === String(k) ? ' selected' : ''}>${esc(v)}</option>`
    ).join('');
    $('#tUsers').innerHTML = pickHtml('tuser', B.users, t ? t.users.map((u) => u.id) : [B.me]);
    $('#tExt').value = t ? t.external : '';
    $('#tMemo').value = t ? t.memo : '';
    $('#tDelete').hidden = !t;
    const linked = $('#tLinked');
    if (t && t.schedule_id) {
      linked.hidden = false;
      linked.innerHTML = `<p class="sec">スケジュール</p><p><a href="index.php?ym=${esc(t.schedule_date.slice(0, 7))}&d=${esc(t.schedule_date)}">${esc(dateLabel(t.schedule_date))} のスケジュールへ展開済み ›</a></p>`;
    } else if (t) {
      linked.hidden = false;
      linked.innerHTML = '<p class="sec">スケジュール</p><button type="button" class="btn wide" id="tExpand">作業日が決まった → スケジュールに展開</button>';
    } else {
      linked.hidden = true;
    }
    $('#tSave').disabled = false;
    dlg.showModal();
  }

  $('#btnAdd').addEventListener('click', () => openEdit(0));
  $('#fabAdd').addEventListener('click', () => openEdit(0));
  $('#tCancel').addEventListener('click', () => dlg.close());
  dlg.addEventListener('cancel', (e) => { e.preventDefault(); dlg.close(); });

  $('#taskForm').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    showErr('');
    const v = $('#tCust').value;
    const p = {
      action: 'save', id: editing ? editing.id : 0,
      name: $('#tName').value,
      customer_id: v && v !== 'new' ? Number(v) : 0,
      customer_name: v === 'new' ? $('#tcName').value : '',
      customer_tel: v === 'new' ? $('#tcTel').value : '',
      customer_zip_code: v === 'new' ? $('#tcZip').value : '',
      customer_mail: v === 'new' ? $('#tcMail').value : '',
      customer_address_1: v === 'new' ? $('#tcAddr1').value : '',
      customer_address_2: v === 'new' ? $('#tcAddr2').value : '',
      task_limit_date: $('#tLimit').value, priority: Number($('#tPrio').value), status: $('#tStatus').value,
      user_ids: checkedValues($('#tUsers'), 'tuser'),
      external_staff_name: $('#tExt').value, memo: $('#tMemo').value,
    };
    if (v === 'new' && !p.customer_name.trim()) { showErr('新規顧客の顧客名を入力してください。'); return; }
    $('#tSave').disabled = true;
    try {
      await api('task_api.php', p);
      location.reload();
    } catch (e) { showErr(e.message); $('#tSave').disabled = false; }
  });

  $('#tDelete').addEventListener('click', async () => {
    if (!confirm('このタスクを削除します。よろしいですか？')) return;
    try { await api('task_api.php', { action: 'delete', id: editing.id }); location.reload(); }
    catch (e) { showErr(e.message); }
  });

  /* ---------- スケジュールへ展開 ---------- */
  const exErr = $('#exErr');
  const showExErr = (m) => { exErr.textContent = m; exErr.hidden = !m; };

  function updateHint() {
    const ids = checkedValues($('#xWorks'), 'xwork');
    const sum = B.work_types.filter((w) => ids.includes(w.id)).reduce((a, w) => a + Number(w.unit_price || 0), 0);
    const h = $('#xHint');
    h.hidden = sum <= 0;
    if (sum > 0) h.innerHTML = `作業内容の単価合計：${esc(yen(sum))} <button type="button" class="btn small" id="xUseSum" data-sum="${sum}">金額に反映</button>`;
  }
  $('#xWorks').addEventListener('change', updateHint);
  $('#xHint').addEventListener('click', (e) => { if (e.target.id === 'xUseSum') $('#xAmount').value = e.target.dataset.sum; });

  $('#tLinked').addEventListener('click', (e) => {
    if (e.target.id !== 'tExpand') return;
    dlg.close();
    showExErr('');
    $('#exTask').textContent = `タスク：${editing.name}${editing.customer_name ? '（' + editing.customer_name + '）' : ''}`;
    $('#xDate').value = editing.limit && editing.limit >= B.today ? editing.limit : B.today;
    $('#xStart').value = ''; $('#xEnd').value = ''; $('#xPlace').value = ''; $('#xAmount').value = '';
    $('#xWorks').innerHTML = pickHtml('xwork', B.work_types, []);
    $('#xUsers').innerHTML = pickHtml('xuser', B.users, editing.users.length ? editing.users.map((u) => u.id) : [B.me]);
    updateHint();
    $('#xSave').disabled = false;
    expDlg.showModal();
  });
  $('#xCancel').addEventListener('click', () => { expDlg.close(); dlg.showModal(); });
  expDlg.addEventListener('cancel', (e) => { e.preventDefault(); expDlg.close(); });

  $('#expForm').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    showExErr('');
    $('#xSave').disabled = true;
    try {
      const r = await api('task_api.php', {
        action: 'to_schedule', id: editing.id,
        work_date: $('#xDate').value, start_time: $('#xStart').value, end_time: $('#xEnd').value,
        work_place: $('#xPlace').value, amount: $('#xAmount').value,
        work_ids: checkedValues($('#xWorks'), 'xwork'), user_ids: checkedValues($('#xUsers'), 'xuser'),
      });
      location.href = `index.php?ym=${r.work_date.slice(0, 7)}&d=${r.work_date}`;
    } catch (e) { showExErr(e.message); $('#xSave').disabled = false; }
  });

  render();
})();