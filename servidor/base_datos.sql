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

CREATE TABLE IF NOT EXISTS eventos (
    id               INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    dispositivo      VARCHAR(50)      NOT NULL,
    tipo             VARCHAR(30)      NOT NULL,           -- alarma, gas_normal, reinicio
    detalle          VARCHAR(255)     NOT NULL,
    gas              SMALLINT UNSIGNED NULL,
    registrado_en    TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_eventos_dispositivo (dispositivo, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
