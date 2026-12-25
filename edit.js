(() => {
  'use strict';

  const cfg = JSON.parse(document.getElementById('edit-config').textContent);
  const TAGS = cfg.tags;

  const $ = (id) => document.getElementById(id);
  const toast = $('toast');
  const menu = $('tagMenu');
  const menuInput = $('tagMenuInput');
  const menuList = $('tagMenuList');
  let toastTimer;
  let ctx = null;
  let changed = false;

  /* ---------- Helpers ---------- */
  function showToast(msg) {
    if (!toast) { alert(msg); return; }
    toast.textContent = msg;
    toast.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toast.classList.remove('show'), 4000);
  }

  async function api(payload) {
    const res = await fetch('group_items_api.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ ...payload, csrf: cfg.csrf }),
    });
    if (res.status === 401) {
      window.location.href = 'login.php?next=' + encodeURIComponent(window.location.pathname + window.location.search);
    }
    const json = await res.json().catch(() => ({ error: 'Invalid server response' }));
    if (!res.ok || json.error) {
      throw new Error(json.error || ('HTTP ' + res.status));
    }
    return json;
  }

  /* ---------- Dialog communication ---------- */
  const cancel = $('cancel');
  if (cancel) {
    cancel.addEventListener('click', () => {
      // Tags are saved live: tell the parent page to reload if something changed
      window.parent.postMessage(changed ? 'edit-saved' : 'edit-cancel', window.location.origin);
    });
  }
  if (cfg.savedEmbed) {
    window.parent.postMessage('edit-saved', window.location.origin);
  }

  /* ---------- Tag menu ---------- */
  if (!menu || !menuInput || !menuList) return;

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
      b.textContent = '＋ "' + q + '" create new';
      menuList.appendChild(b);
    }
  }

  function addChip(tag) {
    const s = document.createElement('span');
    s.className = 'tag ' + ctx.cat;
    s.dataset.id = String(tag.id);
    s.textContent = tag.name;
    ctx.cell.insertBefore(s, ctx.cell.querySelector('.addtag'));
  }

  function removeChip(id) {
    ctx.cell.querySelectorAll('.tag').forEach((a) => { if (a.dataset.id === String(id)) a.remove(); });
  }

  async function toggleTag(tagId) {
    const isOn = !currentIds().has(String(tagId));
    try {
      const res = await api({ action: 'toggle_tag', id: Number(ctx.track), category: ctx.cat, tag_id: Number(tagId), on: isOn });
      if (isOn) addChip(res.tag); else removeChip(tagId);
      changed = true;
      renderMenu();
    } catch (e) { showToast('Error: ' + e.message); }
  }

  async function createTag(name) {
    try {
      const res = await api({ action: 'toggle_tag', id: Number(ctx.track), category: ctx.cat, name, on: true });
      if (!TAGS[ctx.cat].some((t) => t.id === res.tag.id)) {
        TAGS[ctx.cat].push({ id: res.tag.id, name: res.tag.name });
        TAGS[ctx.cat].sort((a, b) => a.name.localeCompare(b.name));
      }
      if (!currentIds().has(String(res.tag.id))) addChip(res.tag);
      changed = true;
      menuInput.value = '';
      renderMenu();
    } catch (e) { showToast('Error: ' + e.message); }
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

  function closeMenu() { menu.hidden = true; ctx = null; }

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

  document.addEventListener('click', (e) => {
    const add = e.target.closest('.addtag');
    if (add) {
      e.preventDefault();
      if (!menu.hidden && ctx && ctx.cell === add.closest('.tagcell')) closeMenu(); else openMenu(add);
      return;
    }
    if (!menu.hidden && !e.target.closest('#tagMenu')) closeMenu();
  });
})();