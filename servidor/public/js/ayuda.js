// =====================================================================
//  ayuda.js - Botón Ayuda: chat de preguntas frecuentes con Michi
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
    if (typeof ventana.showModal !== 'function') {
        botonAbrir.hidden = true;          // navegador muy antiguo sin <dialog>
        return;
    }

    var preguntas = window.PREGUNTAS_AYUDA || [];
    var chat = document.getElementById('ayuda-chat');
    var guia = document.getElementById('ayuda-guia');
    var mensajes = document.getElementById('chat-mensajes');
    var opciones = document.getElementById('chat-opciones');
    var michi = document.getElementById('michi');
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
        burbuja.setAttribute('aria-label', 'Michi está escribiendo');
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
    function mostrar(panel) {
        chat.hidden = panel !== 'chat';
        guia.hidden = panel !== 'guia';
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

    // ---------- Abrir y cerrar ----------
    botonAbrir.addEventListener('click', function () {
        mostrar('chat');
        ventana.showModal();
        if (!saludado) {
            saludado = true;
            mensajeMichi(['¡Hola! Soy Michi 🐱', '¿En qué te puedo ayudar? Elige una pregunta de abajo.']);
        }
        bajar();
    });
    document.getElementById('cerrar-ayuda').addEventListener('click', function () {
        ventana.close();
    });
    ventana.addEventListener('click', function (evento) {
        if (evento.target === ventana) {     // clic en el fondo oscuro, fuera de la ventana
            ventana.close();
        }
    });
})();
