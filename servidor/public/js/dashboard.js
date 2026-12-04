// =====================================================================
//  dashboard.js - Consulta api.php cada 2 s y actualiza el panel visual
//  (medidor de aguja en lenguaje claro, tarjetas de clima y gráficos con área).
// =====================================================================
(function () {
    'use strict';

    var INTERVALO_MS = 2000;
    var CADA_CUANTO_SERIE = 5;
    var tablero = document.getElementById('tablero');
    if (!tablero) { return; }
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
    var umbralActual = 700;
    var tituloOriginal = document.title;

    function $(id) { return document.getElementById(id); }

    // ------------------------------------------------------------------
    //  Medidor de aguja (SVG) con etiquetas amigables
    // ------------------------------------------------------------------
    var MEDIDOR = { cx: 125, cy: 118, r: 90, inicio: -120, fin: 120, maximo: 4095 };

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

    function dibujarMarcasMedidor(umbral) {
        var grupo = $('medidor-marcas');
        while (grupo.firstChild) { grupo.removeChild(grupo.firstChild); }
        var ns = 'http://www.w3.org/2000/svg';

        var etiquetas = [
            { valor: 0, texto: 'Limpio 0' },
            { valor: umbral, texto: 'Alerta ' + formatoEntero.format(umbral) },
            { valor: MEDIDOR.maximo, texto: 'Máx. ' + formatoEntero.format(MEDIDOR.maximo) }
        ];

        etiquetas.forEach(function (item) {
            var angulo = anguloDe(item.valor);
            var exterior = puntoPolar(angulo, MEDIDOR.r + 10);
            var interior = puntoPolar(angulo, MEDIDOR.r + 3);
            var marca = document.createElementNS(ns, 'line');
            marca.setAttribute('x1', exterior[0]);
            marca.setAttribute('y1', exterior[1]);
            marca.setAttribute('x2', interior[0]);
            marca.setAttribute('y2', interior[1]);
            marca.setAttribute('class', 'medidor-marca');
            grupo.appendChild(marca);

            var pos = puntoPolar(angulo, MEDIDOR.r + 16);
            var seno = Math.sin(angulo * Math.PI / 180);
            var coseno = Math.cos(angulo * Math.PI / 180);
            var ancla = seno < -0.25 ? 'end' : (seno > 0.25 ? 'start' : 'middle');
            var texto = document.createElementNS(ns, 'text');
            texto.setAttribute('x', pos[0]);
            texto.setAttribute('y', pos[1] + 4 - 6 * coseno);
            texto.setAttribute('text-anchor', ancla);
            texto.setAttribute('class', 'medidor-etiqueta');
            texto.textContent = item.texto;
            grupo.appendChild(texto);
        });
        // Valores numéricos dentro del arco (cada 500)
        for (var v = 0; v <= MEDIDOR.maximo; v += 500) {
            var ang = anguloDe(v);
            var ini = puntoPolar(ang, MEDIDOR.r - 7);
            var fin = puntoPolar(ang, MEDIDOR.r - 14);
            var tick = document.createElementNS(ns, 'line');
            tick.setAttribute('x1', ini[0]);
            tick.setAttribute('y1', ini[1]);
            tick.setAttribute('x2', fin[0]);
            tick.setAttribute('y2', fin[1]);
            tick.setAttribute('class', 'medidor-marca');
            grupo.appendChild(tick);

            var p = puntoPolar(ang, MEDIDOR.r - 24);
            var num = document.createElementNS(ns, 'text');
            num.setAttribute('x', p[0]);
            num.setAttribute('y', p[1] + 3);
            num.setAttribute('text-anchor', 'middle');
            num.setAttribute('class', 'medidor-escala');
            num.textContent = v >= 1000 ? (v / 1000).toString().replace('.', ',') + 'k' : String(v);
            grupo.appendChild(num);
        }
        $('medidor-pista').setAttribute('d', caminoArco(MEDIDOR.inicio, MEDIDOR.fin, MEDIDOR.r));
    }

    var ultimoUmbralMarcas = null;

    function actualizarMedidor(gas, umbral, alarmaActiva) {
        if (ultimoUmbralMarcas !== umbral) {
            ultimoUmbralMarcas = umbral;
            dibujarMarcasMedidor(umbral);
        }

        var anguloUmbral = anguloDe(umbral);
        $('medidor-zona').setAttribute('d', caminoArco(anguloUmbral, MEDIDOR.fin, MEDIDOR.r));

        var a = puntoPolar(anguloUmbral, MEDIDOR.r + 11);
        var b = puntoPolar(anguloUmbral, MEDIDOR.r - 11);
        var linea = $('medidor-umbral');
        linea.setAttribute('x1', a[0]);
        linea.setAttribute('y1', a[1]);
        linea.setAttribute('x2', b[0]);
        linea.setAttribute('y2', b[1]);

        var arco = $('medidor-arco');
        var figMedidor = document.querySelector('.medidor');
        if (gas === null) {
            arco.setAttribute('d', '');
            $('medidor-aguja').style.transform = 'rotate(' + MEDIDOR.inicio + 'deg)';
            $('medidor-numero').textContent = '–';
        $('medidor-valor').textContent = '–';
            $('medidor-unidad').textContent = 'sin datos aún';
            figMedidor.dataset.alerta = 'no';
            figMedidor.dataset.nivel = 'normal';
            $('medidor-detalle').textContent = 'Esperando la primera lectura del detector.';
            $('medidor-titulo').textContent = 'Estado del aire sin datos';
            return;
        }

        if (gas < 1) {
            arco.setAttribute('d', '');
        } else {
            arco.setAttribute('d', caminoArco(MEDIDOR.inicio, anguloDe(gas), MEDIDOR.r));
        }
        $('medidor-aguja').style.transform = 'rotate(' + anguloDe(gas) + 'deg)';
        $('medidor-numero').textContent = formatoEntero.format(gas);

        var enPeligro = Boolean(alarmaActiva) || gas >= umbral;
        var enPrecaucion = !enPeligro && gas >= Math.round(umbral * 0.65);

        if (enPeligro) {
            $('medidor-valor').textContent = '¡PELIGRO!';
            $('medidor-unidad').textContent = 'Nivel ' + formatoEntero.format(gas) + ' · Límite ' + formatoEntero.format(umbral);
            figMedidor.dataset.alerta = 'si';
            figMedidor.dataset.nivel = 'peligro';
            $('medidor-detalle').textContent = '¡Se detectó gas sobre el límite seguro (' + formatoEntero.format(gas) + ' de ' + formatoEntero.format(umbral) + ')! Ventila de inmediato.';
        } else if (enPrecaucion) {
            $('medidor-valor').textContent = 'ATENCIÓN';
            $('medidor-unidad').textContent = 'Nivel ' + formatoEntero.format(gas) + ' · Límite ' + formatoEntero.format(umbral);
            figMedidor.dataset.alerta = 'no';
            figMedidor.dataset.nivel = 'atencion';
            $('medidor-detalle').textContent = 'El aire subió ligeramente (' + formatoEntero.format(gas) + '), aún bajo el límite de alerta (' + formatoEntero.format(umbral) + ').';
        } else {
            $('medidor-valor').textContent = 'SEGURO';
            $('medidor-unidad').textContent = 'Aire limpio (' + formatoEntero.format(gas) + ' / ' + formatoEntero.format(umbral) + ')';
            figMedidor.dataset.alerta = 'no';
            figMedidor.dataset.nivel = 'normal';
            $('medidor-detalle').textContent = 'El aire está limpio y lejos del nivel de alerta (' + formatoEntero.format(umbral) + ').';
        }

        $('medidor-titulo').textContent = 'Estado del aire: ' + $('medidor-valor').textContent + ' (' + formatoEntero.format(gas) + ', alerta en ' + formatoEntero.format(umbral) + ')';
    }

    // ------------------------------------------------------------------
    //  Utilidades legibles para todas las edades
    // ------------------------------------------------------------------
    function haceCuanto(segundos) {
        if (segundos < 5) { return 'En vivo'; }
        if (segundos < 60) { return 'Hace ' + segundos + ' s'; }
        var min = Math.floor(segundos / 60);
        if (min < 60) { return 'Hace ' + min + ' min'; }
        var horas = Math.floor(min / 60);
        if (horas < 48) { return 'Hace ' + horas + ' h'; }
        return 'Hace ' + Math.floor(horas / 24) + ' días';
    }

    function clasificarTemperatura(temp) {
        if (temp === null || temp === undefined) {
            return { etiqueta: 'Sin dato', clase: '', nota: 'Sensor sin lectura', pct: 0 };
        }
        var pct = Math.max(6, Math.min(100, Math.round((temp / 45) * 100)));
        if (temp >= TEMP_ALERTA) {
            return { etiqueta: '¡Calor alto!', clase: 'insignia-fallida', nota: 'Superó los ' + TEMP_ALERTA + ' °C recomendados', pct: pct };
        }
        if (temp >= 27) {
            return { etiqueta: 'Cálido', clase: 'insignia-aviso', nota: 'Ambiente caluroso en la habitación', pct: pct };
        }
        if (temp >= 17) {
            return { etiqueta: 'Agradable', clase: 'insignia-ok', nota: 'Temperatura cómoda para el hogar', pct: pct };
        }
        return { etiqueta: 'Fresco', clase: 'insignia-pendiente', nota: 'Ambiente frío o fresco', pct: pct };
    }

    function clasificarHumedad(hum) {
        if (hum === null || hum === undefined) {
            return { etiqueta: 'Sin dato', clase: '', nota: 'Sensor sin lectura', pct: 0 };
        }
        var pct = Math.max(5, Math.min(100, Math.round(hum)));
        if (hum > 68) {
            return { etiqueta: 'Húmedo', clase: 'insignia-pendiente', nota: 'Conviene ventilar un poco el ambiente', pct: pct };
        }
        if (hum >= 35) {
            return { etiqueta: 'Ideal', clase: 'insignia-ok', nota: 'Nivel cómodo y saludable (35 % – 68 %)', pct: pct };
        }
        return { etiqueta: 'Seco', clase: 'insignia-aviso', nota: 'Aire más seco de lo habitual', pct: pct };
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

    // ------------------------------------------------------------------
    //  Banda principal de estado
    // ------------------------------------------------------------------
    function decidirEstado(datos) {
        if (!datos) {
            return ['error', 'i-sin-senal', 'No pudimos conectar con el servidor',
                'Revisa tu conexión a internet. Seguiremos intentando cada 2 segundos.'];
        }
        var u = datos.ultima;
        if (!u) {
            return ['sin-datos', 'i-reloj', 'Esperando la primera lectura',
                'Asegúrate de que el detector esté enchufado y con WiFi. Los valores aparecerán solos.'];
        }
        if (!datos.en_linea) {
            var antes = u.alarma ? ' Atención: antes de desconectarse había alerta de gas.' : '';
            return ['sin-conexion', 'i-sin-senal', 'Detector sin conexión',
                'El último reporte llegó ' + haceCuanto(datos.ahora - u.ts).toLowerCase() + '.' + antes +
                ' Verifica que esté enchufado y con internet en casa.'];
        }
        if (u.alarma) {
            return ['peligro', 'i-peligro', '¡PELIGRO: Fuga de gas detectada!',
                'Abre puertas y ventanas, no toques interruptores ni encendedores y cierra el paso del gas si es seguro. Sal al exterior y llama a Bomberos (132).'];
        }
        if (u.calentando) {
            return ['calentando', 'i-reloj', 'Preparando el sensor de gas',
                'El detector acaba de encenderse y está calibrando el aire (toma cerca de 1 a 2 minutos).'];
        }
        if (u.temperatura !== null && u.temperatura >= TEMP_ALERTA) {
            return ['calor', 'i-calor', 'Temperatura alta en la habitación',
                'Se registran ' + formatoDecimal.format(u.temperatura) + ' °C, aunque el aire está libre de gas.'];
        }
        return ['normal', 'i-ok', 'Todo seguro en casa',
            'El aire está limpio y los niveles de gas están bajo control.'];
    }

    function actualizarEstado(datos) {
        var e = decidirEstado(datos);
        var clave = e.join('|');
        if (clave === ultimoEstadoMostrado) { return; }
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
            texto.textContent = 'Sin red';
        } else if (!datos.ultima) {
            caja.dataset.estado = 'cargando';
            texto.textContent = 'Esperando equipo';
        } else if (datos.en_linea) {
            caja.dataset.estado = 'en-linea';
            texto.textContent = 'En línea';
        } else {
            caja.dataset.estado = 'sin-conexion';
            texto.textContent = 'Sin conexión';
        }
    }

    // ------------------------------------------------------------------
    //  Animación fluida de números y pulso visual al cambiar lecturas
    // ------------------------------------------------------------------
    var valoresPrevios = { temp: null, hum: null, gas: null };
    var animacionesActivas = {};
    var reducirMov = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function animarNumeroElemento(id, nuevoValor, sufijo, decimales) {
        var el = $(id);
        if (!el) { return; }
        if (nuevoValor === null || nuevoValor === undefined || isNaN(nuevoValor)) {
            el.textContent = '–';
            valoresPrevios[id] = null;
            return;
        }
        var formateador = decimales ? formatoDecimal : formatoEntero;
        var anterior = valoresPrevios[id];
        valoresPrevios[id] = nuevoValor;

        if (reducirMov || anterior === null || anterior === undefined || Math.abs(nuevoValor - anterior) < 0.05) {
            el.textContent = formateador.format(nuevoValor) + sufijo;
            return;
        }

        // Destello suave para indicar dato nuevo
        el.classList.remove('valor-actualizado');
        void el.offsetWidth;
        el.classList.add('valor-actualizado');

        if (animacionesActivas[id]) {
            cancelAnimationFrame(animacionesActivas[id]);
        }
        var inicioTs = performance.now();
        var duracion = 380;
        function paso(ahora) {
            var t = Math.min(1, (ahora - inicioTs) / duracion);
            var suave = 1 - Math.pow(1 - t, 3);
            var actual = anterior + (nuevoValor - anterior) * suave;
            el.textContent = formateador.format(actual) + sufijo;
            if (t < 1) {
                animacionesActivas[id] = requestAnimationFrame(paso);
            } else {
                el.textContent = formateador.format(nuevoValor) + sufijo;
                delete animacionesActivas[id];
            }
        }
        animacionesActivas[id] = requestAnimationFrame(paso);
    }

    // ------------------------------------------------------------------
    //  Tarjetas visuales de lecturas
    // ------------------------------------------------------------------
    function actualizarLecturas(datos) {
        var u = datos.ultima;
        if (!u) {
            actualizarMedidor(null, umbralActual, false);
            return;
        }
        umbralActual = u.umbral;
        actualizarMedidor(u.gas, u.umbral, u.alarma);

        // Temperatura
        var infoTemp = clasificarTemperatura(u.temperatura);
        animarNumeroElemento('temperatura', u.temperatura, ' °C', true);
        var badgeTemp = $('temperatura-estado');
        badgeTemp.textContent = infoTemp.etiqueta;
        badgeTemp.className = 'insignia ' + infoTemp.clase;
        $('temperatura-barra').style.width = infoTemp.pct + '%';
        $('temperatura-nota').textContent = infoTemp.nota;
        $('tarjeta-temperatura').dataset.alerta = (u.temperatura !== null && u.temperatura >= TEMP_ALERTA) ? 'si' : 'no';

        // Humedad
        var infoHum = clasificarHumedad(u.humedad);
        animarNumeroElemento('humedad', u.humedad, ' %', false);
        var badgeHum = $('humedad-estado');
        badgeHum.textContent = infoHum.etiqueta;
        badgeHum.className = 'insignia ' + infoHum.clase;
        $('humedad-barra').style.width = infoHum.pct + '%';
        $('humedad-nota').textContent = infoHum.nota;

        // Última lectura y señal WiFi amigable
        $('ultima-lectura').textContent = haceCuanto(Math.max(0, datos.ahora - u.ts));
        if (u.rssi === null || u.rssi === undefined) {
            $('senal').textContent = 'Conectado';
        } else if (u.rssi >= -62) {
            $('senal').textContent = 'Buena';
        } else if (u.rssi >= -76) {
            $('senal').textContent = 'Regular';
        } else {
            $('senal').textContent = 'Débil';
        }
    }

    function actualizarEventos(eventos) {
        var lista = $('eventos');
        var iconos = {
            alarma: 'i-peligro', gas_normal: 'i-ok', alarma_cortada: 'i-reinicio', reinicio: 'i-reinicio',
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

            var tdHora = document.createElement('td');
            tdHora.textContent = formatoHora.format(new Date(f.ts * 1000));
            tr.appendChild(tdHora);

            var tdEstado = document.createElement('td');
            var insignia = document.createElement('span');
            insignia.className = 'insignia ' + (f.alarma ? 'insignia-fallida' : 'insignia-ok');
            insignia.textContent = f.alarma ? '¡Gas detectado!' : 'Aire seguro';
            tdEstado.appendChild(insignia);
            tr.appendChild(tdEstado);

            var tdTemp = document.createElement('td');
            tdTemp.textContent = f.temperatura === null ? '–' : formatoDecimal.format(f.temperatura) + ' °C';
            tr.appendChild(tdTemp);

            var tdHum = document.createElement('td');
            tdHum.textContent = f.humedad === null ? '–' : formatoEntero.format(f.humedad) + ' %';
            tr.appendChild(tdHum);

            var tdGas = document.createElement('td');
            tdGas.textContent = formatoEntero.format(f.gas);
            tr.appendChild(tdGas);

            cuerpo.appendChild(tr);
        });
    }

    // ------------------------------------------------------------------
    //  Gráficos visuales e intuitivos (Chart.js con áreas degradadas)
    // ------------------------------------------------------------------
    function color(variable) {
        return getComputedStyle(document.documentElement).getPropertyValue(variable).trim();
    }

    function hexARgba(hex, opacidad) {
        var limpio = hex.replace('#', '').trim();
        if (limpio.length === 3) {
            limpio = limpio[0] + limpio[0] + limpio[1] + limpio[1] + limpio[2] + limpio[2];
        }
        if (limpio.length !== 6) {
            return 'rgba(42, 120, 214, ' + opacidad + ')';
        }
        var r = parseInt(limpio.slice(0, 2), 16);
        var g = parseInt(limpio.slice(2, 4), 16);
        var b = parseInt(limpio.slice(4, 6), 16);
        return 'rgba(' + r + ', ' + g + ', ' + b + ', ' + opacidad + ')';
    }

    function degradadoVertical(contexto, variableColor) {
        var chart = contexto.chart;
        var area = chart.chartArea;
        var base = color(variableColor);
        if (!area) {
            return hexARgba(base, 0.18);
        }
        var grad = chart.ctx.createLinearGradient(0, area.top, 0, area.bottom);
        grad.addColorStop(0, hexARgba(base, 0.34));
        grad.addColorStop(1, hexARgba(base, 0.02));
        return grad;
    }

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
            ctx.setLineDash([4, 4]);
            ctx.beginPath();
            ctx.moveTo(x, area.top);
            ctx.lineTo(x, area.bottom);
            ctx.stroke();
            ctx.restore();
        }
    };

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
            ctx.lineWidth = 2;
            ctx.setLineDash([6, 5]);
            ctx.beginPath();
            ctx.moveTo(area.left, y);
            ctx.lineTo(area.right, y);
            ctx.stroke();
            ctx.setLineDash([]);

            var etiqueta = 'Límite seguro (' + formatoEntero.format(umbralActual) + ')';
            ctx.font = 'bold 12px ' + color('--fuente');
            ctx.textAlign = 'left';
            ctx.lineJoin = 'round';
            ctx.lineWidth = 4;
            ctx.strokeStyle = color('--superficie');
            ctx.strokeText(etiqueta, area.left + 8, Math.max(area.top + 14, y - 7));
            ctx.fillStyle = color('--critico-texto');
            ctx.fillText(etiqueta, area.left + 8, Math.max(area.top + 14, y - 7));
            ctx.restore();
        }
    };

    function opcionesGrafico(tipo) {
        var esTemp = tipo === 'temp';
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
                    borderWidth: 1.5,
                    padding: 12,
                    cornerRadius: 10,
                    displayColors: false,
                    titleFont: { family: color('--fuente'), size: 12, weight: 'normal' },
                    bodyFont: { family: color('--fuente'), size: 15, weight: 'bold' },
                    callbacks: {
                        title: function (items) { return 'Hora: ' + formatoHora.format(new Date(items[0].parsed.x)); },
                        label: function (item) {
                            var val = item.parsed.y;
                            if (esTemp) {
                                return formatoDecimal.format(val) + ' °C · ' + clasificarTemperatura(val).etiqueta;
                            }
                            var estadoTxt = val >= umbralActual ? '¡Sobre el límite!' : 'Aire seguro';
                            return estadoTxt + ' (' + formatoEntero.format(val) + ')';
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
                        font: { family: color('--fuente'), size: 12, weight: 'bold' },
                        maxTicksLimit: 5,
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
                        font: { family: color('--fuente'), size: 12, weight: 'bold' },
                        maxTicksLimit: 5,
                        padding: 8,
                        callback: function (valor) {
                            if (esTemp) {
                                return (Number.isInteger(valor) ? formatoEntero.format(valor) : formatoDecimal.format(valor)) + ' °C';
                            }
                            return formatoEntero.format(Math.round(valor));
                        }
                    }
                }
            }
        };
    }

    function conjunto(variableColor) {
        return {
            data: [],
            fill: true,
            borderColor: color(variableColor),
            backgroundColor: function (ctx) { return degradadoVertical(ctx, variableColor); },
            borderWidth: 3,
            borderJoinStyle: 'round',
            borderCapStyle: 'round',
            pointRadius: 0,
            pointHoverRadius: 6,
            pointHoverBackgroundColor: color(variableColor),
            pointHoverBorderWidth: 2.5,
            pointHoverBorderColor: color('--superficie'),
            tension: 0.28,
            spanGaps: false
        };
    }

    function crearGraficos() {
        if (typeof Chart === 'undefined') { return; }
        var opcionesTemp = opcionesGrafico('temp');
        opcionesTemp.scales.y.grace = 1.5;
        graficoTemperatura = new Chart($('grafico-temperatura'), {
            type: 'line',
            data: { datasets: [conjunto('--serie-temp')] },
            options: opcionesTemp,
            plugins: [pluginCruz]
        });

        var opcionesGas = opcionesGrafico('gas');
        opcionesGas.scales.y.min = 0;
        opcionesGas.scales.y.suggestedMax = 1200;
        graficoGas = new Chart($('grafico-gas'), {
            type: 'line',
            data: { datasets: [conjunto('--serie-gas')] },
            options: opcionesGas,
            plugins: [pluginCruz, pluginUmbral]
        });
    }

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

    function actualizarResumenesGraficos(serie) {
        var temps = [];
        var gases = [];
        serie.forEach(function (p) {
            if (p.temperatura !== null && p.temperatura !== undefined) { temps.push(p.temperatura); }
            if (p.gas !== null && p.gas !== undefined) { gases.push(p.gas); }
        });

        if (temps.length) {
            var ultimaT = temps[temps.length - 1];
            var minT = Math.min.apply(null, temps);
            var maxT = Math.max.apply(null, temps);
            $('resumen-temp-actual').textContent = formatoDecimal.format(ultimaT) + ' °C';
            $('resumen-temp-min').textContent = formatoDecimal.format(minT) + ' °C';
            $('resumen-temp-max').textContent = formatoDecimal.format(maxT) + ' °C';
        } else {
            $('resumen-temp-actual').textContent = '–';
            $('resumen-temp-min').textContent = '–';
            $('resumen-temp-max').textContent = '–';
        }

        $('resumen-gas-umbral').textContent = formatoEntero.format(umbralActual);
        if (gases.length) {
            var maxG = Math.max.apply(null, gases);
            var huboFuga = maxG >= umbralActual;
            $('resumen-gas-max').textContent = formatoEntero.format(maxG);
            var elEstado = $('resumen-gas-estado');
            elEstado.textContent = huboFuga ? '¡Hubo alerta!' : 'Sin fugas';
            elEstado.className = huboFuga ? 'texto-critico' : 'texto-ok';
        } else {
            $('resumen-gas-max').textContent = '–';
            $('resumen-gas-estado').textContent = '–';
            $('resumen-gas-estado').className = '';
        }
    }

    var animarProximaSerie = true;

    function actualizarGraficos(datos) {
        if (!graficoTemperatura || !graficoGas) { return; }
        var serie = datos.serie || [];
        var tramo = datos.tramo_s || 2;
        var desde = (datos.ahora - datos.minutos * 60) * 1000;
        var hasta = datos.ahora * 1000;

        actualizarResumenesGraficos(serie);

        var maxGasSerie = 0;
        serie.forEach(function (p) { if (p.gas > maxGasSerie) { maxGasSerie = p.gas; } });
        graficoGas.options.scales.y.suggestedMax = Math.max(Math.round(umbralActual * 1.45), maxGasSerie + 120);

        var varColorGas = maxGasSerie >= umbralActual ? '--critico' : '--serie-gas';
        graficoGas.data.datasets[0].borderColor = color(varColorGas);
        graficoGas.data.datasets[0].pointHoverBackgroundColor = color(varColorGas);
        graficoGas.data.datasets[0].backgroundColor = function (ctx) { return degradadoVertical(ctx, varColorGas); };

        var usarAnim = animarProximaSerie && !reducirMov;
        animarProximaSerie = false;

        [[graficoTemperatura, 'temperatura'], [graficoGas, 'gas']].forEach(function (par) {
            var grafico = par[0];
            var datosLinea = puntos(serie, par[1], tramo);
            grafico.data.datasets[0].data = datosLinea;
            grafico.options.scales.x.min = desde;
            grafico.options.scales.x.max = hasta;
            grafico.options.animation = usarAnim ? { duration: 450, easing: 'easeOutQuart' } : false;
            grafico.update(usarAnim ? undefined : 'none');
            var hayDatos = datosLinea.some(function (p) { return p.y !== null; });
            var lienzo = grafico.canvas.parentNode;
            lienzo.querySelector('.vacio').hidden = hayDatos;
            lienzo.classList.remove('recargando');
        });
    }

    function aplicarTemaGraficos() {
        [[graficoTemperatura, '--serie-temp', 'temp'], [graficoGas, '--serie-gas', 'gas']].forEach(function (par) {
            var grafico = par[0];
            if (!grafico) { return; }
            var nuevas = opcionesGrafico(par[2]);
            grafico.data.datasets[0].borderColor = color(par[1]);
            grafico.data.datasets[0].pointHoverBorderColor = color('--superficie');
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

    document.querySelectorAll('input[name="rango"]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            minutos = Number(radio.value);
            animarProximaSerie = true;
            document.querySelectorAll('.lienzo').forEach(function (l) { l.classList.add('recargando'); });
            consultas = 1;
            consultar(true);
        });
    });

    if (window.matchMedia) {
        var oscuro = window.matchMedia('(prefers-color-scheme: dark)');
        if (oscuro.addEventListener) {
            oscuro.addEventListener('change', aplicarTemaGraficos);
        }
    }

    actualizarMedidor(null, umbralActual, false);
    crearGraficos();
    ciclo();
})();
