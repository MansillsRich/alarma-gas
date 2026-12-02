// =====================================================================
//  passkey.js - Acceso rápido biométrico (WebAuthn: Touch ID / Face ID)
//  y cambio fluido entre métodos en login.php y perfil.php.
// =====================================================================
(function () {
    'use strict';

    var soportado = typeof window.PublicKeyCredential !== 'undefined'
        && navigator.credentials
        && typeof navigator.credentials.create === 'function'
        && typeof navigator.credentials.get === 'function';

    function b64urlABytes(cadena) {
        var base64 = cadena.replace(/-/g, '+').replace(/_/g, '/');
        while (base64.length % 4 !== 0) {
            base64 += '=';
        }
        var binario = atob(base64);
        var bytes = new Uint8Array(binario.length);
        for (var i = 0; i < binario.length; i++) {
            bytes[i] = binario.charCodeAt(i);
        }
        return bytes;
    }

    function bytesAB64url(buffer) {
        var bytes = new Uint8Array(buffer);
        var binario = '';
        for (var i = 0; i < bytes.length; i++) {
            binario += String.fromCharCode(bytes[i]);
        }
        return btoa(binario).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    function nombreDispositivoSugerido() {
        var ua = navigator.userAgent || '';
        if (/iPhone/i.test(ua)) { return 'Mi iPhone (Face ID / Touch ID)'; }
        if (/iPad/i.test(ua)) { return 'Mi iPad (Touch ID / Face ID)'; }
        if (/Macintosh|Mac OS X/i.test(ua)) { return 'Mi Mac (Touch ID)'; }
        if (/Android/i.test(ua)) { return 'Mi Android (Huella)'; }
        if (/Windows/i.test(ua)) { return 'Mi PC (Windows Hello)'; }
        return 'Este dispositivo';
    }

    function postJson(datos) {
        return fetch('passkey.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify(datos)
        }).then(function (r) {
            return r.json().catch(function () {
                return { ok: false, error: 'Respuesta inesperada del servidor.' };
            });
        });
    }

    // ------------------------------------------------------------------
    //  Navegación entre métodos en login.php (Opciones / Correo / Código QR)
    // ------------------------------------------------------------------
    var vistaMetodos = document.getElementById('vista-metodos');
    var vistaCorreo = document.getElementById('vista-correo');
    var vistaQr = document.getElementById('vista-qr');
    var abrirCorreo = document.getElementById('abrir-vista-correo');
    var abrirQr = document.getElementById('abrir-vista-qr');
    var volverMetodos = document.getElementById('volver-a-metodos');
    var volverDesdeQr = document.getElementById('volver-desde-qr');
    var subtituloAuth = document.getElementById('auth-subtitulo');
    var errorLogin = document.getElementById('passkey-login-error');

    function cambiarVistaLogin(cual) {
        if (!vistaMetodos || !vistaCorreo) { return; }
        if (errorLogin) { errorLogin.hidden = true; }
        vistaMetodos.hidden = cual !== 'metodos';
        vistaCorreo.hidden = cual !== 'correo';
        if (vistaQr) { vistaQr.hidden = cual !== 'qr'; }

        if (subtituloAuth) {
            if (cual === 'correo') {
                subtituloAuth.textContent = 'Ingresa con tu correo y contraseña';
            } else if (cual === 'qr') {
                subtituloAuth.textContent = 'Vincula un detector nuevo';
            } else {
                subtituloAuth.textContent = 'Elige un método seguro para continuar';
            }
        }
        if (cual === 'correo') {
            var campoEmail = document.getElementById('email');
            if (campoEmail) { campoEmail.focus(); }
        } else if (cual === 'qr') {
            var campoCodigo = document.getElementById('codigo_caja');
            if (campoCodigo) { campoCodigo.focus(); }
        }
    }

    if (abrirCorreo) {
        abrirCorreo.addEventListener('click', function (e) {
            e.preventDefault();
            cambiarVistaLogin('correo');
        });
    }
    if (abrirQr) {
        abrirQr.addEventListener('click', function () {
            cambiarVistaLogin('qr');
        });
    }
    if (volverMetodos) {
        volverMetodos.addEventListener('click', function () {
            cambiarVistaLogin('metodos');
        });
    }
    if (volverDesdeQr) {
        volverDesdeQr.addEventListener('click', function () {
            cambiarVistaLogin('metodos');
        });
    }

    // Mostrar u ocultar contraseña
    var botonOjo = document.getElementById('toggle-clave');
    var inputClave = document.getElementById('clave');
    var usoOjo = document.getElementById('icono-ojo-uso');
    if (botonOjo && inputClave && usoOjo) {
        botonOjo.addEventListener('click', function () {
            var visible = inputClave.type === 'text';
            inputClave.type = visible ? 'password' : 'text';
            usoOjo.setAttribute('href', visible ? '#i-ojo' : '#i-ojo-off');
        });
    }

    // En perfil.php si está en 127.0.0.1 actualiza el enlace hacia localhost
    var avisoLocalhost = document.getElementById('passkey-aviso-localhost');
    if (avisoLocalhost && window.location.hostname === '127.0.0.1') {
        var enlaceLocal = avisoLocalhost.querySelector('a');
        if (enlaceLocal) {
            enlaceLocal.href = window.location.protocol + '//localhost'
                + (window.location.port ? ':' + window.location.port : '')
                + window.location.pathname + window.location.search + window.location.hash;
        }
        avisoLocalhost.hidden = false;
    }

    // ------------------------------------------------------------------
    //  1. Botón "Acceso rápido" en login.php
    // ------------------------------------------------------------------
    var botonLogin = document.getElementById('boton-passkey-login');

    function iniciarAccesoRapido() {
        if (!botonLogin) { return; }
        if (window.location.hostname === '127.0.0.1') {
            // En desarrollo local redirige automáticamente a localhost (requerido por WebAuthn)
            var sep = window.location.search ? '&' : '?';
            window.location.href = window.location.protocol + '//localhost'
                + (window.location.port ? ':' + window.location.port : '')
                + window.location.pathname + window.location.search + sep + 'acceso_rapido=1';
            return;
        }
        if (!soportado) {
            if (errorLogin) {
                errorLogin.textContent = 'Este navegador no soporta Acceso rápido biométrico. Usa Google o tu correo.';
                errorLogin.hidden = false;
            }
            return;
        }

        var csrfLogin = botonLogin.dataset.csrf;
        var volverLogin = botonLogin.dataset.volver || 'panel.php';
        if (errorLogin) {
            errorLogin.hidden = true;
            errorLogin.textContent = '';
        }
        botonLogin.disabled = true;

        postJson({ accion: 'login_opciones', csrf: csrfLogin })
            .then(function (resp) {
                if (!resp.ok) {
                    throw new Error(resp.error || 'No se pudo iniciar el acceso rápido.');
                }
                var pub = resp.opciones;
                pub.challenge = b64urlABytes(pub.challenge);
                return navigator.credentials.get({ publicKey: pub });
            })
            .then(function (credencial) {
                var casillaRecordar = document.getElementById('recordar');
                return postJson({
                    accion: 'login_verificar',
                    csrf: csrfLogin,
                    volver: volverLogin,
                    recordar: !casillaRecordar || casillaRecordar.checked ? 1 : 0,
                    id: bytesAB64url(credencial.rawId),
                    clientDataJSON: bytesAB64url(credencial.response.clientDataJSON),
                    authenticatorData: bytesAB64url(credencial.response.authenticatorData),
                    signature: bytesAB64url(credencial.response.signature)
                });
            })
            .then(function (verificacion) {
                if (!verificacion.ok) {
                    throw new Error(verificacion.error || 'No se pudo verificar el acceso rápido.');
                }
                window.location.href = verificacion.redirigir || 'panel.php';
            })
            .catch(function (err) {
                botonLogin.disabled = false;
                if (err && (err.name === 'NotAllowedError' || err.name === 'AbortError')) {
                    return;
                }
                if (errorLogin) {
                    errorLogin.textContent = (err && err.message) ? err.message : 'No hay un Acceso rápido configurado en este dispositivo. Entra con tu correo y actívalo en Perfil.';
                    errorLogin.hidden = false;
                }
            });
    }

    if (botonLogin) {
        botonLogin.addEventListener('click', iniciarAccesoRapido);
        if (window.location.search.indexOf('acceso_rapido=1') !== -1 && window.location.hostname === 'localhost') {
            iniciarAccesoRapido();
        }
    }

    // ------------------------------------------------------------------
    //  2. Activar Acceso rápido en perfil.php
    // ------------------------------------------------------------------
    var botonRegistrar = document.getElementById('boton-passkey-registrar');
    var campoNombre = document.getElementById('passkey-nombre');
    var errorRegistro = document.getElementById('passkey-registro-error');

    if (campoNombre && !campoNombre.value) {
        campoNombre.value = nombreDispositivoSugerido();
    }

    if (botonRegistrar) {
        if (!soportado) {
            botonRegistrar.disabled = true;
            if (errorRegistro) {
                errorRegistro.textContent = 'Este navegador no soporta Acceso rápido biométrico.';
                errorRegistro.hidden = false;
            }
            return;
        }

        var csrfPerfil = botonRegistrar.dataset.csrf;
        botonRegistrar.addEventListener('click', function () {
            if (errorRegistro) {
                errorRegistro.hidden = true;
                errorRegistro.textContent = '';
            }
            botonRegistrar.disabled = true;

            postJson({ accion: 'registro_opciones', csrf: csrfPerfil })
                .then(function (resp) {
                    if (!resp.ok) {
                        throw new Error(resp.error || 'No se pudo iniciar la configuración.');
                    }
                    var pub = resp.opciones;
                    pub.challenge = b64urlABytes(pub.challenge);
                    pub.user.id = b64urlABytes(pub.user.id);
                    pub.excludeCredentials = (pub.excludeCredentials || []).map(function (c) {
                        return { type: c.type, id: b64urlABytes(c.id) };
                    });
                    return navigator.credentials.create({ publicKey: pub });
                })
                .then(function (credencial) {
                    if (typeof credencial.response.getPublicKey !== 'function') {
                        throw new Error('Actualiza tu navegador para usar Acceso rápido.');
                    }
                    var spki = credencial.response.getPublicKey();
                    var authData = credencial.response.getAuthenticatorData();
                    var alg = typeof credencial.response.getPublicKeyAlgorithm === 'function'
                        ? credencial.response.getPublicKeyAlgorithm()
                        : -7;
                    if (!spki || !authData) {
                        throw new Error('El navegador no entregó las credenciales de seguridad.');
                    }
                    return postJson({
                        accion: 'registro_guardar',
                        csrf: csrfPerfil,
                        nombre: campoNombre ? campoNombre.value.trim() : nombreDispositivoSugerido(),
                        id: bytesAB64url(credencial.rawId),
                        alg: alg,
                        publicKey: bytesAB64url(spki),
                        clientDataJSON: bytesAB64url(credencial.response.clientDataJSON),
                        authenticatorData: bytesAB64url(authData)
                    });
                })
                .then(function (guardado) {
                    if (!guardado.ok) {
                        throw new Error(guardado.error || 'No se pudo activar el acceso rápido.');
                    }
                    window.location.hash = 'passkeys';
                    window.location.reload();
                })
                .catch(function (err) {
                    botonRegistrar.disabled = false;
                    if (err && (err.name === 'NotAllowedError' || err.name === 'AbortError')) {
                        return;
                    }
                    if (errorRegistro) {
                        var msg = (err && err.name === 'InvalidStateError')
                            ? 'Este dispositivo ya tiene Acceso rápido activado para tu cuenta.'
                            : ((err && err.message) ? err.message : 'No se pudo activar el acceso rápido.');
                        errorRegistro.textContent = msg;
                        errorRegistro.hidden = false;
                    }
                });
        });
    }
})();
