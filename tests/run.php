<?php
declare(strict_types=1);

/**
 * Tests for the webhook handler and the JSON client.
 * Run: php tests/run.php
 * Needs PHP 8.1+ with pdo_sqlite. No other dependencies.
 */

require __DIR__ . '/../webhook-handler/OrderWebhookHandler.php';
require __DIR__ . '/../feed-fetcher/JsonApiClient.php';

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "ok    $name\n";
    } else {
        $failed++;
        echo "FAIL  $name" . ($detail !== '' ? " ($detail)" : '') . "\n";
    }
}

const SECRET = 'test-secret-not-real';
const NOW = 1_800_000_000;

function freshDb(): PDO
{
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec((string) file_get_contents(__DIR__ . '/../webhook-handler/schema.sql'));
    $db->exec("INSERT INTO orders (order_ref, status) VALUES ('A-1001', 'pending'), ('A-1002', 'shipped')");
    return $db;
}

/** @return array{0:string,1:array<string,string>} body and headers */
function signed(array $event, ?int $timestamp = null, string $secret = SECRET): array
{
    $timestamp ??= NOW;
    $body = json_encode($event, JSON_THROW_ON_ERROR);
    return [$body, [
        'x-webhook-timestamp' => (string) $timestamp,
        'x-webhook-signature' => hash_hmac('sha256', $timestamp . '.' . $body, $secret),
    ]];
}

function orderStatus(PDO $db, string $ref): string
{
    $stmt = $db->prepare('SELECT status FROM orders WHERE order_ref = ?');
    $stmt->execute([$ref]);
    return (string) $stmt->fetchColumn();
}

function event(string $id, string $type, string $ref = 'A-1001', int $at = NOW): array
{
    return ['id' => $id, 'type' => $type, 'order_ref' => $ref, 'occurred_at' => $at];
}

// --- Webhook handler ---

$db = freshDb();
$handler = new OrderWebhookHandler($db, SECRET);

[$body, $headers] = signed(event('evt_1', 'order.paid'));
$r = $handler->handle($body, $headers, NOW);
check('valid paid event is applied', $r->outcome === 'applied' && orderStatus($db, 'A-1001') === 'paid', $r->message);

$r = $handler->handle($body, $headers, NOW);
$count = (int) $db->query("SELECT COUNT(*) FROM webhook_events WHERE event_id = 'evt_1'")->fetchColumn();
check('retry of the same event is ignored', $r->outcome === 'duplicate' && $count === 1, $r->outcome);

[$body, $headers] = signed(event('evt_2', 'order.paid'), null, 'wrong-secret');
$r = $handler->handle($body, $headers, NOW);
check('bad signature is rejected', $r->status === 401, (string) $r->status);

[$body, $headers] = signed(event('evt_3', 'order.paid'), NOW - 3600);
$r = $handler->handle($body, $headers, NOW);
check('old signed request is rejected (replay)', $r->status === 401, (string) $r->status);

$r = $handler->handle('{"id":"evt_4"}', [], NOW);
check('missing signature headers are rejected', $r->status === 401, (string) $r->status);

[$body, $headers] = signed(event('evt_5', 'order.shipped', 'A-1001', NOW + 60));
$handler->handle($body, $headers, NOW);
[$body, $headers] = signed(event('evt_6', 'order.paid', 'A-1001', NOW + 10));
$r = $handler->handle($body, $headers, NOW);
check('late older event does not move the order back', $r->outcome === 'stale' && orderStatus($db, 'A-1001') === 'shipped', $r->outcome);

[$body, $headers] = signed(event('evt_7', 'order.cancelled', 'A-1002', NOW + 120));
$r = $handler->handle($body, $headers, NOW);
check('shipped order cannot be cancelled by webhook', $r->outcome === 'not_allowed' && orderStatus($db, 'A-1002') === 'shipped', $r->outcome);

[$body, $headers] = signed(event('evt_8', 'order.paid', 'NOPE'));
$r = $handler->handle($body, $headers, NOW);
check('unknown order is logged and acknowledged', $r->status === 200 && $r->outcome === 'unknown_order', $r->outcome);

