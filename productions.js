(function () {
  'use strict';

  const cfgEl = document.getElementById('productions-config');
  if (!cfgEl) return;
  const cfg = JSON.parse(cfgEl.textContent);
  const API = 'api/productions_api.php';

  function toast(msg, isError) {
    const t = document.getElementById('toast');
    if (!t) return;
    t.textContent = msg;
    t.className = isError ? 'show error' : 'show';
    clearTimeout(toast.timer);
    toast.timer = setTimeout(() => { t.className = ''; }, 3500);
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

  // Delete production
  document.querySelectorAll('.btn-del-prod').forEach((b) => {
    b.addEventListener('click', async () => {
      if (!confirm('Delete this production and all its track entries?')) return;
      try {
        await api('delete_production', { id: b.dataset.id });
        window.location.reload();
      } catch (err) {
        toast(err.message, true);
      }
    });
  });

  // Dialog for a new production: the form lives in productions_edit.php
  const prodDlg = document.getElementById('prodDialog');
  const prodFrame = document.getElementById('prodFrame');
  if (prodDlg && prodFrame) {
    document.querySelectorAll('.prod-edit').forEach((b) => {
      b.addEventListener('click', () => {
        prodFrame.src = 'productions_edit.php?embed=1&id=' + encodeURIComponent(b.dataset.id || '0');
        prodDlg.showModal();
      });
    });

    window.addEventListener('message', (e) => {
      if (e.origin !== window.location.origin || !e.data || typeof e.data !== 'object') return;
      if (e.data.type === 'prod-saved') {
        prodDlg.close();
        window.location.href = 'productions_list.php?id=' + encodeURIComponent(e.data.id);
      } else if (e.data.type === 'prod-deleted') {
        prodDlg.close();
        window.location.reload();
      } else if (e.data.type === 'prod-cancel') {
        prodDlg.close();
      }
    });

    prodDlg.addEventListener('close', () => { prodFrame.src = 'about:blank'; });
    prodDlg.addEventListener('click', (e) => { if (e.target === prodDlg) prodDlg.close(); });
  }
})();