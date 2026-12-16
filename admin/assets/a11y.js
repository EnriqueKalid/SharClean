/* ==========================================================================
   Sharclean Admin — accesibilidad de formularios (cargado desde _nav.php)

   Muchas pantallas usan el patrón  <label>Nombre</label><input name="…">
   sin for/id, así que el lector de pantalla anuncia campos sin nombre y tocar
   la etiqueta no enfoca el campo. Aquí se asocia cada <label> sin "for" con el
   campo que le sigue (hermano directo, o el único campo dentro del hermano,
   p. ej. .pass-wrap), generando un id único cuando hace falta — funciona
   también en filas repetidas (nómina, incidencias) donde un id fijo chocaría.

   Formularios nuevos: preferir <label for="x"> + id="x" en el HTML; esto es la
   red de seguridad, no el patrón a seguir.
   ========================================================================== */
(function () {
  'use strict';

  var CONTROL = 'input:not([type=hidden]), select, textarea';
  var seq = 0;

  function controlFor(label) {
    var sib = label.nextElementSibling;
    if (!sib) return null;
    if (sib.matches(CONTROL)) return sib;
    var inner = sib.querySelectorAll(CONTROL);
    return inner.length === 1 ? inner[0] : null;
  }

  function link(root) {
    var labels = (root || document).querySelectorAll('label:not([for])');
    for (var i = 0; i < labels.length; i++) {
      var label = labels[i];
      if (label.querySelector(CONTROL)) continue;          // ya envuelve su campo
      var ctl = controlFor(label);
      if (!ctl) continue;                                    // etiqueta de algo que no es campo
      if (!ctl.id) ctl.id = 'campo-' + (++seq);
      label.htmlFor = ctl.id;
    }
  }

  /* Multiselección propia (.msel en Vacantes): operable con teclado y con nombre */
  function enhanceMsel() {
    var ctrls = document.querySelectorAll('.msel-control');
    for (var i = 0; i < ctrls.length; i++) {
      var c = ctrls[i], msel = c.parentElement;
      c.setAttribute('role', 'button');
      c.setAttribute('aria-haspopup', 'true');
      c.setAttribute('aria-expanded', msel.classList.contains('open') ? 'true' : 'false');
      var lbl = msel.previousElementSibling;
      if (lbl && lbl.tagName === 'LABEL') {
        if (!lbl.id) lbl.id = 'etq-' + (++seq);
        c.setAttribute('aria-labelledby', lbl.id + ' ' + (c.id || (c.id = 'msel-' + (++seq))));
      }
      c.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); this.click(); }
        if (e.key === 'Escape' && this.parentElement.classList.contains('open')) this.click();
      });
      new MutationObserver(function (m) {
        var el = m[0].target;
        el.querySelector('.msel-control').setAttribute('aria-expanded', el.classList.contains('open') ? 'true' : 'false');
      }).observe(msel, { attributes: true, attributeFilter: ['class'] });
    }
  }

  /* Menús de acciones (<details class="menu">): solo uno abierto; se cierran al elegir,
     al hacer clic fuera o con Esc (el foco regresa al botón) */
  function menus() {
    var abiertos = function () { return document.querySelectorAll('details.menu[open]'); };
    document.addEventListener('click', function (e) {
      abiertos().forEach(function (d) {
        var dentro = d.contains(e.target);
        if (!dentro || e.target.closest('.menu-list > a, .menu-list > button')) d.open = false;
      });
    });
    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape') return;
      abiertos().forEach(function (d) { d.open = false; d.querySelector('summary').focus(); });
    });
    document.querySelectorAll('details.menu').forEach(function (d) {
      d.addEventListener('toggle', function () {
        if (!d.open) return;
        abiertos().forEach(function (o) { if (o !== d) o.open = false; });
      });
    });
  }

  function init() { link(document); enhanceMsel(); menus(); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();

  window.adminA11yLink = link;   // para contenido que se inserte después (modales armados con JS)
})();
