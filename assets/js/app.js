/* Mesa de Ayuda TI — mejoras progresivas del lado del cliente (todo funciona sin JS) */
(function () {
    'use strict';

    // ------------------------------------------------------------------
    //  Mostrar / ocultar contraseñas
    // ------------------------------------------------------------------
    document.querySelectorAll('.toggle-password').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.getAttribute('data-target'));
            if (!input) { return; }
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.querySelector('i').className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
            btn.setAttribute('aria-label', show ? 'Ocultar contraseña' : 'Mostrar contraseña');
        });
    });

    // ------------------------------------------------------------------
    //  Medidor de fortaleza (orientativo; el servidor valida)
    // ------------------------------------------------------------------
    document.querySelectorAll('[data-strength]').forEach(function (input) {
        var bar = document.querySelector(input.getAttribute('data-strength'));
        var text = document.getElementById('strength-text');
        var min = parseInt(input.getAttribute('data-min') || '10', 10);
        var initial = text ? text.textContent : '';
        if (!bar) { return; }
        input.addEventListener('input', function () {
            var v = input.value;
            var classes = [/[a-z]/, /[A-Z]/, /\d/, /[^A-Za-z0-9]/].filter(function (r) { return r.test(v); }).length;
            var score = 0;
            if (v.length >= min) { score += 2; }
            if (v.length >= min + 4) { score += 1; }
            score += Math.max(0, classes - 1);
            var levels = [[0, 'bg-danger', 'Muy débil'], [2, 'bg-danger', 'Débil'], [3, 'bg-warning', 'Aceptable'], [4, 'bg-info', 'Buena'], [5, 'bg-success', 'Excelente']];
            var level = levels[0];
            levels.forEach(function (l) { if (score >= l[0]) { level = l; } });
            bar.className = 'progress-bar ' + level[1];
            bar.style.width = v.length === 0 ? '0%' : Math.min(100, (score / 6) * 100) + '%';
            if (text) {
                text.textContent = v.length === 0
                    ? initial
                    : 'Fortaleza: ' + level[2] + (v.length < min ? ' · faltan ' + (min - v.length) + ' caracteres' : '');
            }
        });
    });

    // ------------------------------------------------------------------
    //  Confirmación de acciones (texto en data-confirm, nunca en JS en línea)
    // ------------------------------------------------------------------
    document.querySelectorAll('form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!window.confirm(form.getAttribute('data-confirm'))) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        });
    });

    // ------------------------------------------------------------------
    //  Formularios que mandan solo lo cambiado (data-solo-cambios + data-original):
    //  menos campos por petición para no chocar con el filtro del hosting.
    // ------------------------------------------------------------------
    document.querySelectorAll('form[data-solo-cambios]').forEach(function (form) {
        form.addEventListener('submit', function () {
            form.querySelectorAll('[data-original]').forEach(function (campo) {
                campo.disabled = campo.value === campo.getAttribute('data-original');
            });
        });
    });

    // Inmueble GECA elegido de la lista: se manda su id, no el texto.
    document.querySelectorAll('form[data-inmueble-form]').forEach(function (form) {
        form.addEventListener('submit', function () {
            var texto = form.querySelector('input[list]');
            var oculto = form.querySelector('[data-inmueble-id]');
            if (!texto || !oculto || !texto.list) { return; }
            var elegido = Array.prototype.find.call(texto.list.options, function (o) { return o.value === texto.value; });
            oculto.value = elegido ? (elegido.getAttribute('data-id') || '') : '';
            texto.disabled = oculto.value !== '';
        });
    });

    // ------------------------------------------------------------------
    //  Casillas que se mandan juntas en un solo campo "ids" (data-junta-ids="grupo"):
    //  un solo campo por envío, aunque se marquen cientos (filtro del hosting).
    // ------------------------------------------------------------------
    document.querySelectorAll('form[data-junta-ids]').forEach(function (form) {
        form.addEventListener('submit', function (ev) {
            var grupo = form.getAttribute('data-junta-ids');
            var ids = Array.prototype.map.call(document.querySelectorAll('[data-id-check="' + grupo + '"]:checked'), function (c) { return c.value; });
            var campo = form.querySelector('input[name="ids"]');
            if (!ids.length) { ev.preventDefault(); ev.stopImmediatePropagation(); window.alert('Marca al menos un equipo.'); return; }
            if (campo) { campo.value = ids.join(','); }
        });
    });
    document.querySelectorAll('[data-marcar-todos]').forEach(function (cb) {
        cb.addEventListener('change', function () {
            document.querySelectorAll('[data-id-check="' + cb.getAttribute('data-marcar-todos') + '"]').forEach(function (c) { c.checked = cb.checked; });
        });
    });
    document.querySelectorAll('select[data-accion-contrato]').forEach(function (sel) {
        var mostrar = function () {
            sel.form.querySelectorAll('[data-solo-ubicar]').forEach(function (el) { el.classList.toggle('d-none', sel.value !== 'ubicar'); });
        };
        sel.addEventListener('change', mostrar);
        mostrar();
    });

    // ------------------------------------------------------------------
    //  Spinner y bloqueo de doble envío
    // ------------------------------------------------------------------
    document.querySelectorAll('form.needs-loading').forEach(function (form) {
        form.addEventListener('submit', function () {
            var btn = form.querySelector('button[type="submit"]');
            if (!btn) { return; }
            setTimeout(function () { btn.disabled = true; }, 0);
            var spinner = btn.querySelector('.spinner-border');
            if (spinner) { spinner.classList.remove('d-none'); }
        });
    });

    // ------------------------------------------------------------------
    //  Buscador dentro de un <select> (ubicaciones)
    // ------------------------------------------------------------------
    var normalize = function (s) {
        return s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
    };
    document.querySelectorAll('[data-filter-select]').forEach(function (input) {
        var select = document.querySelector(input.getAttribute('data-filter-select'));
        if (!select) { return; }
        input.addEventListener('input', function () {
            var terms = normalize(input.value).split(/\s+/).filter(Boolean);
            var firstVisible = null;
            Array.prototype.forEach.call(select.options, function (opt) {
                var text = normalize(opt.textContent);
                var match = terms.every(function (t) { return text.indexOf(t) !== -1; });
                opt.hidden = !match && !opt.selected;
                if (match && !firstVisible) { firstVisible = opt; }
            });
            if (firstVisible && select.selectedOptions.length && select.selectedOptions[0].hidden) {
                firstVisible.selected = true;
            }
        });
    });

    // ------------------------------------------------------------------
    //  Formulario de nuevo ticket
    // ------------------------------------------------------------------
    var ticketForm = document.getElementById('ticketForm');
    if (ticketForm) {
        var equipo = document.getElementById('equipo_id');
        var picker = ticketForm.querySelector('.ubicacion-picker');
        var hostname = document.getElementById('hostname_reportado');
        var aviso = document.getElementById('discrepanciaAviso');
        var gecaInfo = document.getElementById('gecaInfo');
        var monitorInfo = document.getElementById('monitorInfo');
        var equipoOnly = ticketForm.querySelectorAll('.equipo-only');

        var selected = function () { return equipo.options[equipo.selectedIndex]; };

        var refreshDiscrepancia = function () {
            var opt = selected();
            var gecaInst = opt ? opt.getAttribute('data-geca-inst') : '';
            var actual = picker && picker.ubicacionPicker ? picker.ubicacionPicker.instalacion() : '';
            var show = equipo.value !== '0' && gecaInst && actual && actual !== gecaInst;
            if (aviso) { aviso.classList.toggle('d-none', !show); }
            if (gecaInfo) {
                var geca = opt && equipo.value !== '0' ? opt.getAttribute('data-geca') : '';
                gecaInfo.textContent = geca ? 'En el resguardo GECA figura en: ' + geca : '';
            }
        };

        var refreshEquipo = function (moveUbicacion) {
            var opt = selected();
            var hasEquipo = equipo.value !== '0';
            equipoOnly.forEach(function (el) { el.classList.toggle('d-none', !hasEquipo); });

            var m1 = opt ? opt.getAttribute('data-m1') : '';
            var m2 = opt ? opt.getAttribute('data-m2') : '';
            var r1 = document.getElementById('comp_monitor_1');
            var r2 = document.getElementById('comp_monitor_2');
            if (r1 && r2) {
                r1.disabled = !m1; r2.disabled = !m2;
                document.querySelector('label[for="comp_monitor_1"]').classList.toggle('d-none', !m1);
                document.querySelector('label[for="comp_monitor_2"]').classList.toggle('d-none', !m2);
                if ((r1.checked && !m1) || (r2.checked && !m2)) {
                    document.getElementById('comp_equipo').checked = true;
                }
                if (!hasEquipo) {
                    document.getElementById('comp_general').checked = true;
                }
            }
            if (monitorInfo) {
                monitorInfo.textContent = hasEquipo && (m1 || m2)
                    ? 'Monitores casados: ' + [m1 && ('1: ' + m1), m2 && ('2: ' + m2)].filter(Boolean).join(' · ')
                    : (hasEquipo ? 'Este equipo no tiene monitores registrados en el GECA.' : '');
            }
            if (hostname) {
                hostname.placeholder = hasEquipo && opt ? 'PMxxx' + opt.getAttribute('data-serie') : 'PMxxx + serie';
            }
            if (moveUbicacion && hasEquipo && opt && opt.getAttribute('data-ub') && picker && picker.ubicacionPicker) {
                picker.ubicacionPicker.set(opt.getAttribute('data-ub'), opt.getAttribute('data-niv'), opt.getAttribute('data-ala'));
            }
            refreshDiscrepancia();
        };

        if (equipo) {
            equipo.addEventListener('change', function () { refreshEquipo(true); });
            if (picker) { picker.addEventListener('ubicacion:change', refreshDiscrepancia); }
            refreshEquipo(false);
        }
        if (hostname) {
            hostname.addEventListener('input', function () {
                var pos = hostname.selectionStart;
                hostname.value = hostname.value.toUpperCase().replace(/\s+/g, '');
                hostname.setSelectionRange(pos, pos);
            });
        }
    }

    // --- Nuevo ticket: descripción de la categoría elegida ---
    document.querySelectorAll('select[data-categoria]').forEach(function (sel) {
        var ayuda = sel.parentNode.querySelector('[data-categoria-descripcion]');
        var pintar = function () {
            var op = sel.options[sel.selectedIndex];
            var d = op ? op.getAttribute('data-descripcion') : '';
            if (ayuda) { ayuda.textContent = d ? 'Abarca: ' + d : 'Abarca: elige una categoría para ver ejemplos.'; }
        };
        sel.addEventListener('change', pintar);
        pintar();
    });

    // --- Nuevo ticket de TI: tipos con varios equipos ---
    var tipoSel = document.getElementById('tipo_ticket');
    if (tipoSel && tipoSel.getAttribute('data-tipos-ti')) {
        var tiposTi = tipoSel.getAttribute('data-tipos-ti').split(',');
        var soloTi = document.querySelector('[data-solo-ti]');
        var noTi = document.querySelector('[data-no-ti]');
        var cambiarTipo = function () {
            var esTi = tiposTi.indexOf(tipoSel.value) !== -1;
            if (soloTi) { soloTi.classList.toggle('d-none', !esTi); }
            if (noTi) { noTi.classList.toggle('d-none', esTi); }
        };
        tipoSel.addEventListener('change', cambiarTipo);
        cambiarTipo();

        var buscar = document.querySelector('[data-buscar-equipos]');
        var resultados = document.querySelector('[data-resultados]');
        var elegidos = document.querySelector('[data-elegidos]');
        var temporizador = null;
        var agregar = function (eq) {
            if (elegidos.querySelector('input[value="' + eq.id + '"]')) { return; }
            var li = document.createElement('li');
            li.className = 'list-group-item d-flex justify-content-between align-items-center gap-2 px-0';
            var txt = document.createElement('span');
            txt.textContent = eq.texto;
            var oculto = document.createElement('input');
            oculto.type = 'hidden'; oculto.name = 'equipos[]'; oculto.value = String(eq.id);
            var quitar = document.createElement('button');
            quitar.type = 'button'; quitar.className = 'btn btn-sm btn-link text-danger p-0'; quitar.textContent = 'Quitar';
            quitar.addEventListener('click', function () { li.remove(); });
            li.appendChild(txt); li.appendChild(oculto); li.appendChild(quitar);
            elegidos.appendChild(li);
        };
        if (buscar && resultados && elegidos) {
            buscar.addEventListener('input', function () {
                clearTimeout(temporizador);
                var q = buscar.value.trim();
                resultados.textContent = '';
                if (q.length < 3) { return; }
                temporizador = setTimeout(function () {
                    fetch(buscar.getAttribute('data-buscar-equipos') + '?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                        .then(function (r) { return r.ok ? r.json() : []; })
                        .then(function (lista) {
                            resultados.textContent = '';
                            if (!lista.length) {
                                var vacio = document.createElement('div');
                                vacio.className = 'list-group-item small text-body-secondary';
                                vacio.textContent = 'Sin coincidencias.';
                                resultados.appendChild(vacio);
                            }
                            lista.forEach(function (eq) {
                                var b = document.createElement('button');
                                b.type = 'button'; b.className = 'list-group-item list-group-item-action small';
                                b.textContent = '+ ' + eq.texto;
                                b.addEventListener('click', function () { agregar(eq); b.remove(); });
                                resultados.appendChild(b);
                            });
                        })
                        .catch(function () {});
                }, 250);
            });
        }
    }

    // ------------------------------------------------------------------
    //  Carga GECA
    // ------------------------------------------------------------------
    var gecaForm = document.getElementById('gecaForm');
    if (gecaForm) {
        var input = document.getElementById('archivo');
        var button = document.getElementById('gecaSubmit');
        var wait = document.getElementById('gecaWait');

        gecaForm.addEventListener('submit', function (event) {
            var file = input && input.files && input.files[0];
            if (!file) { return; }

            var ext = file.name.split('.').pop().toLowerCase();
            var allowed = (input.getAttribute('accept') || '').replace(/\./g, '').split(',');
            if (allowed.indexOf(ext) === -1) {
                event.preventDefault();
                alert('Formato no permitido. Usa ' + input.getAttribute('accept'));
                return;
            }
            var max = parseInt(input.getAttribute('data-max-bytes') || '0', 10);
            if (max > 0 && file.size > max) {
                event.preventDefault();
                alert('El archivo excede el tamaño máximo permitido (' + Math.floor(max / 1048576) + ' MB).');
                return;
            }
            if (!confirm('¿Procesar "' + file.name + '"? Los equipos que no aparezcan en el archivo quedarán como no vigentes.')) {
                event.preventDefault();
                return;
            }
            button.disabled = true;
            button.querySelector('.spinner-border').classList.remove('d-none');
            button.querySelector('.label').textContent = 'Procesando…';
            if (wait) { wait.classList.remove('d-none'); }
        });
    }

    // --- Vista previa de imagen (avisos): input[type=file][data-preview="#marco"] ---
    document.querySelectorAll('input[type="file"][data-preview]').forEach(function (input) {
        var marco = document.querySelector(input.getAttribute('data-preview'));
        if (!marco) { return; }
        input.addEventListener('change', function () {
            var file = input.files && input.files[0];
            var aviso = marco.parentNode.querySelector('.aviso-imagen-aviso');
            if (aviso) { aviso.remove(); }
            if (!file) { return; }
            var max = parseInt(input.getAttribute('data-max-bytes') || '0', 10);
            var img = marco.querySelector('img') || document.createElement('img');
            img.alt = 'Vista previa';
            img.onload = function () {
                URL.revokeObjectURL(img.src);
                var msg = '';
                if (img.naturalWidth < 960 || img.naturalHeight < 540) {
                    msg = 'La imagen mide ' + img.naturalWidth + '×' + img.naturalHeight + ' px; se necesita al menos 960×540.';
                } else if (Math.abs(img.naturalWidth / img.naturalHeight - 16 / 9) > 0.08) {
                    msg = 'No es 16:9: en el carrusel se recortará al centro (así se ve en esta vista previa).';
                }
                if (max > 0 && file.size > max) {
                    msg = 'La imagen pesa más de ' + Math.floor(max / 1048576) + ' MB.';
                }
                if (msg) {
                    var p = document.createElement('div');
                    p.className = 'aviso-imagen-aviso small text-warning-emphasis mb-2';
                    p.textContent = msg;
                    marco.insertAdjacentElement('afterend', p);
                }
            };
            img.src = URL.createObjectURL(file);
            marco.insertBefore(img, marco.firstChild);
            marco.classList.remove('is-empty');
        });
    });

    // --- Mensajes: cerrar con animación; los de éxito se cierran solos (data-autocierre) ---
    function cerrarMensaje(el) {
        if (el.classList.contains('saliendo')) { return; }
        el.style.maxHeight = el.offsetHeight + 'px';
        el.classList.add('saliendo');
        setTimeout(function () { el.remove(); }, 360);
    }
    document.querySelectorAll('.msg').forEach(function (el) {
        var x = el.querySelector('.msg-cerrar');
        if (x) { x.addEventListener('click', function () { cerrarMensaje(el); }); }
        var barra = el.querySelector('.msg-barra');
        if (barra) {
            barra.addEventListener('animationend', function () { cerrarMensaje(el); });
            if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                setTimeout(function () { cerrarMensaje(el); }, parseInt(el.getAttribute('data-autocierre') || '6000', 10));
            }
        }
    });

    // --- Selects que envían su formulario al cambiar (p. ej. "¿Para quién es el ticket?") ---
    document.querySelectorAll('select[data-autoenviar]').forEach(function (sel) {
        sel.addEventListener('change', function () { if (sel.form) { sel.form.submit(); } });
    });

    // --- Mesa de Tickets: la instalación del ticket mueve la del selector de ubicación ---
    document.querySelectorAll('select[data-sync-instalacion]').forEach(function (sel) {
        var destino = document.getElementById(sel.getAttribute('data-sync-instalacion'));
        if (!destino) { return; }
        sel.addEventListener('change', function () {
            destino.value = sel.value;
            destino.dispatchEvent(new Event('change', { bubbles: true }));
        });
    });

    // --- Equipo ↔ componente: los monitores casados son opciones propias del selector ---
    document.querySelectorAll('select[data-sync-componente]').forEach(function (sel) {
        var form = sel.form;
        if (!form) { return; }
        var radios = form.querySelectorAll('input[name="componente_afectado"]');
        var opcion = function () { return sel.options[sel.selectedIndex]; };
        sel.addEventListener('change', function () {
            var opt = opcion();
            var comp = opt ? opt.getAttribute('data-comp') : null;
            if (sel.value === '0') { comp = 'general'; }
            if (!comp) { return; }
            var actual = form.querySelector('input[name="componente_afectado"]:checked');
            // Al pasar a un equipo se conserva "General" si ya estaba elegido.
            if (comp === 'equipo' && actual && actual.value === 'general') { return; }
            radios.forEach(function (r) { if (r.value === comp) { r.checked = true; } });
        });
        radios.forEach(function (r) {
            r.addEventListener('change', function () {
                if (sel.value === '0' || r.value === 'general') { return; }
                var comp = r.value === 'monitor_1' || r.value === 'monitor_2' ? r.value : 'equipo';
                var valor = sel.value;
                Array.prototype.forEach.call(sel.options, function (o) {
                    if (o.value === valor && o.getAttribute('data-comp') === comp) { o.selected = true; }
                });
            });
        });
    });

    // --- Mesa: "Al guardar" solo ofrece al personal de la instalación elegida ---
    document.querySelectorAll('select[data-filtra-inst]').forEach(function (sel) {
        var origen = document.getElementById(sel.getAttribute('data-filtra-inst'));
        if (!origen) { return; }
        var vacio = sel.getAttribute('data-filtra-vacio') || 'fila';
        var filtrar = function () {
            var inst = origen.value;
            Array.prototype.forEach.call(sel.options, function (op) {
                var lista = op.getAttribute('data-inst');
                if (lista === null) { return; }
                var vale = lista === '*' || (' ' + lista + ' ').indexOf(' ' + inst + ' ') !== -1;
                op.hidden = !vale;
                op.disabled = !vale;
                if (!vale && op.selected) { sel.value = vacio; }
            });
        };
        origen.addEventListener('change', filtrar);
        filtrar();
    });

    // --- Enviar correo con plantilla: copia asunto y mensaje de la plantilla elegida ---
    document.querySelectorAll('select[data-plantilla-destino]').forEach(function (sel) {
        var id = sel.getAttribute('data-plantilla-destino');
        var asunto = document.getElementById(id + '_asunto');
        var cuerpo = document.getElementById(id + '_cuerpo');
        sel.addEventListener('change', function () {
            var op = sel.options[sel.selectedIndex];
            if (op && op.value !== '' && asunto && cuerpo) {
                asunto.value = op.getAttribute('data-asunto') || '';
                cuerpo.value = op.getAttribute('data-cuerpo') || '';
            }
        });
    });

    // --- Aviso nuevo: "Pedir confirmación de lectura" según la importancia elegida ---
    var conf = document.querySelector('input[name="requiere_confirmacion"][data-por-importancia]');
    if (conf) {
        document.querySelectorAll('input[name="importancia"]').forEach(function (r) {
            r.addEventListener('change', function () { conf.checked = r.value === 'urgente' || r.value === 'importante'; });
        });
    }
})();
