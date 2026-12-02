// =====================================================================
//  panel.js - Actualiza el estado visual de cada equipo en "Mis hogares" cada 5 s
// =====================================================================
(function () {
    'use strict';

    var INTERVALO_MS = 5000;
    var entero = new Intl.NumberFormat('es-CL', { maximumFractionDigits: 0 });
    var decimal = new Intl.NumberFormat('es-CL', { minimumFractionDigits: 1, maximumFractionDigits: 1 });

    function resumenAire(equipo) {
        if (equipo.ts === null) {
            return 'Sin lecturas aún';
        }
        var gas = Number(equipo.gas || 0);
        var umbral = Math.max(1, Number(equipo.umbral || 700));
        if (equipo.estado === 'peligro' || gas >= umbral) {
            return '¡Gas sobre límite!';
        }
        if (gas >= Math.round(umbral * 0.65)) {
            return 'Aire en precaución';
        }
        return 'Aire limpio';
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
                        var txtEstado = enlace.querySelector('.equipo-estado-texto');
                        if (txtEstado) { txtEstado.textContent = equipo.estado_texto; }

                        var txtAire = enlace.querySelector('.equipo-aire-texto');
                        if (txtAire) { txtAire.textContent = resumenAire(equipo); }

                        var txtTemp = enlace.querySelector('.equipo-temp-texto');
                        if (txtTemp) {
                            txtTemp.textContent = equipo.temperatura !== null ? (decimal.format(equipo.temperatura) + ' °C') : '– °C';
                        }

                        var txtHum = enlace.querySelector('.equipo-hum-texto');
                        if (txtHum) {
                            txtHum.textContent = equipo.humedad !== null ? (entero.format(equipo.humedad) + ' %') : '– %';
                        }

                        if (equipo.estado === 'peligro') { hayPeligro = true; }
                    });
                });
                document.title = (hayPeligro ? 'PELIGRO - ' : '') + document.title.replace(/^PELIGRO - /, '');
            })
            .catch(function () {})
            .finally(function () { setTimeout(actualizar, INTERVALO_MS); });
    }

    setTimeout(actualizar, INTERVALO_MS);
})();
