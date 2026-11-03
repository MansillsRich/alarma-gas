<?php
// =====================================================================
//  vincular.php - Agregar un equipo a un hogar con el código de su caja
// =====================================================================
require_once __DIR__ . '/../plantilla.php';

$usuario = exigir_sesion();
$errores = [];

try {
    $bd = conectar_bd();
    $hogares = consultar_todas(
        $bd,
        'SELECT h.id, h.nombre FROM hogares h JOIN miembros_hogar m ON m.hogar_id = h.id
         WHERE m.usuario_id = ? AND m.rol = \'titular\' ORDER BY h.nombre',
        'i',
        [$usuario['id']]
    );

    if (!$hogares) {
        avisar('info', 'Primero crea un hogar; después podrás agregarle equipos.');
        redirigir('hogar.php');
    }

    $hogar_elegido = (int) ($_POST['hogar'] ?? $_GET['hogar'] ?? $hogares[0]['id']);
    $codigo_texto = texto_formulario('codigo', 20);
    $nombre = texto_formulario('nombre', 60);

    if (es_post()) {
        verificar_csrf();
        $codigo = normalizar_codigo($codigo_texto);

        if (rol_en_hogar($bd, $usuario['id'], $hogar_elegido) !== 'titular') {
            $errores[] = 'Elige uno de tus hogares.';
        }
        if (strlen($codigo) !== 8) {
            $errores[] = 'El código tiene 8 letras y números, por ejemplo AB12-CD34.';
        }
        if (mb_strlen($nombre) < 2) {
            $errores[] = 'Ponle un nombre al equipo, por ejemplo "Cocina".';
        }

        if (!$errores) {
            $equipo = consultar_fila($bd, 'SELECT id, hogar_id FROM dispositivos WHERE codigo_vinculacion = ?', 's', [$codigo]);
            if (!$equipo) {
                $errores[] = 'No encontramos un equipo con ese código. Revisa la etiqueta de la caja.';
            } elseif ($equipo['hogar_id'] !== null) {
                $errores[] = 'Ese equipo ya está vinculado a un hogar. Si es tuyo, desvincúlalo primero desde ese hogar.';
            } else {
                // La condición "hogar_id IS NULL" evita que dos personas lo vinculen al mismo tiempo
                $vinculados = consultar(
                    $bd,
                    'UPDATE dispositivos SET hogar_id = ?, nombre = ?, vinculado_en = NOW() WHERE id = ? AND hogar_id IS NULL',
                    'isi',
                    [$hogar_elegido, $nombre, $equipo['id']]
                );
                if ($vinculados === 1) {
                    avisar('exito', 'Vinculaste "' . $nombre . '". Cuando el equipo esté encendido y con WiFi, verás sus datos aquí.');
                    redirigir('dispositivo.php?id=' . (int) $equipo['id']);
                }
                $errores[] = 'Ese equipo acaba de ser vinculado por otra cuenta.';
            }
        }
    }
} catch (mysqli_sql_exception $error) {
    registrar_error('vincular', $error);
    http_response_code(500);
    exit('No se pudo vincular el equipo por un problema del servidor. Inténtalo en unos minutos.');
}

encabezado('Agregar equipo', $usuario, 'panel');
?>
<header class="pagina-cabecera">
    <p class="migas"><a href="panel.php">Mis hogares</a></p>
    <h1>Agregar equipo</h1>
    <p class="subtitulo">Escribe el código de vinculación que viene en la etiqueta de la caja del detector.</p>
</header>
<section class="tarjeta tarjeta-angosta">
    <?php errores_formulario($errores); ?>
    <form method="post" class="formulario" novalidate>
        <?= campo_csrf() ?>
        <label for="codigo">Código de vinculación</label>
        <input id="codigo" name="codigo" class="entrada-codigo" required maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="AB12-CD34" value="<?= e($codigo_texto) ?>">
        <label for="hogar">Hogar</label>
        <select id="hogar" name="hogar">
            <?php foreach ($hogares as $hogar): ?>
            <option value="<?= (int) $hogar['id'] ?>"<?= (int) $hogar['id'] === $hogar_elegido ? ' selected' : '' ?>><?= e($hogar['nombre']) ?></option>
            <?php endforeach; ?>
        </select>
        <label for="nombre">¿Dónde está instalado?</label>
        <input id="nombre" name="nombre" required maxlength="60" placeholder="Cocina" value="<?= e($nombre) ?>">
        <button type="submit" class="boton boton-principal">Agregar equipo</button>
    </form>
</section>
<?php
pie();
