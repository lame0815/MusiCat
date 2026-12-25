(() => {
  'use strict';

  const cfg = JSON.parse(document.getElementById('view-config').textContent);
  const $ = (id) => document.getElementById(id);
  const toast = $('toast');
  const editDlg = $('editDialog');
  const editFrame = $('editFrame');
  let toastTimer;

  /* ---------- Hilfen ---------- */
  function showToast(msg) {
    toast.textContent = msg;
    toast.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toast.classList.remove('show'), 4000);
  }

  async function api(payload) {
    const res = await fetch('api.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ ...payload, csrf: cfg.csrf }),
    });
    const json = await res.json().catch(() => ({ error: 'Ung�ltige Antwort vom Server' }));
    if (!res.ok || json.error) throw new Error(json.error || ('HTTP ' + res.status));
    return json;
  }

  async function copyText(text) {
    try {
      await navigator.clipboard.writeText(text);
      return true;
    } catch (e) {
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      let ok = false;
      try { ok = document.execCommand('copy'); } catch (err) { /* ignorieren */ }
      ta.remove();
      return ok;
    }
  }

  function paintStars(el, value) {
    el.dataset.rating = String(value);
    el.querySelectorAll('.star').forEach((s) => s.classList.toggle('on', Number(s.dataset.v) <= value));
  }

  /* ---------- Player ---------- */
  const audio = $('audio');
  const player = document.querySelector('.player');

  if (audio) {
    const playBtn = $('playBtn');
    const seek = $('seek');
    const tCur = $('tCur');
    const tDur = $('tDur');
    let seeking = false;

    const fmt = (s) => {
      if (!isFinite(s)) return '0:00';
      s = Math.round(s);
      return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
    };
    const duration = () => (isFinite(audio.duration) && audio.duration > 0)
      ? audio.duration : (cfg.durationSec || 0);

    tDur.textContent = fmt(duration());

    playBtn.addEventListener('click', () => {
      if (audio.paused) {
        audio.play().catch((err) => showToast('Playing not possible: ' + err.message));
      } else {
        audio.pause();
      }
    });
    audio.addEventListener('play', () => playBtn.classList.add('playing'));
    audio.addEventListener('pause', () => playBtn.classList.remove('playing'));
    audio.addEventListener('loadedmetadata', () => { tDur.textContent = fmt(duration()); });
    audio.addEventListener('timeupdate', () => {
      const d = duration();
      tCur.textContent = fmt(audio.currentTime);
      if (d > 0 && !seeking) seek.value = String(Math.round(audio.currentTime / d * 1000));
    });
    seek.addEventListener('input', () => {
      seeking = true;
      const d = duration();
      if (d > 0) tCur.textContent = fmt(seek.value / 1000 * d);
    });
    seek.addEventListener('change', () => {
      const d = duration();
      if (d > 0) audio.currentTime = seek.value / 1000 * d;
      seeking = false;
    });
    audio.addEventListener('ended', () => {
      playBtn.classList.remove('playing');
      const nextUrl = player.dataset.nextUrl;
      if (nextUrl) window.location.href = nextUrl;
    });

    if (new URLSearchParams(window.location.search).get('autoplay') === '1') {
      audio.play().catch(() => showToast('Autostart blocked by browser. Please press Play.'));
    }
  }

  // Immer nur ein Player gleichzeitig
  document.addEventListener('play', (e) => {
    document.querySelectorAll('audio').forEach((a) => { if (a !== e.target) a.pause(); });
  }, true);

  /* ---------- Zur�ck zur Liste (Filter bleiben erhalten) ---------- */
  const back = $('backLink');
  if (back) {
    back.addEventListener('click', (e) => {
      try {
        const r = new URL(document.referrer);
        if (r.origin === window.location.origin && r.pathname.endsWith('/index.php') && history.length > 1) {
          e.preventDefault();
          history.back();
        }
      } catch (err) { /* kein Referrer */ }
    });
  }

  /* ---------- Klicks ---------- */
  document.addEventListener('click', async (e) => {
    const star = e.target.closest('.star');
    if (star) {
      const box = star.closest('.stars');
      const prev = Number(box.dataset.rating) || 0;
      const v = Number(star.dataset.v);
      const next = (v === prev) ? 0 : v;
      paintStars(box, next);
      try {
        await api({ action: 'set_rating', id: Number(box.dataset.track), value: next });
      } catch (err) {
        paintStars(box, prev);
        showToast('Rating nicht gespeichert: ' + err.message);
      }
      return;
    }

    const edit = e.target.closest('.edit-btn');
    if (edit) {
      e.preventDefault();
      editFrame.src = 'edit.php?id=' + encodeURIComponent(edit.dataset.id) + '&embed=1';
      editDlg.showModal();
      return;
    }

    /*const folder = e.target.closest('.folder-link');
    if (folder && (folder.getAttribute('href') || '').toLowerCase().startsWith('file:')) {
      e.preventDefault();
      const path = folder.dataset.path || '';
      const ok = await copyText(path);
      showToast(ok ? 'Pfad kopiert � im Explorer in die Adresszeile einf�gen: ' + path
                   : 'Kopieren nicht m�glich. Pfad: ' + path);
      return;
    }*/

    const row = e.target.closest('tr[data-href]');
    if (row && !e.target.closest('a, button, audio, input, select, .stars, .tag')) {
      window.location.href = row.dataset.href;
    }
  });
  
  /* ---------- Filter dialog (composer / album / folders) ---------- */
  /*const filterDlg = $('filterDialog');
  const filterList = $('filterList');
  const filterSearch = $('filterSearch');
  const filterTitle = $('filterTitle');
  const FILTER_TITLES = { composer: 'Composers', album: 'Albums', folder: 'Folders' };
  let filterKind = '';
  let filterData = null;

  function applyFilter(type, value) {
    filterDlg.close();
    window.location.href = 'view.php?id=' + encodeURIComponent(cfg.id)
      + '&ft=' + encodeURIComponent(type) + '&fv=' + encodeURIComponent(value) + '&jump=1';
  }

  function pickButton(type, value, text) {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'fpick';
    b.dataset.type = type;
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
    if (count === 0) filterList.textContent = 'No entries.';
  }

  async function openFilter(kind) {
    filterKind = kind;
    filterData = null;
    filterTitle.textContent = FILTER_TITLES[kind] || kind;
    filterSearch.value = '';
    filterList.textContent = 'Loading …';
    filterDlg.showModal();
    try {
      const res = await fetch(cfg.filterApi + '?kind=' + encodeURIComponent(kind), { credentials: 'same-origin' });
      const json = await res.json();
      if (!res.ok || json.error) throw new Error(json.error || ('HTTP ' + res.status));
      filterData = json;
      renderFilter();
      filterSearch.focus();
    } catch (err) {
      filterList.textContent = 'Loading failed: ' + err.message;
    }
  }

  document.addEventListener('click', (e) => {
    const btn = e.target.closest('.filter-btn');
    if (btn) { e.preventDefault(); openFilter(btn.dataset.kind); }
  });
  filterSearch.addEventListener('input', renderFilter);
  filterList.addEventListener('click', (e) => {
    const b = e.target.closest('.fpick');
    if (b) applyFilter(b.dataset.type, b.dataset.value);
  });
  $('filterClose').addEventListener('click', () => filterDlg.close());
  filterDlg.addEventListener('click', (e) => { if (e.target === filterDlg) filterDlg.close(); });

  /* ---------- Bearbeiten-Dialog ---------- */
  window.addEventListener('message', (e) => {
    if (e.origin !== window.location.origin) return;
    if (e.data === 'edit-saved') { editDlg.close(); window.location.reload(); }
    else if (e.data === 'edit-cancel') { editDlg.close(); }
  });
  editDlg.addEventListener('close', () => { editFrame.src = 'about:blank'; });
  editDlg.addEventListener('click', (e) => { if (e.target === editDlg) editDlg.close(); });
})();