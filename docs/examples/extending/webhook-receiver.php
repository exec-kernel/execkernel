<?php
declare(strict_types=1);

// Controlled test endpoint. It records full requests; it is not a business inbox.
// WEBHOOK_RECEIVER_DIR must be an existing writable directory outside public files.
// WEBHOOK_FAIL_FIRST=1 makes the first valid request for each delivery return 503.
function reply(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || ($_SERVER['REQUEST_URI'] ?? '') !== '/webhook') {
    reply(404, ['error' => 'unexpected_route']);
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
    reply(415, ['error' => 'json_required']);
}
$secret = getenv('WEBHOOK_SECRET');
$directory = getenv('WEBHOOK_RECEIVER_DIR');
if (!is_string($secret) || $secret === '' || !is_string($directory)
    || !is_dir($directory) || !is_writable($directory)) {
    reply(500, ['error' => 'receiver_not_configured']);
}

$rawBody = file_get_contents('php://input');
if (!is_string($rawBody) || strlen($rawBody) > 8192) {
    reply(413, ['error' => 'body_too_large']);
}
$receivedSignature = $_SERVER['HTTP_X_EXECKERNEL_SIGNATURE'] ?? '';
$expectedSignature = 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
if (!hash_equals($expectedSignature, $receivedSignature)) {
    reply(401, ['error' => 'invalid_signature']);
}
try {
    $event = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    reply(400, ['error' => 'invalid_json']);
}
if (!is_array($event)
    || ($event['event'] ?? null) !== 'execkernel.node.terminal'
    || ($event['graph'] ?? null) !== 'review-notice'
    || ($event['graph_version'] ?? null) !== '1.0.0'
    || ($event['context_scope'] ?? null) !== 'result'
    || ($event['node_id'] ?? null) !== 20
    || !is_string($event['delivery_id'] ?? null)
    || preg_match('/^[a-f0-9]{64}$/D', $event['delivery_id']) !== 1
    || !is_array($event['context'] ?? null)
    || !is_string($event['context']['reference'] ?? null)
    || $event['context']['reference'] === '') {
    reply(422, ['error' => 'unexpected_event']);
}

$counter = fopen($directory . '/' . $event['delivery_id'] . '.count', 'c+');
if ($counter === false || !flock($counter, LOCK_EX)) {
    reply(500, ['error' => 'cannot_record_request']);
}
$attempt = (int) stream_get_contents($counter) + 1;
rewind($counter);
ftruncate($counter, 0);
fwrite($counter, (string) $attempt);
fflush($counter);

$status = getenv('WEBHOOK_FAIL_FIRST') === '1' && $attempt === 1 ? 503 : 200;
$record = [
    'request_number' => $attempt,
    'received_at' => microtime(true),
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $_SERVER['REQUEST_URI'],
    'protocol' => $_SERVER['SERVER_PROTOCOL'],
    'headers' => getallheaders(),
    'body' => $rawBody,
    'delivery_id' => $event['delivery_id'],
    'reference' => $event['context']['reference'],
    'http_status' => $status,
];
$written = file_put_contents(
    $directory . '/requests.jsonl',
    json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
    FILE_APPEND | LOCK_EX,
);
flock($counter, LOCK_UN);
fclose($counter);
if ($written === false) {
    reply(500, ['error' => 'cannot_record_request']);
}

reply($status, $status === 200
    ? ['accepted' => true, 'reference' => $event['context']['reference']]
    : ['accepted' => false, 'error' => 'temporary_unavailable']);
