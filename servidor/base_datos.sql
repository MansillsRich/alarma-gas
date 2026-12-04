-- =====================================================================
--  Esquema de la base de datos del detector de gas
--  Es seguro ejecutarlo varias veces: migrar.php lo aplica en cada
--  instalación y en cada actualización (CREATE ... IF NOT EXISTS y
--  ALTER ... IF [NOT] EXISTS de MariaDB).
--  Si más adelante agregan columnas, sumen aquí sus ALTER TABLE.
-- =====================================================================

-- ---------- Cuentas ----------
CREATE TABLE IF NOT EXISTS usuarios (
    id               INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    email            VARCHAR(190)     NOT NULL,
    clave_hash       VARCHAR(255)     NOT NULL,
    nombre           VARCHAR(80)      NOT NULL,
    telefono         VARCHAR(30)      NULL,
    es_admin         TINYINT(1)       NOT NULL DEFAULT 0,
    creado_en        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ultimo_acceso    TIMESTAMP        NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_usuarios_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Intentos fallidos de inicio de sesión (para bloquear ataques de fuerza bruta)
CREATE TABLE IF NOT EXISTS intentos_login (
    id               INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    email            VARCHAR(190)     NOT NULL,
    ip               VARCHAR(45)      NOT NULL,
    creado_en        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_intentos_email (email, creado_en),
    INDEX idx_intentos_ip (ip, creado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Hogares y quién pertenece a cada uno ----------
CREATE TABLE IF NOT EXISTS hogares (
    id               INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    nombre           VARCHAR(80)      NOT NULL,          -- "Casa de mamá"
    direccion        VARCHAR(160)     NULL,
    persona_nombre   VARCHAR(80)      NULL,              -- persona cuidada
    persona_telefono VARCHAR(30)      NULL,
    notas            VARCHAR(500)     NULL,
    creado_en        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS miembros_hogar (
    hogar_id         INT UNSIGNED     NOT NULL,
    usuario_id       INT UNSIGNED     NOT NULL,
    rol              ENUM('titular','familiar') NOT NULL DEFAULT 'familiar',
    creado_en        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (hogar_id, usuario_id),
    INDEX idx_miembros_usuario (usuario_id),
    CONSTRAINT fk_miembros_hogar FOREIGN KEY (hogar_id) REFERENCES hogares (id) ON DELETE CASCADE,
    CONSTRAINT fk_miembros_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Solicitudes para unirse a un hogar: quien escanea el QR de un equipo que ya
-- tiene hogar queda aquí hasta que el titular la apruebe o la rechace.
CREATE TABLE IF NOT EXISTS solicitudes_hogar (
    id               INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    hogar_id         INT UNSIGNED     NOT NULL,
    usuario_id       INT UNSIGNED     NOT NULL,
    creado_en        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_solicitudes_hogar_usuario (hogar_id, usuario_id),
    INDEX idx_solicitudes_usuario (usuario_id),
    CONSTRAINT fk_solicitudes_hogar FOREIGN KEY (hogar_id) REFERENCES hogares (id) ON DELETE CASCADE,
    CONSTRAINT fk_solicitudes_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Equipos ----------
-- El administrador los da de alta; el cliente los vincula a su hogar con el código de la caja.
CREATE TABLE IF NOT EXISTS dispositivos (
    id                 INT UNSIGNED   NOT NULL AUTO_INCREMENT,
    serial             VARCHAR(50)    NOT NULL,          -- va en el tópico MQTT y es el usuario MQTT
    codigo_vinculacion CHAR(8)        NOT NULL,          -- impreso en la caja, sin guion
    mqtt_clave_hash    VARCHAR(255)   NOT NULL,
    hogar_id           INT UNSIGNED   NULL,
    nombre             VARCHAR(60)    NULL,              -- "Cocina"
    vinculado_en       TIMESTAMP      NULL,              -- el hogar solo ve datos desde esta fecha
    ultima_conexion    TIMESTAMP      NULL,
    creado_en          TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_dispositivos_serial (serial),
    UNIQUE KEY uq_dispositivos_codigo (codigo_vinculacion),
    INDEX idx_dispositivos_hogar (hogar_id),
    CONSTRAINT fk_dispositivos_hogar FOREIGN KEY (hogar_id) REFERENCES hogares (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Datos de los sensores ----------
CREATE TABLE IF NOT EXISTS lecturas (
    id               BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    dispositivo      VARCHAR(50)      NOT NULL,          -- serial del equipo
    gas              SMALLINT UNSIGNED NOT NULL,          -- lectura analógica del MQ-2 (0-4095)
    umbral           SMALLINT UNSIGNED NOT NULL,          -- umbral configurado en la ESP32
    temperatura      DECIMAL(4,1)     NULL,               -- °C (NULL si el sensor falló)
    humedad          DECIMAL(4,1)     NULL,               -- % (NULL si el sensor falló)
    alarma           TINYINT(1)       NOT NULL,           -- 1 mientras el gas supera el umbral
    calentando       TINYINT(1)       NOT NULL DEFAULT 0, -- 1 durante el calentamiento del MQ-2
    uptime_s         INT UNSIGNED     NULL,               -- segundos desde que encendió la ESP32
    rssi             SMALLINT         NULL,               -- señal WiFi en dBm
    registrado_en    TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_dispositivo_fecha (dispositivo, registrado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- El equipo solo monitorea: ya no hay llave de paso (versiones anteriores la guardaban)
ALTER TABLE lecturas DROP COLUMN IF EXISTS valvula_cerrada;
ALTER TABLE lecturas ADD COLUMN IF NOT EXISTS rssi SMALLINT NULL AFTER uptime_s;
-- Para que bot.php borre rápido las lecturas antiguas (DIAS_LECTURAS)
CREATE INDEX IF NOT EXISTS idx_lecturas_fecha ON lecturas (registrado_en);

CREATE TABLE IF NOT EXISTS eventos (
    id               INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    dispositivo      VARCHAR(50)      NOT NULL,
    tipo             VARCHAR(30)      NOT NULL,           -- alarma, gas_normal, alarma_cortada, reinicio, desconexion, conexion
    detalle          VARCHAR(255)     NOT NULL,
    gas              SMALLINT UNSIGNED NULL,
    registrado_en    TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_eventos_dispositivo (dispositivo, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Avisos por Telegram (fase 2) ----------
-- Cada cuenta conecta su propio Telegram desde Perfil.
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS telegram_chat_id      BIGINT           NULL;
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS telegram_usuario      VARCHAR(40)      NULL;   -- @usuario para las llamadas
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS telegram_token        CHAR(16)         NULL;   -- enlace de conexión de un solo uso
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS telegram_token_creado TIMESTAMP        NULL;
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS aviso_informativo     TINYINT(1)       NOT NULL DEFAULT 1;  -- gas normal, reinicios, reconexión
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS aviso_llamada         TINYINT(1)       NOT NULL DEFAULT 0;  -- llamada de voz en una alerta de gas
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS aviso_resumen         TINYINT(1)       NOT NULL DEFAULT 1;  -- resumen diario
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS resumen_hora          TINYINT UNSIGNED NOT NULL DEFAULT 21;
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS resumen_enviado       DATE             NULL;
CREATE INDEX IF NOT EXISTS idx_usuarios_telegram_token ON usuarios (telegram_token);

-- 1 mientras el equipo lleva varios minutos sin enviar datos (para avisar una sola vez)
ALTER TABLE dispositivos ADD COLUMN IF NOT EXISTS desconectado TINYINT(1) NOT NULL DEFAULT 0;

-- Cola de mensajes: ingest.php y el bot agregan filas; bot.php las envía
CREATE TABLE IF NOT EXISTS notificaciones (
    id               INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    usuario_id       INT UNSIGNED     NOT NULL,
    canal            ENUM('telegram','llamada') NOT NULL,
    texto            VARCHAR(1500)    NOT NULL,
    estado           ENUM('pendiente','enviada','fallida') NOT NULL DEFAULT 'pendiente',
    intentos         TINYINT UNSIGNED NOT NULL DEFAULT 0,
    error            VARCHAR(255)     NULL,
    creado_en        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    enviar_desde     TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    enviado_en       TIMESTAMP        NULL,
    PRIMARY KEY (id),
    INDEX idx_notificaciones_cola (estado, enviar_desde),
    CONSTRAINT fk_notificaciones_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Soporte en vivo: conversación de cada cuenta con el equipo de soporte.
-- Los mensajes del usuario los envía bot.php al chat SOPORTE_CHAT_ID; las respuestas
-- (con "Responder" en Telegram) vuelven aquí y la pestaña Soporte las muestra.
CREATE TABLE IF NOT EXISTS soporte_mensajes (
    id               INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    usuario_id       INT UNSIGNED     NOT NULL,
    dispositivo_id   INT UNSIGNED     NULL,             -- equipo desde el que escribió (contexto para soporte)
    de               ENUM('usuario','soporte') NOT NULL,
    texto            VARCHAR(1000)    NOT NULL,
    estado           ENUM('pendiente','enviado','fallido') NOT NULL DEFAULT 'pendiente',
    telegram_msg_id  BIGINT           NULL,             -- id del mensaje en el chat de soporte (para saber a quién responde)
    creado_en        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_soporte_usuario (usuario_id, id),
    INDEX idx_soporte_estado (estado),
    INDEX idx_soporte_telegram (telegram_msg_id),
    CONSTRAINT fk_soporte_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sesiones persistentes ("Mantener sesión iniciada" por 30 días mediante cookie segura)
CREATE TABLE IF NOT EXISTS sesiones_recordadas (
    id               INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    usuario_id       INT UNSIGNED     NOT NULL,
    selector         CHAR(24)         NOT NULL,
    validador_hash   CHAR(64)         NOT NULL,
    expira_en        TIMESTAMP        NOT NULL,
    creado_en        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sesiones_selector (selector),
    INDEX idx_sesiones_expira (expira_en),
    CONSTRAINT fk_sesiones_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Passkeys / WebAuthn (Touch ID, Face ID, Windows Hello o llave de seguridad)
CREATE TABLE IF NOT EXISTS passkeys (
    id               INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    usuario_id       INT UNSIGNED     NOT NULL,
    credencial_id    VARCHAR(512)     NOT NULL,
    clave_publica    TEXT             NOT NULL,
    algoritmo        SMALLINT         NOT NULL DEFAULT -7,
    contador         INT UNSIGNED     NOT NULL DEFAULT 0,
    nombre           VARCHAR(80)      NOT NULL,
    ultimo_uso       TIMESTAMP        NULL,
    creado_en        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_passkeys_credencial (credencial_id),
    INDEX idx_passkeys_usuario (usuario_id),
    CONSTRAINT fk_passkeys_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Códigos de vinculación equivocados (para frenar a quien prueba códigos al azar)
CREATE TABLE IF NOT EXISTS intentos_vinculacion (
    id               INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    usuario_id       INT UNSIGNED     NOT NULL,
    ip               VARCHAR(45)      NOT NULL,
    creado_en        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_vinculacion_usuario (usuario_id, creado_en),
    INDEX idx_vinculacion_ip (ip, creado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Inicio de sesión con Google (OAuth 2.0 OpenID Connect)
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS google_id VARCHAR(80) NULL DEFAULT NULL;
CREATE INDEX IF NOT EXISTS idx_usuarios_google ON usuarios (google_id);

-- 1 cuando se comprobó que el correo es de la persona (hoy: cuentas que entraron con Google).
-- google_auth.php no une Google a una cuenta con contraseña sin correo verificado: alguien
-- pudo registrarla con el correo de otra persona para quedarse con su acceso.
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS correo_verificado TINYINT(1) NOT NULL DEFAULT 0;
UPDATE usuarios SET correo_verificado = 1 WHERE google_id IS NOT NULL AND correo_verificado = 0;
