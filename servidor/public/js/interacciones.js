// =====================================================================
//  interacciones.js - Micro-interacciones globales de GasSafe:
//  1. Entrada escalonada fluida de tarjetas al abrir cualquier vista
//  2. Efecto de brillo suave ("spotlight") siguiendo el cursor sobre tarjetas
//  3. Tarjetas interactivas clicables que llevan y resaltan su gráfico/sección
// =====================================================================
(function () {
    'use strict';

    var reducir = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    // 1. Entrada escalonada (se limpia al terminar para no interferir con :hover transform)
    if (!reducir) {
        var bloques = document.querySelectorAll(
            '.estado, .tarjeta-medidor, .metrica-tarjeta, .tarjeta-grafico, .equipo, .hogar, .auth-caja, .contenido > .tarjeta, .columnas > .tarjeta, .pila > .tarjeta'
        );
        var vistos = [];
        bloques.forEach(function (el) {
            if (el.hidden || vistos.indexOf(el) !== -1) { return; }
            // Si un .equipo está dentro de .hogar, animamos ambos con orden progresivo
            vistos.push(el);
        });
        vistos.forEach(function (el, idx) {
            el.style.setProperty('--orden', String(Math.min(idx, 9)));
            el.classList.add('anim-entrada');
            el.addEventListener('animationend', function limpiar(ev) {
                if (ev.target !== el) { return; }
                el.classList.remove('anim-entrada');
                el.style.removeProperty('--orden');
                el.removeEventListener('animationend', limpiar);
            });
        });
    }

    // 2. Brillo suave ("spotlight") siguiendo el puntero en tarjetas interactivas
    if (!reducir && window.matchMedia && window.matchMedia('(hover: hover)').matches) {
        var pendiente = false;
        var ultimoEvento = null;
        var tarjetaActiva = null;

        document.addEventListener('pointermove', function (e) {
            ultimoEvento = e;
            if (pendiente) { return; }
            pendiente = true;
            requestAnimationFrame(function () {
                pendiente = false;
                if (!ultimoEvento || !ultimoEvento.target || !ultimoEvento.target.closest) { return; }
                var card = ultimoEvento.target.closest('.metrica-tarjeta, .tarjeta-medidor, .tarjeta-grafico, .equipo');
                if (!card) {
                    tarjetaActiva = null;
                    return;
                }
                tarjetaActiva = card;
                var rect = card.getBoundingClientRect();
                var x = Math.round(ultimoEvento.clientX - rect.left);
                var y = Math.round(ultimoEvento.clientY - rect.top);
                card.style.setProperty('--mx', x + 'px');
                card.style.setProperty('--my', y + 'px');
            });
        }, { passive: true });
    }

    // 3. Tarjetas de métricas conectadas con su gráfico o tabla ([data-ir-a])
    document.querySelectorAll('[data-ir-a]').forEach(function (tarjeta) {
        tarjeta.setAttribute('tabindex', '0');
        tarjeta.setAttribute('role', 'button');

        function activarDestino(evento) {
            // No interceptar clics sobre botones internos (como "¿Qué es?") o enlaces
            if (evento.target && evento.target.closest && evento.target.closest('button, a, input, summary')) {
                return;
            }
            var idDestino = tarjeta.getAttribute('data-ir-a');
            var destino = idDestino ? document.getElementById(idDestino) : null;
            if (!destino) { return; }

            // Si el destino es un <details> cerrado (ej. tabla de lecturas), lo abre
            if (destino.tagName === 'DETAILS' && !destino.open) {
                destino.open = true;
            }

            destino.scrollIntoView({ behavior: reducir ? 'auto' : 'smooth', block: 'center' });
            destino.classList.remove('tarjeta-destello');
            void destino.offsetWidth;
            destino.classList.add('tarjeta-destello');
            setTimeout(function () {
                destino.classList.remove('tarjeta-destello');
            }, 1300);
        }

        tarjeta.addEventListener('click', activarDestino);
        tarjeta.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') {
                if (e.target === tarjeta) {
                    e.preventDefault();
                    activarDestino(e);
                }
            }
        });
    });
})();
