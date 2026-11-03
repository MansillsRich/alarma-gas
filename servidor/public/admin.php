<?php
// =====================================================================
//  admin.php - Alta de equipos (solo administradores)
//  Cada equipo recibe un código de serie, una clave MQTT y un código de
//  vinculación para la caja (con su etiqueta QR en etiqueta.php).
//  La clave MQTT se muestra una sola vez.
// =====================================================================
require_once __DIR__ . '/../plantilla.php';

$usuario = exigir_admin();
$errores = [];
$credenciales = null;    // se muestran una vez después de crear o renovar

// Guarda un equipo nuevo con códigos únicos; reintenta si un código aleatorio ya existía
function crear_equipo($bd, $serial)
{
    $clave = bin2hex(random_bytes(12));
    for ($intento = 0; $intento < 5; $intento++) {
        $codigo = codigo_aleatorio(8);
        $serial_final = $serial !== '' ? $serial : 'ag-' . strtolower(codigo_aleatorio(6));
        try {
            consultar(
                $bd,
                'INSERT INTO dispositivos (serial, codigo_vinculacion, mqtt_clave_hash) VALUES (?, ?, ?)',
                'sss',
                [$serial_final, $codigo, password_hash($clave, PASSWORD_DEFAULT)]
            );
            return ['id' => (int) mysqli_insert_id($bd), 'serial' => $serial_final, 'clave' => $clave, 'codigo' => $codigo];
        } catch (mysqli_sql_exception $error) {
            if ($error->getCode() !== 1062) {      // 1062 = valor duplicado
                throw $error;
            }
            if ($serial !== '' && consultar_fila($bd, 'SELECT id FROM dispositivos WHERE serial = ?', 's', [$serial])) {
                return null;                        // el serial elegido ya existe
            }
        }
    }
    throw new RuntimeException('No se pudo generar un código único.');
}

try {
    $bd = conectar_bd();

    if (es_post()) {
        verificar_csrf();
        $accion = $_POST['accion'] ?? '';

        if ($accion === 'crear') {
            $serial = strtolower(texto_formulario('serial', 50));
            if ($serial !== '' && !dispositivo_valido($serial)) {
                $errores[] = 'El código de serie solo puede tener letras, números, guion y guion bajo (máximo 50).';
            } else {
                $credenciales = crear_equipo($bd, $serial);
                if ($credenciales === null) {
                    $errores[] = 'Ya existe un equipo con el código de serie "' . $serial . '".';
                }
            }
        } elseif ($accion === 'renovar_clave') {
            $dispositivo_id = (int) ($_POST['dispositivo_id'] ?? 0);
            $fila = consultar_fila($bd, 'SELECT serial, codigo_vinculacion FROM dispositivos WHERE id = ?', 'i', [$dispositivo_id]);
            if ($fila) {
                $clave = bin2hex(random_bytes(12));
                consultar($bd, 'UPDATE dispositivos SET mqtt_clave_hash = ? WHERE id = ?', 'si', [password_hash($clave, PASSWORD_DEFAULT), $dispositivo_id]);
                $credenciales = ['id' => $dispositivo_id, 'serial' => $fila['serial'], 'clave' => $clave, 'codigo' => $fila['codigo_vinculacion'], 'renovada' => true];
            }
        } elseif ($accion === 'liberar') {
            // Quita el equipo de su hogar (por ejemplo, para entregarlo a otra persona)
            $dispositivo_id = (int) ($_POST['dispositivo_id'] ?? 0);
            $liberados = consultar(
                $bd,
                'UPDATE dispositivos SET hogar_id = NULL, nombre = NULL, vinculado_en = NULL, desconectado = 0 WHERE id = ? AND hogar_id IS NOT NULL',
                'i',
                [$dispositivo_id]
            );
            if ($liberados === 1) {
                avisar('exito', 'El equipo quedó libre para vincularlo a otra cuenta.');
            }
            redirigir('admin.php');
        }
    }

    $equipos = consultar_todas(
        $bd,
        'SELECT d.id, d.serial, d.codigo_vinculacion, d.nombre, d.hogar_id, h.nombre AS hogar_nombre,
                UNIX_TIMESTAMP(d.ultima_conexion) AS ultima_ts, UNIX_TIMESTAMP(d.creado_en) AS creado_ts
         FROM dispositivos d LEFT JOIN hogares h ON h.id = d.hogar_id
         ORDER BY d.creado_en DESC, d.id DESC'
    );
    $totales = consultar_fila(
        $bd,
        'SELECT (SELECT COUNT(*) FROM usuarios) AS usuarios, (SELECT COUNT(*) FROM hogares) AS hogares,
                (SELECT COUNT(*) FROM dispositivos) AS equipos,
                (SELECT COUNT(*) FROM dispositivos WHERE ultima_conexion >= NOW() - INTERVAL 1 MINUTE) AS en_linea'
    );
} catch (mysqli_sql_exception $error) {
    registrar_error('admin', $error);
    http_response_code(500);
    exit('No se pudo cargar la administración. Inténtalo en unos minutos.');
}

