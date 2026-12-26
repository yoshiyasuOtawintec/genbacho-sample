'use strict';

/* 請求書の発行（invoice.php） */
(() => {
  const btn = $('#btnIssue');
  if (!btn) return;
  const picks = () => $$('.js-pick').filter((c) => c.checked);
  const total = () => picks().reduce((a, c) => a + Number(c.dataset.amount), 0);
  const ids = () => picks().map((c) => Number(c.value));

  function sync() {
    const t = total();
    $('#pickCount').textContent = picks().length;
    $('#pickTotal').textContent = t.toLocaleString('ja-JP');
    $('#pickTax').textContent = Math.floor(t * 10 / 110).toLocaleString('ja-JP');
    btn.disabled = $('#btnDraft').disabled = picks().length === 0;
  }
  $$('.js-pick').forEach((c) => c.addEventListener('change', sync));
  sync();

  $('#btnDraft').addEventListener('click', () => {
    const q = new URLSearchParams({ action: 'draft', customer_id: btn.dataset.customer, ym: btn.dataset.ym, issue_date: $('#issueDate').value, ids: ids().join(',') });
    window.open('invoice.php?' + q, '_blank');
  });

  btn.addEventListener('click', async () => {
    if (!confirm(`${picks().length}件、合計${yen(total())}の請求書を発行します。\n発行すると、金額・顧客・作業日は変更できなくなります。`)) return;
    const err = $('#issueErr');
    err.hidden = true;
    btn.disabled = true;
    try {
      const r = await api('invoice.php', { action: 'issue', customer_id: Number(btn.dataset.customer), ids: ids(), issue_date: $('#issueDate').value, total: total() });
      location.href = 'invoices.php?issued=' + r.id;
    } catch (e) {
      err.textContent = e.message;
      err.hidden = false;
      btn.disabled = false;
    }
  });
})();
