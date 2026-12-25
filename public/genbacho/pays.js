'use strict';
(() => {
  const B = bootData();
  const dlg = $('#pDlg');
  const form = $('#pForm');
  const err = $('#pErr');
  const sel = $('#pCust');
  let editingId = 0;
  const showErr = (m) => { err.textContent = m; err.hidden = !m; };

  // 顧客情報（コピーして保持する項目）。要素ID は c_ + 列名
  const CF = ['name', 'zip_code', 'tel', 'address_1', 'address_2', 'mail', 'bank_name', 'bank_branch', 'bank_account_type', 'bank_account_no'];
  const setCust = (c) => CF.forEach((k) => { $('#c_' + k).value = c ? (c[k] ?? '') : ''; });

  const custOptions = (id) => '<option value="">選択してください</option>'
    + B.customers.map((c) => `<option value="${c.id}"${Number(id) === c.id ? ' selected' : ''}>${esc(c.name)}</option>`).join('')
    + '<option value="new">＋ 新規顧客を登録</option>';

  // ---- 振込先：既定はマスタの内容を表示だけ。別口座のときだけ「変更する」で入力 ----
  const BK = ['bank_name', 'bank_branch', 'bank_account_type', 'bank_account_no'];
  const masterOf = () => B.customers.find((x) => String(x.id) === sel.value) || null;
  const bankText = (c) => {
    const t = c ? [c.bank_name, c.bank_branch, c.bank_account_type, c.bank_account_no].filter(Boolean).join('　') : '';
    return t || '（顧客マスタに振込先が登録されていません）';
  };
  const bankSame = (m) => !!m && BK.every((k) => ($('#c_' + k).value || '') === (m[k] || ''));
  function bankMode(edit) {
    const isNew = sel.value === 'new';
    $('#pBankView').hidden = edit || isNew;
    $('#pBankEdit').hidden = !(edit || isNew);
    $('#pBankReset').hidden = isNew;
    $('#pBankHint').hidden = isNew;
  }
  $('#pBankChange').addEventListener('click', () => bankMode(true));
  $('#pBankReset').addEventListener('click', () => {
    const m = masterOf();
    BK.forEach((k) => { $('#c_' + k).value = m ? (m[k] || '') : ''; });
    $('#pBankText').textContent = bankText(m);
    bankMode(false);
  });

  function syncCust(fill) {
    const v = sel.value;
    const isNew = v === 'new';
    $('#pNewCust').hidden = !isNew;     // 顧客名・住所などは新規登録のときだけ入力
    $('#pBank').hidden = v === '';      // 振込先は顧客を選んだら常に表示
    $('#c_name').required = isNew;
    if (fill) setCust(isNew || v === '' ? null : masterOf());
    const m = masterOf();
    $('#pBankText').textContent = bankText(m);
    // マスタに振込先が無いときは最初から入力できるようにする
    bankMode(!!m && !BK.some((k) => m[k]));
  }
  sel.addEventListener('change', () => syncCust(true));

  function open(row) {
    editingId = row ? Number(row.id) : 0;
    $('#pdTitle').textContent = '仕入請求の' + (row ? '編集' : '追加');
    $('#pInvoiceDate').value = row ? row.invoice_date : ymd(new Date());
    $('#pPayDate').value = row ? (row.pay_date || '') : '';
    $('#pAmount').value = row ? row.amount : '';
    sel.innerHTML = custOptions(row && row.customer_id ? row.customer_id : '');
    if (row && !row.customer_id) {
      // 顧客マスタから削除済みの請求：コピーされた内容のまま保存すると新規顧客として再登録する
      sel.value = 'new';
    }
    syncCust(!row);
    if (row) {
      setCust(row);                      // 編集時は保存済みの内容をそのまま使う
      const m = masterOf();
      if (m) bankMode(!bankSame(m));     // マスタと違う口座で保存済みなら、変更後の内容を入力欄で見せる
    }
    $('#pFile').value = '';
    $('#pRemoveFile').checked = false;
    $('#pCurFile').hidden = !(row && row.attachment);
    if (row && row.attachment) {
      $('#pCurLink').textContent = row.attachment_name || '表示';
      $('#pCurLink').href = 'pays.php?file=' + row.id;
    }
    $('#pDelete').hidden = !row;
    $('#pSave').disabled = false;
    showErr('');
    dlg.showModal();
  }

  $('#pNew').addEventListener('click', () => open(null));
  $('#pGrid').addEventListener('click', (ev) => {
    const tr = ev.target.closest('tr[data-row]');
    if (tr && ev.target.closest('.edit')) open(JSON.parse(tr.dataset.row));
  });
  $('#pCancel').addEventListener('click', () => dlg.close());

  async function post(fd) {
    let res;
    try {
      res = await fetch('pays.php', {
        method: 'POST', credentials: 'same-origin', body: fd,
        headers: { 'X-CSRF-Token': CSRF, 'X-Requested-With': 'fetch' },
      });
    } catch (e) { throw new Error('通信に失敗しました。ネットワークをご確認ください。'); }
    let json = null;
    try { json = await res.json(); } catch (e) { /* noop */ }
    if (res.status === 401) { alert(json?.message || 'ログインの有効期限が切れました。'); location.href = 'login.php'; throw new Error('unauthorized'); }
    if (!json || !json.ok) throw new Error(json?.message || 'エラーが発生しました。');
    return json;
  }

  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    if (!sel.value) { showErr('顧客を選択してください。'); return; }
    const fd = new FormData();
    fd.append('action', 'save');
    fd.append('id', String(editingId));
    fd.append('customer_id', sel.value);
    fd.append('invoice_date', $('#pInvoiceDate').value);
    fd.append('pay_date', $('#pPayDate').value);
    fd.append('amount', $('#pAmount').value);
    CF.forEach((k) => fd.append('c_' + k, $('#c_' + k).value));
    const file = $('#pFile').files[0];
    if (file) fd.append('file', file);
    if ($('#pRemoveFile').checked) fd.append('remove_file', '1');
    $('#pSave').disabled = true;
    try { await post(fd); location.reload(); }
    catch (e) { showErr(e.message); $('#pSave').disabled = false; }
  });

  $('#pDelete').addEventListener('click', async () => {
    if (!confirm('この仕入請求を削除します。添付ファイルも削除されます。よろしいですか？')) return;
    const fd = new FormData();
    fd.append('action', 'delete');
    fd.append('id', String(editingId));
    try { await post(fd); location.reload(); }
    catch (e) { showErr(e.message); }
  });
})();
