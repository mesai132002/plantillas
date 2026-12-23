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
 *  9. [data-imprimir] (2026-12-18): imprime la página (contraseña temporal).
 * 10. form[data-por-partes] (2026-12-21): sube un archivo grande en pedazos de 1 MB (el Excel de RH; PHP deja subir 2 MB).
 * 11. form[data-por-pasos] (2026-12-22): carga algo largo por partes, una petición corta por parte, con su avance.
 * 12. input[data-filtra="#tabla"] (2026-12-22): esconde los renglones de esa tabla o lista que no tienen lo escrito (sin importar acentos ni mayúsculas).
 * 13. details[data-desplegable] (2026-12-22, x-ui.desplegable): uno abierto a la vez; Esc o tocar fuera lo cierra.
 * 14. form[data-limite="bytes"] (2026-12-22): avisa si el archivo pesa de más, antes de enviarlo; [data-pasar-a="id"] lo pasa a otro formulario.
 * 15. button[data-submenu="id"] (2026-12-23): abre o cierra el submenú de una sección del menú lateral.
 * 16. [data-marca-todas="#lista"] (2026-12-23): marca o quita lo que se ve de una lista de casillas (Horarios: varias áreas).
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
    // 8. Horarios (2026-12-16): «¿A quién aplica?» enseña solo los campos de esa opción (sin JavaScript se ven todos). 2026-12-23: un
    //    formulario puede tener varios grupos [data-elige] (permisos: qué y a quién), con valores que no se repitan entre ellos.
    function camposElegidos(form) {
        var elegidos = Array.prototype.map.call(form.querySelectorAll('[data-elige] input:checked'), function (i) { return i.value; });
        form.querySelectorAll('[data-solo-si]').forEach(function (bloque) {
            bloque.hidden = !bloque.getAttribute('data-solo-si').split(' ').some(function (v) { return elegidos.indexOf(v) !== -1; });
        });
    }
    document.querySelectorAll('[data-elige]').forEach(function (grupo) {
        var form = grupo.closest('form');
        if (!form) return;
        camposElegidos(form);
        grupo.addEventListener('change', function () { camposElegidos(form); });
    });
    // 9. (2026-12-18, A7b) Un botón con data-imprimir abre el diálogo de imprimir (la contraseña temporal).
    document.querySelectorAll('[data-imprimir]').forEach(function (b) {
        b.addEventListener('click', function () { window.print(); });
    });

    // 10. (2026-12-21, A8b) Subir un archivo grande en pedazos: form[data-por-partes="URL de los pedazos"]. PHP deja subir 2 MB y el
    //     Excel de RH pesa ~18 MB: se manda en pedazos de 1 MB (POST a la URL, cuerpo crudo, cabeceras X-Subida, X-Parte, X-Partes,
    //     X-Nombre y el token CSRF del mismo formulario; Web\ImportacionRhController@partes). Al llegar el último, el formulario se envía
    //     con name="subida" y sin el archivo. [data-por-partes-estado] dice cómo va. Sin JavaScript se envía normal (archivos chicos).
    var PEDAZO = 1024 * 1024;
    function idSubida() {
        var bytes = new Uint8Array(16);
        window.crypto.getRandomValues(bytes);
        return Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    }
    document.querySelectorAll('form[data-por-partes]').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            var entrada = form.querySelector('input[type=file]');
            if (!entrada || !entrada.files.length || !window.fetch || !window.crypto) return;
            e.preventDefault();
            var archivo = entrada.files[0];
            var partes = Math.max(1, Math.ceil(archivo.size / PEDAZO));
            var id = idSubida();
            var url = form.getAttribute('data-por-partes');
            var token = (form.querySelector('input[name=_token]') || {}).value || '';
            var estado = form.querySelector('[data-por-partes-estado]');
            var boton = form.querySelector('button[type=submit]');
            function decir(texto, error) {
                if (!estado) return;
                estado.hidden = false;
                estado.textContent = texto;
                estado.classList.toggle('ui-mensaje-error', !!error);
            }
            function enviar(i) {
                decir('Subiendo el archivo… ' + Math.round(i * 100 / partes) + ' %');
                fetch(url, {
                    method: 'POST', credentials: 'same-origin', body: archivo.slice(i * PEDAZO, (i + 1) * PEDAZO),
                    headers: {
                        'X-CSRF-TOKEN': token, 'X-Subida': id, 'X-Parte': String(i), 'X-Partes': String(partes),
                        'X-Nombre': encodeURIComponent(archivo.name), 'Content-Type': 'application/octet-stream', 'Accept': 'application/json'
                    }
                }).then(function (r) {
                    var json = (r.headers.get('Content-Type') || '').indexOf('json') !== -1;
                    if (!json) throw new Error(r.status === 419 ? 'La sesión venció: recarga la página y vuelve a elegir el archivo.' : 'No se pudo subir el archivo (error ' + r.status + ').');
                    return r.json();
                }).then(function (d) {
                    if (!d.ok) throw new Error(d.error || 'No se pudo subir el archivo.');
                    if (i + 1 < partes) { enviar(i + 1); return; }
                    decir('Archivo subido. Revisándolo… puede tardar un minuto; no cierres la página.');
                    form.querySelector('input[name=subida]').value = id;
                    entrada.disabled = true;   // ya está en el servidor: no se manda otra vez
                    form.submit();
                }).catch(function (err) {
                    decir(err.message, true);
                    if (boton) boton.disabled = false;
                });
            }
            if (boton) boton.disabled = true;
            enviar(0);
        });
    });

    // 11. (2026-12-22) Cargar por partes: form[data-por-pasos] (data-por-pasos-que: qué se cuenta; si no, «capturas»). Repite el mismo POST (Accept: application/json; Web\ImportacionRhController
    //     @asistenciasAplicar) hasta que responde listo: true y entonces abre su «url». Cada petición carga una parte, así ninguna tarda.
    //     409 = la anterior sigue trabajando: espera. Si se corta (red, servidor), reintenta; repetir no duplica nada. Se escucha en
    //     document para que la confirmación (parte 5) vaya primero. Sin JavaScript, el formulario se envía normal.
    var REINTENTOS = 6;
    function cargarPorPasos(form) {
        var avance = form.querySelector('[data-por-pasos-avance]');
        var estado = form.querySelector('[data-por-pasos-estado]');
        var barra = form.querySelector('progress');
        var boton = form.querySelector('button[type=submit]');
        var que = form.getAttribute('data-por-pasos-que') || 'capturas';
        var fallas = 0;
        var numero = function (n) { return Number(n).toLocaleString('es-MX'); };
        function decir(texto) { if (estado) estado.textContent = texto; }
        function salir(e) { e.preventDefault(); e.returnValue = ''; }
        function parar(texto) {
            window.removeEventListener('beforeunload', salir);
            decir(texto);
            if (boton) { boton.disabled = false; boton.textContent = 'Seguir'; }
            form.removeAttribute('data-confirmar');   // ya se confirmó: seguir no vuelve a preguntar
        }
        function otraVez(segundos) { setTimeout(paso, segundos * 1000); }
        function paso() {
            fetch(form.action, {
                method: 'POST', credentials: 'same-origin', body: new FormData(form), headers: { 'Accept': 'application/json' }
            }).then(function (r) {
                if (r.status === 401 || r.status === 419) { parar('Tu sesión terminó. Vuelve a entrar y abre esta página: sigue donde iba.'); return null; }
                if (r.status === 403) { parar('Tu cuenta no puede hacer esto.'); return null; }
                if (r.status === 409) { otraVez(3); return null; }
                if (r.status >= 500) throw new Error('error ' + r.status);
                return r.json();
            }).then(function (d) {
                if (!d) return;
                if (!d.ok) { parar(d.error || 'La carga se detuvo.'); return; }
                fallas = 0;
                if (barra) { barra.max = d.total; barra.value = d.capturas; }
                if (d.listo) {
                    window.removeEventListener('beforeunload', salir);
                    decir('Listo: ' + numero(d.capturas) + ' ' + que + '.');
                    window.location.assign(d.url);
                    return;
                }
                decir('Van ' + numero(d.capturas) + ' de ' + numero(d.total) + ' ' + que + ' ('
                    + Math.floor(d.capturas * 100 / Math.max(1, d.total)) + ' %). Deja esta página abierta.');
                paso();
            }).catch(function () {
                fallas++;
                if (fallas > REINTENTOS) { parar('La carga se detuvo: no hay conexión con el servidor. Lo que ya se hizo está guardado; presiona «Seguir».'); return; }
                decir('Se perdió la conexión; reintentando (' + fallas + ' de ' + REINTENTOS + ')…');
                otraVez(Math.min(20, 2 * fallas));
            });
        }
        if (avance) avance.hidden = false;
        if (boton) boton.disabled = true;
        decir('Trabajando… no cierres esta página.');
        window.addEventListener('beforeunload', salir);
        paso();
    }
    document.addEventListener('submit', function (e) {
        var form = e.target.closest('form[data-por-pasos]');
        if (!form || e.defaultPrevented || !window.fetch) return;
        e.preventDefault();
        cargarPorPasos(form);
    });

    // 12. (2026-12-22) Filtrar una tabla o lista ya pintada (~80 áreas: cuentas/formulario, cierre del día). Enter no envía el formulario. Lo marcado nunca se
    //     esconde: así no se guarda algo que no se ve.
    function sinAcentos(t) { return t.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
    document.querySelectorAll('input[data-filtra]').forEach(function (entrada) {
        var filas = document.querySelectorAll(entrada.getAttribute('data-filtra') + ' tbody tr, ' + entrada.getAttribute('data-filtra') + ' > li');
        entrada.addEventListener('input', function () {
            var q = sinAcentos(entrada.value.trim());
            filas.forEach(function (f) { f.hidden = q !== '' && !f.querySelector('input:checked') && sinAcentos(f.textContent).indexOf(q) === -1; });
        });
        entrada.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
    });

    // 13. (2026-12-22) Desplegables. Al enviar un formulario de adentro se recuerda cuál estaba abierto (solo en esta pestaña): al volver
    //     sale abierto otra vez, para cerrar varias áreas seguidas sin volver a buscarlo.
    var desplegables = Array.prototype.slice.call(document.querySelectorAll('details[data-desplegable]'));
    var RECORDAR = 'ui-desplegable';
    function memoria(hacer) { try { return hacer(window.sessionStorage); } catch (e) { return null; } }
    desplegables.forEach(function (d) {
        d.addEventListener('toggle', function () {
            if (!d.open) return;
            desplegables.forEach(function (otro) { if (otro !== d) otro.open = false; });
            var panel = d.querySelector('.ui-desplegable-panel');   // que quepa en lo que queda de pantalla debajo del botón
            panel.style.maxHeight = telefono.matches ? '' : Math.max(220, window.innerHeight - panel.getBoundingClientRect().top - 14) + 'px';
        });
    });
    if (desplegables.length) {
        var abierto = memoria(function (m) { var id = m.getItem(RECORDAR); m.removeItem(RECORDAR); return id; });
        desplegables.forEach(function (d) { if (d.id === abierto) d.open = true; });
        document.addEventListener('submit', function (e) {
            var d = e.target.closest('details[data-desplegable]');
            if (d && !e.defaultPrevented) memoria(function (m) { m.setItem(RECORDAR, d.id); });
        });
        document.addEventListener('click', function (e) {
            if (telefono.matches) return;   // en el teléfono se abren en su lugar, no encima
            desplegables.forEach(function (d) { if (d.open && !d.contains(e.target)) d.open = false; });
        });
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            desplegables.forEach(function (d) {
                if (!d.open) return;
                d.open = false;
                d.querySelector('summary').focus();
            });
        });
    }

    // 15. (2026-12-23) Submenú de una sección del menú lateral
    document.querySelectorAll('button[data-submenu]').forEach(function (b) {
        b.addEventListener('click', function () {
            var abierta = b.parentNode.classList.toggle('abierta');
            b.setAttribute('aria-expanded', abierta ? 'true' : 'false');
        });
    });

    // 16. (2026-12-23) Marcar o quitar todas las casillas que se ven de una lista (lo filtrado con data-filtra no se toca)
    document.querySelectorAll('[data-marca-todas]').forEach(function (b) {
        b.addEventListener('click', function () {
            var casillas = Array.prototype.filter.call(document.querySelectorAll(b.getAttribute('data-marca-todas') + ' input[type=checkbox]'),
                function (c) { return !c.closest('[hidden]'); });
            var todas = casillas.every(function (c) { return c.checked; });
            casillas.forEach(function (c) { c.checked = !todas; });
        });
    });

    // 14. (2026-12-22) Archivo demasiado pesado para subirse de una vez (asistencia/importar, «Subir una lista»). Se avisa al elegirlo y no se
    //     envía; un botón [data-pasar-a] pone ese mismo archivo en el campo del Excel de RH (que lo sube en pedazos, parte 10) y lo envía.
    document.querySelectorAll('form[data-limite]').forEach(function (form) {
        var limite = Number(form.getAttribute('data-limite'));
        var entrada = form.querySelector('input[type=file]');
        var aviso = form.querySelector('[data-limite-aviso]');
        function pasado() {
            var f = entrada.files[0];
            var si = !!f && limite > 0 && f.size > limite;
            aviso.hidden = !si;
            if (si) aviso.querySelector('[data-limite-peso]').textContent = (f.size / 1048576).toFixed(1) + ' MB';
            return si;
        }
        entrada.addEventListener('change', pasado);
        form.addEventListener('submit', function (e) { if (pasado()) e.preventDefault(); });
        form.querySelectorAll('[data-pasar-a]').forEach(function (boton) {
            boton.addEventListener('click', function () {
                var destino = document.getElementById(boton.getAttribute('data-pasar-a'));
                if (!destino || !entrada.files.length) return;
                destino.files = entrada.files;
                destino.dispatchEvent(new Event('change', { bubbles: true }));
                destino.form.scrollIntoView({ block: 'center' });
                destino.form.requestSubmit();
            });
        });
    });
})();
