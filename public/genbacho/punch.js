'use strict';

(() => {
  const box = document.querySelector('.punch');
  const clock = document.getElementById('clock');
  const btnIn = document.getElementById('btnIn');
  const btnOut = document.getElementById('btnOut');
  const msg = document.getElementById('msg');
  const stStart = document.getElementById('stStart');
  const stEnd = document.getElementById('stEnd');

  // 表示用の時計（サーバー時刻との差を補正。記録時刻はサーバーが決定）
  const offset = Number(box.dataset.serverNow) - Date.now();
  const pad = (n) => String(n).padStart(2, '0');
  const tick = () => {
    const d = new Date(Date.now() + offset);
    clock.textContent = `${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
  };
  tick();
  setInterval(tick, 1000);

  const render = (start, end) => {
    stStart.textContent = start || '--:--';
    stEnd.textContent = end || '--:--';
    btnIn.disabled = !!start;
    btnOut.disabled = !start || !!end;
  };
  render(box.dataset.start, box.dataset.end);

  const show = (text, ok) => {
    msg.textContent = text;
    msg.className = 'msg ' + (ok ? 'ok' : 'err');
  };

  const punch = async (action) => {
    btnIn.disabled = btnOut.disabled = true;
    try {
      const r = await api('punch.php', { action });
      render(r.start, r.end);
      show(r.message, true);
    } catch (e) {
      show(e.message, false);
      try {
        const r = await api('punch.php', { action: 'status' });
        render(r.start, r.end);
      } catch (_) { /* noop */ }
    }
  };

  btnIn.addEventListener('click', () => punch('in'));
  btnOut.addEventListener('click', () => {
    if (confirm('退勤を記録します。よろしいですか？')) punch('out');
  });
})();