[$body, $headers] = signed(['id' => 'evt_9', 'type' => 'order.exploded', 'order_ref' => 'A-1001', 'occurred_at' => NOW]);
$r = $handler->handle($body, $headers, NOW);
check('unknown event type is rejected', $r->status === 400, (string) $r->status);

[$body, $headers] = signed(['id' => 'evt_10', 'type' => 'order.paid', 'order_ref' => 'A-1001']);
$r = $handler->handle($body, $headers, NOW);
check('missing occurred_at is rejected', $r->status === 400, (string) $r->status);

// --- JSON client ---

final class FakeTransport implements HttpTransport
{
    public int $calls = 0;
    /** @param array<int, HttpResponse|ApiException> $queue */
    public function __construct(private array $queue)
    {
    }
    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): HttpResponse
    {
        $this->calls++;
        $next = array_shift($this->queue);
        if ($next instanceof ApiException) {
            throw $next;
        }
        return $next ?? new HttpResponse(500, '{}');
    }
}

$waits = [];
$recordSleep = function (int $ms) use (&$waits): void {
    $waits[] = $ms;
};

$t = new FakeTransport([
    new ApiException('Connection failed: timeout'),
    new HttpResponse(503, 'busy'),
    new HttpResponse(200, '{"tracking_number":"1Z999","status":"in_transit"}'),
]);
$client = new JsonApiClient('https://api.example.com', 'token', $t, 15, [500, 1500, 4000], $recordSleep);
$data = $client->getJson('/shipments/1', ['tracking_number', 'status']);
check('retries timeouts and 503, then succeeds', $data['status'] === 'in_transit' && $t->calls === 3, "calls={$t->calls}");
check('backoff waits grow between retries', $waits === [500, 1500], json_encode($waits));

$waits = [];
$t = new FakeTransport([
    new HttpResponse(429, 'slow down', ['retry-after' => '2']),
    new HttpResponse(200, '{"ok":true}'),
]);
$client = new JsonApiClient('https://api.example.com', 'token', $t, 15, [500, 1500], $recordSleep);
$client->getJson('/rates');
check('429 waits for Retry-After', $waits === [2000], json_encode($waits));

$t = new FakeTransport([new HttpResponse(404, '{"error":"not found"}')]);
$client = new JsonApiClient('https://api.example.com', 'token', $t, 15, [500, 1500], $recordSleep);
try {
    $client->getJson('/missing');
    check('404 is not retried', false);
} catch (ApiException $e) {
    check('404 is not retried', $t->calls === 1 && $e->httpStatus === 404, "calls={$t->calls}");
}

$t = new FakeTransport([new HttpResponse(500, 'x'), new HttpResponse(500, 'x'), new HttpResponse(500, 'x')]);
$client = new JsonApiClient('https://api.example.com', 'token', $t, 15, [1, 1], $recordSleep);
try {
    $client->getJson('/down');
    check('gives up after the last retry', false);
} catch (ApiException $e) {
    check('gives up after the last retry', $t->calls === 3 && $e->attempts === 3, "calls={$t->calls}");
}

$t = new FakeTransport([new HttpResponse(200, '<html>maintenance</html>')]);
$client = new JsonApiClient('https://api.example.com', 'token', $t, 15, [], $recordSleep);
try {
    $client->getJson('/rates');
    check('non-JSON 200 response is an error', false);
} catch (ApiException $e) {
    check('non-JSON 200 response is an error', str_contains($e->getMessage(), 'not valid JSON'), $e->getMessage());
}

$t = new FakeTransport([new HttpResponse(200, '{"status":"ok"}')]);
$client = new JsonApiClient('https://api.example.com', 'token', $t, 15, [], $recordSleep);
try {
    $client->getJson('/rates', ['tracking_number']);
    check('missing required field is an error', false);
} catch (ApiException $e) {
    check('missing required field is an error', str_contains($e->getMessage(), 'tracking_number'), $e->getMessage());
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
