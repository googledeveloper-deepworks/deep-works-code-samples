<?php
declare(strict_types=1);

/**
 * Order webhook handler.
 *
 * Marketplaces and carriers retry webhooks, and they don't promise to send them
 * in order or only once. This handler:
 *   1. checks the HMAC-SHA256 signature on the raw body before trusting anything,
 *   2. ignores events it has already processed (unique event id),
 *   3. ignores events that are older than the last one applied to the same order,
 *   4. does the status change and the event log in one transaction.
 *
 * Plain PHP with PDO. The demo runs on SQLite; the SQL is kept simple so it
 * also runs on MariaDB/MySQL with the small changes noted in schema.sql.
 */

final class WebhookResult
{
    public function __construct(
        public readonly int $status,
        public readonly string $outcome,
        public readonly string $message,
    ) {
    }
}

final class OrderWebhookHandler
{
    /** Statuses an order can move through, in order. Used to reject nonsense transitions. */
    private const FLOW = ['pending', 'paid', 'shipped', 'delivered'];

    private const EVENT_STATUS = [
        'order.paid' => 'paid',
        'order.shipped' => 'shipped',
        'order.delivered' => 'delivered',
        'order.cancelled' => 'cancelled',
    ];

    public function __construct(
        private readonly PDO $db,
        private readonly string $secret,
        private readonly int $toleranceSeconds = 300,
    ) {
    }

    /**
     * @param array<string,string> $headers lower-cased header names
     */
    public function handle(string $rawBody, array $headers, ?int $now = null): WebhookResult
    {
        $now ??= time();

        if (strlen($rawBody) > 256_000) {
            return new WebhookResult(413, 'rejected', 'Body too large');
        }
        if (!$this->signatureOk($rawBody, $headers, $now)) {
            return new WebhookResult(401, 'rejected', 'Bad or missing signature');
        }

        $event = json_decode($rawBody, true);
        $problem = $this->validate($event);
        if ($problem !== null) {
            return new WebhookResult(400, 'rejected', $problem);
        }

        $eventId = (string) $event['id'];
        $orderRef = (string) $event['order_ref'];
        $type = (string) $event['type'];
        $occurredAt = (int) $event['occurred_at'];
        $newStatus = self::EVENT_STATUS[$type];

        $this->db->beginTransaction();
        try {
            // Claim the event id first. If it is already there, this is a retry.
            $claim = $this->db->prepare(
                'INSERT INTO webhook_events (event_id, order_ref, event_type, occurred_at, outcome)
                 VALUES (?, ?, ?, ?, ?)
                 ON CONFLICT (event_id) DO NOTHING'
            );
            $claim->execute([$eventId, $orderRef, $type, $occurredAt, 'processing']);
            if ($claim->rowCount() === 0) {
                $this->db->commit();
                return new WebhookResult(200, 'duplicate', 'Event already processed');
            }

            $order = $this->lockOrder($orderRef);
            if ($order === null) {
                $this->finishEvent($eventId, 'unknown_order');
                $this->db->commit();
                // 200 so the sender stops retrying; the event is logged for review.
                return new WebhookResult(200, 'unknown_order', 'No order with that reference');
            }

            if ($order['last_event_at'] !== null && $occurredAt < (int) $order['last_event_at']) {
                $this->finishEvent($eventId, 'stale');
                $this->db->commit();
                return new WebhookResult(200, 'stale', 'Newer event already applied');
            }

            if (!$this->transitionAllowed((string) $order['status'], $newStatus)) {
                $this->finishEvent($eventId, 'not_allowed');
                $this->db->commit();
                return new WebhookResult(200, 'not_allowed', 'Status change not allowed from ' . $order['status']);
            }

            $update = $this->db->prepare('UPDATE orders SET status = ?, last_event_at = ? WHERE id = ?');
            $update->execute([$newStatus, $occurredAt, $order['id']]);
            $this->finishEvent($eventId, 'applied');
            $this->db->commit();
            return new WebhookResult(200, 'applied', 'Order set to ' . $newStatus);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            // 500 tells the sender to retry later. Nothing was written.
            return new WebhookResult(500, 'error', 'Could not process event');
        }
    }

    /** @param array<string,string> $headers */
    private function signatureOk(string $rawBody, array $headers, int $now): bool
    {
        $timestamp = $headers['x-webhook-timestamp'] ?? '';
        $signature = $headers['x-webhook-signature'] ?? '';
        if ($timestamp === '' || $signature === '' || !ctype_digit($timestamp)) {
            return false;
        }
        // Reject old requests so a captured request can't be replayed later.
        if (abs($now - (int) $timestamp) > $this->toleranceSeconds) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $this->secret);
        return hash_equals($expected, strtolower($signature));
    }

    private function validate(mixed $event): ?string
    {
        if (!is_array($event)) {
            return 'Body is not a JSON object';
        }
        foreach (['id', 'type', 'order_ref'] as $field) {
            if (!isset($event[$field]) || !is_string($event[$field]) || $event[$field] === '') {
                return "Missing field: $field";
            }
        }
        if (!isset($event['occurred_at']) || !is_int($event['occurred_at'])) {
            return 'Missing or invalid field: occurred_at';
        }
        if (!isset(self::EVENT_STATUS[$event['type']])) {
            return 'Unknown event type';
        }
        return null;
    }

    /** @return array{id:int,status:string,last_event_at:?int}|null */
    private function lockOrder(string $orderRef): ?array
    {
        $stmt = $this->db->prepare('SELECT id, status, last_event_at FROM orders WHERE order_ref = ?');
        $stmt->execute([$orderRef]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'status' => (string) $row['status'],
            'last_event_at' => $row['last_event_at'] === null ? null : (int) $row['last_event_at'],
        ];
    }

    private function transitionAllowed(string $from, string $to): bool
    {
        if ($from === 'cancelled' || $from === 'delivered') {
            return false;
        }
        if ($to === 'cancelled') {
            return in_array($from, ['pending', 'paid'], true);
        }
        $fromIndex = array_search($from, self::FLOW, true);
        $toIndex = array_search($to, self::FLOW, true);
        return $fromIndex !== false && $toIndex !== false && $toIndex > $fromIndex;
    }

    private function finishEvent(string $eventId, string $outcome): void
    {
        $stmt = $this->db->prepare('UPDATE webhook_events SET outcome = ? WHERE event_id = ?');
        $stmt->execute([$outcome, $eventId]);
    }
}
