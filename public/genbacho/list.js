'use strict';

(() => {
  const grid = document.getElementById('grid');
  const dlg = document.getElementById('editDlg');
  const fStart = document.getElementById('fStart');
  const fEnd = document.getElementById('fEnd');
  const fRemark = document.getElementById('fRemark');
  const err = document.getElementById('dlgErr');
  const btnDelete = document.getElementById('btnDelete');
  const btnSave = document.getElementById('btnSave');
  let current = null;

  const showErr = (t) => { err.textContent = t; err.hidden = !t; };

  grid.addEventListener('click', (ev) => {
    const btn = ev.target.closest('button.edit');
    if (!btn) return;
    const tr = btn.closest('tr');
    current = tr.dataset.date;
    document.getElementById('dlgTitle').textContent = tr.dataset.start ? '勤怠の修正' : '勤怠の入力';
    document.getElementById('dlgDate').textContent = tr.dataset.label;
    fStart.value = tr.dataset.start;
    fEnd.value = tr.dataset.end;
    fRemark.value = tr.dataset.remark;
    btnDelete.hidden = !tr.dataset.start;
    showErr('');
    dlg.showModal();
  });

  document.getElementById('btnCancel').addEventListener('click', () => dlg.close());

  document.getElementById('editForm').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    btnSave.disabled = true;
    try {
      await api('update.php', {
        action: 'save', date: current, user_id: Number(grid.dataset.uid),
        start: fStart.value, end: fEnd.value, remark: fRemark.value,
      });
      location.reload();
    } catch (e) {
      showErr(e.message);
      btnSave.disabled = false;
    }
  });

  btnDelete.addEventListener('click', async () => {
    if (!confirm('この日の記録を削除します。よろしいですか？')) return;
    try {
      await api('update.php', { action: 'delete', date: current, user_id: Number(grid.dataset.uid) });
      location.reload();
    } catch (e) {
      showErr(e.message);
    }
  });
})();
