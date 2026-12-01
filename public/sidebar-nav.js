(function () {
  var key = 'metalrubber-sidebar-collapsed';
  var nav = document.querySelector('.sheet-nav');
  var toggle = document.querySelector('.nav-toggle');
  if (!nav || !toggle) return;

  function apply(collapsed) {
    document.body.classList.toggle('sidebar-collapsed', collapsed);
    toggle.setAttribute('aria-expanded', String(!collapsed));
    toggle.setAttribute('aria-label', collapsed ? 'Mostrar barra lateral' : 'Ocultar barra lateral');
    toggle.setAttribute('title', collapsed ? 'Mostrar barra lateral' : 'Ocultar barra lateral');
    toggle.textContent = collapsed ? '›' : '‹';
  }

  try {
    apply(localStorage.getItem(key) === 'true');
  } catch (error) {
    apply(false);
  }

  toggle.addEventListener('click', function () {
    var collapsed = !document.body.classList.contains('sidebar-collapsed');
    apply(collapsed);
    try {
      localStorage.setItem(key, String(collapsed));
    } catch (error) {
      // The control still works for this page if storage is unavailable.
    }
  });
})();
