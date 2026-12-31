(function () {
  document.addEventListener('play', function (e) {
    const current = e.target;
    if (!(current instanceof HTMLAudioElement)) return;
    document.querySelectorAll('audio').forEach(function (a) {
      if (a !== current && !a.paused) a.pause();
    });
  }, true);
})();