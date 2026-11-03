// Muestra el campo "Nombre del hogar nuevo" solo si se elige "+ Crear un hogar nuevo"
(function () {
    'use strict';
    var lista = document.getElementById('hogar');
    var campo = document.getElementById('campo-hogar-nuevo');
    if (!lista || !campo) {
        return;
    }
    function actualizar() {
        var nuevo = lista.value === 'nuevo';
        campo.hidden = !nuevo;
        document.getElementById('hogar_nuevo').required = nuevo;
    }
    lista.addEventListener('change', function () {
        actualizar();
        if (lista.value === 'nuevo') {
            document.getElementById('hogar_nuevo').focus();
        }
    });
    actualizar();
})();
