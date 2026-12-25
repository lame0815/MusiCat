(function () {
  const $ = (id) => document.getElementById(id);
  const api = 'scan_control.php';
  const labels = { idle: 'Ready', running: 'Running', done: 'Done', stopped: 'Stopped', error: 'Error' };
  let timer = null;

  function ready() {
    const running = $('start').dataset.running === '1';
    $('start').disabled = running
      || $('path').value.trim() === ''
      || $('typ').value === ''
      || $('license').value === '';
    $('stop').disabled = !running;
  }

  function render(st) {
    const running = !!st.running;
    $('start').dataset.running = running ? '1' : '0';
    let text = 'Status: ' + (labels[st.state] || st.state || '?');
    if (st.phase) text += ' – ' + st.phase;
    if (st.started) text += ' (started ' + st.started + ')';
    $('state').textContent = text;

    const total = Number(st.total || 0), done = Number(st.done || 0);
    $('bar').hidden = !(running && total > 0);
    if (total > 0) { $('bar').max = total; $('bar').value = Math.min(done, total); }

    const t = $('stats');
    t.textContent = '';
    Object.entries(st.stats || {}).forEach(([k, v]) => {
      const tr = t.insertRow();
      tr.insertCell().textContent = k;
      tr.insertCell().textContent = String(v);
    });

    const lines = st.log || [];
    $('log').hidden = lines.length === 0;
    $('log').textContent = lines.join('\n');
    if (st.error) $('msg').textContent = st.error;

    ready();
    if (running && !timer) timer = setInterval(poll, 2000);
    if (!running && timer) { clearInterval(timer); timer = null; }
  }

  async function call(action, body) {
    const opts = body
      ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }
      : { method: 'POST' };
    const r = await fetch(api + '?action=' + action, opts);
    const j = await r.json().catch(() => ({ error: 'Invalid response (HTTP ' + r.status + ').' }));
    if (!r.ok) { const e = new Error(j.error || 'Error'); e.data = j; throw e; }
    return j;
  }

  async function poll() {
    try {
      const r = await fetch(api + '?action=status');
      render(await r.json());
    } catch (e) {
      $('msg').textContent = 'Status unavailable.';
    }
  }

  $('scan-form').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    $('msg').textContent = '';
    $('start').disabled = true;
    const body = { path: $('path').value.trim(), typ: $('typ').value, license: $('license').value };
    ['dry_run', 'quick', 'retag', 'typ_existing', 'no_thumbs'].forEach((k) => { body[k] = $(k).checked; });
    try {
      render(await call('start', body));
    } catch (e) {
      $('msg').textContent = e.message;
      if (e.data && e.data.log) { $('log').hidden = false; $('log').textContent = e.data.log.join('\n'); }
      ready();
    }
  });

  $('stop').addEventListener('click', async () => {
    $('msg').textContent = '';
    try { await call('stop'); poll(); } catch (e) { $('msg').textContent = e.message; }
  });

  $('path').addEventListener('input', ready);
  $('typ').addEventListener('change', ready);
  $('license').addEventListener('change', ready);
  ready();
  poll();
})();