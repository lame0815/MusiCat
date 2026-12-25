(() => {
  'use strict';

  const cfg = JSON.parse(document.getElementById('prodedit-config').textContent);
  const API = 'api/productions_api.php';
  const form = document.getElementById('prodForm');
  const toastEl = document.getElementById('toast');
  let toastTimer;

  function toast(msg, isError) {
    if (!toastEl) { alert(msg); return; }
    toastEl.textContent = msg;
    toastEl.className = isError ? 'show error' : 'show';
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { toastEl.className = ''; }, 3500);
  }

  async function api(action, data) {
    const fd = new FormData();
    fd.append('action', action);
    fd.append('csrf', cfg.csrf);
    Object.keys(data || {}).forEach((k) => fd.append(k, data[k]));
    const res = await fetch(API, { method: 'POST', body: fd, credentials: 'same-origin' });
    const json = await res.json().catch(() => ({ ok: false, error: 'Invalid response' }));
    if (!json.ok) throw new Error(json.error || 'Request failed');
    return json;
  }

  const notify = (type, extra) => {
    window.parent.postMessage({ type, ...(extra || {}) }, window.location.origin);
  };

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const json = await api('save_production', Object.fromEntries(new FormData(form)));
      if (cfg.embed) notify('prod-saved', { id: json.id });
      else window.location.href = 'productions_list.php?id=' + json.id;
    } catch (err) {
      toast(err.message, true);
    }
  });

  const cancel = document.getElementById('prodCancel');
  if (cancel) cancel.addEventListener('click', () => notify('prod-cancel'));

  const del = document.getElementById('prodDelete');
  if (del) {
    del.addEventListener('click', async () => {
      if (!confirm('Delete this production and all its track entries?')) return;
      try {
        await api('delete_production', { id: cfg.id });
        if (cfg.embed) notify('prod-deleted');
        else window.location.href = 'productions.php';
      } catch (err) {
        toast(err.message, true);
      }
    });
  }
})();