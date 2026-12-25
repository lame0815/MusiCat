(() => {
  'use strict';

  // Forms with data-confirm ask for confirmation before they are submitted
  document.addEventListener('submit', (e) => {
    const form = e.target.closest('form.js-confirm');
    if (form && !confirm(form.dataset.confirm || 'Are you sure?')) {
      e.preventDefault();
    }
  });
})();