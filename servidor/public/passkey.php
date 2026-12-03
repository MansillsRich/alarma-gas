<?php
// =====================================================================
//  passkey.php - Registro y autenticación con Passkeys (WebAuthn JSON)
// =====================================================================

require_once __DIR__ . '/../passkeys.php';

if (!es_post()) {
    responder_json(['ok' => false, 'error' => 'Este endpoint solo acepta POST.'], 405);
}

$entrada = json_decode(file_get_contents('php://input'), true);
if (!is_array($entrada)) {
    responder_json(['ok' => false, 'error' => 'Solicitud JSON inválida.'], 400);
}

iniciar_sesion();
$csrf = (string) ($entrada['csrf'] ?? '');
if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $csrf)) {
    responder_json(['ok' => false, 'error' => 'La página expiró. Recárgala e inténtalo de nuevo.'], 400);
}

if (!passkeys_disponibles_en_host()) {
    responder_json([
        'ok'    => false,
        'error' => 'Las Passkeys requieren entrar por "localhost" (en pruebas locales) o con HTTPS activo en un dominio.',
    ], 400);
}

$accion = (string) ($entrada['accion'] ?? '');

try {
    $bd = conectar_bd();

    // ------------------------------------------------------------------
    //  1. Opciones para registrar una nueva Passkey (requiere sesión)
    // ------------------------------------------------------------------
    if ($accion === 'registro_opciones') {
        $usuario = usuario_actual();
        if (!$usuario) {
            responder_json(['ok' => false, 'error' => 'Inicia sesión primero.'], 401);
        }
        $actuales = consultar_todas(
            $bd,
            'SELECT credencial_id FROM passkeys WHERE usuario_id = ?',
            'i',
            [$usuario['id']]
        );
        if (count($actuales) >= MAX_PASSKEYS_USUARIO) {
            responder_json([
                'ok'    => false,
                'error' => 'Ya alcanzaste el límite máximo de ' . MAX_PASSKEYS_USUARIO . ' dispositivos con Acceso rápido. Quita uno en tu perfil para agregar otro.',
            ], 400);
        }
        $excluir = [];
        foreach ($actuales as $fila) {
            $excluir[] = ['type' => 'public-key', 'id' => $fila['credencial_id']];
        }

        responder_json([
            'ok'       => true,
            'opciones' => [
                'rp'                     => ['name' => NOMBRE_SITIO, 'id' => passkey_rp_id()],
                'user'                   => [
                    'id'          => b64url_codificar('gassafe-usuario-' . (int) $usuario['id']),
                    'name'        => $usuario['email'],
                    'displayName' => $usuario['nombre'],
                ],
                'challenge'              => crear_desafio_passkey('create'),
                'pubKeyCredParams'       => [
                    ['type' => 'public-key', 'alg' => -7],    // ES256 (Touch ID / Face ID / Android)
                    ['type' => 'public-key', 'alg' => -257],  // RS256 (Windows Hello / llaves USB)
                ],
                'timeout'                => 60000,
                'excludeCredentials'     => $excluir,
                'authenticatorSelection' => [
                    'residentKey'        => 'required',
                    'requireResidentKey' => true,
                    'userVerification'   => 'preferred',
                ],
                'attestation'            => 'none',
            ],
        ]);
    }

    // ------------------------------------------------------------------
    //  2. Verificar y guardar nueva Passkey (requiere sesión)
    // ------------------------------------------------------------------
    if ($accion === 'registro_guardar') {
        $usuario = usuario_actual();
        if (!$usuario) {
            responder_json(['ok' => false, 'error' => 'Inicia sesión primero.'], 401);
        }
        $desafio = consumir_desafio_passkey('create');
        $credencial_id = trim((string) ($entrada['id'] ?? ''));
        $raw_id = b64url_decodificar($credencial_id);
        $client_data = b64url_decodificar((string) ($entrada['clientDataJSON'] ?? ''));
        $auth_data = b64url_decodificar((string) ($entrada['authenticatorData'] ?? ''));
        $spki_der = b64url_decodificar((string) ($entrada['publicKey'] ?? ''));
        $algoritmo = (int) ($entrada['alg'] ?? -7);
        $nombre = mb_substr(trim((string) ($entrada['nombre'] ?? '')), 0, 80);
        if ($nombre === '') {
            $nombre = 'Mi dispositivo';
        }

        if ($raw_id === false || strlen($credencial_id) > 512) {
            responder_json(['ok' => false, 'error' => 'Identificador de Passkey inválido.'], 400);
        }
        if (!in_array($algoritmo, [-7, -257], true)) {
            responder_json(['ok' => false, 'error' => 'Algoritmo de clave no compatible.'], 400);
        }
        if (!verificar_client_data_webauthn($client_data, 'webauthn.create', $desafio)) {
            responder_json(['ok' => false, 'error' => 'La validación del desafío falló o expiró. Inténtalo de nuevo.'], 400);
        }
        $contador = verificar_auth_data_webauthn($auth_data);
        if ($contador === null) {
            responder_json(['ok' => false, 'error' => 'Datos del autenticador no válidos para este dominio.'], 400);
        }
        $pem = spki_der_a_pem($spki_der);
        if ($pem === null) {
            responder_json(['ok' => false, 'error' => 'Tu navegador no entregó una clave pública compatible.'], 400);
        }

        $total = consultar_fila($bd, 'SELECT COUNT(*) AS n FROM passkeys WHERE usuario_id = ?', 'i', [$usuario['id']]);
        if ((int) ($total['n'] ?? 0) >= MAX_PASSKEYS_USUARIO) {
            responder_json([
                'ok'    => false,
                'error' => 'Ya alcanzaste el límite máximo de ' . MAX_PASSKEYS_USUARIO . ' dispositivos con Acceso rápido. Quita uno en tu perfil para agregar otro.',
            ], 400);
        }

        $existe = consultar_fila($bd, 'SELECT id FROM passkeys WHERE credencial_id = ?', 's', [$credencial_id]);
        if ($existe) {
            responder_json(['ok' => false, 'error' => 'Esta Passkey ya estaba registrada.'], 409);
        }

        consultar(
            $bd,
            'INSERT INTO passkeys (usuario_id, credencial_id, clave_publica, algoritmo, contador, nombre)
             VALUES (?, ?, ?, ?, ?, ?)',
            'issiis',
            [$usuario['id'], $credencial_id, $pem, $algoritmo, $contador, $nombre]
        );
        avisar('exito', 'Passkey "' . $nombre . '" guardada. Ya puedes usarla para entrar sin contraseña.');
        responder_json(['ok' => true]);
    }

    // ------------------------------------------------------------------
    //  3. Opciones para iniciar sesión con Passkey (sin sesión previa)
    // ------------------------------------------------------------------
    if ($accion === 'login_opciones') {
        responder_json([
            'ok'       => true,
            'opciones' => [
                'challenge'        => crear_desafio_passkey('get'),
                'rpId'             => passkey_rp_id(),
                'timeout'          => 60000,
                'userVerification' => 'preferred',
            ],
        ]);
    }

    // ------------------------------------------------------------------
    //  4. Verificar firma de Passkey e iniciar sesión
    // ------------------------------------------------------------------
    if ($accion === 'login_verificar') {
        if (login_bloqueado($bd, '')) {
            responder_json(['ok' => false, 'error' => 'Demasiados intentos desde esta red. Espera unos minutos.'], 429);
        }

        $desafio = consumir_desafio_passkey('get');
        $credencial_id = trim((string) ($entrada['id'] ?? ''));
        $client_data = b64url_decodificar((string) ($entrada['clientDataJSON'] ?? ''));
        $auth_data = b64url_decodificar((string) ($entrada['authenticatorData'] ?? ''));
        $firma = b64url_decodificar((string) ($entrada['signature'] ?? ''));

        if ($credencial_id === '' || $client_data === false || $auth_data === false || $firma === false) {
            responder_json(['ok' => false, 'error' => 'Respuesta de Passkey incompleta.'], 400);
        }
        if (!verificar_client_data_webauthn($client_data, 'webauthn.get', $desafio)) {
            responder_json(['ok' => false, 'error' => 'El desafío expiró. Vuelve a presionar Entrar con Passkey.'], 400);
        }
        $nuevo_contador = verificar_auth_data_webauthn($auth_data);
        if ($nuevo_contador === null) {
            responder_json(['ok' => false, 'error' => 'El autenticador no coincide con este dominio.'], 400);
        }

        $fila = consultar_fila(
            $bd,
            'SELECT p.id AS passkey_id, p.clave_publica, p.contador,
                    u.id, u.email, u.nombre, u.es_admin
             FROM passkeys p JOIN usuarios u ON u.id = p.usuario_id
             WHERE p.credencial_id = ?',
            's',
            [$credencial_id]
        );
        if (!$fila) {
            registrar_intento_fallido($bd, 'passkey');
            responder_json(['ok' => false, 'error' => 'Esta Passkey no está vinculada a ninguna cuenta aquí. Inicia sesión con tu correo y agrégala en Perfil.'], 401);
        }

        $datos_firmados = $auth_data . hash('sha256', $client_data, true);
        $verificado = openssl_verify($datos_firmados, $firma, $fila['clave_publica'], OPENSSL_ALGO_SHA256);
        if ($verificado !== 1) {
            registrar_intento_fallido($bd, $fila['email']);
            responder_json(['ok' => false, 'error' => 'La firma criptográfica de la Passkey no es válida.'], 401);
        }

        // Protección contra clonación cuando el autenticador reporta contador > 0
        $contador_anterior = (int) $fila['contador'];
        if (($contador_anterior > 0 || $nuevo_contador > 0) && $nuevo_contador <= $contador_anterior) {
            responder_json(['ok' => false, 'error' => 'Contador de seguridad inválido en la Passkey.'], 401);
        }

        limpiar_intentos($bd, $fila['email']);
        consultar(
            $bd,
            'UPDATE passkeys SET contador = ?, ultimo_uso = NOW() WHERE id = ?',
            'ii',
            [$nuevo_contador, $fila['passkey_id']]
        );
        consultar($bd, 'UPDATE usuarios SET ultimo_acceso = NOW() WHERE id = ?', 'i', [$fila['id']]);

        abrir_sesion($fila);
        if (!empty($entrada['recordar'])) {
            recordar_sesion($bd, (int) $fila['id']);
        }

        $volver = destino_seguro((string) ($entrada['volver'] ?? 'panel.php'));
        responder_json(['ok' => true, 'redirigir' => $volver]);
    }

    responder_json(['ok' => false, 'error' => 'Acción desconocida.'], 400);
} catch (mysqli_sql_exception $error) {
    registrar_error('passkey', $error);
    responder_json(['ok' => false, 'error' => 'Error de base de datos al procesar la Passkey.'], 500);
}
