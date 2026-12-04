<?php
// =====================================================================
//  invitacion.php - Sumarse a un hogar como familiar (P16)
//
//  No tiene relación con vincular.php (equipos). Dos formas de llegar:
//   - QR familiar: invitacion.php?t=<token>. El token se guarda en la
//     sesión y se redirige a invitacion.php sin él, para que no quede en
//     el historial ni viaje por el parámetro "volver" del login.
//   - Invitación por correo: el panel envía POST con el id.
// =====================================================================
require_once __DIR__ . '/../plantilla.php';
require_once __DIR__ . '/../familia.php';

iniciar_sesion();

if (isset($_GET['t'])) {
    $token = strtolower(trim((string) $_GET['t']));
    if (token_invitacion_valido($token)) {
        $_SESSION['invitacion_token'] = $token;
    } else {
        unset($_SESSION['invitacion_token']);
        avisar('error', 'El enlace de la invitación está incompleto. Vuelve a escanear el QR.');
    }
    redirigir('invitacion.php');
}

$usuario = usuario_actual();
$token = $_SESSION['invitacion_token'] ?? null;

try {
    $bd = conectar_bd();

    // ---------- Responder (aceptar o rechazar) ----------
    if (es_post()) {
        $usuario = exigir_sesion();
        verificar_csrf();
        $accion = $_POST['accion'] ?? '';
        $por_id = isset($_POST['invitacion_id']);
        $invitacion = $por_id
            ? buscar_invitacion($bd, 'id', (int) $_POST['invitacion_id'])
            : ($token !== null ? buscar_invitacion($bd, 'token', $token) : null);

        // Una invitación por correo solo la puede responder su destinatario
        if ($por_id && (!$invitacion || $invitacion['para_usuario_id'] === null || (int) $invitacion['para_usuario_id'] !== $usuario['id'])) {
            $invitacion = null;
        }

        if ($accion === 'rechazar' && $invitacion && $invitacion['para_usuario_id'] !== null) {
            rechazar_invitacion($bd, (int) $invitacion['id'], $usuario['id'], $usuario['nombre']);
            avisar('info', 'Rechazaste la invitación a "' . $invitacion['hogar_nombre'] . '".');
            redirigir('panel.php');
        }
        if ($accion === 'rechazar') {
            // Una invitación por QR no se marca como rechazada: el titular puede dársela a otra persona
            unset($_SESSION['invitacion_token']);
            avisar('info', 'No te sumaste al hogar.');
            redirigir('panel.php');
        }

        if ($accion === 'aceptar') {
            $motivo = problema_invitacion($invitacion, $usuario['id']);
            if ($motivo === null) {
                [$ok, $resultado] = aceptar_invitacion($bd, (int) $invitacion['id'], $usuario['id'], $usuario['nombre']);
                if ($ok) {
                    unset($_SESSION['invitacion_token']);
                    avisar('exito', 'Te sumaste a "' . $invitacion['hogar_nombre'] . '". Recibirás sus alertas según tu configuración de avisos en Perfil.');
                    redirigir('hogar.php?id=' . (int) $resultado);
                }
                $motivo = $resultado;
            }
            avisar('error', $motivo);
            redirigir($por_id ? 'panel.php' : 'invitacion.php');
        }
        redirigir('panel.php');
    }

    $invitacion = $token !== null ? buscar_invitacion($bd, 'token', $token) : null;
    $problema = $token === null
        ? 'No hay ninguna invitación abierta. Escanea el QR que te compartieron.'
        : problema_invitacion($invitacion, $usuario['id'] ?? null);
    $ya_miembro = !$problema && $usuario && rol_en_hogar($bd, $usuario['id'], (int) $invitacion['hogar_id']) !== null;
} catch (mysqli_sql_exception $error) {
    registrar_error('invitacion', $error);
    http_response_code(500);
    exit('No se pudo cargar la invitación. Inténtalo en unos minutos.');
}

if ($problema) {
    unset($_SESSION['invitacion_token']);
}
$volver = rawurlencode('/invitacion.php');

encabezado('Invitación familiar', $usuario, 'panel');
?>
<header class="pagina-cabecera">
    <h1>Invitación familiar</h1>
    <p class="subtitulo">Para sumarte a un hogar y ver el estado de la persona que cuidan. No sirve para agregar detectores.</p>
</header>
<section class="tarjeta tarjeta-angosta invitacion">
    <?php if ($problema): ?>
        <p class="aviso aviso-error"><?= e($problema) ?></p>
        <a class="boton" href="<?= $usuario ? 'panel.php' : 'login.php' ?>"><?= $usuario ? 'Ir a mis hogares' : 'Iniciar sesión' ?></a>
    <?php else: ?>
        <p class="invitacion-texto">
            <strong><?= e($invitacion['creador_nombre'] ?: 'El titular') ?></strong> te invita a sumarte como familiar a
            <strong><?= e($invitacion['hogar_nombre']) ?></strong><?= $invitacion['persona_nombre'] ? ', donde vive ' . e($invitacion['persona_nombre']) : '' ?>.
        </p>
        <ul class="invitacion-lista">
            <li>Verás el estado de sus detectores y la información de la persona cuidada.</li>
            <li>Podrás recibir las alertas de gas por Telegram o llamada.</li>
            <li>No podrás cambiar la configuración del hogar.</li>
        </ul>
        <p class="tenue">Vence el <?= e(date('d/m/Y H:i', (int) $invitacion['expira_ts'])) ?>.</p>

        <?php if (!$usuario): ?>
            <div class="acciones">
                <a class="boton boton-principal" href="login.php?volver=<?= $volver ?>">Ya tengo cuenta</a>
                <a class="boton" href="registro.php?volver=<?= $volver ?>">Crear mi cuenta</a>
            </div>
        <?php elseif ($ya_miembro): ?>
            <p class="aviso">Ya eres parte de este hogar.</p>
            <a class="boton" href="hogar.php?id=<?= (int) $invitacion['hogar_id'] ?>">Ver el hogar</a>
        <?php else: ?>
            <p>Entrarás como <strong><?= e($usuario['nombre']) ?></strong> (<?= e($usuario['email']) ?>).</p>
            <div class="acciones">
                <form method="post">
                    <?= campo_csrf() ?>
                    <input type="hidden" name="accion" value="aceptar">
                    <button type="submit" class="boton boton-principal">Unirme al hogar</button>
                </form>
                <form method="post">
                    <?= campo_csrf() ?>
                    <input type="hidden" name="accion" value="rechazar">
                    <button type="submit" class="boton">Ahora no</button>
                </form>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php
pie();
