-- Checks to run after the migration, before calling it done.
-- Each query should return the result noted in the comment.

-- 1. The migration is recorded. Expect 1 row.
SELECT version, applied_at FROM schema_migrations WHERE version = '2026_12_22_create_shipments';

-- 2. Both tables exist. Expect 2 rows.
SELECT table_name, engine, table_collation
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name IN ('shipments', 'shipment_status_history');

-- 3. Shipments whose order no longer exists. Expect 0 rows.
SELECT s.id, s.order_id
FROM shipments s
LEFT JOIN orders o ON o.id = s.order_id
WHERE o.id IS NULL;

-- 4. Shipments marked delivered without a delivered_at time. Expect 0 rows.
SELECT id FROM shipments WHERE status = 'delivered' AND delivered_at IS NULL;

-- 5. Latest status in the history should match the shipment's current status. Expect 0 rows.
SELECT s.id, s.status, h.new_status AS last_history_status
FROM shipments s
JOIN shipment_status_history h ON h.id = (
    SELECT h2.id FROM shipment_status_history h2
    WHERE h2.shipment_id = s.id
    ORDER BY h2.changed_at DESC, h2.id DESC
    LIMIT 1
)
WHERE h.new_status <> s.status;
