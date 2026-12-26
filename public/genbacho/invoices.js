'use strict';

/* 発行済み請求書（invoices.php） */
(() => {
  const dlg = $('#voidDlg');
  let id = 0;
  const show = (el, m) => { el.textContent = m; el.hidden = !m; };

  // CSVはダウンロードなので画面が変わらない。「出力済」を見せるため読み直す
  $('#csvForm')?.addEventListener('submit', (ev) => {
    if (!$$('input[name="ids[]"]:checked').length) { ev.preventDefault(); show($('#invErr'), 'CSVに出す請求書を選んでください。'); return; }
    setTimeout(() => location.reload(), 1500);
  });

  $$('.js-paid').forEach((b) => b.addEventListener('click', async () => {
    const tr = b.closest('tr');
    if (!confirm(`${tr.dataset.no} の仕事を、すべて入金済にします。`)) return;
    try { await api('invoices.php', { action: 'paid', id: Number(tr.dataset.id) }); location.reload(); }
    catch (e) { show($('#invErr'), e.message); }
  }));

  $$('.js-void').forEach((b) => b.addEventListener('click', () => {
    const tr = b.closest('tr');
    id = Number(tr.dataset.id);
    $('#voidTitle').textContent = `${tr.dataset.no} の取り消し`;
    $('#voidPaid').hidden = tr.dataset.paid === '0';
    $('#voidExported').hidden = tr.dataset.exported === '0';
    $('#voidReason').value = '';
    show($('#voidErr'), '');
    dlg.showModal();
  }));
  $('#voidCancel').addEventListener('click', () => dlg.close());
  $('#voidForm').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    try { await api('invoices.php', { action: 'void', id, reason: $('#voidReason').value }); location.href = 'invoices.php'; }
    catch (e) { show($('#voidErr'), e.message); }
  });
})();
