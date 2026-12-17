/*
 * Interfaz (2026-12-07), sin dependencias. Lo carga layouts/app.blade.php al final (defer).
 *  1. Menú del teléfono: ☰ (#ui-menu-boton) abre #ui-menu; el velo (#ui-velo), Esc o elegir un enlace lo cierran.
 *  2. Aviso flotante: window.uiAviso('texto'). Cualquier enlace o botón con data-aviso="texto" lo enseña en vez de navegar
 *     (módulos y acciones en preparación). Un <select> con data-aviso-cambio="texto" lo enseña al cambiar.
 *  3. (2026-12-15, asistencia) data-centrar-foco: centra la columna del día en foco (th[data-foco]) al abrir, en escritorio y tableta.
 *  4. details[data-abierto-escritorio]: abierto en escritorio, cerrado en el teléfono (≤720 px) al cargar.
 *  5. form[data-confirmar="pregunta"]: pide confirmación antes de enviar (validar el día, quitar un registro).
 *  6. [data-selector-codigo] + [data-solo-codigo="R"]: lo que solo aplica a un código se enseña cuando ese código está elegido.
 *     Puede ser una lista separada por espacios (data-solo-codigo="A C R", 2026-12-16: las horas de llegada y salida).
 *  8. [data-elige] + [data-solo-si="area area_tipo"] (2026-12-16, horarios): enseña solo los campos de la opción elegida.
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

    var telefono = window.matchMedia('(max-width: 720px)');

    // 3. Centrar el día en foco (la persona queda fija a la izquierda: se centra en lo que queda visible)
    document.querySelectorAll('[data-centrar-foco]').forEach(function (caja) {
        if (telefono.matches) return;
        var dia = caja.querySelector('th[data-foco]');
        var persona = caja.querySelector('thead .ui-cuadricula-persona');
        if (!dia) return;
        var fija = persona ? persona.offsetWidth : 0;
        caja.scrollLeft = Math.max(0, dia.offsetLeft - fija - (caja.clientWidth - fija - dia.offsetWidth) / 2);
    });

    // 4. Plegables: cerrados en el teléfono
    if (telefono.matches) {
        document.querySelectorAll('details[data-abierto-escritorio]').forEach(function (d) { d.removeAttribute('open'); });
    }

    // 5. Confirmar antes de enviar
    document.addEventListener('submit', function (e) {
        var form = e.target.closest('form[data-confirmar]');
        if (form && !window.confirm(form.getAttribute('data-confirmar'))) e.preventDefault();
    });

    // 6. Campos que solo aplican a un código (hora y minutos de retardo para «R»)
    function camposDeCodigo(form) {
        var elegido = form.querySelector('[data-selector-codigo] input:checked');
        form.querySelectorAll('[data-solo-codigo]').forEach(function (bloque) {
            bloque.hidden = !elegido || bloque.getAttribute('data-solo-codigo').split(' ').indexOf(elegido.value) === -1;
        });
    }
    document.querySelectorAll('[data-selector-codigo]').forEach(function (sel) {
        var form = sel.closest('form');
        if (!form) return;
        camposDeCodigo(form);
        sel.addEventListener('change', function () { camposDeCodigo(form); });
    });

    // 7. Subir archivo (asistencia/importar, A3d): enseñar el nombre del archivo elegido y marcar la caja al arrastrar encima
    document.querySelectorAll('input[type=file][data-archivo]').forEach(function (entrada) {
        var caja = entrada.closest('label');
        var nombre = caja && caja.querySelector('[data-archivo-nombre]');
        entrada.addEventListener('change', function () {
            if (nombre && entrada.files.length) nombre.textContent = entrada.files[0].name;
        });
        ['dragenter', 'dragover'].forEach(function (ev) {
            entrada.addEventListener(ev, function () { caja.classList.add('ui-archivo-encima'); });
        });
        ['dragleave', 'drop'].forEach(function (ev) {
            entrada.addEventListener(ev, function () { caja.classList.remove('ui-archivo-encima'); });
        });
    });
    // 8. Horarios (2026-12-16): «¿A quién aplica?» enseña solo los campos de esa opción (sin JavaScript se ven todos)
    function camposElegidos(form) {
        var elegido = form.querySelector('[data-elige] input:checked');
        form.querySelectorAll('[data-solo-si]').forEach(function (bloque) {
            bloque.hidden = !elegido || bloque.getAttribute('data-solo-si').split(' ').indexOf(elegido.value) === -1;
        });
    }
    document.querySelectorAll('[data-elige]').forEach(function (grupo) {
        var form = grupo.closest('form');
        if (!form) return;
        camposElegidos(form);
        grupo.addEventListener('change', function () { camposElegidos(form); });
    });
})();
