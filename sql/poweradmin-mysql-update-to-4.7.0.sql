CREATE TABLE IF NOT EXISTS webhook_totals (
    id INTEGER PRIMARY KEY,
    delivered BIGINT NOT NULL,
    retried BIGINT NOT NULL,
    failed BIGINT NOT NULL
) ENGINE=InnoDB;
INSERT IGNORE INTO webhook_totals (id, delivered, retried, failed) VALUES (1, 0, 0, 0);

CREATE TABLE IF NOT EXISTS webhook_deliveries (
    event_id CHAR(32) NOT NULL,
    endpoint VARCHAR(63) NOT NULL,
    destination CHAR(64) NOT NULL,
    event_type VARCHAR(32) NOT NULL,
    payload MEDIUMTEXT NOT NULL,
    created_at BIGINT NOT NULL,
    available_at BIGINT NOT NULL,
    last_error VARCHAR(32) DEFAULT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    failed_at BIGINT DEFAULT NULL,
    PRIMARY KEY (event_id, endpoint),
    KEY idx_webhook_endpoint (endpoint, failed_at),
    KEY idx_webhook_due (failed_at, available_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
