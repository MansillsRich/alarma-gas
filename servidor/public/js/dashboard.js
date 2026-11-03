// =====================================================================
//  dashboard.js - Consulta api.php cada 2 s y actualiza la página.
//  Sin frameworks: JavaScript del navegador + Chart.js para los gráficos.
// =====================================================================
(function () {
    'use strict';

    var INTERVALO_MS = 2000;          // cada cuánto se consulta el estado (la ficha pide < 5 s)
    var CADA_CUANTO_SERIE = 5;        // la serie de los gráficos se pide 1 de cada 5 consultas (10 s)
    var tablero = document.getElementById('tablero');
    var DISPOSITIVO = tablero.dataset.dispositivo;
    var TEMP_ALERTA = Number(tablero.dataset.tempAlerta) || 40;

    var formatoEntero = new Intl.NumberFormat('es-CL', { maximumFractionDigits: 0 });
    var formatoDecimal = new Intl.NumberFormat('es-CL', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
    var formatoHora = new Intl.DateTimeFormat('es-CL', { hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' });
    var formatoHoraCorta = new Intl.DateTimeFormat('es-CL', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
    var formatoFecha = new Intl.DateTimeFormat('es-CL', { day: 'numeric', month: 'short' });

    var minutos = 15;
    var consultas = 0;
    var ultimoEstadoMostrado = '';
    var graficoTemperatura = null;
    var graficoGas = null;
    var umbralActual = 1800;
    var tituloOriginal = document.title;

    function $(id) { return document.getElementById(id); }

    // ------------------------------------------------------------------
    //  Medidor de aguja (SVG)
    // ------------------------------------------------------------------
    var MEDIDOR = { cx: 120, cy: 118, r: 92, inicio: -120, fin: 120, maximo: 4095 };

    function puntoPolar(grados, radio) {
        var rad = grados * Math.PI / 180;
        return [MEDIDOR.cx + radio * Math.sin(rad), MEDIDOR.cy - radio * Math.cos(rad)];
    }

    function caminoArco(desde, hasta, radio) {
        var a = puntoPolar(desde, radio);
        var b = puntoPolar(hasta, radio);
        var grande = (hasta - desde) > 180 ? 1 : 0;
        return 'M' + a[0].toFixed(2) + ' ' + a[1].toFixed(2) +
               ' A' + radio + ' ' + radio + ' 0 ' + grande + ' 1 ' + b[0].toFixed(2) + ' ' + b[1].toFixed(2);
    }

    function anguloDe(valor) {
        var v = Math.max(0, Math.min(MEDIDOR.maximo, valor));
        return MEDIDOR.inicio + (v / MEDIDOR.maximo) * (MEDIDOR.fin - MEDIDOR.inicio);
    }

    function dibujarMarcasMedidor() {
        var grupo = $('medidor-marcas');
        var ns = 'http://www.w3.org/2000/svg';
        [0, 1000, 2000, 3000, 4000].forEach(function (valor) {
            var angulo = anguloDe(valor);
            var exterior = puntoPolar(angulo, MEDIDOR.r + 9);
            var interior = puntoPolar(angulo, MEDIDOR.r + 4);
            var marca = document.createElementNS(ns, 'line');
            marca.setAttribute('x1', exterior[0]);
            marca.setAttribute('y1', exterior[1]);
            marca.setAttribute('x2', interior[0]);
            marca.setAttribute('y2', interior[1]);
            marca.setAttribute('class', 'medidor-marca');
            grupo.appendChild(marca);

            // La etiqueta va por fuera del arco y se alinea hacia afuera para no tocarlo
            var pos = puntoPolar(angulo, MEDIDOR.r + 13);
            var seno = Math.sin(angulo * Math.PI / 180);
            var coseno = Math.cos(angulo * Math.PI / 180);
            var ancla = seno < -0.3 ? 'end' : (seno > 0.3 ? 'start' : 'middle');
            var texto = document.createElementNS(ns, 'text');
            texto.setAttribute('x', pos[0]);
            texto.setAttribute('y', pos[1] + 4 - 7 * coseno);
            texto.setAttribute('text-anchor', ancla);
            texto.setAttribute('class', 'medidor-etiqueta');
            texto.textContent = formatoEntero.format(valor);
            grupo.appendChild(texto);
        });
        $('medidor-pista').setAttribute('d', caminoArco(MEDIDOR.inicio, MEDIDOR.fin, MEDIDOR.r));
    }

    function actualizarMedidor(gas, umbral) {
        var anguloUmbral = anguloDe(umbral);
        $('medidor-zona').setAttribute('d', caminoArco(anguloUmbral, MEDIDOR.fin, MEDIDOR.r));

        var a = puntoPolar(anguloUmbral, MEDIDOR.r + 10);
        var b = puntoPolar(anguloUmbral, MEDIDOR.r - 10);
        var linea = $('medidor-umbral');
        linea.setAttribute('x1', a[0]);
        linea.setAttribute('y1', a[1]);
        linea.setAttribute('x2', b[0]);
        linea.setAttribute('y2', b[1]);

        var arco = $('medidor-arco');
        if (gas === null || gas < 1) {
            arco.setAttribute('d', '');
        } else {
            arco.setAttribute('d', caminoArco(MEDIDOR.inicio, anguloDe(gas), MEDIDOR.r));
        }
        $('medidor-aguja').style.transform = 'rotate(' + anguloDe(gas || 0) + 'deg)';
        $('medidor-valor').textContent = gas === null ? '–' : formatoEntero.format(gas);
        document.querySelector('.medidor').dataset.alerta = (gas !== null && gas >= umbral) ? 'si' : 'no';
        $('medidor-nota').textContent = 'Lectura del sensor MQ-2 (0 a 4.095). Alerta desde ' + formatoEntero.format(umbral) + '.';
        $('medidor-titulo').textContent = gas === null
            ? 'Nivel de gas sin datos'
            : 'Nivel de gas ' + formatoEntero.format(gas) + ' de 4.095, umbral ' + formatoEntero.format(umbral);
    }

    // ------------------------------------------------------------------
    //  Utilidades de texto
    // ------------------------------------------------------------------
    function haceCuanto(segundos) {
        if (segundos < 5) { return 'recién'; }
        if (segundos < 60) { return 'hace ' + segundos + ' s'; }
        var min = Math.floor(segundos / 60);
        if (min < 60) { return 'hace ' + min + ' min'; }
        var horas = Math.floor(min / 60);
        if (horas < 48) { return 'hace ' + horas + ' h'; }
        return 'hace ' + Math.floor(horas / 24) + ' días';
    }

    function horaEvento(ts) {
        var fecha = new Date(ts * 1000);
        var hoy = new Date();
        if (fecha.toDateString() === hoy.toDateString()) {
            return 'Hoy, ' + formatoHora.format(fecha);
        }
        return formatoFecha.format(fecha) + ', ' + formatoHoraCorta.format(fecha);
    }

    function icono(id, clase) {
        var ns = 'http://www.w3.org/2000/svg';
        var svg = document.createElementNS(ns, 'svg');
        svg.setAttribute('class', 'icono ' + (clase || ''));
        svg.setAttribute('aria-hidden', 'true');
        var uso = document.createElementNS(ns, 'use');
        uso.setAttribute('href', '#' + id);
        svg.appendChild(uso);
        return svg;
    }

    function ponerContenido(elemento, nodos) {
        while (elemento.firstChild) { elemento.removeChild(elemento.firstChild); }
        nodos.forEach(function (nodo) {
            elemento.appendChild(typeof nodo === 'string' ? document.createTextNode(nodo) : nodo);
        });
    }

    // ------------------------------------------------------------------
    //  Banda de estado
    // ------------------------------------------------------------------
    function decidirEstado(datos) {
        if (!datos) {
            return ['error', 'i-sin-senal', 'No se pudo contactar al servidor',
                'Revisa tu conexión a internet. La página reintenta sola cada 2 segundos.'];
        }
        var u = datos.ultima;
        if (!u) {
            return ['sin-datos', 'i-reloj', 'Esperando la primera lectura',
                'Enciende el equipo y verifica que esté conectado al WiFi. Los datos aparecerán aquí apenas lleguen.'];
        }
        if (!datos.en_linea) {
            var antes = u.alarma ? ' En ese momento había gas sobre el umbral.' : '';
            return ['sin-conexion', 'i-sin-senal', 'Sin conexión con el equipo',
                'La última lectura llegó ' + haceCuanto(datos.ahora - u.ts) + '.' + antes +
                ' Revisa que el equipo tenga corriente y WiFi.'];
        }
        if (u.alarma) {
            return ['peligro', 'i-peligro', 'PELIGRO: gas detectado',
                'Abre puertas y ventanas, no enciendas luces ni fuego y cierra la llave del gas si es seguro hacerlo. Sal de la casa y llama a Bomberos (132) desde afuera.'];
        }
        if (u.calentando) {
            return ['calentando', 'i-reloj', 'Sensor de gas calentando',
                'Las lecturas de gas se estabilizan durante los primeros minutos después de encender el equipo.'];
        }
        if (u.temperatura !== null && u.temperatura >= TEMP_ALERTA) {
            return ['calor', 'i-calor', 'Temperatura alta',
                'Se registran ' + formatoDecimal.format(u.temperatura) + ' °C. El nivel de gas es normal.'];
        }
        return ['normal', 'i-ok', 'Todo normal',
            'El nivel de gas está bajo el umbral de alerta.'];
    }

    function actualizarEstado(datos) {
        var e = decidirEstado(datos);
        var clave = e.join('|');
        if (clave === ultimoEstadoMostrado) { return; }   // evita repetir el anuncio a lectores de pantalla
        ultimoEstadoMostrado = clave;

        $('estado').dataset.estado = e[0];
        $('estado-uso').setAttribute('href', '#' + e[1]);
        $('estado-titulo').textContent = e[2];
        $('estado-detalle').textContent = e[3];
        $('emergencia').hidden = e[0] !== 'peligro';
        document.title = e[0] === 'peligro' ? 'PELIGRO - ' + tituloOriginal : tituloOriginal;
    }

    function actualizarConexion(datos) {
        var caja = $('conexion');
        var texto = $('conexion-texto');
        if (!datos) {
            caja.dataset.estado = 'sin-conexion';
            texto.textContent = 'Servidor no disponible';
        } else if (!datos.ultima) {
            caja.dataset.estado = 'cargando';
            texto.textContent = 'Sin lecturas todavía';
        } else if (datos.en_linea) {
            caja.dataset.estado = 'en-linea';
            texto.textContent = 'Equipo en línea';
        } else {
            caja.dataset.estado = 'sin-conexion';
            texto.textContent = 'Equipo sin conexión';
        }
    }

    // ------------------------------------------------------------------
    //  Lecturas actuales
    // ------------------------------------------------------------------
    function textoSenal(rssi) {
        if (rssi === null || rssi === undefined) { return 'Sin dato'; }
        var calidad = rssi >= -60 ? 'buena' : (rssi >= -75 ? 'regular' : 'débil');
        return calidad.charAt(0).toUpperCase() + calidad.slice(1) + ' (' + rssi + ' dBm)';
    }

    function actualizarLecturas(datos) {
        var u = datos.ultima;
        if (!u) {
            actualizarMedidor(null, umbralActual);
            return;
        }
        umbralActual = u.umbral;
        actualizarMedidor(u.gas, u.umbral);

        if (u.temperatura === null) {
            ponerContenido($('temperatura'), ['Sin dato']);
        } else if (u.temperatura >= TEMP_ALERTA) {
            ponerContenido($('temperatura'), [icono('i-calor', 'icono-serio'), formatoDecimal.format(u.temperatura) + ' °C']);
        } else {
            ponerContenido($('temperatura'), [formatoDecimal.format(u.temperatura) + ' °C']);
        }

        $('humedad').textContent = u.humedad === null ? 'Sin dato' : formatoEntero.format(u.humedad) + ' %';
        $('ultima-lectura').textContent = haceCuanto(Math.max(0, datos.ahora - u.ts));
        $('senal').textContent = textoSenal(u.rssi);
    }

    function actualizarEventos(eventos) {
        var lista = $('eventos');
        var iconos = {
            alarma: 'i-peligro', gas_normal: 'i-ok', reinicio: 'i-reinicio',
            desconexion: 'i-sin-senal', conexion: 'i-ok'
        };
        while (lista.firstChild) { lista.removeChild(lista.firstChild); }
        eventos.forEach(function (ev) {
            var item = document.createElement('li');
            item.className = 'evento';
            item.dataset.tipo = ev.tipo;
            item.appendChild(icono(iconos[ev.tipo] || 'i-reloj'));
            var hora = document.createElement('span');
            hora.className = 'evento-hora';
            hora.textContent = horaEvento(ev.ts);
            var detalle = document.createElement('span');
            detalle.className = 'evento-detalle';
            detalle.textContent = ev.detalle;
            item.appendChild(hora);
            item.appendChild(detalle);
            lista.appendChild(item);
        });
        $('eventos-vacio').hidden = eventos.length > 0;
    }

    function actualizarTabla(filas) {
        var cuerpo = $('tabla-lecturas');
        while (cuerpo.firstChild) { cuerpo.removeChild(cuerpo.firstChild); }
        filas.forEach(function (f) {
            var tr = document.createElement('tr');
            [
                formatoHora.format(new Date(f.ts * 1000)),
                formatoEntero.format(f.gas),
                f.temperatura === null ? 'Sin dato' : formatoDecimal.format(f.temperatura) + ' °C',
                f.humedad === null ? 'Sin dato' : formatoEntero.format(f.humedad) + ' %',
                f.alarma ? 'Gas detectado' : 'Normal'
            ].forEach(function (valor) {
                var td = document.createElement('td');
                td.textContent = valor;
                tr.appendChild(td);
            });
            cuerpo.appendChild(tr);
        });
    }

    // ------------------------------------------------------------------
    //  Gráficos (Chart.js)
    // ------------------------------------------------------------------
    function color(variable) {
        return getComputedStyle(document.documentElement).getPropertyValue(variable).trim();
    }

    // Línea vertical que sigue al cursor (crosshair)
    var pluginCruz = {
        id: 'cruz',
        afterDatasetsDraw: function (chart) {
            var activos = chart.tooltip && chart.tooltip.getActiveElements();
            if (!activos || !activos.length) { return; }
            var x = activos[0].element.x;
            var area = chart.chartArea;
            var ctx = chart.ctx;
            ctx.save();
            ctx.strokeStyle = color('--tenue');
            ctx.lineWidth = 1;
            ctx.beginPath();
            ctx.moveTo(x, area.top);
            ctx.lineTo(x, area.bottom);
            ctx.stroke();
            ctx.restore();
        }
    };

    // Línea horizontal con el umbral de alarma en el gráfico de gas
    var pluginUmbral = {
        id: 'umbral',
        afterDatasetsDraw: function (chart) {
            if (chart.canvas.id !== 'grafico-gas') { return; }
            var y = chart.scales.y.getPixelForValue(umbralActual);
            var area = chart.chartArea;
            if (y < area.top || y > area.bottom) { return; }
            var ctx = chart.ctx;
            ctx.save();
            ctx.strokeStyle = color('--critico');
            ctx.lineWidth = 1.5;
            ctx.beginPath();
            ctx.moveTo(area.left, y);
            ctx.lineTo(area.right, y);
            ctx.stroke();
            // Etiqueta a la izquierda con un borde del color del fondo, para leerse aunque la cruce la línea
            var etiqueta = 'Umbral ' + formatoEntero.format(umbralActual);
            ctx.font = '12px ' + color('--fuente');
            ctx.textAlign = 'left';
            ctx.lineJoin = 'round';
            ctx.lineWidth = 4;
            ctx.strokeStyle = color('--papel');
            ctx.strokeText(etiqueta, area.left + 6, y - 7);
            ctx.fillStyle = color('--tinta-2');
            ctx.fillText(etiqueta, area.left + 6, y - 7);
            ctx.restore();
        }
    };

    function opcionesGrafico(etiqueta, unidad, decimales) {
        return {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            parsing: false,
            normalized: true,
            interaction: { mode: 'index', axis: 'x', intersect: false },
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: color('--superficie'),
                    titleColor: color('--tinta-2'),
                    bodyColor: color('--tinta'),
                    borderColor: color('--linea'),
                    borderWidth: 1,
                    padding: 10,
                    displayColors: false,
                    titleFont: { family: color('--fuente'), size: 12, weight: 'normal' },
                    bodyFont: { family: color('--fuente'), size: 15, weight: 'bold' },
                    callbacks: {
                        title: function (items) { return formatoHora.format(new Date(items[0].parsed.x)); },
                        label: function (item) {
                            var f = decimales ? formatoDecimal : formatoEntero;
                            return f.format(item.parsed.y) + unidad + '  ' + etiqueta;
                        }
                    }
                }
            },
            scales: {
                x: {
                    type: 'linear',
                    grid: { color: color('--linea'), drawTicks: false },
                    border: { display: false },
                    ticks: {
                        color: color('--tenue'),
                        font: { family: color('--fuente'), size: 12 },
                        maxTicksLimit: 6,
                        padding: 8,
                        maxRotation: 0,
                        callback: function (valor) { return formatoHoraCorta.format(new Date(valor)); }
                    }
                },
                y: {
                    grid: { color: color('--linea'), drawTicks: false },
                    border: { display: false },
                    ticks: {
                        color: color('--tenue'),
                        font: { family: color('--fuente'), size: 12 },
                        maxTicksLimit: 5,
                        padding: 8,
                        callback: function (valor) {
                            return Number.isInteger(valor) ? formatoEntero.format(valor) : formatoDecimal.format(valor);
                        }
                    }
                }
            }
        };
    }

    function conjunto(variableColor) {
        return {
            data: [],
            borderColor: color(variableColor),
            backgroundColor: color(variableColor),
            borderWidth: 2,
            borderJoinStyle: 'round',
            borderCapStyle: 'round',
            pointRadius: 0,
            pointHoverRadius: 5,
            pointHoverBorderWidth: 2,
            pointHoverBorderColor: color('--papel'),
            tension: 0.2,
            spanGaps: false
        };
    }

    function crearGraficos() {
        if (typeof Chart === 'undefined') { return; }
        var opcionesTemp = opcionesGrafico('temperatura', ' °C', true);
        opcionesTemp.scales.y.grace = 1;          // 1 °C de aire arriba y abajo para no exagerar variaciones mínimas
        graficoTemperatura = new Chart($('grafico-temperatura'), {
            type: 'line',
            data: { datasets: [conjunto('--serie-temp')] },
            options: opcionesTemp,
            plugins: [pluginCruz]
        });

        var opcionesGas = opcionesGrafico('gas', '', false);
        opcionesGas.scales.y.min = 0;
        opcionesGas.scales.y.suggestedMax = 2500;
        graficoGas = new Chart($('grafico-gas'), {
            type: 'line',
            data: { datasets: [conjunto('--serie-gas')] },
            options: opcionesGas,
            plugins: [pluginCruz, pluginUmbral]
        });
    }

    // Convierte la serie en puntos {x, y} e inserta cortes donde faltaron datos,
    // para que el gráfico no una con una recta un período en que el equipo estuvo apagado.
    function puntos(serie, campo, tramo) {
        var resultado = [];
        var anterior = null;
        serie.forEach(function (p) {
            if (anterior !== null && p.ts - anterior > tramo * 3) {
                resultado.push({ x: (anterior + tramo) * 1000, y: null });
            }
            resultado.push({ x: p.ts * 1000, y: p[campo] });
            anterior = p.ts;
        });
        return resultado;
    }

    function actualizarGraficos(datos) {
        if (!graficoTemperatura || !graficoGas) { return; }
        var serie = datos.serie || [];
        var tramo = datos.tramo_s || 2;
        var desde = (datos.ahora - datos.minutos * 60) * 1000;
        var hasta = datos.ahora * 1000;

        [[graficoTemperatura, 'temperatura'], [graficoGas, 'gas']].forEach(function (par) {
            var grafico = par[0];
            var datosLinea = puntos(serie, par[1], tramo);
            grafico.data.datasets[0].data = datosLinea;
            grafico.options.scales.x.min = desde;
            grafico.options.scales.x.max = hasta;
            grafico.update('none');
            var hayDatos = datosLinea.some(function (p) { return p.y !== null; });
            var lienzo = grafico.canvas.parentNode;
            lienzo.querySelector('.vacio').hidden = hayDatos;
            lienzo.classList.remove('recargando');
        });
    }

    function aplicarTemaGraficos() {
        [[graficoTemperatura, '--serie-temp'], [graficoGas, '--serie-gas']].forEach(function (par) {
            var grafico = par[0];
            if (!grafico) { return; }
            var nuevas = opcionesGrafico('', '', false);
            grafico.data.datasets[0].borderColor = color(par[1]);
            grafico.data.datasets[0].backgroundColor = color(par[1]);
            grafico.data.datasets[0].pointHoverBorderColor = color('--papel');
            ['x', 'y'].forEach(function (eje) {
                grafico.options.scales[eje].grid.color = nuevas.scales[eje].grid.color;
                grafico.options.scales[eje].ticks.color = nuevas.scales[eje].ticks.color;
            });
            var t = grafico.options.plugins.tooltip;
            t.backgroundColor = nuevas.plugins.tooltip.backgroundColor;
            t.titleColor = nuevas.plugins.tooltip.titleColor;
            t.bodyColor = nuevas.plugins.tooltip.bodyColor;
            t.borderColor = nuevas.plugins.tooltip.borderColor;
            grafico.update('none');
        });
    }

    // ------------------------------------------------------------------
    //  Ciclo de consulta
    // ------------------------------------------------------------------
    function consultar(conSerie) {
        var url = 'api.php?id=' + encodeURIComponent(DISPOSITIVO) + (conSerie ? '&serie=1&minutos=' + minutos : '');
        var controlador = new AbortController();
        var limite = setTimeout(function () { controlador.abort(); }, 8000);

        return fetch(url, { cache: 'no-store', credentials: 'same-origin', signal: controlador.signal })
            .then(function (respuesta) {
                if (respuesta.status === 401) {
                    // La sesión expiró: volver a iniciar sesión y regresar a este equipo
                    window.location.href = 'login.php?volver=' + encodeURIComponent(window.location.pathname + window.location.search);
                    throw new Error('Sesión expirada');
                }
                if (!respuesta.ok) { throw new Error('HTTP ' + respuesta.status); }
                return respuesta.json();
            })
            .then(function (datos) {
                if (!datos.ok) { throw new Error(datos.error || 'Respuesta inválida'); }
                actualizarEstado(datos);
                actualizarConexion(datos);
                actualizarLecturas(datos);
                actualizarEventos(datos.eventos || []);
                if (conSerie) {
                    actualizarGraficos(datos);
                    actualizarTabla(datos.tabla || []);
                }
            })
            .catch(function () {
                actualizarEstado(null);
                actualizarConexion(null);
            })
            .finally(function () { clearTimeout(limite); });
    }

    function ciclo() {
        var conSerie = (consultas % CADA_CUANTO_SERIE) === 0;
        consultas++;
        consultar(conSerie).then(function () { setTimeout(ciclo, INTERVALO_MS); });
    }

    // Cambio de rango: pide la serie de inmediato y reinicia el conteo
    document.querySelectorAll('input[name="rango"]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            minutos = Number(radio.value);
            document.querySelectorAll('.lienzo').forEach(function (l) { l.classList.add('recargando'); });
            consultas = 1;
            consultar(true);
        });
    });

    // Si cambia el modo claro/oscuro del sistema, los gráficos toman los nuevos colores
    if (window.matchMedia) {
        var oscuro = window.matchMedia('(prefers-color-scheme: dark)');
        if (oscuro.addEventListener) {
            oscuro.addEventListener('change', aplicarTemaGraficos);
        }
    }

    dibujarMarcasMedidor();
    actualizarMedidor(null, umbralActual);
    crearGraficos();
    ciclo();
})();
