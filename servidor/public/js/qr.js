// =====================================================================
//  qr.js - Dibuja un código QR dentro de cada elemento con data-qr="texto"
//  Usa vendor/qrcode.js (qrcode-generator, licencia MIT).
// =====================================================================
(function () {
    'use strict';
    document.querySelectorAll('[data-qr]').forEach(function (elemento) {
        var qr = qrcode(0, 'M');           // tamaño automático, corrección de errores media
        qr.addData(elemento.dataset.qr);
        qr.make();
        elemento.innerHTML = qr.createSvgTag({
            cellSize: 4,
            margin: 8,
            scalable: true,
            title: elemento.dataset.qrTitulo || 'Código QR'
        });
    });
})();
