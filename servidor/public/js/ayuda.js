// =====================================================================
//  ayuda.js - Asistente interactivo en el margen inferior en todas las vistas
//  (Michi, Doggo, Canario o Rata), con respuestas contextuales por pantalla
//  y botones rápidos [data-ayuda-clave] para explicar métricas o gráficos.
// =====================================================================
(function () {
    'use strict';

    var ventana = document.getElementById('ayuda');
    var botonAbrir = document.getElementById('abrir-ayuda');
    if (!ventana || !botonAbrir) {
        return;
    }
    if (typeof ventana.show !== 'function') {
        botonAbrir.hidden = true;
        return;
    }

    var vistaActual = ventana.dataset.vista || document.body.dataset.vista || 'panel';
    var catalogo = (window.AYUDA_POR_VISTA && window.AYUDA_POR_VISTA[vistaActual])
        || (window.AYUDA_POR_VISTA && window.AYUDA_POR_VISTA.panel)
        || { subtitulo: 'Asistente de ayuda', saludo: '¿En qué te puedo ayudar?', preguntas: window.PREGUNTAS_AYUDA || [] };
    var preguntas = catalogo.preguntas || [];

    var chat = document.getElementById('ayuda-chat');
    var guia = document.getElementById('ayuda-guia');
    var mensajes = document.getElementById('chat-mensajes');
    var opciones = document.getElementById('chat-opciones');
    var michi = document.getElementById('michi');
    var nombre = 'Michi';
    var emoji = '🐱';
    var saludado = false;
    var respondiendo = false;

    function bajar() {
        mensajes.scrollTop = mensajes.scrollHeight;
    }

    function mensajeUsuario(texto) {
        var burbuja = document.createElement('p');
        burbuja.className = 'chat-burbuja chat-usuario';
        burbuja.textContent = texto;
        mensajes.appendChild(burbuja);
    }

    function mensajeMichi(parrafos, enlaces) {
        var fila = document.createElement('div');
        fila.className = 'chat-fila';
        var cara = michi.cloneNode(true);
        cara.removeAttribute('id');
        cara.removeAttribute('role');
        cara.removeAttribute('tabindex');
        cara.removeAttribute('aria-label');
        cara.setAttribute('aria-hidden', 'true');
        cara.setAttribute('class', 'michi michi-mini');
        cara.querySelectorAll('circle.michi-pupila, circle.michi-brillo').forEach(function (ojo) {
            ojo.style.transform = '';
        });
        fila.appendChild(cara);

        var burbuja = document.createElement('div');
        burbuja.className = 'chat-burbuja chat-michi';
        parrafos.forEach(function (texto) {
            var p = document.createElement('p');
            p.textContent = texto;
            burbuja.appendChild(p);
        });
        (enlaces || []).forEach(function (enlace) {
            if (!/^(https?:|mailto:|tel:)/.test(enlace.url)) {
                return;
            }
            var a = document.createElement('a');
            a.className = 'chat-enlace';
            a.href = enlace.url;
            a.textContent = enlace.texto;
            if (/^https?:/.test(enlace.url)) {
                a.target = '_blank';
                a.rel = 'noopener';
            }
            burbuja.appendChild(a);
        });
        fila.appendChild(burbuja);
        mensajes.appendChild(fila);
        return fila;
    }

    function escribiendo() {
        var fila = mensajeMichi([]);
        var burbuja = fila.querySelector('.chat-burbuja');
        burbuja.classList.add('chat-escribiendo');
        burbuja.setAttribute('aria-label', nombre + ' está escribiendo');
        burbuja.innerHTML = '<span></span><span></span><span></span>';
        return fila;
    }

    var formConsulta = document.getElementById('asistente-consulta-form');
    var inputConsulta = document.getElementById('asistente-consulta-texto');
    var checkTelegram = document.getElementById('asistente-enviar-tg');

    function consultarServidor(textoPregunta, etiquetaVisible) {
        if (respondiendo || !textoPregunta) {
            return;
        }
        var csrf = formConsulta ? formConsulta.dataset.csrf : '';
        respondiendo = true;
        mensajeUsuario(etiquetaVisible || textoPregunta);
        var puntos = escribiendo();
        bajar();

        fetch('asistente_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({
                csrf: csrf,
                pregunta: textoPregunta,
                enviar_telegram: checkTelegram && checkTelegram.checked ? 1 : 0
            })
        })
            .then(function (r) {
                return r.json().catch(function () {
                    return { ok: false, error: 'No se pudo procesar la respuesta.' };
                });
            })
            .then(function (datos) {
                puntos.remove();
                if (!datos.ok) {
                    mensajeMichi([datos.error || 'No pude consultar los registros en este momento.']);
                } else {
                    var lista = (datos.parrafos || []).slice();
                    if (datos.nota_telegram) {
                        lista.push(datos.nota_telegram);
                    }
                    mensajeMichi(lista);
                }
                bajar();
                respondiendo = false;
            })
            .catch(function () {
                puntos.remove();
                mensajeMichi(['Sin conexión con el servidor. Inténtalo de nuevo en unos segundos.']);
                bajar();
                respondiendo = false;
            });
    }

    if (formConsulta && inputConsulta) {
        formConsulta.addEventListener('submit', function (e) {
            e.preventDefault();
            var texto = inputConsulta.value.trim();
            if (!texto || respondiendo) {
                return;
            }
            inputConsulta.value = '';
            consultarServidor(texto, texto);
        });
    }

    function responder(item) {
        if (respondiendo || !item) {
            return;
        }
        if (item.consultaServidor) {
            consultarServidor(item.consultaServidor, item.pregunta);
            return;
        }
        respondiendo = true;
        mensajeUsuario(item.pregunta);
        var puntos = escribiendo();
        bajar();
        setTimeout(function () {
            puntos.remove();
            var textos = typeof item.dinamica === 'function' ? item.dinamica() : (item.respuesta || []);
            mensajeMichi(textos, item.enlaces);
            bajar();
            respondiendo = false;
        }, 450);
    }

    preguntas.forEach(function (item) {
        var boton = document.createElement('button');
        boton.type = 'button';
        boton.className = 'chat-opcion';
        boton.textContent = item.pregunta;
        boton.addEventListener('click', function () {
            responder(item);
        });
        opciones.appendChild(boton);
    });

    // ---------- Pestañas: chat, guía y soporte en vivo ----------
    var soporte = document.getElementById('ayuda-soporte');
    function mostrar(panel) {
        chat.hidden = panel !== 'chat';
        guia.hidden = panel !== 'guia';
        if (soporte) {
            soporte.hidden = panel !== 'soporte';
        }
    }
    document.getElementById('ver-mas').addEventListener('click', function () {
        mostrar('guia');
        document.getElementById('volver-chat').focus();
    });
    document.getElementById('volver-chat').addEventListener('click', function () {
        mostrar('chat');
        document.getElementById('ver-mas').focus();
        bajar();
    });

    if (soporte) {
        var listaSoporte = document.getElementById('soporte-mensajes');
        var formSoporte = document.getElementById('soporte-form');
        var textoSoporte = document.getElementById('soporte-texto');
        var errorSoporte = document.getElementById('soporte-error');
        var tablero = document.getElementById('tablero');
        var ultimoId = 0;
        var consultando = false;

        var agregarMensaje = function (m) {
            var burbuja = document.createElement('div');
            burbuja.className = 'chat-burbuja ' + (m.de === 'usuario' ? 'chat-usuario' : 'chat-michi');
            if (m.de !== 'usuario') {
                var autor = document.createElement('strong');
                autor.textContent = m.de === 'soporte' ? 'Soporte GasSafe' : nombre;
                burbuja.appendChild(autor);
            }
            var p = document.createElement('p');
            p.className = 'soporte-texto';
            p.textContent = m.texto;
            burbuja.appendChild(p);
            listaSoporte.appendChild(burbuja);
        };

        var cargarSoporte = function () {
            if (consultando) {
                return;
            }
            consultando = true;
            fetch('soporte.php?desde=' + ultimoId, { cache: 'no-store', credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (datos) {
                    if (datos.ok && datos.mensajes.length) {
                        datos.mensajes.forEach(function (m) {
                            if (m.id > ultimoId) {
                                agregarMensaje(m);
                                ultimoId = m.id;
                            }
                        });
                        listaSoporte.scrollTop = listaSoporte.scrollHeight;
                    }
                })
                .catch(function () {})
                .then(function () { consultando = false; });
        };

        setInterval(function () {
            if (ventana.open && !soporte.hidden) {
                cargarSoporte();
            }
        }, 3000);

        document.getElementById('abrir-soporte').addEventListener('click', function () {
            mostrar('soporte');
            textoSoporte.focus();
            cargarSoporte();
        });
        document.getElementById('volver-soporte').addEventListener('click', function () {
            mostrar('chat');
            document.getElementById('abrir-soporte').focus();
            bajar();
        });

        formSoporte.addEventListener('submit', function (evento) {
            evento.preventDefault();
            if (textoSoporte.value.trim() === '') {
                return;
            }
            var datos = new FormData(formSoporte);
            datos.append('dispositivo', tablero ? tablero.dataset.dispositivo : '');
            errorSoporte.textContent = '';
            formSoporte.querySelector('button').disabled = true;
            fetch('soporte.php', { method: 'POST', body: datos, credentials: 'same-origin' })
                .then(function (r) {
                    return r.json().catch(function () {
                        return { ok: false, error: 'La página expiró. Recárgala e inténtalo de nuevo.' };
                    });
                })
                .then(function (respuesta) {
                    if (respuesta.ok && respuesta.comando) {
                        textoSoporte.value = '';
                        agregarMensaje({ de: 'usuario', texto: respuesta.comando });
                        agregarMensaje({ de: 'bot', texto: respuesta.respuesta });
                        listaSoporte.scrollTop = listaSoporte.scrollHeight;
                    } else if (respuesta.ok) {
                        textoSoporte.value = '';
                        cargarSoporte();
                    } else {
                        errorSoporte.textContent = respuesta.error;
                    }
                })
                .catch(function () {
                    errorSoporte.textContent = 'No se pudo enviar. Revisa tu conexión.';
                })
                .then(function () {
                    formSoporte.querySelector('button').disabled = false;
                });
        });
        textoSoporte.addEventListener('keydown', function (evento) {
            if (evento.key === 'Enter' && !evento.shiftKey) {
                evento.preventDefault();
                formSoporte.requestSubmit();
            }
        });
    }

    // ---------- Asistente apoyado en el margen inferior e interactividad ----------
    var figuraBoton = document.getElementById('michi-figura');
    var globoBoton = document.getElementById('michi-globo');
    var subtituloCabecera = document.getElementById('michi-subtitulo');
    var caraBoton = michi.cloneNode(true);
    caraBoton.removeAttribute('id');
    caraBoton.removeAttribute('role');
    caraBoton.removeAttribute('tabindex');
    caraBoton.removeAttribute('aria-label');
    caraBoton.setAttribute('class', 'michi');
    figuraBoton.appendChild(caraBoton);

    var sonidoActual = '¡Aquí estoy para ayudarte!';
    var estadoSensorActual = 'normal';
    var temporizadorSubtitulo = null;
    var sinMovimiento = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function animarSalto(elemento) {
        if (!elemento || sinMovimiento) {
            return;
        }
        elemento.classList.remove('asistente-salta');
        void elemento.offsetWidth;
        elemento.classList.add('asistente-salta');
        setTimeout(function () {
            elemento.classList.remove('asistente-salta');
        }, 450);
    }

    function actualizarGloboYEstado() {
        if (estadoSensorActual === 'peligro') {
            botonAbrir.dataset.alerta = 'peligro';
            globoBoton.textContent = '⚠️ ¡Gas detectado!';
            if (!temporizadorSubtitulo && subtituloCabecera) {
                subtituloCabecera.textContent = '⚠️ ¡Alerta de gas activa!';
            }
        } else {
            delete botonAbrir.dataset.alerta;
            globoBoton.textContent = 'Pregúntale a ' + nombre;
            if (!temporizadorSubtitulo && subtituloCabecera) {
                subtituloCabecera.textContent = catalogo.subtitulo || 'Guía de esta pantalla';
            }
        }
    }

    function moverOjosHacia(svg, clienteX, clienteY) {
        if (!svg || sinMovimiento) {
            return;
        }
        var rect = svg.getBoundingClientRect();
        if (rect.width === 0 || rect.height === 0) {
            return;
        }
        var cx = rect.left + rect.width / 2;
        var cy = rect.top + rect.height * 0.52;
        var dx = clienteX - cx;
        var dy = clienteY - cy;
        var distancia = Math.hypot(dx, dy) || 1;
        var maxDesplazamiento = 2.2;
        var factor = Math.min(maxDesplazamiento, distancia / 45) / distancia;
        var ox = (dx * factor).toFixed(2);
        var oy = (dy * factor).toFixed(2);
        svg.querySelectorAll('circle.michi-pupila, circle.michi-brillo').forEach(function (pieza) {
            pieza.style.transform = 'translate(' + ox + 'px, ' + oy + 'px)';
        });
    }

    var rafMirada = false;
    var ultimoX = 0;
    var ultimoY = 0;
    document.addEventListener('pointermove', function (e) {
        if (sinMovimiento) {
            return;
        }
        ultimoX = e.clientX;
        ultimoY = e.clientY;
        if (rafMirada) {
            return;
        }
        rafMirada = true;
        requestAnimationFrame(function () {
            rafMirada = false;
            moverOjosHacia(caraBoton, ultimoX, ultimoY);
            if (ventana.open) {
                moverOjosHacia(michi, ultimoX, ultimoY);
            }
        });
    });

    function acariciarAsistente() {
        animarSalto(michi);
        animarSalto(caraBoton);
        if (!subtituloCabecera) {
            return;
        }
        clearTimeout(temporizadorSubtitulo);
        subtituloCabecera.textContent = sonidoActual;
        temporizadorSubtitulo = setTimeout(function () {
            temporizadorSubtitulo = null;
            actualizarGloboYEstado();
        }, 2400);
    }
    michi.addEventListener('click', acariciarAsistente);
    michi.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            acariciarAsistente();
        }
    });

    // Reacción ante alerta de gas tanto en dispositivo.php (#estado) como en panel.php (.equipo[data-estado="peligro"])
    var bandaEstado = document.getElementById('estado');
    if (bandaEstado && typeof MutationObserver === 'function') {
        var observarEstado = function () {
            var nuevo = bandaEstado.dataset.estado || 'normal';
            if (nuevo !== estadoSensorActual) {
                estadoSensorActual = nuevo;
                actualizarGloboYEstado();
                if (nuevo === 'peligro') {
                    animarSalto(caraBoton);
                }
            }
        };
        observarEstado();
        new MutationObserver(observarEstado).observe(bandaEstado, {
            attributes: true,
            attributeFilter: ['data-estado']
        });
    } else if (document.getElementById('hogares') && typeof MutationObserver === 'function') {
        var revisarHogares = function () {
            var peligro = document.querySelector('.equipo[data-estado="peligro"]') ? 'peligro' : 'normal';
            if (peligro !== estadoSensorActual) {
                estadoSensorActual = peligro;
                actualizarGloboYEstado();
                if (peligro === 'peligro') {
                    animarSalto(caraBoton);
                }
            }
        };
        revisarHogares();
        new MutationObserver(revisarHogares).observe(document.getElementById('hogares'), {
            subtree: true,
            attributes: true,
            attributeFilter: ['data-estado']
        });
    }

    // ---------- Cambiar asistente: Michi, Doggo, Canario o Rata ----------
    var botonCambiar = document.getElementById('cambiar-asistente');
    var menuAsistentes = document.getElementById('menu-asistentes');
    var asistentes = menuAsistentes.querySelectorAll('.asistente-opcion');

    function usarAsistente(opcion) {
        var dibujo = opcion.querySelector('svg').innerHTML;
        michi.innerHTML = dibujo;
        caraBoton.innerHTML = dibujo;
        nombre = opcion.dataset.nombre;
        emoji = opcion.dataset.emoji;
        sonidoActual = opcion.dataset.sonido || ('¡Hola! Soy ' + nombre + ' ' + emoji);
        document.getElementById('ayuda-titulo').textContent = nombre;
        michi.setAttribute('aria-label', 'Acariciar a ' + nombre);
        botonAbrir.setAttribute('aria-label', nombre + ', asistente de ayuda');
        actualizarGloboYEstado();
        asistentes.forEach(function (o) {
            o.setAttribute('aria-pressed', o === opcion ? 'true' : 'false');
        });
    }
    function abrirMenu(abrir) {
        menuAsistentes.hidden = !abrir;
        botonCambiar.setAttribute('aria-expanded', abrir ? 'true' : 'false');
    }

    var guardado = null;
    try {
        guardado = localStorage.getItem('asistente');
    } catch (e) {}
    usarAsistente(Array.prototype.find.call(asistentes, function (o) {
        return o.dataset.nombre === guardado;
    }) || asistentes[0]);

    botonCambiar.addEventListener('click', function () {
        abrirMenu(menuAsistentes.hidden);
    });
    asistentes.forEach(function (opcion) {
        opcion.addEventListener('click', function () {
            abrirMenu(false);
            botonCambiar.focus();
            if (opcion.dataset.nombre === nombre) {
                acariciarAsistente();
                return;
            }
            usarAsistente(opcion);
            animarSalto(michi);
            animarSalto(caraBoton);
            try {
                localStorage.setItem('asistente', nombre);
            } catch (e) {}
            mostrar('chat');
            saludar();
            bajar();
        });
    });

    function saludar() {
        mensajeMichi(['¡Hola! Soy ' + nombre + ' ' + emoji, catalogo.saludo]);
    }

    function abrirChatConAsistente() {
        mostrar('chat');
        if (!ventana.open) {
            ventana.show();
            botonAbrir.setAttribute('aria-expanded', 'true');
        }
        if (!saludado) {
            saludado = true;
            saludar();
        }
        bajar();
    }

    botonAbrir.addEventListener('click', function () {
        animarSalto(caraBoton);
        if (ventana.open) {
            ventana.close();
            return;
        }
        abrirChatConAsistente();
    });

    // Botones contextuales dentro de cualquier vista: <button data-ayuda-clave="medidor">
    document.querySelectorAll('[data-ayuda-clave]').forEach(function (disparador) {
        disparador.addEventListener('click', function () {
            var clave = disparador.dataset.ayudaClave;
            var pregunta = Array.prototype.find.call(preguntas, function (p) {
                return p.clave === clave;
            });
            animarSalto(caraBoton);
            abrirChatConAsistente();
            if (pregunta) {
                responder(pregunta);
            }
        });
    });

    document.getElementById('limpiar-chat').addEventListener('click', function () {
        if (respondiendo) {
            return;
        }
        mensajes.textContent = '';
        saludar();
    });
    document.getElementById('cerrar-ayuda').addEventListener('click', function () {
        ventana.close();
    });
    ventana.addEventListener('close', function () {
        botonAbrir.setAttribute('aria-expanded', 'false');
        botonAbrir.focus();
    });
    document.addEventListener('keydown', function (evento) {
        if (evento.key === 'Escape' && ventana.open) {
            ventana.close();
        }
    });
})();
