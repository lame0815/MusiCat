(() => {
  'use strict';

  const cfg = JSON.parse(document.getElementById('index-config').textContent);
  const CSRF = cfg.csrf;
  const TAGS = cfg.tags;
  const KEY = 'musikdb_selection';

  const $ = (id) => document.getElementById(id);
  // Nur registrieren, wenn das Element existiert (je nach Rolle ausgeblendet)
  const on = (el, type, fn) => { if (el) el.addEventListener(type, fn); };

  const editDlg = $('editDialog');
  const editFrame = $('editFrame');
  const bulkDlg = $('bulkDialog');
  const toast = $('toast');
  const bulkBtn = $('bulkBtn');
  const groupBtn = $('groupBtn');
  const selClear = $('selClear');
  const selCount = $('selCount');
  const selPage = $('selPage');
  const boxes = [...document.querySelectorAll('.rowsel')];
  const menu = $('tagMenu');
  const menuInput = $('tagMenuInput');
  const menuList = $('tagMenuList');
  let toastTimer;
  let ctx = null;

  /* ---------- Hilfen ---------- */
  function showToast(msg) {
    if (!toast) { alert(msg); return; }
    toast.textContent = msg;
    toast.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toast.classList.remove('show'), 4000);
  }

  async function api(payload, url = 'group_items_api.php') {
    const res = await fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ ...payload, csrf: CSRF }),
    });
    if (res.status === 401) {
      window.location.href = 'login.php?next=' + encodeURIComponent(window.location.pathname + window.location.search);
    }
    const json = await res.json().catch(() => ({ error: 'Ungültige Antwort vom Server' }));
    if (!res.ok || json.error) {
      throw new Error(json.error || ('HTTP ' + res.status));
    }
    return json;
  }

  /* ---------- Typ-Filter wirkt sofort ---------- */
  const typSel = $('typFilter');
  on(typSel, 'change', () => typSel.form.submit());

  /* ---------- Mehrfachauswahl (nur Editoren) ---------- */
  let selected;
  try { selected = new Set(JSON.parse(sessionStorage.getItem(KEY) || '[]')); }
  catch (e) { selected = new Set(); }
  const persist = () => sessionStorage.setItem(KEY, JSON.stringify([...selected]));

  function refresh() {
    boxes.forEach((b) => {
      b.checked = selected.has(b.value);
      const tr = b.closest('tr');
      if (tr) tr.classList.toggle('selected', b.checked);
    });
    if (selCount) selCount.textContent = selected.size;
    if (bulkBtn) bulkBtn.disabled = selected.size === 0;
    if (selClear) selClear.disabled = selected.size === 0;
    if (groupBtn) groupBtn.disabled = selected.size < 2;
    if (selPage) selPage.checked = boxes.length > 0 && boxes.every((b) => b.checked);
  }

  boxes.forEach((b) => b.addEventListener('change', () => {
    if (b.checked) selected.add(b.value); else selected.delete(b.value);
    persist();
    refresh();
  }));
  on(selPage, 'change', () => {
    boxes.forEach((b) => { if (selPage.checked) selected.add(b.value); else selected.delete(b.value); });
    persist();
    refresh();
  });
  on(selClear, 'click', () => { selected.clear(); persist(); refresh(); });

  on(bulkBtn, 'click', () => {
    if (!selected.size || !bulkDlg) return;
    const f = document.createElement('form');
    f.method = 'post';
    f.action = 'bulk.php';
    f.target = 'bulkFrame';
    const i = document.createElement('input');
    i.type = 'hidden';
    i.name = 'ids';
    i.value = [...selected].join(',');
    f.appendChild(i);
    document.body.appendChild(f);
    bulkDlg.showModal();
    f.submit();
    f.remove();
  });

  /* ---------- Sterne ---------- */
  function paintStars(td, value) {
    td.dataset.rating = String(value);
    td.querySelectorAll('.star').forEach((s) => s.classList.toggle('on', Number(s.dataset.v) <= value));
  }

  /* ---------- Tag-Schnellmenü (nur Editoren) ---------- */
  function filterUrl(cat, id) {
    const p = new URLSearchParams(window.location.search);
    p.set(cat, String(id));
    p.set('page', '1');
    return '?' + p.toString();
  }

  const currentIds = () => new Set([...ctx.cell.querySelectorAll('.tag')].map((a) => a.dataset.id));

  function renderMenu() {
    const q = menuInput.value.trim();
    const ql = q.toLowerCase();
    const cur = currentIds();
    menuList.innerHTML = '';
    TAGS[ctx.cat]
      .filter((t) => q === '' || t.name.toLowerCase().includes(ql))
      .forEach((t) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.dataset.id = String(t.id);
        const isOn = cur.has(String(t.id));
        b.className = isOn ? 'on' : '';
        b.textContent = (isOn ? '✓ ' : '\u2003') + t.name;
        menuList.appendChild(b);
      });
    if (q !== '' && !TAGS[ctx.cat].some((t) => t.name === q)) {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'newopt';
      b.dataset.new = q;
      b.textContent = '＋ „' + q + '“ neu anlegen';
      menuList.appendChild(b);
    }
  }

  function addChip(tag) {
    const a = document.createElement('a');
    a.className = 'tag ' + ctx.cat;
    a.dataset.id = String(tag.id);
    a.href = filterUrl(ctx.cat, tag.id);
    a.title = 'Nach diesem Tag filtern';
    a.textContent = tag.name;
    ctx.cell.insertBefore(a, ctx.cell.querySelector('.addtag'));
  }

  function removeChip(id) {
    ctx.cell.querySelectorAll('.tag').forEach((a) => { if (a.dataset.id === String(id)) a.remove(); });
  }

  async function toggleTag(tagId) {
    const isOn = !currentIds().has(String(tagId));
    try {
      const res = await api({ action: 'toggle_tag', id: Number(ctx.track), category: ctx.cat, tag_id: Number(tagId), on: isOn });
      if (isOn) addChip(res.tag); else removeChip(tagId);
      renderMenu();
    } catch (e) { showToast('Fehler: ' + e.message); }
  }

  async function createTag(name) {
    try {
      const res = await api({ action: 'toggle_tag', id: Number(ctx.track), category: ctx.cat, name, on: true });
      if (!TAGS[ctx.cat].some((t) => t.id === res.tag.id)) {
        TAGS[ctx.cat].push({ id: res.tag.id, name: res.tag.name });
        TAGS[ctx.cat].sort((a, b) => a.name.localeCompare(b.name, 'de'));
      }
      if (!currentIds().has(String(res.tag.id))) addChip(res.tag);
      menuInput.value = '';
      renderMenu();
    } catch (e) { showToast('Fehler: ' + e.message); }
  }

  function openMenu(btn) {
    const cell = btn.closest('.tagcell');
    ctx = { cell, cat: cell.dataset.cat, track: cell.dataset.track };
    const r = btn.getBoundingClientRect();
    menu.hidden = false;
    menu.style.left = Math.min(r.left + window.scrollX, window.scrollX + document.documentElement.clientWidth - 260) + 'px';
    menu.style.top = (r.bottom + window.scrollY + 4) + 'px';
    menuInput.value = '';
    renderMenu();
    menuInput.focus();
  }

  function closeMenu() { if (menu) menu.hidden = true; ctx = null; }

  if (menu && menuInput && menuList) {
    menuInput.addEventListener('input', renderMenu);
    menuInput.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') { closeMenu(); return; }
      if (e.key !== 'Enter') return;
      e.preventDefault();
      const q = menuInput.value.trim();
      if (!q) return;
      const exact = TAGS[ctx.cat].find((t) => t.name === q);
      if (exact) {
        if (!currentIds().has(String(exact.id))) toggleTag(exact.id);
      } else {
        createTag(q);
      }
    });
    menuList.addEventListener('click', (e) => {
      const b = e.target.closest('button');
      if (!b) return;
      if (b.dataset.new) createTag(b.dataset.new); else toggleTag(b.dataset.id);
    });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !menu.hidden) closeMenu(); });
  }

  /* ---------- Globale Klicks ---------- */
  document.addEventListener('click', async (e) => {
    const add = e.target.closest('.addtag');
    if (add && menu) {
      e.preventDefault();
      if (!menu.hidden && ctx && ctx.cell === add.closest('.tagcell')) closeMenu(); else openMenu(add);
      return;
    }
    if (menu && !menu.hidden && !e.target.closest('#tagMenu')) closeMenu();

	
	const fav = e.target.closest('.fav-btn');
	if (fav) {
	  try {
	    const res = await api({ action: 'toggle_favorite', id: Number(fav.dataset.id) });
	    fav.textContent = res.favorite ? '♥' : '♡';
	    fav.classList.toggle('on', res.favorite);
	    fav.setAttribute('aria-pressed', res.favorite ? 'true' : 'false');
	  } catch (err) {
	    showToast('Favorite not saved: ' + err.message);
	  }
	  return;
	}
	
    const star = e.target.closest('.star');
    if (star) {
      const td = star.closest('.stars');
      const cur = Number(td.dataset.rating) || 0;
      const v = Number(star.dataset.v);
      const next = (v === cur) ? 0 : v;
      paintStars(td, next);
      try {
        await api({ action: 'set_rating', id: Number(td.dataset.track), value: next });
      } catch (err) {
        paintStars(td, cur);
        showToast('Rating nicht gespeichert: ' + err.message);
      }
      return;
    }

    const ungroup = e.target.closest('.btn-ungroup');
    if (ungroup) {
      e.preventDefault();
      const n = ungroup.dataset.children;
      if (!confirm('Gruppierung auflösen? ' + n + ' untergeordnete Titel werden wieder einzeln angezeigt.')) return;
      ungroup.disabled = true;
      try {
        await api({ id: Number(ungroup.dataset.id) }, 'ungroup.php');
        window.location.reload();
      } catch (err) {
        ungroup.disabled = false;
        showToast('Gruppe nicht aufgelöst: ' + err.message);
      }
      return;
    }

    const edit = e.target.closest('.edit-btn');
    if (edit && editDlg && editFrame) {
      e.preventDefault();
      editFrame.src = edit.getAttribute('href') + '&embed=1';
      editDlg.showModal();
    }
  });

  /* ---------- Dialoge (nur Editoren) ---------- */
  window.addEventListener('message', (e) => {
    if (e.origin !== window.location.origin) return;
    if (e.data === 'edit-saved' && editDlg) { editDlg.close(); window.location.reload(); }
    else if (e.data === 'edit-cancel' && editDlg) { editDlg.close(); }
    else if (e.data === 'bulk-saved' && bulkDlg) { selected.clear(); persist(); bulkDlg.close(); window.location.reload(); }
    else if (e.data === 'bulk-cancel' && bulkDlg) { bulkDlg.close(); }
  });

  [editDlg, bulkDlg].filter(Boolean).forEach((d) => {
    d.addEventListener('close', () => {
      const fr = d.querySelector('iframe');
      if (fr) fr.src = 'about:blank';
    });
    d.addEventListener('click', (e) => { if (e.target === d) d.close(); });
  });

  /* ---------- Gruppieren (nur Editoren) ---------- */
  const groupDlg = $('groupDialog');
  const groupList = $('groupList');
  const groupMsg = $('groupMsg');
  const groupOk = $('groupOk');

  if (groupBtn && groupDlg && groupList && groupMsg && groupOk) {
    groupBtn.addEventListener('click', async () => {
      groupMsg.textContent = '';
      groupList.textContent = 'Lade …';
      groupOk.disabled = true;
      groupDlg.showModal();
      try {
        const res = await api({ action: 'group_info', ids: [...selected].map(Number) });
        groupList.innerHTML = '';
        const withChildren = res.tracks.filter((t) => t.child_count > 0);
        res.tracks.forEach((t) => {
          const label = document.createElement('label');
          const radio = document.createElement('input');
          radio.type = 'radio';
          radio.name = 'mainTrack';
          radio.value = String(t.id);
          if (withChildren.length === 1 && withChildren[0].id === t.id) radio.checked = true;
          const title = document.createElement('span');
          title.className = 'gtitle';
          title.textContent = t.title;
          const folder = document.createElement('span');
          folder.className = 'muted';
          folder.textContent = t.folder || '(Hauptordner)';
          label.append(radio, title, folder);
          if (t.child_count > 0) {
            const b = document.createElement('span');
            b.className = 'gbadge warn';
            b.textContent = 'Haupttitel von ' + t.child_count;
            label.appendChild(b);
          }
          if (t.parentId !== null) {
            const b = document.createElement('span');
            b.className = 'gbadge';
            b.textContent = 'untergeordnet';
            label.appendChild(b);
          }
          groupList.appendChild(label);
        });
        groupOk.disabled = !groupList.querySelector('input:checked');
      } catch (e) {
        groupList.textContent = '';
        groupMsg.textContent = e.message;
      }
    });

    groupList.addEventListener('change', () => { groupOk.disabled = !groupList.querySelector('input:checked'); });
    on($('groupCancel'), 'click', () => groupDlg.close());

    groupOk.addEventListener('click', async () => {
      const picked = groupList.querySelector('input:checked');
      if (!picked) return;
      groupMsg.textContent = '';
      groupOk.disabled = true;
      try {
        await api({ action: 'group_apply', ids: [...selected].map(Number), main_id: Number(picked.value) });
        selected.clear();
        persist();
        groupDlg.close();
        window.location.reload();
      } catch (e) {
        groupMsg.textContent = e.message;
        groupOk.disabled = false;
      }
    });
  }
  
  /* ---------- Filter dialogs (composer / album / folders) ---------- */
  const filterDlg = $('filterDialog');
  const filterList = $('filterList');
  const filterSearch = $('filterSearch');
  const filterTitle = $('filterTitle');
  const filterForm = $('filterForm');
  const FILTER_API = 'api/index_filter_api.php';
  const FILTER_TITLES = { composer: 'Composers', album: 'Albums', folder: 'Folders' };
  let filterKind = '';
  let filterData = null;

  function applyFilter(kind, value) {
    const field = filterForm.elements[kind];
    if (!field) return;
    field.value = value;
    filterDlg.close();
    filterForm.submit();
  }

  function pickButton(kind, value, text) {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'fpick';
    b.dataset.kind = kind;
    b.dataset.value = value;
    b.textContent = text;
    return b;
  }

  function buildNode(node, q) {
    const kids = node.children.map((c) => buildNode(c, q)).filter(Boolean);
    const match = q === '' || node.path.toLowerCase().includes(q);
    if (!match && kids.length === 0) return null;

    const wrap = document.createElement('div');
    wrap.className = 'fnode';
    const row = document.createElement('div');
    row.className = 'frow';
    const caret = document.createElement('button');
    caret.type = 'button';
    caret.className = 'fcaret';
    caret.disabled = kids.length === 0;
    caret.textContent = kids.length ? (q ? '▾' : '▸') : '';
    row.append(caret, pickButton('folder', node.path, node.name + ' (' + node.count + ')'));
    wrap.appendChild(row);

    if (kids.length) {
      const box = document.createElement('div');
      box.className = 'fchildren';
      box.hidden = !q;
      kids.forEach((k) => box.appendChild(k));
      wrap.appendChild(box);
      caret.addEventListener('click', () => {
        box.hidden = !box.hidden;
        caret.textContent = box.hidden ? '▸' : '▾';
      });
    }
    return wrap;
  }

  function renderFilter() {
    const q = filterSearch.value.trim().toLowerCase();
    filterList.textContent = '';
    if (!filterData) return;

    filterList.appendChild(pickButton(filterKind, '', '(all)'));
    let count = 0;
    if (filterKind === 'folder') {
      filterData.tree.forEach((n) => {
        const el = buildNode(n, q);
        if (el) { filterList.appendChild(el); count++; }
      });
    } else {
      filterData.items
        .filter((it) => q === '' || it.value.toLowerCase().includes(q))
        .forEach((it) => {
          filterList.appendChild(pickButton(filterKind, it.value, it.value + ' (' + it.count + ')'));
          count++;
        });
    }
    if (count === 0) {
      const p = document.createElement('p');
      p.className = 'muted';
      p.textContent = 'No entries.';
      filterList.appendChild(p);
    }
  }

  async function openFilter(kind) {
    filterKind = kind;
    filterData = null;
    filterTitle.textContent = FILTER_TITLES[kind] || kind;
    filterSearch.value = '';
    filterList.textContent = 'Loading …';
    filterDlg.showModal();
    try {
      const res = await fetch(FILTER_API + '?kind=' + encodeURIComponent(kind), { credentials: 'same-origin' });
      const json = await res.json();
      if (!res.ok || json.error) throw new Error(json.error || ('HTTP ' + res.status));
      filterData = json;
      renderFilter();
      filterSearch.focus();
    } catch (err) {
      filterList.textContent = 'Loading failed: ' + err.message;
    }
  }

  if (filterDlg && filterList && filterSearch && filterForm) {
    document.addEventListener('click', (e) => {
      const btn = e.target.closest('.filter-btn');
      if (btn) { e.preventDefault(); openFilter(btn.dataset.kind); }
    });
    filterSearch.addEventListener('input', renderFilter);
    filterList.addEventListener('click', (e) => {
      const b = e.target.closest('.fpick');
      if (b) applyFilter(b.dataset.kind, b.dataset.value);
    });
    on($('filterClose'), 'click', () => filterDlg.close());
    filterDlg.addEventListener('click', (e) => { if (e.target === filterDlg) filterDlg.close(); });
  }

  refresh();
})();


//Folder checkboxes in the grouped view
(function () {
  let bulk = false;

  const rowBoxes = (folder) => Array.from(document.querySelectorAll('tr[data-folder]'))
    .filter((tr) => tr.dataset.folder === folder)
    .map((tr) => tr.querySelector('.rowsel'))
    .filter(Boolean);

  function syncGroups() {
    document.querySelectorAll('.groupsel').forEach((g) => {
      const boxes = rowBoxes(g.dataset.folder);
      const n = boxes.filter((b) => b.checked).length;
      g.checked = boxes.length > 0 && n === boxes.length;
      g.indeterminate = n > 0 && n < boxes.length;
    });
  }

  document.addEventListener('change', (e) => {
    const t = e.target;
    if (bulk) return;
    if (t.classList.contains('groupsel')) {
      const state = t.checked;
      bulk = true;
      try {
        rowBoxes(t.dataset.folder).forEach((b) => {
          if (b.checked !== state) {
            b.checked = state;
            b.dispatchEvent(new Event('change', { bubbles: true }));
          }
        });
      } finally {
        bulk = false;
      }
    }
    syncGroups();
  });

  setTimeout(syncGroups, 0);
})();

