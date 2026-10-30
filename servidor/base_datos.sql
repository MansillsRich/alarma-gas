-- =====================================================================
--  Esquema de la base de datos de la alarma de gas
--  Es seguro ejecutarlo varias veces (IF NOT EXISTS): migrar.php lo aplica
--  en cada instalación y en cada actualización.
--  Si más adelante agregan columnas, sumen aquí sus ALTER TABLE.
-- =====================================================================

CREATE TABLE IF NOT EXISTS lecturas (
    id               BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    dispositivo      VARCHAR(50)      NOT NULL,
    gas              SMALLINT UNSIGNED NOT NULL,          -- lectura analógica del MQ-2 (0-4095)
    umbral           SMALLINT UNSIGNED NOT NULL,          -- umbral configurado en la ESP32
    temperatura      DECIMAL(4,1)     NULL,               -- °C (NULL si el DHT22 falló)
    humedad          DECIMAL(4,1)     NULL,               -- % (NULL si el DHT22 falló)
    valvula_cerrada  TINYINT(1)       NOT NULL,
    alarma           TINYINT(1)       NOT NULL,           -- 1 mientras el gas supera el umbral
    calentando       TINYINT(1)       NOT NULL DEFAULT 0, -- 1 durante el calentamiento del MQ-2
    uptime_s         INT UNSIGNED     NULL,               -- segundos desde que encendió la ESP32
    registrado_en    TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_dispositivo_fecha (dispositivo, registrado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS eventos (
    id               INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    dispositivo      VARCHAR(50)      NOT NULL,
    tipo             VARCHAR(30)      NOT NULL,           -- alarma, gas_normal, rearme, valvula_cerrada, reinicio
    detalle          VARCHAR(255)     NOT NULL,
    gas              SMALLINT UNSIGNED NULL,
    registrado_en    TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_eventos_dispositivo (dispositivo, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
