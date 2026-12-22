-- Example migration: track shipments per order, and record which migrations ran.
-- Written for MariaDB/MySQL. Safe to run twice.

CREATE TABLE IF NOT EXISTS schema_migrations (
    version     VARCHAR(64)  NOT NULL PRIMARY KEY,
    applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
);


-- 1. Shipments table. One order can have more than one shipment (split orders).
CREATE TABLE IF NOT EXISTS shipments (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id         BIGINT UNSIGNED NOT NULL,
    carrier          VARCHAR(32)     NOT NULL,
    tracking_number  VARCHAR(64)     NULL,
    status           ENUM('pending','label_created','in_transit','delivered','returned','failed')
                     NOT NULL DEFAULT 'pending',
    shipped_at       DATETIME        NULL,
    delivered_at     DATETIME        NULL,
    created_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY shipments_carrier_tracking (carrier, tracking_number),
    KEY shipments_order_id (order_id),
    KEY shipments_status_updated (status, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2. History of status changes, so a bad update can be traced and explained.
CREATE TABLE IF NOT EXISTS shipment_status_history (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    shipment_id  BIGINT UNSIGNED NOT NULL,
    old_status   VARCHAR(32)     NULL,
    new_status   VARCHAR(32)     NOT NULL,
    source       VARCHAR(32)     NOT NULL,   -- 'carrier_webhook', 'staff', 'cron'
    changed_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY shipment_status_history_shipment (shipment_id, changed_at),
    CONSTRAINT shipment_status_history_shipment_fk
        FOREIGN KEY (shipment_id) REFERENCES shipments (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO schema_migrations (version) VALUES ('2026_12_22_create_shipments');
