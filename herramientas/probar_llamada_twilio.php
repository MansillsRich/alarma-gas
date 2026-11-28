#!/usr/bin/env php
<?php
// =====================================================================
//  probar_llamada_twilio.php - Prueba local de llamadas con Twilio Voice
//
//  Funciona desde la terminal del Mac o del servidor sin necesitar MariaDB
//  ni servidor/config.php.
//
//  Ejemplos de uso:
//    1) Ver el guion hablado y el XML TwiML sin realizar llamada:
//       php herramientas/probar_llamada_twilio.php --dry-run
//
//    2) Ejecutar una llamada telefónica real de prueba:
//       TWILIO_SID=AC... TWILIO_TOKEN=... TWILIO_DESDE=+1... \
//         php herramientas/probar_llamada_twilio.php +56976756170
// =====================================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Si se pasan variables de entorno en la terminal o no existe servidor/config.php,
// se definen aquí y se omite cargar config.php para no depender de MariaDB local.
$claves_entorno = ['TWILIO_SID', 'TWILIO_TOKEN', 'TWILIO_DESDE', 'TWILIO_VOZ', 'TWILIO_IDIOMA', 'TWILIO_API', 'TWILIO_TWIML_URL'];
$uso_entorno = false;
foreach ($claves_entorno as $clave) {
    $valor = getenv($clave);
    if ($valor !== false && trim($valor) !== '') {
        define($clave, trim($valor));
        $uso_entorno = true;
    }
}
if ($uso_entorno || !file_exists(__DIR__ . '/../servidor/config.php')) {
    define('OMITIR_CONFIG', true);
}

require_once __DIR__ . '/../servidor/avisos.php';

function mostrar_uso()
{
    echo <<<'TXT'
Uso:
  php herramientas/probar_llamada_twilio.php --dry-run [opciones]
  TWILIO_SID=AC... TWILIO_TOKEN=... TWILIO_DESDE=+1... php herramientas/probar_llamada_twilio.php +56976756170 [opciones]

Opciones opcionales para simular los datos de la fuga:
  --dry-run                Muestra el guion y el XML TwiML sin llamar a Twilio
  --prueba                 Usa el guion del botón "Probar la llamada" de Perfil (en vez de fuga real)
  --nombre="Richard"       Nombre del usuario para el saludo con --prueba
  --hogar="Casa de mamá"   Nombre del hogar simulado
  --detector="Cocina"      Nombre del detector o habitación
  --gas=2450               Lectura del sensor MQ-2 (0-4095)
  --umbral=1800            Umbral de alerta configurado
  --temp=23.4              Temperatura ambiente en °C
  --contacto="Mamá"        Nombre de contacto del hogar
  --contacto-tel="+56..."  Teléfono de contacto del hogar
  --texto="..."            Texto personalizado en vez del guion de emergencia
  -h, --help               Muestra esta ayuda

TXT;
}

$dry_run = false;
$modo_prueba = false;
$nombre_prueba = '';
$telefono_arg = '';
$texto_personalizado = null;
$equipo = [
    'hogar_nombre'     => 'Casa de mamá',
    'nombre'           => 'Cocina',
    'persona_nombre'   => 'Rosa',
    'persona_telefono' => '+56 9 8765 4321',
];
$datos = [
    'gas'         => 2450,
    'umbral'      => 1800,
    'temperatura' => 23.4,
];

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run' || $arg === '-n') {
        $dry_run = true;
    } elseif ($arg === '--prueba') {
        $modo_prueba = true;
    } elseif (str_starts_with($arg, '--nombre=')) {
        $nombre_prueba = substr($arg, strlen('--nombre='));
    } elseif ($arg === '--help' || $arg === '-h') {
        mostrar_uso();
        exit(0);
    } elseif (str_starts_with($arg, '--hogar=')) {
        $equipo['hogar_nombre'] = substr($arg, strlen('--hogar='));
    } elseif (str_starts_with($arg, '--detector=')) {
        $equipo['nombre'] = substr($arg, strlen('--detector='));
    } elseif (str_starts_with($arg, '--gas=')) {
        $datos['gas'] = (int) substr($arg, strlen('--gas='));
    } elseif (str_starts_with($arg, '--umbral=')) {
        $datos['umbral'] = (int) substr($arg, strlen('--umbral='));
    } elseif (str_starts_with($arg, '--temp=')) {
        $val = substr($arg, strlen('--temp='));
        $datos['temperatura'] = $val === '' ? null : (float) $val;
    } elseif (str_starts_with($arg, '--contacto=')) {
        $equipo['persona_nombre'] = substr($arg, strlen('--contacto='));
    } elseif (str_starts_with($arg, '--contacto-tel=')) {
        $equipo['persona_telefono'] = substr($arg, strlen('--contacto-tel='));
    } elseif (str_starts_with($arg, '--texto=')) {
        $texto_personalizado = substr($arg, strlen('--texto='));
    } elseif (str_starts_with($arg, '-')) {
        fwrite(STDERR, "Opción desconocida: {$arg}\n\n");
        mostrar_uso();
        exit(1);
    } else {
        $telefono_arg .= ($telefono_arg === '' ? '' : ' ') . $arg;
    }
}

