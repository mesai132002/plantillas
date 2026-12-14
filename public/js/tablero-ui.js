/*
 * Interfaz (2026-12-07), sin dependencias. Lo carga layouts/app.blade.php al final (defer).
 *  1. Menú del teléfono: ☰ (#ui-menu-boton) abre #ui-menu; el velo (#ui-velo), Esc o elegir un enlace lo cierran.
 *  2. Aviso flotante: window.uiAviso('texto'). Cualquier enlace o botón con data-aviso="texto" lo enseña en vez de navegar
 *     (módulos y acciones en preparación). Un <select> con data-aviso-cambio="texto" lo enseña al cambiar.
 * Sin onclick en el HTML (deja la puerta abierta a una Content-Security-Policy estricta).
 */
(function () {
    'use strict';

    var menu = document.getElementById('ui-menu');
    var velo = document.getElementById('ui-velo');
    var boton = document.getElementById('ui-menu-boton');

    function menuAbierto(abrir) {
        if (!menu || !boton) return;
        menu.classList.toggle('abierto', abrir);
        if (velo) velo.hidden = !abrir;
        boton.setAttribute('aria-expanded', abrir ? 'true' : 'false');
        boton.setAttribute('aria-label', abrir ? 'Cerrar menú' : 'Abrir menú');
        if (abrir) {
            var primero = menu.querySelector('a');
            if (primero) primero.focus();
        }
    }

    if (boton) boton.addEventListener('click', function () { menuAbierto(!menu.classList.contains('abierto')); });
    if (velo) velo.addEventListener('click', function () { menuAbierto(false); boton.focus(); });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && menu && menu.classList.contains('abierto')) { menuAbierto(false); boton.focus(); }
    });

    var reloj;
    window.uiAviso = function (texto) {
        var caja = document.getElementById('ui-aviso');
        if (!caja) return;
        caja.textContent = texto;
        caja.classList.add('visible');
        clearTimeout(reloj);
        reloj = setTimeout(function () { caja.classList.remove('visible'); }, 2600);
    };

    document.addEventListener('click', function (e) {
        var el = e.target.closest('[data-aviso]');
        if (el) {
            e.preventDefault();
            window.uiAviso(el.getAttribute('data-aviso'));
            menuAbierto(false);
            return;
        }
        // Enlace real del menú en el teléfono: cierra el menú al navegar
        if (e.target.closest('#ui-menu a')) menuAbierto(false);
    });

    document.addEventListener('change', function (e) {
        var sel = e.target.closest('[data-aviso-cambio]');
        if (sel) window.uiAviso(sel.getAttribute('data-aviso-cambio'));
    });
})();