encabezado('Equipos', $usuario, 'admin');
?>
<header class="pagina-cabecera">
    <h1>Equipos</h1>
    <p class="subtitulo">
        <?= (int) $totales['equipos'] ?> equipos (<?= (int) $totales['en_linea'] ?> en línea) ·
        <?= (int) $totales['hogares'] ?> hogares · <?= (int) $totales['usuarios'] ?> cuentas
    </p>
</header>

<?php if ($credenciales): ?>
<section class="tarjeta tarjeta-credenciales" aria-labelledby="credenciales-titulo">
    <h2 id="credenciales-titulo"><?= empty($credenciales['renovada']) ? 'Equipo registrado' : 'Clave MQTT renovada' ?></h2>
    <p>Copia la clave ahora: <strong>no se vuelve a mostrar</strong>. Si la pierdes, genera una nueva.</p>
    <dl class="ficha">
        <div><dt>Código de serie</dt><dd><code><?= e($credenciales['serial']) ?></code></dd></div>
        <div><dt>Clave MQTT</dt><dd><code><?= e($credenciales['clave']) ?></code></dd></div>
        <div><dt>Código de vinculación (para la caja)</dt><dd><code><?= e(formato_codigo($credenciales['codigo'])) ?></code></dd></div>
    </dl>
    <p>Líneas para <code>config.h</code> del equipo:</p>
<pre class="codigo">#define ID_EQUIPO      "<?= e($credenciales['serial']) ?>"
#define MQTT_USUARIO   ID_EQUIPO
#define MQTT_CLAVE     "<?= e($credenciales['clave']) ?>"</pre>
    <p><a class="boton" href="etiqueta.php?id=<?= (int) $credenciales['id'] ?>" target="_blank" rel="noopener">Imprimir etiqueta con QR para la caja</a></p>
</section>
<?php endif; ?>

<section class="tarjeta">
    <h2>Registrar un equipo nuevo</h2>
    <?php errores_formulario($errores); ?>
    <form method="post" class="formulario formulario-linea" novalidate>
        <?= campo_csrf() ?>
        <input type="hidden" name="accion" value="crear">
        <label for="serial">Código de serie <span class="opcional">(opcional)</span></label>
        <input id="serial" name="serial" maxlength="50" placeholder="Se genera solo, ej. ag-7k3p92" spellcheck="false" autocapitalize="off">
        <button type="submit" class="boton boton-principal">Registrar equipo</button>
    </form>
    <p class="ayuda">Para un equipo que ya está programado (como <code>esp32-01</code>), escribe su ID_EQUIPO tal cual.</p>
</section>

<section class="tarjeta">
    <h2>Equipos registrados</h2>
    <?php if (!$equipos): ?>
    <p class="tenue">Todavía no hay equipos.</p>
    <?php else: ?>
    <div class="tabla-contenedor">
        <table class="tabla-datos">
            <thead>
                <tr>
                    <th scope="col">Código de serie</th>
                    <th scope="col">Código de vinculación</th>
                    <th scope="col">Hogar</th>
                    <th scope="col">Último dato</th>
                    <th scope="col"><span class="oculto">Acciones</span></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($equipos as $equipo): ?>
                <tr>
                    <td><code><?= e($equipo['serial']) ?></code></td>
                    <td><code><?= e(formato_codigo($equipo['codigo_vinculacion'])) ?></code></td>
                    <td><?= $equipo['hogar_nombre'] ? e($equipo['hogar_nombre'] . ' · ' . $equipo['nombre']) : '<span class="tenue">Sin vincular</span>' ?></td>
                    <td><?= $equipo['ultima_ts'] === null ? '<span class="tenue">Nunca</span>' : e(date('d/m/Y H:i:s', (int) $equipo['ultima_ts'])) ?></td>
                    <td>
                        <div class="acciones-tabla">
                            <a href="etiqueta.php?id=<?= (int) $equipo['id'] ?>" target="_blank" rel="noopener">Etiqueta QR</a>
                            <?php if ($equipo['hogar_id'] !== null): ?>
                            <form method="post" onsubmit="return confirm('¿Liberar este equipo? Su hogar actual dejará de verlo y quedará disponible para otra cuenta.');">
                                <?= campo_csrf() ?>
                                <input type="hidden" name="accion" value="liberar">
                                <input type="hidden" name="dispositivo_id" value="<?= (int) $equipo['id'] ?>">
                                <button type="submit" class="enlace-boton">Liberar</button>
                            </form>
                            <?php endif; ?>
                            <form method="post" onsubmit="return confirm('¿Generar una clave MQTT nueva? El equipo dejará de conectarse hasta que actualices su config.h.');">
                                <?= campo_csrf() ?>
                                <input type="hidden" name="accion" value="renovar_clave">
                                <input type="hidden" name="dispositivo_id" value="<?= (int) $equipo['id'] ?>">
                                <button type="submit" class="enlace-boton">Nueva clave MQTT</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>
<?php
pie();
