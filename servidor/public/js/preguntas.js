// =====================================================================
//  preguntas.js - Respuestas contextuales del asistente para cada vista
//  de GasSafe (explica la pantalla actual, sus métricas, gráficos y acciones).
// =====================================================================
(function () {
    'use strict';

    // Lee los valores visibles en tiempo real dentro de dispositivo.php
    function explicacionEnVivo() {
        var estado = document.getElementById('estado');
        var valorGas = document.getElementById('medidor-valor');
        var detalleGas = document.getElementById('medidor-detalle');
        var temp = document.getElementById('temperatura');
        var tempEstado = document.getElementById('temperatura-estado');
        var hum = document.getElementById('humedad');
        var senal = document.getElementById('senal');

        var claveEstado = estado ? estado.dataset.estado : '';
        var parrafos = [];

        if (claveEstado === 'peligro') {
            parrafos.push('⚠️ En este momento hay una ALERTA DE GAS activa (' + (detalleGas ? detalleGas.textContent : 'sobre el límite seguro') + ').');
            parrafos.push('Abre puertas y ventanas, no toques interruptores eléctricos, cierra la llave de paso si es seguro y llama a Bomberos (132) desde afuera.');
        } else if (claveEstado === 'sin-conexion') {
            parrafos.push('En este momento el detector figura sin conexión: hace varios segundos no envía lecturas. Conviene revisar que esté enchufado y que haya WiFi en la casa.');
        } else if (valorGas && valorGas.textContent && valorGas.textContent !== '–') {
            parrafos.push('Estado del aire ahora: ' + valorGas.textContent + (detalleGas ? ' (' + detalleGas.textContent + ').' : '.'));
        } else {
            parrafos.push('Todavía estamos esperando la primera lectura en vivo del detector.');
        }

        if (temp && temp.textContent && temp.textContent !== '–') {
            parrafos.push('Temperatura actual: ' + temp.textContent.trim() + (tempEstado && tempEstado.textContent ? ' — ' + tempEstado.textContent + '.' : '.'));
        }
        if (hum && hum.textContent && hum.textContent !== '–') {
            parrafos.push('Humedad ambiental: ' + hum.textContent.trim() + ' (entre 35 % y 65 % es lo más cómodo para una habitación).');
        }
        if (senal && senal.textContent && senal.textContent !== '–') {
            parrafos.push('Conexión WiFi del equipo: ' + senal.textContent.trim() + '.');
        }
        return parrafos;
    }

    window.AYUDA_POR_VISTA = {
        dispositivo: {
            subtitulo: 'Guía del detector en vivo',
            saludo: 'Estoy vigilando este detector contigo. Toca cualquier pregunta (o los botones «¿Qué es?» de la página) y te explico cada valor en simple.',
            preguntas: [
                {
                    clave: 'en-vivo',
                    pregunta: '¿Qué significan las lecturas de ahora mismo?',
                    dinamica: explicacionEnVivo
                },
                {
                    clave: 'reinicios',
                    pregunta: 'Últimos 5 registros de reinicio',
                    consultaServidor: 'Dame los últimos 5 registros de reinicio del dispositivo'
                },
                {
                    clave: 'medidor',
                    pregunta: '¿Cómo leo la aguja del medidor de gas?',
                    respuesta: [
                        'La aguja te muestra qué tan limpio está el aire en tiempo real, igual que el velocímetro de un auto.',
                        'Mientras esté en la zona verde/azul («Aire seguro»), todo marcha bien. Si se acerca a la línea roja («Cerca del límite»), puede haber humo o vapores en la cocina. Si cruza la marca roja («¡Fuga!»), se activa la alarma sonora en casa y los avisos a la familia.',
                        'Importante: el detector vigila y avisa de inmediato, pero no cierra la llave de paso del gas por sí solo.'
                    ]
                },
                {
                    clave: 'temperatura',
                    pregunta: '¿Qué indican Temperatura, Humedad y WiFi?',
                    respuesta: [
                        '🌡️ Temperatura: muestra los grados actuales de la habitación y si el ambiente está Fresco, Agradable o Cálido. Si llega a 40 °C o más, GasSafe muestra una alerta preventiva de calor alto.',
                        '💧 Humedad: indica qué tan seco o húmedo está el aire (entre 35 % y 65 % es ideal para el bienestar en casa).',
                        '📶 Señal WiFi y Última lectura: confirman que el detector está conectado a internet y enviando datos cada 2 segundos.'
                    ]
                },
                {
                    clave: 'historial',
                    pregunta: '¿Cómo funcionan los gráficos de Historial?',
                    respuesta: [
                        'Arriba puedes elegir ver los últimos 15 minutos, 1 hora, 6 horas o 24 horas.',
                        'En cada tarjeta verás de un vistazo el valor Mínimo, Promedio/Actual y Máximo del período, sin tener que adivinar números en la curva.',
                        'En el gráfico de gas, la línea punteada roja marca el límite de seguridad: si la curva se mantiene debajo de esa línea, no hubo fugas. Puedes tocar o pasar el dedo por el gráfico para ver la hora exacta de cada punto.'
                    ]
                },
                {
                    clave: 'eventos',
                    pregunta: '¿Qué aparece en Eventos recientes y en la tabla?',
                    respuesta: [
                        'Eventos recientes guarda una bitácora clara con fecha y hora cada vez que ocurre algo importante: una detección de gas, el retorno a aire normal, un corte de WiFi o un reinicio tras un corte de luz.',
                        'Más arriba, en «Ver detalle de las últimas 20 lecturas», puedes revisar fila por fila los registros exactos recibidos por el servidor.'
                    ]
                },
                {
                    clave: 'emergencia',
                    pregunta: '¿Qué hago si detecta una fuga de gas?',
                    respuesta: [
                        '1. Abre puertas y ventanas para ventilar de inmediato.',
                        '2. No enciendas ni apagues interruptores de luz, electrodomésticos ni fósforos.',
                        '3. Cierra la llave del cilindro o cañería solo si es seguro acercarse.',
                        '4. Sal de la vivienda y usa los botones rojos en pantalla para llamar a Bomberos (132) o a quien vive en casa.'
                    ],
                    enlaces: [
                        { texto: 'Llamar a Bomberos (132)', url: 'tel:132' },
                        { texto: 'Llamar a SAMU (131)', url: 'tel:131' }
                    ]
                }
            ]
        },

        panel: {
            subtitulo: 'Guía de Mis hogares',
            saludo: 'Aquí tienes el resumen en vivo de todas las casas que cuidas. También puedes pedirme reportes como los últimos 5 reinicios y recibirlos en Telegram.',
            preguntas: [
                {
                    pregunta: 'Últimos 5 registros de reinicio',
                    consultaServidor: 'Dame los últimos 5 registros de reinicio del dispositivo'
                },
                {
                    pregunta: '¿Qué veo en esta pantalla de Mis hogares?',
                    respuesta: [
                        'Aquí aparecen todos los hogares a los que perteneces (como la casa propia o la de un familiar) junto con sus detectores GasSafe.',
                        'El estado de cada tarjeta se actualiza automáticamente cada 5 segundos sin recargar la página. Toca cualquier detector para abrir su medidor de aguja y sus gráficos.'
                    ]
                },
                {
                    pregunta: '¿Qué significan los colores de cada detector?',
                    respuesta: [
                        '🟢 Borde verde (Aire seguro): todo está normal y el equipo está en línea.',
                        '🟠 Borde naranjo (Temperatura alta): hace 40 °C o más en esa habitación.',
                        '🔴 Tarjeta roja (Gas detectado): ¡hay alerta de gas activa! Entra de inmediato para ver los botones de emergencia.',
                        '⚪ Sin conexión / Estabilizando: el equipo recién encendió o perdió conexión eléctrica / WiFi.'
                    ]
                },
                {
                    pregunta: '¿Cómo agrego un detector nuevo o invito familiares?',
                    respuesta: [
                        'Para instalar un detector nuevo, toca «Agregar equipo» arriba y escanea el QR de la caja o escribe su código de 8 letras y números.',
                        'Para que otro familiar también reciba alertas y vea el estado desde su celular, entra a «Administrar hogar» y agrégalo con el correo de su cuenta.'
                    ]
                }
            ]
        },

        login: {
            subtitulo: 'Ayuda para iniciar sesión',
            saludo: '¡Bienvenido a GasSafe! Elige tu método preferido para ingresar.',
            preguntas: [
                {
                    pregunta: '¿Cómo funciona «Acceso rápido»?',
                    respuesta: [
                        'Con «Acceso rápido» entras en un toque usando la huella o el reconocimiento facial de tu equipo (Touch ID, Face ID o Windows Hello), sin escribir correo ni contraseña.',
                        'Para activarlo por primera vez, ingresa con tu cuenta, abre Perfil y toca «Activar acceso rápido».'
                    ]
                },
                {
                    pregunta: '¿Puedo entrar con Google o con mi correo?',
                    respuesta: [
                        'Sí. Toca «Continuar con Google» para usar tu cuenta de Google, o elige «Usar correo electrónico» para desplegar el formulario clásico de correo y contraseña.'
                    ]
                },
                {
                    pregunta: '¿Tengo el código QR de una caja nueva?',
                    respuesta: [
                        'Toca «Vincular con código QR» o escanea la etiqueta con la cámara de tu celular: después de ingresar quedarás directo en la activación de tu detector.'
                    ]
                }
            ]
        },

        registro: {
            subtitulo: 'Ayuda para crear tu cuenta',
            saludo: 'Crear tu cuenta toma menos de un minuto. ¿Tienes alguna duda?',
            preguntas: [
                {
                    pregunta: '¿Para qué sirve mi cuenta de GasSafe?',
                    respuesta: [
                        'Con tu cuenta puedes registrar detectores en tu casa o en la de un familiar, revisar el aire y la temperatura desde cualquier lugar y recibir avisos en tu teléfono ante cualquier emergencia.'
                    ]
                },
                {
                    pregunta: '¿Un familiar ya instaló el detector en su casa?',
                    respuesta: [
                        '¡Perfecto! Solo crea tu cuenta aquí con tu correo y avísale al titular de ese hogar qué correo usaste: él te agregará en la sección «Familia» y verás el detector de inmediato.'
                    ]
                },
                {
                    pregunta: '¿Qué contraseña me conviene elegir?',
                    respuesta: [
                        'Usa al menos 8 caracteres. Una vez dentro, podrás activar Touch ID / Face ID (Passkey) en tu Perfil para entrar con un toque sin tener que recordarla a cada rato.'
                    ]
                }
            ]
        },

        perfil: {
            subtitulo: 'Guía de Perfil y Alertas',
            saludo: 'Desde aquí configuras tus accesos rápidos con huella y cómo te avisamos ante una emergencia.',
            preguntas: [
                {
                    pregunta: '¿Cómo activo Touch ID / Face ID (Passkey)?',
                    respuesta: [
                        'En la tarjeta «Acceso rápido (Passkey / Touch ID)», ponle un nombre reconocible a tu equipo (por ejemplo «Mi iPhone» o «Mi Mac») y toca «Guardar Passkey en este dispositivo».',
                        'La próxima vez que cierres sesión, podrás volver a entrar con un solo toque usando tu huella o rostro.'
                    ]
                },
                {
                    pregunta: '¿Cómo funcionan las llamadas telefónicas de emergencia?',
                    respuesta: [
                        'Guarda tu número celular con código de país en «Tus datos» (por ejemplo +56 9 1234 5678) y marca «Llamarme cuando se detecte gas».',
                        'Si hay una fuga, GasSafe llamará automáticamente a tu teléfono y una voz en español te dirá en qué hogar y habitación ocurre la alerta. Puedes usar «Probar la llamada» para verificarlo.'
                    ]
                },
                {
                    pregunta: '¿Qué avisos envía Telegram y qué es el resumen diario?',
                    respuesta: [
                        'Al conectar Telegram recibes alertas instantáneas de gas, avisos si se corta el internet o la luz en la casa, y opcionalmente un resumen diario a la hora que elijas con la temperatura y estado del día.'
                    ]
                }
            ]
        },

        hogar: {
            subtitulo: 'Guía de configuración del hogar',
            saludo: 'Aquí organizas quién vive en la casa, sus detectores y los familiares que reciben alertas.',
            preguntas: [
                {
                    pregunta: '¿Por qué es importante el teléfono de quien vive aquí?',
                    respuesta: [
                        'Cuando un detector de este hogar detecta gas, ese nombre y teléfono aparecen como un botón gigante de llamada directa junto al de Bomberos (132), para que cualquier familiar pueda llamarle en un segundo.'
                    ]
                },
                {
                    pregunta: '¿Cuál es la diferencia entre Titular y Familiar?',
                    respuesta: [
                        'El Titular administra el hogar: puede cambiar nombres, agregar o desvincular detectores e invitar personas.',
                        'El Familiar puede monitorear todo en tiempo real y recibir alertas en su propio celular y Telegram, sin riesgo de borrar o desconfigurar nada por accidente.'
                    ]
                },
                {
                    pregunta: '¿Qué significa «Desvincular» un detector?',
                    respuesta: [
                        'Quita el detector de este hogar y lo deja libre de fábrica para poder instalarlo o vincularlo en otra cuenta con el código de su caja.'
                    ]
                }
            ]
        },

        vincular: {
            subtitulo: 'Guía para agregar tu detector',
            saludo: 'Vamos a conectar tu detector GasSafe a un hogar en pocos segundos.',
            preguntas: [
                {
                    pregunta: '¿Dónde encuentro el código de vinculación?',
                    respuesta: [
                        'Está impreso en la etiqueta con código QR que viene dentro de la caja de tu detector. Tiene 8 letras y números separados por un guion, por ejemplo AB12-CD34.'
                    ]
                },
                {
                    pregunta: '¿Qué escribo en «¿Dónde está instalado?»?',
                    respuesta: [
                        'Pon el lugar exacto dentro de la casa donde ubicaste el equipo, como «Cocina», «Calefont», «Pasillo» o «Logia». Así toda la familia sabrá de inmediato dónde suena una alerta.'
                    ]
                }
            ]
        },

        admin: {
            subtitulo: 'Guía de administración de equipos',
            saludo: 'Vista técnica de inventario y provisión de detectores GasSafe.',
            preguntas: [
                {
                    pregunta: '¿Qué diferencia hay entre Serie, Clave MQTT y Código de caja?',
                    respuesta: [
                        'Código de serie (ej. esp32-01) y Clave MQTT van grabados en el firmware del detector para autenticarse con el servidor.',
                        'Código de vinculación (ej. AB12-CD34) es el código público de la etiqueta QR que usa el cliente final para agregar el detector a su hogar.'
                    ]
                },
                {
                    pregunta: '¿Cuándo usar «Liberar» o «Nueva clave MQTT»?',
                    respuesta: [
                        'Usa «Liberar» si un equipo cambia de dueño y necesitas desvincularlo de su hogar actual.',
                        'Usa «Nueva clave MQTT» solo si vas a reprogramar el equipo físico, ya que invalidará la clave anterior de inmediato.'
                    ]
                }
            ]
        },

        etiqueta: {
            subtitulo: 'Guía de etiquetas QR',
            saludo: 'Desde aquí puedes imprimir las etiquetas de activación para cada caja.',
            preguntas: [
                {
                    pregunta: '¿Cómo usa el usuario final esta etiqueta?',
                    respuesta: [
                        'Al escanear el código QR con la cámara del celular, se abre GasSafe con el código de 8 caracteres ya cargado, listo para asignarlo a su hogar sin errores de tipeo.'
                    ]
                }
            ]
        }
    };

    // Respaldo general por si se abre en una página nueva
    window.PREGUNTAS_AYUDA = window.AYUDA_POR_VISTA.panel.preguntas;
})();
