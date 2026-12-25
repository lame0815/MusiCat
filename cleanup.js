(() => {
  'use strict';

  const form = document.getElementById('delForm');
  if (!form) return;

  const boxes = [...document.querySelectorAll('.sel')];
  const all = document.getElementById('all');
  const btn = document.getElementById('delBtn');
  const cnt = document.getElementById('cnt');
  const perPage = document.getElementById('pp');

  function refresh() {
    const n = boxes.filter((b) => b.checked).length;
    cnt.textContent = String(n);
    btn.disabled = n === 0;
    all.checked = boxes.length > 0 && n === boxes.length;
    boxes.forEach((b) => b.closest('tr').classList.toggle('selected', b.checked));
  }

  boxes.forEach((b) => b.addEventListener('change', refresh));
  all.addEventListener('change', () => {
    boxes.forEach((b) => { b.checked = all.checked; });
    refresh();
  });

  form.addEventListener('submit', (e) => {
    const n = boxes.filter((b) => b.checked).length;
    if (!confirm(n + ' entries will be permanently deleted from the database. Tags and notes will be lost.')) {
      e.preventDefault();
    }
  });

  if (perPage) {
    perPage.addEventListener('change', () => perPage.form.submit());
  }

  refresh();
})();