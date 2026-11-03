// Botón "Imprimir" de etiqueta.php
(function () {
    'use strict';
    var boton = document.getElementById('imprimir');
    if (boton) {
        boton.addEventListener('click', function () { window.print(); });
    }
})();
