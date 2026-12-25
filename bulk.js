(() => {
  'use strict';

  const cfg = JSON.parse(document.getElementById('bulk-config').textContent);

  if (cfg.done) {
    window.parent.postMessage('bulk-saved', window.location.origin);
    return;
  }

  const $ = (id) => document.getElementById(id);
  const TAGS = cfg.tags;
  const holder = $('tagInputs');
  const menu = $('tagMenu');
  const menuInput = $('tagMenuInput');
  const menuList = $('tagMenuList');

  $('cancel').addEventListener('click', () => {
    window.parent.postMessage('bulk-cancel', window.location.origin);
  });

  if (!menu || !holder) return;

  // Staged changes: state[cat] = Map(tagId -> 'add' | 'remove'), fresh[cat] = new tag names
  const state = {};
  const fresh = {};
  Object.keys(TAGS).forEach((c) => { state[c] = new Map(); fresh[c] = []; });
  let ctx = null;

  const nameOf = (cat, id) => (TAGS[cat].find((t) => t.id === id) || {}).name || '';

  function chip(cell, btn, cat, mode, text, key) {
    const s = document.createElement('span');
    s.className = 'tag ' + cat + ' ' + mode;
    s.dataset.key = key;
    s.textContent = (mode === 'add' ? '+ ' : '− ') + text;
    cell.insertBefore(s, btn);
  }

  function sync() {
    holder.innerHTML = '';
    Object.keys(TAGS).forEach((cat) => {
      const cell = document.querySelector('.tagcell[data-cat="' + cat + '"]');
      const btn = cell.querySelector('.addtag');
      cell.querySelectorAll('.tag').forEach((e) => e.remove());

      state[cat].forEach((mode, id) => {
        chip(cell, btn, cat, mode, nameOf(cat, id), 'id:' + id);
        const inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = mode + '[' + cat + '][]';
        inp.value = String(id);
        holder.appendChild(inp);
      });
      fresh[cat].forEach((n) => chip(cell, btn, cat, 'add', n, 'new:' + n));
      if (fresh[cat].length) {
        const inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = 'new_tags[' + cat + ']';
        inp.value = fresh[cat].join(',');
        holder.appendChild(inp);
      }
    });
  }

  function renderMenu() {
    const q = menuInput.value.trim();
    const ql = q.toLowerCase();
    menuList.innerHTML = '';
    TAGS[ctx.cat]
      .filter((t) => q === '' || t.name.toLowerCase().includes(ql))
      .forEach((t) => {
        const mode = state[ctx.cat].get(t.id);
        const b = document.createElement('button');
        b.type = 'button';
        b.dataset.id = String(t.id);
        b.className = mode ? 'on' : '';
        b.textContent = (mode === 'add' ? '+ ' : mode === 'remove' ? '− ' : '\u2003') + t.name;
        menuList.appendChild(b);
      });
    const exists = TAGS[ctx.cat].some((t) => t.name === q) || fresh[ctx.cat].includes(q);
    if (q !== '' && !exists) {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'newopt';
      b.dataset.new = q;
      b.textContent = '＋ "' + q + '" create new';
      menuList.appendChild(b);
    }
  }

  function cycle(id) {
    const m = state[ctx.cat];
    const cur = m.get(id);
    if (!cur) m.set(id, 'add');
    else if (cur === 'add') m.set(id, 'remove');
    else m.delete(id);
    sync();
    renderMenu();
  }

  function createTag(raw) {
    const name = raw.replace(/,/g, ' ').trim().slice(0, 100);
    if (!name) return;
    const known = TAGS[ctx.cat].find((t) => t.name === name);
    if (known) {
      state[ctx.cat].set(known.id, 'add');
    } else if (!fresh[ctx.cat].includes(name)) {
      fresh[ctx.cat].push(name);
    }
    menuInput.value = '';
    sync();
    renderMenu();
  }

  function openMenu(btn) {
    const cell = btn.closest('.tagcell');
    ctx = { cell, cat: cell.dataset.cat };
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
    createTag(menuInput.value);
  });
  menuList.addEventListener('click', (e) => {
    const b = e.target.closest('button');
    if (!b) return;
    if (b.dataset.new) createTag(b.dataset.new); else cycle(Number(b.dataset.id));
  });

  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !menu.hidden) closeMenu(); });

  document.addEventListener('click', (e) => {
    const add = e.target.closest('.addtag');
    if (add) {
      e.preventDefault();
      if (!menu.hidden && ctx && ctx.cell === add.closest('.tagcell')) closeMenu(); else openMenu(add);
      return;
    }
    const chipEl = e.target.closest('.tagcell .tag');
    if (chipEl) {
      const cat = chipEl.closest('.tagcell').dataset.cat;
      const key = chipEl.dataset.key;
      if (key.startsWith('id:')) state[cat].delete(Number(key.slice(3)));
      else fresh[cat] = fresh[cat].filter((n) => n !== key.slice(4));
      sync();
      if (ctx) renderMenu();
      return;
    }
    if (!menu.hidden && !e.target.closest('#tagMenu')) closeMenu();
  });
})();