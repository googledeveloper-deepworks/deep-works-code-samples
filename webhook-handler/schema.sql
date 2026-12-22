-- Demo schema for the webhook handler (SQLite).
-- On MariaDB/MySQL: use BIGINT AUTO_INCREMENT for ids, and replace
-- "ON CONFLICT (event_id) DO NOTHING" in OrderWebhookHandler with
-- "INSERT IGNORE" (or ON DUPLICATE KEY UPDATE event_id = event_id).

CREATE TABLE IF NOT EXISTS orders (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    order_ref     TEXT NOT NULL UNIQUE,
    status        TEXT NOT NULL DEFAULT 'pending'
                  CHECK (status IN ('pending', 'paid', 'shipped', 'delivered', 'cancelled')),
    last_event_at INTEGER
);

CREATE TABLE IF NOT EXISTS webhook_events (
    event_id    TEXT PRIMARY KEY,
    order_ref   TEXT NOT NULL,
    event_type  TEXT NOT NULL,
    occurred_at INTEGER NOT NULL,
    outcome     TEXT NOT NULL,
    received_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS webhook_events_order_ref ON webhook_events (order_ref);
