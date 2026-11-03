// =====================================================================
//  panel.js - Actualiza el estado de cada equipo en "Mis hogares" cada 5 s
// =====================================================================
(function () {
    'use strict';

    var INTERVALO_MS = 5000;
    var entero = new Intl.NumberFormat('es-CL', { maximumFractionDigits: 0 });
    var decimal = new Intl.NumberFormat('es-CL', { minimumFractionDigits: 1, maximumFractionDigits: 1 });

    function textoLectura(equipo) {
        if (equipo.ts === null) {
            return 'Esperando la primera lectura';
        }
        var partes = ['Gas ' + entero.format(equipo.gas)];
        if (equipo.temperatura !== null) { partes.push(decimal.format(equipo.temperatura) + ' °C'); }
        if (equipo.humedad !== null) { partes.push(entero.format(equipo.humedad) + ' %'); }
        return partes.join(' · ');
    }

    function actualizar() {
        fetch('api.php?panel=1', { cache: 'no-store', credentials: 'same-origin' })
            .then(function (respuesta) {
                if (respuesta.status === 401) {
                    window.location.href = 'login.php';
                    return null;
                }
                return respuesta.ok ? respuesta.json() : null;
            })
            .then(function (datos) {
                if (!datos || !datos.ok) { return; }
                var hayPeligro = false;
                datos.hogares.forEach(function (hogar) {
                    hogar.equipos.forEach(function (equipo) {
                        var enlace = document.querySelector('[data-equipo="' + equipo.id + '"]');
                        if (!enlace) { return; }
                        enlace.dataset.estado = equipo.estado;
                        enlace.querySelector('.equipo-estado-texto').textContent = equipo.estado_texto;
                        enlace.querySelector('.equipo-lectura').textContent = textoLectura(equipo);
                        if (equipo.estado === 'peligro') { hayPeligro = true; }
                    });
                });
                document.title = (hayPeligro ? 'PELIGRO - ' : '') + document.title.replace(/^PELIGRO - /, '');
            })
            .catch(function () { /* sin red: se reintenta en el próximo ciclo */ })
            .finally(function () { setTimeout(actualizar, INTERVALO_MS); });
    }

    setTimeout(actualizar, INTERVALO_MS);
})();
