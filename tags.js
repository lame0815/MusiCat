(() => {
  'use strict';

  const cfg = JSON.parse(document.getElementById('tags-config').textContent);
  const ALL = cfg.all;
  const $ = (id) => document.getElementById(id);
  const renameDlg = $('renameDialog');
  const mergeDlg = $('mergeDialog');
  const deleteDlg = $('deleteDialog');

  const tracks = (n) => (n === 0 ? 'no tracks' : (n === 1 ? '1 track' : n + ' tracks'));

  document.addEventListener('click', (e) => {
    const rn = e.target.closest('.js-rename');
    if (rn) {
      $('renameId').value = rn.dataset.id;
      const input = $('renameName');
      input.value = rn.dataset.name;
      $('renameInfo').textContent = 'Category: ' + rn.dataset.cat;
      renameDlg.showModal();
      input.focus();
      input.select();
      return;
    }

    const mg = e.target.closest('.js-merge');
    if (mg) {
      const sel = $('mergeTarget');
      const submit = $('mergeSubmit');
      const hint = $('mergeHint');
      $('mergeId').value = mg.dataset.id;
      sel.innerHTML = '';
      const options = (ALL[mg.dataset.catkey] || []).filter((t) => String(t.id) !== mg.dataset.id);
      options.forEach((t) => {
        const o = document.createElement('option');
        o.value = String(t.id);
        o.textContent = t.name + ' (' + t.cnt + ')';
        sel.appendChild(o);
      });
      const n = Number(mg.dataset.count);
      $('mergeText').textContent =
        'The tag “' + mg.dataset.name + '” (' + mg.dataset.cat + ', assigned to ' + tracks(n) +
        ') will be moved into the selected tag and then deleted.';
      if (options.length === 0) {
        submit.disabled = true;
        hint.textContent = 'There is no other tag in this category to merge with.';
      } else {
        submit.disabled = false;
        hint.textContent = 'Tracks that already have both tags keep the target tag only once. This cannot be undone.';
      }
      mergeDlg.showModal();
      return;
    }

    const del = e.target.closest('.js-delete');
    if (del) {
      const n = Number(del.dataset.count);
      $('deleteId').value = del.dataset.id;
      $('deleteText').textContent =
        'The tag “' + del.dataset.name + '” (' + del.dataset.cat + ') is assigned to ' + tracks(n) + '. ' +
        'Deleting it removes all assignments to this tag. This cannot be undone.';
      deleteDlg.showModal();
      return;
    }

    if (e.target.closest('.js-close')) {
      e.target.closest('dialog').close();
      return;
    }
    if (e.target instanceof HTMLDialogElement) {
      e.target.close();
    }
  });
})();