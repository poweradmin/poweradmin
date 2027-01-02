CREATE TABLE IF NOT EXISTS webhook_totals (
    id INTEGER PRIMARY KEY,
    delivered BIGINT NOT NULL,
    retried BIGINT NOT NULL,
    failed BIGINT NOT NULL
);
INSERT INTO webhook_totals (id, delivered, retried, failed) VALUES (1, 0, 0, 0) ON CONFLICT (id) DO NOTHING;

CREATE TABLE IF NOT EXISTS webhook_deliveries (
    event_id CHAR(32) NOT NULL,
    endpoint VARCHAR(63) NOT NULL,
    destination CHAR(64) NOT NULL,
    event_type VARCHAR(32) NOT NULL,
    payload TEXT NOT NULL,
    created_at BIGINT NOT NULL,
    available_at BIGINT NOT NULL,
    last_error VARCHAR(32) DEFAULT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    failed_at BIGINT DEFAULT NULL,
    PRIMARY KEY (event_id, endpoint)
);
CREATE INDEX IF NOT EXISTS idx_webhook_due ON webhook_deliveries (failed_at, available_at);
CREATE INDEX IF NOT EXISTS idx_webhook_endpoint ON webhook_deliveries (endpoint, failed_at);
