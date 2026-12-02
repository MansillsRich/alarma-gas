// =====================================================================
//  ayuda.js - Botón Ayuda: chat de preguntas frecuentes con Michi
//  (o el asistente que se elija: Doggo, Canario o Rata)
//  y la guía del panel en la pestaña "Ver más".
//  Las preguntas y respuestas están en js/preguntas.js.
// =====================================================================
(function () {
    'use strict';

    var ventana = document.getElementById('ayuda');
    var botonAbrir = document.getElementById('abrir-ayuda');
    if (!ventana || !botonAbrir) {
        return;
    }
    if (typeof ventana.show !== 'function') {
        botonAbrir.hidden = true;          // navegador muy antiguo sin <dialog>
        return;
    }

    var preguntas = window.PREGUNTAS_AYUDA || [];
    var chat = document.getElementById('ayuda-chat');
    var guia = document.getElementById('ayuda-guia');
    var mensajes = document.getElementById('chat-mensajes');
    var opciones = document.getElementById('chat-opciones');
    var michi = document.getElementById('michi');
    var nombre = 'Michi';                  // asistente elegido (ver "Cambiar asistente")
    var emoji = '🐱';
    var saludado = false;
    var respondiendo = false;

    // ---------- Mensajes ----------
    function bajar() {
        mensajes.scrollTop = mensajes.scrollHeight;
    }

    function mensajeUsuario(texto) {
        var burbuja = document.createElement('p');
        burbuja.className = 'chat-burbuja chat-usuario';
        burbuja.textContent = texto;
        mensajes.appendChild(burbuja);
    }

    // Mensaje de Michi: su carita + párrafos + enlaces opcionales
    function mensajeMichi(parrafos, enlaces) {
        var fila = document.createElement('div');
        fila.className = 'chat-fila';
        var cara = michi.cloneNode(true);
        cara.removeAttribute('id');
        cara.setAttribute('class', 'michi michi-mini');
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

    function responder(item) {
        if (respondiendo) {
            return;
        }
        respondiendo = true;
        mensajeUsuario(item.pregunta);
        var puntos = escribiendo();
        bajar();
        setTimeout(function () {
            puntos.remove();
            mensajeMichi(item.respuesta, item.enlaces);
            bajar();
            respondiendo = false;
        }, 700);
    }

    // ---------- Botones de preguntas ----------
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

    // ---------- Pestañas: chat y "Ver más" ----------
    var soporte = document.getElementById('ayuda-soporte');   // no existe si SOPORTE_CHAT_ID está apagado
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

    // ---------- Soporte en vivo (soporte.php <-> Telegram del equipo) ----------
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
                autor.textContent = m.de === 'soporte' ? 'Soporte' : nombre;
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
                .catch(function () {})        // sin red: se reintenta en la próxima vuelta
                .then(function () { consultando = false; });
        };

        // Solo se consulta mientras la pestaña está a la vista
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
                        // Comando (/estado, /resumen...): respuesta inmediata, no queda guardada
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
        // Enter envía; Shift+Enter hace un salto de línea
        textoSoporte.addEventListener('keydown', function (evento) {
            if (evento.key === 'Enter' && !evento.shiftKey) {
                evento.preventDefault();
                formSoporte.requestSubmit();
            }
        });
    }

    // ---------- Botón flotante con la cara del asistente ----------
    var caraBoton = michi.cloneNode(true);
    caraBoton.removeAttribute('id');
    botonAbrir.prepend(caraBoton);

    // ---------- Cambiar asistente: Michi, Doggo, Canario o Rata ----------
    var botonCambiar = document.getElementById('cambiar-asistente');
    var menuAsistentes = document.getElementById('menu-asistentes');
    var asistentes = menuAsistentes.querySelectorAll('.asistente-opcion');

    function usarAsistente(opcion) {
        var dibujo = opcion.querySelector('svg').innerHTML;
        michi.innerHTML = dibujo;          // las caritas de los mensajes nuevos se copian de aquí
        caraBoton.innerHTML = dibujo;
        nombre = opcion.dataset.nombre;
        emoji = opcion.dataset.emoji;
        document.getElementById('ayuda-titulo').textContent = nombre;
        botonAbrir.querySelector('span').textContent = nombre;
        botonAbrir.setAttribute('aria-label', nombre + ', ayuda');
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
    } catch (e) {}                         // modo privado o almacenamiento bloqueado: queda Michi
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
                return;
            }
            usarAsistente(opcion);
            try {
                localStorage.setItem('asistente', nombre);
            } catch (e) {}
            mostrar('chat');
            saludar();
            bajar();
        });
    });

    // ---------- Abrir y cerrar (chat flotante, sin bloquear la página) ----------
    botonAbrir.addEventListener('click', function () {
        if (ventana.open) {
            ventana.close();
            return;
        }
        mostrar('chat');
        ventana.show();
        botonAbrir.setAttribute('aria-expanded', 'true');
        if (!saludado) {
            saludado = true;
            saludar();
        }
        bajar();
    });
    function saludar() {
        mensajeMichi(['¡Hola! Soy ' + nombre + ' ' + emoji, '¿En qué te puedo ayudar? Elige una pregunta de abajo.']);
    }
    document.getElementById('limpiar-chat').addEventListener('click', function () {
        if (respondiendo) {
            return;                          // no borrar mientras Michi está escribiendo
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
        if (evento.key === 'Escape' && ventana.open) {   // show() no cierra con Esc como showModal()
            ventana.close();
        }
    });
})();
