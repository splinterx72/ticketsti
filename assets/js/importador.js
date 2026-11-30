/* Selector de registros desde Excel/CSV (listado → Seleccionados → destino). Sin librerías. */
(function () {
    'use strict';

    var CAMPOS_CONTRATO = [
        ['serie', 'Serie', true], ['ficha', 'Ficha del usuario', false], ['tipo', 'Tipo', false],
        ['marca', 'Marca', false], ['modelo', 'Modelo', false], ['ubicacion', 'Ubicación', false]
    ];

    function el(tag, cls, txt) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (txt !== undefined) { n.textContent = txt; }
        return n;
    }
    function opcion(valor, texto) { var o = el('option', '', texto); o.value = valor; return o; }
    function sinAcentos(v) { return String(v || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
    function limpio(v) { return String(v || '').replace(/[\t\r\n]+/g, ' ').trim(); }

    document.querySelectorAll('[data-importador]').forEach(function (raiz) {
        var q = function (s) { return raiz.querySelector(s); };
        var modo = raiz.getAttribute('data-modo');
        var datos = null;               // {columnas, filas, sugeridas, hojas}
        var seleccion = [];             // índices de fila elegidos (en orden)
        var mapa = {};                  // contrato: campo → índice de columna
        var claveCol = 0, claveTipo = 'serie';
        var ver = [];                   // columnas visibles además de la clave

        function error(msg) { q('[data-imp-error]').textContent = msg || ''; }

        function leer() {
            var input = q('[data-imp-archivo]');
            if (!input.files.length) { error('Elige un archivo.'); return; }
            error('');
            var fd = new FormData();
            fd.append('_csrf', raiz.getAttribute('data-csrf'));
            fd.append('archivo', input.files[0]);
            fd.append('hoja', q('[data-imp-hoja]').value || '0');
            q('[data-imp-leer]').disabled = true;
            fetch(raiz.getAttribute('data-url'), { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json().catch(function () { return { error: 'Respuesta inválida del servidor (' + r.status + ').' }; }); })
                .then(function (d) {
                    q('[data-imp-leer]').disabled = false;
                    if (d.error) { error(d.error); return; }
                    datos = d; seleccion = [];
                    pintarHojas(); configurar(); pintarListado(); pintarSeleccion();
                    q('[data-imp-panel]').classList.remove('d-none');
                    if (d.truncado) { error('El archivo trae ' + d.total + ' filas; se muestran las primeras ' + d.filas.length + '.'); }
                })
                .catch(function () { q('[data-imp-leer]').disabled = false; error('No se pudo leer el archivo.'); });
        }

        function pintarHojas() {
            var sel = q('[data-imp-hoja]');
            sel.textContent = '';
            (datos.hojas || []).forEach(function (h, i) { var o = opcion(String(i), h); if (i === datos.hoja) { o.selected = true; } sel.appendChild(o); });
            sel.classList.toggle('d-none', (datos.hojas || []).length < 2);
        }

        function selectorColumna(etq, valor, permitirVacio, alCambiar) {
            var col = el('div', 'col-sm-4');
            col.appendChild(el('label', 'form-label small mb-1', etq));
            var s = el('select', 'form-select form-select-sm');
            if (permitirVacio) { s.appendChild(opcion('', '— No viene —')); }
            datos.columnas.forEach(function (c, i) { s.appendChild(opcion(String(i), c)); });
            s.value = valor === null || valor === undefined ? '' : String(valor);
            s.addEventListener('change', function () {
                alCambiar(s.value === '' ? null : parseInt(s.value, 10));
                var k = columnaClave();
                if (ver.indexOf(k) !== -1) { ver.splice(ver.indexOf(k), 1); }
                pintarVer(); pintarListado(); pintarSeleccion();
            });
            col.appendChild(s);
            return col;
        }

        function configurar() {
            var cont = q('[data-imp-config]');
            cont.textContent = '';
            var sug = datos.sugeridas || {};
            if (modo === 'contrato') {
                mapa = {};
                CAMPOS_CONTRATO.forEach(function (c) {
                    var inicial = sug[c[0]] !== undefined ? sug[c[0]] : null;
                    if (inicial === null) {
                        datos.columnas.forEach(function (n, i) { if (inicial === null && sinAcentos(n).indexOf(c[0]) !== -1) { inicial = i; } });
                    }
                    if (c[2] && inicial === null) { inicial = 0; }
                    mapa[c[0]] = inicial;
                    cont.appendChild(selectorColumna(c[1], inicial, !c[2], function (v) { mapa[c[0]] = v; }));
                });
            } else {
                claveTipo = sug.serie !== null && sug.serie !== undefined ? 'serie' : (sug.ficha !== null && sug.ficha !== undefined ? 'ficha' : 'serie');
                claveCol = sug[claveTipo] !== null && sug[claveTipo] !== undefined ? sug[claveTipo] : 0;
                cont.appendChild(selectorColumna('Columna a usar', claveCol, false, function (v) { claveCol = v; }));
                var col = el('div', 'col-sm-8');
                col.appendChild(el('span', 'form-label small mb-1 d-block', 'Esa columna trae'));
                var nombre = 'imp_tipo_' + Math.random().toString(36).slice(2, 9);
                ['serie', 'ficha'].forEach(function (t) {
                    var w = el('div', 'form-check form-check-inline');
                    var r = el('input', 'form-check-input'); r.type = 'radio'; r.name = nombre; r.value = t; r.id = nombre + '_' + t;
                    r.checked = claveTipo === t;
                    r.addEventListener('change', function () { claveTipo = t; pintarSeleccion(); });
                    var l = el('label', 'form-check-label', t === 'serie' ? 'Series de equipos' : 'Fichas de usuarios (todos sus equipos)');
                    l.htmlFor = r.id;
                    w.appendChild(r); w.appendChild(l); col.appendChild(w);
                });
                cont.appendChild(col);
            }
            var fc = q('[data-imp-filtro-col]');
            fc.textContent = ''; fc.appendChild(opcion('', 'Sin filtro'));
            datos.columnas.forEach(function (c, i) { fc.appendChild(opcion(String(i), c)); });
            if (sug.servicio !== null && sug.servicio !== undefined) { fc.value = String(sug.servicio); }
            valoresFiltro();
            verPorOmision();
        }

        // Columnas visibles por omisión: ficha, la que sigue a la ficha (suele ser el nombre
        // del usuario), modelo y fecha; el usuario las cambia con los botones.
        function verPorOmision() {
            var k = columnaClave(), sug = datos.sugeridas || {}, cand = [];
            var buscar = function (txt) {
                var r = null;
                datos.columnas.forEach(function (c, i) { if (r === null && sinAcentos(c).indexOf(txt) !== -1) { r = i; } });
                return r;
            };
            if (sug.ficha !== null && sug.ficha !== undefined) {
                cand.push(sug.ficha);
                if (sug.ficha + 1 < datos.columnas.length) { cand.push(sug.ficha + 1); }
            }
            cand.push(buscar('modelo'), buscar('fecha'));
            ver = [];
            cand.forEach(function (c) { if (c !== null && c !== k && ver.indexOf(c) === -1 && ver.length < 4) { ver.push(c); } });
            datos.columnas.forEach(function (c, i) { if (ver.length < 3 && i !== k && ver.indexOf(i) === -1) { ver.push(i); } });
            pintarVer();
        }

        function pintarVer() {
            var cont = q('[data-imp-ver]'), k = columnaClave(), grupo = 'impver' + Math.random().toString(36).slice(2, 8);
            cont.textContent = '';
            datos.columnas.forEach(function (c, i) {
                if (i === k) { return; }
                var id = grupo + '_' + i;
                var cb = el('input', 'btn-check'); cb.type = 'checkbox'; cb.id = id; cb.checked = ver.indexOf(i) !== -1; cb.autocomplete = 'off';
                cb.addEventListener('change', function () {
                    if (cb.checked) { ver.push(i); } else { ver.splice(ver.indexOf(i), 1); }
                    ver.sort(function (a, b) { return a - b; });
                    pintarListado(); pintarSeleccion();
                });
                var l = el('label', 'btn btn-sm btn-outline-primary', c); l.htmlFor = id;
                cont.appendChild(cb); cont.appendChild(l);
            });
        }

        function valoresFiltro() {
            var fc = q('[data-imp-filtro-col]'), fv = q('[data-imp-filtro-val]');
            fv.textContent = ''; fv.appendChild(opcion('', 'Todos'));
            fv.disabled = fc.value === '';
            if (fc.value === '') { return; }
            var i = parseInt(fc.value, 10), vistos = {};
            datos.filas.forEach(function (f) { var v = limpio(f[i]); if (v !== '') { vistos[v] = (vistos[v] || 0) + 1; } });
            Object.keys(vistos).sort().forEach(function (v) { fv.appendChild(opcion(v, v + ' (' + vistos[v] + ')')); });
        }

        function columnaClave() { return modo === 'contrato' ? mapa.serie : claveCol; }

        function visibles() {
            var fc = q('[data-imp-filtro-col]').value, fv = q('[data-imp-filtro-val]').value;
            var texto = q('[data-imp-buscar]').value.trim().toLowerCase();
            var k = columnaClave();
            var out = [];
            datos.filas.forEach(function (f, i) {
                if (k === null || limpio(f[k]) === '') { return; }
                if (fc !== '' && fv !== '' && limpio(f[parseInt(fc, 10)]) !== fv) { return; }
                if (texto !== '' && f.join(' ').toLowerCase().indexOf(texto) === -1) { return; }
                out.push(i);
            });
            return out;
        }

        function columnasVista() {
            var k = columnaClave();
            return [k].concat(ver.filter(function (i) { return i !== k; }));
        }

        function pintarListado() {
            var cols = columnasVista(), thead = q('[data-imp-thead]'), tbody = q('[data-imp-tbody]');
            thead.textContent = ''; tbody.textContent = '';
            var tr = el('tr'); tr.appendChild(el('th', '', ''));
            cols.forEach(function (c) { tr.appendChild(el('th', '', datos.columnas[c])); });
            thead.appendChild(tr);
            var vis = visibles();
            vis.slice(0, 1500).forEach(function (i) {
                var f = datos.filas[i], fila = el('tr');
                var td = el('td'); var cb = el('input', 'form-check-input'); cb.type = 'checkbox'; cb.value = String(i);
                cb.disabled = seleccion.indexOf(i) !== -1;
                td.appendChild(cb); fila.appendChild(td);
                cols.forEach(function (c, j) { fila.appendChild(el('td', j === 0 ? 'font-monospace fw-semibold' : '', limpio(f[c]))); });
                if (cb.disabled) { fila.classList.add('text-body-secondary'); }
                tbody.appendChild(fila);
            });
            var k = columnaClave(), vacias = datos.filas.filter(function (f) { return k === null || limpio(f[k]) === ''; }).length;
            var fc = q('[data-imp-filtro-col]'), fv = q('[data-imp-filtro-val]');
            q('[data-imp-conteo]').textContent = vis.length + ' de ' + datos.filas.length + ' filas'
                + (fc.value !== '' && fv.value !== '' ? ' · filtro: ' + datos.columnas[parseInt(fc.value, 10)] + ' = ' + fv.value : '')
                + (vacias ? ' · ' + vacias + ' sin ' + datos.columnas[k] : '')
                + (vis.length > 1500 ? ' (se muestran 1500)' : '');
            q('[data-imp-todos]').checked = false;
        }

        function etiqueta(i) {
            var f = datos.filas[i], k = columnaClave(), otras = [];
            columnasVista().slice(1, 4).forEach(function (c) { if (limpio(f[c])) { otras.push(limpio(f[c])); } });
            return limpio(f[k]) + (otras.length ? ' · ' + otras.join(' · ') : '');
        }

        function pintarSeleccion() {
            var ul = q('[data-imp-sel]');
            ul.textContent = '';
            seleccion.forEach(function (i) {
                var li = el('li', 'list-group-item d-flex justify-content-between align-items-center gap-2 py-1');
                li.appendChild(el('span', 'text-truncate', etiqueta(i)));
                var b = el('button', 'btn btn-sm btn-link text-danger p-0', 'Quitar'); b.type = 'button';
                b.addEventListener('click', function () { seleccion.splice(seleccion.indexOf(i), 1); pintarSeleccion(); pintarListado(); });
                li.appendChild(b); ul.appendChild(li);
            });
            q('[data-imp-nsel]').textContent = String(seleccion.length);
            q('[data-imp-ok]').textContent = '';
            sincronizar();
        }

        function agregar() {
            var k = columnaClave(), ya = {};
            seleccion.forEach(function (i) { ya[limpio(datos.filas[i][k]).toUpperCase()] = true; });
            q('[data-imp-tbody]').querySelectorAll('input[type=checkbox]:checked:not(:disabled)').forEach(function (cb) {
                var i = parseInt(cb.value, 10), v = limpio(datos.filas[i][k]).toUpperCase();
                if (!ya[v]) { ya[v] = true; seleccion.push(i); }
            });
            pintarSeleccion(); pintarListado();
        }

        function anexar(id, lineas) {
            var t = document.getElementById(id);
            if (!t) { return 0; }
            var actuales = t.value.split(/\r?\n/).map(function (s) { return s.trim(); }).filter(Boolean);
            var claves = {};
            actuales.forEach(function (s) { claves[s.split('\t')[0].toUpperCase()] = true; });
            var nuevas = lineas.filter(function (s) { var c = s.split('\t')[0].toUpperCase(); if (claves[c]) { return false; } claves[c] = true; return true; });
            t.value = actuales.concat(nuevas).join('\n');
            t.dispatchEvent(new Event('input', { bubbles: true }));
            return nuevas.length;
        }

        // Modo tarea: lo seleccionado se guarda solo en los campos ocultos (valor⇥datos del archivo).
        function sincronizar() {
            var campos = raiz.querySelectorAll('[data-imp-sync]');
            if (!campos.length || modo !== 'clave' || !datos) { return; }
            var cols = columnasVista().slice(1);
            var lineas = seleccion.map(function (i) {
                var f = datos.filas[i];
                var extra = cols.map(function (c) { return limpio(f[c]) ? datos.columnas[c] + ': ' + limpio(f[c]) : ''; }).filter(Boolean).join(' · ');
                return limpio(f[claveCol]).toUpperCase() + '\t' + extra;
            });
            campos.forEach(function (t) { t.value = t.getAttribute('data-imp-sync') === claveTipo ? lineas.join('\n') : ''; });
            var previos = raiz.querySelector('[data-imp-previos]');
            if (previos) { previos.classList.add('d-none'); }
        }

        function usar() {
            if (!seleccion.length) { q('[data-imp-ok]').textContent = 'No hay seleccionados.'; return; }
            var n;
            if (modo === 'contrato') {
                var lineas = seleccion.map(function (i) {
                    var f = datos.filas[i];
                    return CAMPOS_CONTRATO.map(function (c) { return mapa[c[0]] === null ? '' : limpio(f[mapa[c[0]]]); }).join('\t');
                });
                n = anexar(raiz.getAttribute('data-destino-lineas'), lineas);
            } else {
                var valores = seleccion.map(function (i) { return limpio(datos.filas[i][claveCol]).toUpperCase(); });
                n = anexar(raiz.getAttribute('data-destino-' + claveTipo), valores);
            }
            q('[data-imp-ok]').textContent = n + ' agregados a la lista' + (seleccion.length - n > 0 ? ' (' + (seleccion.length - n) + ' ya estaban)' : '') + '.';
        }

        q('[data-imp-leer]').addEventListener('click', leer);
        // Al elegir (o cambiar) el archivo se lee de inmediato, empezando por la primera hoja.
        q('[data-imp-archivo]').addEventListener('change', function () { q('[data-imp-hoja]').value = ''; q('[data-imp-hoja]').textContent = ''; leer(); });
        q('[data-imp-hoja]').addEventListener('change', leer);
        q('[data-imp-filtro-col]').addEventListener('change', function () { valoresFiltro(); pintarListado(); });
        q('[data-imp-quitar-filtro]').addEventListener('click', function () {
            q('[data-imp-filtro-col]').value = ''; q('[data-imp-buscar]').value = ''; valoresFiltro(); pintarListado();
        });
        q('[data-imp-filtro-val]').addEventListener('change', pintarListado);
        q('[data-imp-buscar]').addEventListener('input', pintarListado);
        q('[data-imp-todos]').addEventListener('change', function (ev) {
            q('[data-imp-tbody]').querySelectorAll('input[type=checkbox]:not(:disabled)').forEach(function (cb) { cb.checked = ev.target.checked; });
        });
        q('[data-imp-agregar]').addEventListener('click', agregar);
        q('[data-imp-vaciar]').addEventListener('click', function () { seleccion = []; pintarSeleccion(); pintarListado(); });
        if (q('[data-imp-usar]')) { q('[data-imp-usar]').addEventListener('click', usar); }
        // Si el formulario regresó con errores, avisa que lo ya elegido del archivo sigue guardado.
        (function () {
            var n = 0;
            raiz.querySelectorAll('[data-imp-sync]').forEach(function (t) { n += t.value.split(/\n/).filter(function (s) { return s.trim(); }).length; });
            var previos = raiz.querySelector('[data-imp-previos]');
            if (previos && n) { previos.textContent = n + ' registros del archivo ya están en la lista de la tarea.'; previos.classList.remove('d-none'); }
        })();
    });
})();