if (!$dry_run && $telefono_arg === '') {
    mostrar_uso();
    exit(1);
}

$hora = date('H:i');
if ($texto_personalizado !== null) {
    $guion = $texto_personalizado;
} elseif ($modo_prueba) {
    $guion = construir_guion_prueba($nombre_prueba);
} else {
    $guion = construir_guion_llamada($equipo, $datos, $hora);
}
$twiml = construir_twiml_llamada($guion);

if ($dry_run) {
    echo "=== MODO SIMULACIÓN (--dry-run) ===\n";
    echo 'Voz / Idioma : ' . TWILIO_VOZ . ' (' . TWILIO_IDIOMA . ")\n";
    echo 'Largo guion  : ' . mb_strlen($guion) . " caracteres\n";
    echo 'Largo TwiML  : ' . strlen($twiml) . " bytes (máximo inline Twilio: 4000)\n";
    if ($telefono_arg !== '') {
        $norm = normalizar_telefono_e164($telefono_arg);
        echo 'Destino E.164: ' . ($norm !== '' ? $norm : "INVÁLIDO ({$telefono_arg})") . "\n";
    }
    echo "\n--- Guion hablado ---\n" . $guion . "\n";
    echo "\n--- XML TwiML generado ---\n" . $twiml . "\n";

    if (class_exists('SimpleXMLElement')) {
        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($twiml);
        if ($xml === false) {
            fwrite(STDERR, "\n[ERROR] El TwiML generado no es XML válido.\n");
            exit(1);
        }
        echo "\n[OK] XML TwiML validado correctamente.\n";
    }
    exit(0);
}

$destino = normalizar_telefono_e164($telefono_arg);
if ($destino === '') {
    fwrite(STDERR, "Error: El teléfono '{$telefono_arg}' no es válido. Usa formato internacional E.164, por ejemplo +56976756170.\n");
    exit(1);
}

if (!twilio_configurado()) {
    fwrite(STDERR, "Error: Faltan credenciales de Twilio (TWILIO_SID, TWILIO_TOKEN o TWILIO_DESDE).\n");
    fwrite(STDERR, "Ejemplo:\n  TWILIO_SID=AC... TWILIO_TOKEN=... TWILIO_DESDE=+1... php herramientas/probar_llamada_twilio.php {$destino}\n");
    exit(1);
}

$desde = normalizar_telefono_e164(TWILIO_DESDE) ?: TWILIO_DESDE;
echo "Iniciando llamada con Twilio Programmable Voice...\n";
echo "  Desde  : {$desde}\n";
echo "  Hacia  : {$destino}\n";
echo '  Voz    : ' . TWILIO_VOZ . ' (' . TWILIO_IDIOMA . ")\n";
echo "  Guion  : {$guion}\n\n";

[$ok, $codigo, $detalle] = llamar_twilio($destino, $guion);

if ($ok) {
    echo "[OK] HTTP {$codigo} — {$detalle}\n";
    echo "Nota: En cuentas Trial de Twilio, al contestar escucharás un breve mensaje en inglés de Twilio; presiona cualquier tecla del teclado numérico para escuchar el guion de emergencia en español.\n";
    exit(0);
}

fwrite(STDERR, "[ERROR] HTTP {$codigo} — {$detalle}\n");
if (str_contains($detalle, '21219')) {
    fwrite(STDERR, "Sugerencia (cuenta Trial): Verifica el número {$destino} en Twilio Console > Phone Numbers > Manage > Verified Caller IDs.\n");
} elseif (str_contains($detalle, '21215')) {
    fwrite(STDERR, "Sugerencia: Habilita llamadas hacia Chile (+56) en Twilio Console > Voice > Settings > Geo Permissions.\n");
}
exit(1);
