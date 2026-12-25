'use strict';

(() => {
  const B = bootData();
  const grid = $('#mGrid');
  const dlg = $('#mDlg');
  const err = $('#mErr');
  let editingId = 0;
  const showErr = (m) => { err.textContent = m; err.hidden = !m; };

  const input = (key, f, value) => {
    const req = f.required ? ' required' : '';
    const v = esc(value ?? '');
    const max = f.max ? ` maxlength="${f.max}"` : '';
    let ctl;
    if (f.type === 'color') ctl = `<input type="color" data-k="${key}" value="${esc(value || '#27408b')}">`;
    else if (f.type === 'int') ctl = `<input type="number" data-k="${key}" min="0" max="99999999" inputmode="numeric" value="${v}"${req}>`;
    else if (f.type === 'tel') ctl = `<input type="tel" data-k="${key}" inputmode="tel"${max} value="${v}"${req}>`;
    else if (f.type === 'select') ctl = `<select data-k="${key}"><option value="">選択してください</option>${(f.options || []).map((o) => `<option value="${esc(o)}"${o === value ? ' selected' : ''}>${esc(o)}</option>`).join('')}</select>`;
    else if (f.type === 'email') ctl = `<input type="email" data-k="${key}"${max} value="${v}"${req}>`;
    else ctl = `<input type="text" data-k="${key}"${max}${f.inputmode ? ` inputmode="${f.inputmode}"` : ''} value="${v}"${req}>`;
    return `<label>${esc(f.label)}${f.required ? ' <span class="badge red">必須</span>' : ''}${ctl}</label>${f.hint ? `<p class="hint">${esc(f.hint)}</p>` : ''}`;
  };

  function open(row) {
    editingId = row ? Number(row.id) : 0;
    $('#mdTitle').textContent = B.title + (row ? 'の編集' : 'の追加');
    $('#mFields').innerHTML = Object.entries(B.fields).map(([k, f]) => input(k, f, row ? row[k] : (f.default ?? ''))).join('');
    $('#mDelete').hidden = !row;
    $('#mSave').disabled = false;
    showErr('');
    dlg.showModal();
    const first = $('#mFields input');
    if (first && !row) first.focus();
  }

  $('#mNew').addEventListener('click', () => open(null));
  grid.addEventListener('click', (ev) => {
    const tr = ev.target.closest('tr[data-row]');
    if (tr && ev.target.closest('.edit')) open(JSON.parse(tr.dataset.row));
  });
  $('#mCancel').addEventListener('click', () => dlg.close());

  $('#mForm').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const p = { action: editingId ? 'update' : 'create', id: editingId };
    $$('#mFields [data-k]').forEach((i) => { p[i.dataset.k] = i.value; });
    $('#mSave').disabled = true;
    try { await api(B.url, p); location.reload(); }
    catch (e) { showErr(e.message); $('#mSave').disabled = false; }
  });

  $('#mDelete').addEventListener('click', async () => {
    if (!confirm(B.delete_confirm)) return;
    try { await api(B.url, { action: 'delete', id: editingId }); location.reload(); }
    catch (e) { showErr(e.message); }
  });

  const search = $('#mSearch');
  if (search) {
    search.addEventListener('input', () => {
      const q = search.value.trim().toLowerCase();
      $$('tbody tr[data-row]', grid).forEach((tr) => {
        tr.hidden = q !== '' && !tr.textContent.toLowerCase().includes(q);
      });
    });
  }
})();
