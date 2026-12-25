(function () {
  'use strict';

  const cfgEl = document.getElementById('productions-config');
  if (!cfgEl) return;
  const cfg = JSON.parse(cfgEl.textContent);
  const API = 'api/productions_api.php';
  let usages = cfg.usages || [];

  function toast(msg, isError) {
    const t = document.getElementById('toast');
    if (!t) return;
    t.textContent = msg;
    t.className = isError ? 'show error' : 'show';
    clearTimeout(toast.timer);
    toast.timer = setTimeout(() => { t.className = ''; }, 3500);
  }

  async function api(action, data, method) {
    method = method || 'POST';
    data = data || {};
    let res;
    if (method === 'GET') {
      const qs = new URLSearchParams({ action, ...data });
      res = await fetch(API + '?' + qs.toString(), { credentials: 'same-origin' });
    } else {
      const fd = new FormData();
      fd.append('action', action);
      fd.append('csrf', cfg.csrf);
      Object.keys(data).forEach((k) => fd.append(k, data[k]));
      res = await fetch(API, { method: 'POST', body: fd, credentials: 'same-origin' });
    }
    const json = await res.json().catch(() => ({ ok: false, error: 'Invalid response' }));
    if (!json.ok) throw new Error(json.error || 'Request failed');
    return json;
  }

  function el(tag, props, children) {
    const e = document.createElement(tag);
    Object.entries(props || {}).forEach(([k, v]) => {
      if (k === 'text') e.textContent = v;
      else if (k === 'class') e.className = v;
      else e.setAttribute(k, v);
    });
    (children || []).forEach((c) => e.appendChild(c));
    return e;
  }

  function button(label, onClick, cls) {
    const b = el('button', { type: 'button', text: label, class: cls || '' });
    b.addEventListener('click', onClick);
    return b;
  }

  // Production dialog (edit): the form lives in productions_edit.php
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
        window.location.reload();
      } else if (e.data.type === 'prod-deleted') {
        prodDlg.close();
        window.location.href = 'productions.php';
      } else if (e.data.type === 'prod-cancel') {
        prodDlg.close();
      }
    });

    prodDlg.addEventListener('close', () => { prodFrame.src = 'about:blank'; });
    prodDlg.addEventListener('click', (e) => { if (e.target === prodDlg) prodDlg.close(); });
  }

  const body = document.getElementById('usageBody');
  if (!body) return;

  const externals = () => usages.filter((u) => !u.track_id);

  async function refresh() {
    try {
      const json = await api('list_usages', { production_id: cfg.productionId }, 'GET');
      usages = json.usages;
      render();
    } catch (err) {
      toast(err.message, true);
    }
  }

  function warningsCell(u) {
    const td = el('td');
    u.warnings.forEach((w) => {
      td.appendChild(el('span', { class: 'wchip w-' + w.level, text: w.text }));
      td.appendChild(document.createTextNode(' '));
    });
    return td;
  }

  function titleCell(u) {
    const td = el('td');
    if (u.track_id) {
      td.appendChild(el('a', {
        class: 'black_link',
        href: 'view.php?id=' + u.track_id + '&back=' + encodeURIComponent('productions_list.php?id=' + cfg.productionId),
        text: u.title,
      }));
    } else {
      td.appendChild(el('span', { text: u.title }));
      td.appendChild(el('span', { class: 'muted', text: ' · external' }));
    }
    return td;
  }

  async function removeUsage(u) {
    if (!confirm('Remove "' + u.title + '" from this production?')) return;
    try {
      await api('delete_usage', { id: u.id, production_id: cfg.productionId });
      await refresh();
    } catch (err) {
      toast(err.message, true);
    }
  }

  async function adoptLicense(u) {
    try {
      await api('adopt_license', { id: u.id, production_id: cfg.productionId });
      toast('License updated');
      await refresh();
    } catch (err) {
      toast(err.message, true);
    }
  }

  // Link an external entry to a library track
  async function linkUsage(u, t) {
    try {
      await api('link_usage', { id: u.id, production_id: cfg.productionId, track_id: t.id });
      toast('Linked to "' + (t.title || t.filename) + '"');
      await refresh();
    } catch (err) {
      toast(err.message, true);
    }
  }

  function renderLinkRow(u) {
    const input = el('input', {
      type: 'search',
      placeholder: 'Search title, filename or hash …',
      autocomplete: 'off',
      value: u.title,
    });
    const list = el('div', { class: 'link-results' });
    let timer = null;

    async function run() {
      const q = input.value.trim();
      list.replaceChildren();
      if (q.length < 2) return;
      try {
        const json = await api('search_tracks', { q }, 'GET');
        if (!json.tracks.length) {
          list.appendChild(el('div', { class: 'muted', text: 'No matches' }));
          return;
        }
        json.tracks.forEach((t) => {
          const label = (t.title || t.filename) + (t.folder ? ' · ' + t.folder : '');
          list.appendChild(button(label, () => linkUsage(u, t), 'result-item'));
        });
      } catch (err) {
        toast(err.message, true);
      }
    }

    input.addEventListener('keydown', (e) => { if (e.key === 'Enter') e.preventDefault(); });
    input.addEventListener('input', () => {
      clearTimeout(timer);
      timer = setTimeout(run, 250);
    });

    const cell = el('td', { colspan: '7' }, [
      el('div', { text: 'Link external title "' + u.title + '" to a library track:' }),
      input,
      list,
      button('Cancel', render),
    ]);
    setTimeout(() => { input.focus(); run(); }, 0);
    return el('tr', {}, [cell]);
  }

  function renderEditRow(u) {
    const inIn = el('input', { type: 'text', value: u.time_in, placeholder: 'HH:MM:SS', maxlength: '9' });
    const inOut = el('input', { type: 'text', value: u.time_out, placeholder: 'HH:MM:SS', maxlength: '9' });
    const inNote = el('input', { type: 'text', value: u.note, maxlength: '500' });

    const save = button('Save', async () => {
      try {
        await api('update_usage', {
          id: u.id,
          production_id: cfg.productionId,
          time_in: inIn.value,
          time_out: inOut.value,
          note: inNote.value,
        });
        await refresh();
      } catch (err) {
        toast(err.message, true);
      }
    }, 'primary');
    const cancel = button('Cancel', render);

    return el('tr', {}, [
      titleCell(u),
      el('td', {}, [inIn]),
      el('td', {}, [inOut]),
      el('td', { text: '' }),
      el('td', {}, [inNote]),
      warningsCell(u),
      el('td', { class: 'actions' }, [save, cancel]),
    ]);
  }

  // Button "Delete external titles (n)"
  const extBtn = document.getElementById('externalDeleteBtn');
  function updateExternalBtn() {
    if (!extBtn) return;
    const n = externals().length;
    extBtn.disabled = n === 0;
    extBtn.textContent = 'Delete external titles (' + n + ')';
  }

  function render() {
    updateExternalBtn();
    body.replaceChildren();
    if (!usages.length) {
      body.appendChild(el('tr', {}, [el('td', { colspan: '7', text: 'No tracks yet.' })]));
      return;
    }
    usages.forEach((u) => {
      const actions = el('td', { class: 'actions' });
      if (cfg.canEdit) {
        actions.appendChild(button('Edit', () => {
          tr.replaceWith(renderEditRow(u));
        }));
        if (!u.track_id) {
          actions.appendChild(button('Link', () => {
            tr.replaceWith(renderLinkRow(u));
          }));
        }
        if (u.can_adopt) {
          actions.appendChild(button('Use current license', () => adoptLicense(u)));
        }
        actions.appendChild(button('Delete', () => removeUsage(u)));
      }
      const tr = el('tr', {}, [
        titleCell(u),
        el('td', { text: u.time_in }),
        el('td', { text: u.time_out }),
        el('td', { text: u.duration }),
        el('td', { text: u.note }),
        warningsCell(u),
        actions,
      ]);
      body.appendChild(tr);
    });
  }

  // Delete all external titles after confirming the list
  const extDlg = document.getElementById('externalDialog');
  const extList = document.getElementById('externalList');
  const extOk = document.getElementById('externalOk');
  const extCancel = document.getElementById('externalCancel');
  if (extBtn && extDlg && extList && extOk) {
    extBtn.addEventListener('click', () => {
      const items = externals();
      if (!items.length) return;
      extList.replaceChildren(...items.map((u) => el('li', {
        text: u.title + (u.time_in ? ' (' + u.time_in + (u.time_out ? ' – ' + u.time_out : '') + ')' : ''),
      })));
      document.getElementById('externalCount').textContent = String(items.length);
      extDlg.showModal();
    });
    if (extCancel) extCancel.addEventListener('click', () => extDlg.close());
    extDlg.addEventListener('click', (e) => { if (e.target === extDlg) extDlg.close(); });

    extOk.addEventListener('click', async () => {
      extOk.disabled = true;
      try {
        const r = await api('delete_externals', { production_id: cfg.productionId });
        extDlg.close();
        toast('Deleted ' + r.deleted + ' external titles');
        await refresh();
      } catch (err) {
        toast(err.message, true);
      } finally {
        extOk.disabled = false;
      }
    });
  }

  render();

  // Import DaVinci Resolve EDL with audio
  const importBtn = document.getElementById('importBtn');
  const importDlg = document.getElementById('importDialog');
  const importForm = document.getElementById('importForm');
  if (importBtn && importDlg && importForm) {
    importBtn.addEventListener('click', () => importDlg.showModal());
    const importCancel = document.getElementById('importCancel');
    if (importCancel) importCancel.addEventListener('click', () => importDlg.close());

    importForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const f = importForm.elements['file'].files[0];
      if (!f) return;
      try {
        const r = await api('import_cues', {
          production_id: cfg.productionId,
          file: f,
          fps: importForm.elements['fps'].value,
          offset: importForm.elements['offset'].value,
          tracks: importForm.elements['tracks'].value,
          skip_video: importForm.elements['skip_video'].checked ? '1' : '0',
          merge: importForm.elements['merge'].checked ? '1' : '0',
        });
        importDlg.close();
        importForm.reset();
        toast('Imported ' + r.imported + ' (' + r.matched + ' matched, ' + r.external + ' external, ' + r.skipped + ' skipped)');
        await refresh();
      } catch (err) {
        toast(err.message, true);
      }
    });
  }

  // Add a single track by hand
  const usageForm = document.getElementById('usageForm');
  if (!usageForm || !cfg.canEdit) return;

  const search = document.getElementById('trackSearch');
  const results = document.getElementById('trackResults');
  const selected = document.getElementById('usageSelected');
  const trackIdInput = usageForm.elements['track_id'];
  const titleInput = usageForm.elements['title'];
  let searchTimer = null;

  function clearSelection() {
    trackIdInput.value = '0';
    selected.replaceChildren();
    usageForm.classList.remove('has-track');
    titleInput.disabled = false;
  }

  function selectTrack(t) {
    trackIdInput.value = String(t.id);
    titleInput.value = '';
    titleInput.disabled = true;
    search.value = '';
    results.hidden = true;
    results.replaceChildren();
    usageForm.classList.add('has-track');

    const nodes = [
      el('span', { text: 'Selected track: ' }),
      el('strong', { text: t.title || t.filename }),
    ];
    if (t.folder) nodes.push(el('span', { class: 'muted', text: ' · ' + t.folder }));
    nodes.push(document.createTextNode(' '));
    nodes.push(button('Clear', clearSelection));
    selected.replaceChildren(...nodes);
  }

  search.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') e.preventDefault();
  });

  search.addEventListener('input', () => {
    clearTimeout(searchTimer);
    const q = search.value.trim();
    if (q.length < 2) {
      results.hidden = true;
      results.replaceChildren();
      return;
    }
    searchTimer = setTimeout(async () => {
      try {
        const json = await api('search_tracks', { q }, 'GET');
        if (json.by_hash && json.tracks.length === 1) {
          selectTrack(json.tracks[0]);
          return;
        }
        results.replaceChildren();
        if (!json.tracks.length) {
          results.appendChild(el('div', { class: 'muted', text: 'No matches' }));
        }
        json.tracks.forEach((t) => {
          const label = (t.title || t.filename) + (t.folder ? ' · ' + t.folder : '');
          results.appendChild(button(label, () => selectTrack(t), 'result-item'));
        });
        results.hidden = false;
      } catch (err) {
        toast(err.message, true);
      }
    }, 250);
  });

  titleInput.addEventListener('input', () => {
    if (titleInput.value.trim() !== '') clearSelection();
  });

  usageForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const trackId = trackIdInput.value;
    const title = titleInput.value.trim();
    if (trackId === '0' && title === '') {
      toast('Choose a track or enter a title', true);
      return;
    }
    try {
      await api('add_usage', {
        production_id: cfg.productionId,
        track_id: trackId,
        title,
        time_in: usageForm.elements['time_in'].value,
        time_out: usageForm.elements['time_out'].value,
        note: usageForm.elements['note'].value,
      });
      usageForm.reset();
      clearSelection();
      await refresh();
    } catch (err) {
      toast(err.message, true);
    }
  });
})();