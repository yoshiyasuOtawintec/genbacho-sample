'use strict';

(() => {
  const grid = document.getElementById('usersGrid');
  const me = Number(grid.dataset.me);
  const dlg = document.getElementById('userDlg');
  const uLoginId = document.getElementById('uLoginId');
  const uName = document.getElementById('uName');
  const uPass = document.getElementById('uPass');
  const uAuth = document.getElementById('uAuth');
  const uDept = document.getElementById('uDept');
  const uSched = document.getElementById('uSched');
  const uDelete = document.getElementById('uDelete');
  const err = document.getElementById('udErr');
  // LINE連携（使わない設定のときは要素がない）
  const box = document.getElementById('uApprove');
  const target = document.getElementById('uTarget');
  const fields = document.getElementById('uFields');
  const lineRow = document.getElementById('uLine');
  const save = document.getElementById('uSave');
  let editingId = 0;
  let approvingId = 0;   // 承認中の仮登録（line_accounts.id）

  const showErr = (t) => { err.textContent = t; err.hidden = !t; };

  // 既存ユーザーに紐付けるときは、ユーザー情報の入力欄を出さない（必須チェックも外す）
  const toggleFields = (on) => {
    fields.hidden = !on;
    fields.querySelectorAll('input,select').forEach((el) => { el.disabled = !on; });
  };

  const open = (id, user_id, name, auth, dept = 0, sched = 1, lineName = '') => {
    editingId = id;
    approvingId = 0;
    save.textContent = '保存';
    toggleFields(true);
    if (box) box.hidden = true;
    if (lineRow) {
      lineRow.hidden = !lineName;
      document.getElementById('uLineOf').textContent = lineName;
    }
    document.getElementById('udTitle').textContent = id ? 'ユーザーの編集' : 'ユーザーの追加';
    uLoginId.value = user_id;
    uName.value = name;
    uPass.value = '';
    uPass.required = !id;
    document.getElementById('uPassHint').textContent = id ? '変更する場合のみ入力（空欄なら現在のパスワードのまま）' : '4文字以上';
    uAuth.value = String(auth);
    uDept.value = dept ? String(dept) : '';
    uSched.value = String(sched);
    uDelete.hidden = !id || id === me;
    showErr('');
    dlg.showModal();
  };

  document.getElementById('btnNew').addEventListener('click', () => open(0, '', '', 2));
  grid.addEventListener('click', (ev) => {
    const btn = ev.target.closest('button.edit');
    if (!btn) return;
    const tr = btn.closest('tr');
    open(Number(tr.dataset.id), tr.dataset.userId, tr.dataset.name, Number(tr.dataset.auth), Number(tr.dataset.dept), Number(tr.dataset.sched), tr.dataset.line);
  });

  /* ---------- LINE仮登録の承認・却下、連携の解除 ---------- */
  document.getElementById('linePending')?.addEventListener('click', async (ev) => {
    const tr = ev.target.closest('tr');
    const id = Number(tr?.dataset.lineId);
    if (ev.target.closest('.approve')) {
      open(0, 'line' + String(id).padStart(4, '0'), tr.dataset.name, 2);
      approvingId = id;
      document.getElementById('udTitle').textContent = 'LINE仮登録の承認';
      document.getElementById('uLineName').textContent = tr.dataset.lineName;
      document.getElementById('uPassHint').textContent = '空欄でも登録できます（LINEだけでログインするユーザーになります）';
      uPass.required = false;
      target.value = '0';
      box.hidden = false;
      save.textContent = '承認する';
    } else if (ev.target.closest('.reject')) {
      if (!confirm(`${tr.dataset.name} さんの仮登録を却下します。よろしいですか？`)) return;
      try {
        await api('users.php', { action: 'line_reject', line_id: id });
      } catch (e) {
        alert(e.message);
      }
      location.reload();
    }
  });
  target?.addEventListener('change', () => toggleFields(target.value === '0'));
  document.getElementById('uUnlink')?.addEventListener('click', async () => {
    if (!confirm('このユーザーとLINEの連携を解除します。よろしいですか？')) return;
    try {
      await api('users.php', { action: 'line_unlink', id: editingId });
      location.reload();
    } catch (e) {
      showErr(e.message);
    }
  });
  document.getElementById('uCancel').addEventListener('click', () => dlg.close());

  document.getElementById('userForm').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    try {
      await api('users.php', {
        action: approvingId ? 'line_approve' : (editingId ? 'update' : 'create'),
        line_id: approvingId, id: approvingId ? Number(target.value) : editingId, user_id: uLoginId.value, name: uName.value, password: uPass.value, auth_flg: Number(uAuth.value), department_id: Number(uDept.value || 0), schedule_flg: Number(uSched.value),
      });
      location.reload();
    } catch (e) {
      showErr(e.message);
    }
  });

  uDelete.addEventListener('click', async () => {
    if (!confirm('このユーザーと、そのユーザーの勤怠データをすべて削除します。よろしいですか？')) return;
    try {
      await api('users.php', { action: 'delete', id: editingId });
      location.reload();
    } catch (e) {
      showErr(e.message);
    }
  });
})();
