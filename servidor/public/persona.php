<?php
// =====================================================================
//  persona.php - Perfil de la persona cuidada de un hogar (P16)
//  La ven todos los miembros del hogar; solo el titular la edita.
//  Alergias y medicamentos: visibles para familiares solo si el titular lo permite.
// =====================================================================
require_once __DIR__ . '/../plantilla.php';
require_once __DIR__ . '/../equipos.php';
require_once __DIR__ . '/../familia.php';
require_once __DIR__ . '/../fotos.php';

$usuario = exigir_sesion();
$hogar_id = (int) ($_GET['hogar'] ?? 0);
$errores = [];
$errores_novedad = [];
$editar = false;

try {
    $bd = conectar_bd();
    $rol = rol_en_hogar($bd, $usuario['id'], $hogar_id);
    if ($rol === null) {
        http_response_code(404);
        encabezado('Persona no encontrada', $usuario, 'panel');
        echo '<section class="vacio-grande"><h1>No encontrado</h1><p>Este hogar no existe o no tienes acceso a él.</p><a class="boton" href="panel.php">Volver a mis hogares</a></section>';
        pie();
        exit;
    }
    $es_titular = $rol === 'titular';
    $ficha = ficha_persona($bd, $hogar_id);

    if (es_post() && in_array($_POST['accion'] ?? '', ['novedad', 'borrar_novedad'], true)) {
        // Cualquier miembro del hogar registra visitas, observaciones y novedades
        verificar_csrf();
        if ($_POST['accion'] === 'novedad') {
            $tipo = $_POST['tipo'] ?? '';
            $texto = mb_substr(trim((string) ($_POST['texto'] ?? '')), 0, 1000);
            $cuando = trim((string) ($_POST['ocurrido_en'] ?? ''));
            $ts = $cuando === '' ? time() : strtotime($cuando);
            if (!array_key_exists($tipo, TIPOS_NOVEDAD)) {
                $errores_novedad[] = 'Elige si es una visita, una observación o una novedad.';
            }
            if (mb_strlen($texto) < 3) {
                $errores_novedad[] = 'Escribe qué pasó.';
            }
            if ($ts === false || $ts > time() + 300 || $ts < time() - 365 * 86400) {
                $errores_novedad[] = 'La fecha debe estar dentro del último año y no en el futuro.';
            }
            if (!$errores_novedad) {
                consultar(
                    $bd,
                    'INSERT INTO novedades_hogar (hogar_id, usuario_id, tipo, texto, ocurrido_en) VALUES (?, ?, ?, ?, FROM_UNIXTIME(?))',
                    'iissi',
                    [$hogar_id, $usuario['id'], $tipo, $texto, $ts]
                );
                registrar_actividad($bd, $hogar_id, $usuario['id'], 'novedad_registrada', TIPOS_NOVEDAD[$tipo]);
                avisar('exito', 'Registramos la ' . mb_strtolower(TIPOS_NOVEDAD[$tipo]) . '. La verá toda la familia.');
                redirigir('persona.php?hogar=' . $hogar_id . '#bitacora');
            }
        } else {
            // El autor borra lo suyo; el titular, cualquier entrada
            $borradas = consultar(
                $bd,
                'DELETE FROM novedades_hogar WHERE id = ? AND hogar_id = ? AND (usuario_id = ? OR ? = 1)',
                'iiii',
                [(int) ($_POST['novedad_id'] ?? 0), $hogar_id, $usuario['id'], $es_titular ? 1 : 0]
            );
            if ($borradas === 1) {
                registrar_actividad($bd, $hogar_id, $usuario['id'], 'novedad_borrada', 'Entrada de la bitácora');
                avisar('exito', 'Borraste la entrada.');
            }
            redirigir('persona.php?hogar=' . $hogar_id . '#bitacora');
        }
    } elseif (es_post() && in_array($_POST['accion'] ?? '', ['foto_persona', 'quitar_foto_persona'], true)) {
        verificar_csrf();
        if (!$es_titular) {
            http_response_code(403);
            exit('Solo el titular del hogar puede cambiar la foto de la persona cuidada.');
        }
        $anterior = $ficha['foto'];
        $nueva = null;
        if ($_POST['accion'] === 'foto_persona') {
            [$nueva, $error_foto] = guardar_foto_subida('foto');
            if ($error_foto) {
                avisar('error', $error_foto);
                redirigir('persona.php?hogar=' . $hogar_id . '&editar=1');
            }
        }
        consultar(
            $bd,
            'INSERT INTO personas_cuidadas (hogar_id, foto, actualizado_por) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE foto = VALUES(foto), actualizado_por = VALUES(actualizado_por), actualizado_en = CURRENT_TIMESTAMP',
            'isi',
            [$hogar_id, $nueva, $usuario['id']]
        );
        borrar_foto($anterior);
        registrar_actividad($bd, $hogar_id, $usuario['id'], 'foto_cambiada', $nueva ? 'Foto de la persona cuidada' : 'Quitó la foto de la persona cuidada');
        avisar('exito', $nueva ? 'Actualizamos la foto.' : 'Quitamos la foto.');
        redirigir('persona.php?hogar=' . $hogar_id);
    } elseif (es_post()) {
        verificar_csrf();
        if (!$es_titular) {
            http_response_code(403);
            exit('Solo el titular del hogar puede editar el perfil de la persona cuidada.');
        }
        $texto_largo = fn($clave, $max) => mb_substr(trim((string) ($_POST[$clave] ?? '')), 0, $max);
        $nuevo = [
            'persona_nombre'   => texto_formulario('persona_nombre', 80),
            'persona_telefono' => texto_formulario('persona_telefono', 30),
            'correo'           => mb_strtolower(texto_formulario('correo', 190)),
            'movilidad'        => texto_formulario('movilidad', 160),
            'info_emergencia'  => $texto_largo('info_emergencia', 300),
            'notas_emergencia' => $texto_largo('notas_emergencia', 1000),
            'alergias'         => $texto_largo('alergias', 500),
            'medicamentos'     => $texto_largo('medicamentos', 500),
            'salud_visible'    => isset($_POST['salud_visible']) ? 1 : 0,
        ];
        if (!telefono_valido($nuevo['persona_telefono'])) {
            $errores[] = 'El teléfono solo puede tener números, espacios y el signo +.';
        }
        if ($nuevo['correo'] !== '' && !filter_var($nuevo['correo'], FILTER_VALIDATE_EMAIL)) {
            $errores[] = 'Escribe un correo válido o déjalo vacío.';
        }
        if (!$errores) {
            mysqli_begin_transaction($bd);
            consultar(
                $bd,
                'UPDATE hogares SET persona_nombre = NULLIF(?, \'\'), persona_telefono = NULLIF(?, \'\') WHERE id = ?',
                'ssi',
                [$nuevo['persona_nombre'], $nuevo['persona_telefono'], $hogar_id]
            );
            consultar(
                $bd,
                'INSERT INTO personas_cuidadas
                    (hogar_id, correo, movilidad, info_emergencia, notas_emergencia, alergias, medicamentos, salud_visible, actualizado_por)
                 VALUES (?, NULLIF(?, \'\'), NULLIF(?, \'\'), NULLIF(?, \'\'), NULLIF(?, \'\'), NULLIF(?, \'\'), NULLIF(?, \'\'), ?, ?)
                 ON DUPLICATE KEY UPDATE correo = VALUES(correo), movilidad = VALUES(movilidad),
                    info_emergencia = VALUES(info_emergencia), notas_emergencia = VALUES(notas_emergencia),
                    alergias = VALUES(alergias), medicamentos = VALUES(medicamentos),
                    salud_visible = VALUES(salud_visible), actualizado_por = VALUES(actualizado_por),
                    actualizado_en = CURRENT_TIMESTAMP',
                'issssssii',
                [$hogar_id, $nuevo['correo'], $nuevo['movilidad'], $nuevo['info_emergencia'], $nuevo['notas_emergencia'],
                 $nuevo['alergias'], $nuevo['medicamentos'], $nuevo['salud_visible'], $usuario['id']]
            );
            // Sin datos médicos en el registro: solo que se editó
            registrar_actividad($bd, $hogar_id, $usuario['id'], 'ficha_editada', 'Perfil de la persona cuidada');
            mysqli_commit($bd);
            avisar('exito', 'Guardamos el perfil de la persona cuidada.');
            redirigir('persona.php?hogar=' . $hogar_id);
        }
        $ficha = array_merge($ficha, $nuevo);
        $editar = true;
    }
    $editar = $editar || ($es_titular && isset($_GET['editar']));

    $novedades = novedades_del_hogar($bd, $hogar_id);

    // Estado actual: los detectores de este hogar
    $equipos = [];
    foreach (hogares_con_equipos($bd, $usuario['id'])['hogares'] as $h) {
        if ($h['id'] === $hogar_id) {
            $equipos = $h['equipos'];
        }
    }
} catch (mysqli_sql_exception $error) {
    registrar_error('persona', $error);
    http_response_code(500);
    exit('No se pudo cargar el perfil. Inténtalo en unos minutos.');
}

$nombre = $ficha['persona_nombre'] ?: 'Persona cuidada';
$ver_salud = puede_ver_salud($rol, $ficha);
$hay_peligro = (bool) array_filter($equipos, fn($e) => $e['estado'] === 'peligro');

encabezado($nombre, $usuario, 'panel');
?>
<header class="pagina-cabecera">
    <p class="migas"><a href="panel.php">Mis hogares</a> / <a href="hogar.php?id=<?= $hogar_id ?>"><?= e($ficha['hogar_nombre']) ?></a></p>
    <p class="etiqueta-seccion">Persona cuidada</p>
    <div class="persona-cabecera">
        <?= avatar_html($nombre, url_foto('hogar', $hogar_id, $ficha['foto']), 'avatar-grande') ?>
        <div>
            <h1><?= e($nombre) ?></h1>
            <p class="subtitulo">Vive en <?= e($ficha['hogar_nombre']) ?><?= $ficha['direccion'] ? ' · ' . e($ficha['direccion']) : '' ?></p>
        </div>
    </div>
    <?php if ($es_titular && !$editar): ?>
    <div class="acciones"><a class="boton" href="persona.php?hogar=<?= $hogar_id ?>&amp;editar=1">Editar perfil</a></div>
    <?php endif; ?>
</header>

<?php if ($editar): ?>
<section class="tarjeta tarjeta-angosta">
    <h2>Editar perfil de la persona cuidada</h2>
    <?php if (fotos_disponibles()): ?>
    <form method="post" enctype="multipart/form-data" class="formulario formulario-foto">
        <?= campo_csrf() ?>
        <input type="hidden" name="accion" value="foto_persona">
        <label for="foto">Foto <span class="opcional">(JPG, PNG o WebP, hasta <?= (int) FOTO_MAX_MB ?> MB)</span></label>
        <input id="foto" name="foto" type="file" accept="image/jpeg,image/png,image/webp" required>
        <button type="submit" class="boton boton-chico">Subir foto</button>
    </form>
    <?php if ($ficha['foto']): ?>
    <form method="post" onsubmit="return confirm('¿Quitar la foto?');">
        <?= campo_csrf() ?>
        <input type="hidden" name="accion" value="quitar_foto_persona">
        <button type="submit" class="enlace-boton">Quitar foto</button>
    </form>
    <?php endif; ?>
    <p class="ayuda">La foto se guarda reducida y sin datos de ubicación. Solo la ven los miembros de este hogar.</p>
    <?php endif; ?>
    <?php errores_formulario($errores); ?>
    <form method="post" class="formulario" novalidate>
        <?= campo_csrf() ?>
        <input type="hidden" name="accion" value="ficha">
        <label for="persona_nombre">Nombre completo</label>
        <input id="persona_nombre" name="persona_nombre" maxlength="80" value="<?= e($ficha['persona_nombre']) ?>" placeholder="Rosa Muñoz">
        <label for="persona_telefono">Teléfono <span class="opcional">(aparece en las alertas para llamarla)</span></label>
        <input id="persona_telefono" name="persona_telefono" type="tel" maxlength="30" value="<?= e($ficha['persona_telefono']) ?>" placeholder="+56 9 1234 5678">
        <label for="correo">Correo de contacto <span class="opcional">(opcional, no crea una cuenta)</span></label>
        <input id="correo" name="correo" type="email" maxlength="190" value="<?= e($ficha['correo']) ?>">

        <h3>Para una emergencia</h3>
        <label for="movilidad">Movilidad <span class="opcional">(va en la alerta de gas)</span></label>
        <input id="movilidad" name="movilidad" maxlength="160" value="<?= e($ficha['movilidad']) ?>" placeholder="Usa bastón; le cuesta bajar escaleras">
        <label for="info_emergencia">Información clave para quien acuda <span class="opcional">(va en la alerta de gas, máx. 300)</span></label>
        <textarea id="info_emergencia" name="info_emergencia" maxlength="300" rows="2" placeholder="Duerme en la pieza del fondo. Llave con el vecino Juan, casa 12."><?= e($ficha['info_emergencia']) ?></textarea>
        <label for="notas_emergencia">Notas de emergencia <span class="opcional">(solo en la plataforma)</span></label>
        <textarea id="notas_emergencia" name="notas_emergencia" maxlength="1000" rows="3"><?= e($ficha['notas_emergencia']) ?></textarea>

        <h3>Salud <span class="opcional">(nunca sale de la plataforma)</span></h3>
        <label for="alergias">Alergias</label>
        <textarea id="alergias" name="alergias" maxlength="500" rows="2"><?= e($ficha['alergias']) ?></textarea>
        <label for="medicamentos">Medicamentos</label>
        <textarea id="medicamentos" name="medicamentos" maxlength="500" rows="2"><?= e($ficha['medicamentos']) ?></textarea>
        <label class="casilla"><input type="checkbox" name="salud_visible" value="1"<?= (int) $ficha['salud_visible'] === 1 ? ' checked' : '' ?>> Los familiares pueden ver alergias y medicamentos</label>

        <div class="acciones">
            <button type="submit" class="boton boton-principal">Guardar perfil</button>
            <a class="boton" href="persona.php?hogar=<?= $hogar_id ?>">Cancelar</a>
        </div>
    </form>
</section>
<?php else: ?>
<div class="columnas">
    <div class="pila">
        <section class="tarjeta persona-estado" data-estado="<?= $hay_peligro ? 'peligro' : 'normal' ?>">
            <h2>Estado actual</h2>
            <?php if (!$equipos): ?>
            <p class="tenue">Este hogar todavía no tiene detectores.</p>
            <?php endif; ?>
            <ul class="lista-filas">
            <?php foreach ($equipos as $equipo): ?>
                <li>
                    <a class="fila-principal" href="dispositivo.php?id=<?= (int) $equipo['id'] ?>">
                        <span class="fila-titulo"><?= e($equipo['nombre']) ?></span>
                        <span class="tenue"><?= e($equipo['estado_texto']) ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
            </ul>
        </section>

        <section class="tarjeta">
            <h2>Contacto</h2>
            <dl class="ficha">
                <div><dt>Teléfono</dt><dd><?= $ficha['persona_telefono'] ? '<a href="' . e(enlace_telefono($ficha['persona_telefono'])) . '">' . e($ficha['persona_telefono']) . '</a>' : 'Sin teléfono' ?></dd></div>
                <div><dt>Correo</dt><dd><?= e($ficha['correo'] ?: 'Sin correo') ?></dd></div>
                <div><dt>Dirección</dt><dd><?= e($ficha['direccion'] ?: 'Sin dirección') ?></dd></div>
                <?php if ($ficha['notas']): ?>
                <div><dt>Notas del hogar</dt><dd><?= nl2br(e($ficha['notas'])) ?></dd></div>
                <?php endif; ?>
            </dl>
        </section>
    </div>

    <div class="pila">
        <section class="tarjeta tarjeta-emergencia">
            <h2>Para una emergencia</h2>
            <dl class="ficha">
                <div><dt>Movilidad</dt><dd><?= e($ficha['movilidad'] ?: 'Sin información') ?></dd></div>
                <div><dt>Información clave</dt><dd><?= $ficha['info_emergencia'] ? nl2br(e($ficha['info_emergencia'])) : 'Sin información' ?></dd></div>
                <?php if ($ficha['notas_emergencia']): ?>
                <div><dt>Notas de emergencia</dt><dd><?= nl2br(e($ficha['notas_emergencia'])) ?></dd></div>
                <?php endif; ?>
            </dl>
            <p class="ayuda">La movilidad y la información clave se incluyen en las alertas de gas.</p>
        </section>

        <section class="tarjeta">
            <h2>Salud</h2>
            <?php if ($ver_salud): ?>
            <dl class="ficha">
                <div><dt>Alergias</dt><dd><?= $ficha['alergias'] ? nl2br(e($ficha['alergias'])) : 'Sin información' ?></dd></div>
                <div><dt>Medicamentos</dt><dd><?= $ficha['medicamentos'] ? nl2br(e($ficha['medicamentos'])) : 'Sin información' ?></dd></div>
            </dl>
            <?php if ($es_titular): ?>
            <p class="ayuda"><?= (int) $ficha['salud_visible'] === 1 ? 'Los familiares del hogar pueden ver esta sección.' : 'Solo tú ves esta sección.' ?></p>
            <?php endif; ?>
            <?php else: ?>
            <p class="tenue">El titular del hogar decidió no compartir esta información.</p>
            <?php endif; ?>
        </section>
        <section class="tarjeta" id="bitacora">
            <h2>Bitácora familiar</h2>
            <p class="tenue">Visitas, observaciones y novedades sobre <?= e($nombre) ?>. Las ve toda la familia del hogar.</p>
            <?php errores_formulario($errores_novedad); ?>
            <form method="post" class="formulario" novalidate>
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="novedad">
                <label for="tipo">Tipo</label>
                <select id="tipo" name="tipo">
                    <?php foreach (TIPOS_NOVEDAD as $clave => $texto_tipo): ?>
                    <option value="<?= e($clave) ?>"<?= ($_POST['tipo'] ?? 'visita') === $clave ? ' selected' : '' ?>><?= e($texto_tipo) ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="texto">Qué pasó</label>
                <textarea id="texto" name="texto" maxlength="1000" rows="3" required placeholder="La visité a las 17:00, estaba bien y tomó sus remedios."><?= e($errores_novedad ? (string) ($_POST['texto'] ?? '') : '') ?></textarea>
                <label for="ocurrido_en">Cuándo <span class="opcional">(vacío = ahora)</span></label>
                <input id="ocurrido_en" name="ocurrido_en" type="datetime-local">
                <button type="submit" class="boton">Registrar</button>
            </form>
            <?php if (!$novedades): ?>
            <p class="tenue">Todavía no hay entradas.</p>
            <?php endif; ?>
            <ul class="lista-filas bitacora">
            <?php foreach ($novedades as $nov): ?>
                <li>
                    <div class="fila-principal">
                        <span class="fila-titulo"><span class="insignia insignia-<?= $nov['tipo'] === 'visita' ? 'ok' : ($nov['tipo'] === 'novedad' ? 'aviso' : 'pendiente') ?>"><?= e(TIPOS_NOVEDAD[$nov['tipo']]) ?></span></span>
                        <span><?= nl2br(e($nov['texto'])) ?></span>
                        <span class="tenue"><?= e($nov['autor'] ?? 'Cuenta eliminada') ?> · <?= e(date('d/m/Y H:i', (int) $nov['ocurrido_ts'])) ?></span>
                    </div>
                    <?php if ($es_titular || (int) $nov['usuario_id'] === $usuario['id']): ?>
                    <form method="post" onsubmit="return confirm('¿Borrar esta entrada de la bitácora?');">
                        <?= campo_csrf() ?>
                        <input type="hidden" name="accion" value="borrar_novedad">
                        <input type="hidden" name="novedad_id" value="<?= (int) $nov['id'] ?>">
                        <button type="submit" class="enlace-boton">Borrar</button>
                    </form>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
            </ul>
        </section>

        <?php if ($ficha['actualizado_ts']): ?>
        <p class="tenue">Actualizado el <?= e(date('d/m/Y H:i', (int) $ficha['actualizado_ts'])) ?><?= $ficha['actualizado_nombre'] ? ' por ' . e($ficha['actualizado_nombre']) : '' ?>.</p>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
<?php
pie();
