// =====================================================================
//  preguntas.js - Preguntas frecuentes que responde Michi (botón Ayuda)
//
//  Para agregar una pregunta, copia un bloque { ... } y cámbiale el texto:
//    pregunta: lo que aparece en el botón
//    respuesta: lista de párrafos que responde Michi
//    enlaces (opcional): botones bajo la respuesta, con texto y url
//                        (https://..., mailto:correo@... o tel:+56...)
//  El orden de esta lista es el orden de los botones.
// =====================================================================
window.PREGUNTAS_AYUDA = [
    {
        pregunta: '¿Cómo funciona?',
        respuesta: [
            'En la casa hay un detector con un sensor de gas y otro de temperatura y humedad.',
            'Cada 2 segundos envía sus lecturas por WiFi a esta plataforma, y este panel se actualiza solo.',
            'Si el gas pasa el nivel de alerta, el panel se pone en rojo, muestra botones para llamar a emergencias y, si activaste los avisos en tu Perfil, te llega un mensaje por Telegram y una llamada telefónica al número registrado en tu cuenta.'
        ]
    },
    {
        pregunta: '¿Qué hace este proyecto?',
        respuesta: [
            'Ayuda a las familias a cuidar a un adulto mayor que vive solo: avisa a tiempo si hay una fuga de gas en su casa.',
            'Además muestra la temperatura y la humedad, y avisa si el detector se queda sin luz o sin internet.',
            'El equipo solo detecta y avisa: no corta el gas.'
        ]
    },
    {
        pregunta: '¿Llamar al soporte técnico?',
        respuesta: [
            'Si tienes un problema con el detector o con la plataforma, contáctanos:',
            'Correo: (por completar)',
            'Teléfono: (por completar)',
            'Pronto sumaremos una inteligencia artificial que podrá resolver tus dudas aquí mismo.'
        ]
    },
    {
        pregunta: 'Responsables del proyecto',
        respuesta: [
            'Este detector lo hicieron Richard Mansilla, Jorge Mendoza y Pedro Huaiquiche, para el curso de Programación Robótica de la Universidad Católica de Temuco.'
        ]
    }
];
