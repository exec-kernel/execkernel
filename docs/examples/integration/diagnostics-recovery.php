<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\Contracts\TransportInterface;
use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Client\HttpTransport;
use ExecKernel\Config\Config;
use ExecKernel\Exceptions\ExecKernelConnectionException;
use ExecKernel\Exceptions\ExecKernelException;
use ExecKernel\Utils\RetryPolicy;
use ExecKernel\Utils\SdkEventDispatcher;

// This teaching transport discards one successful reply after the real API
// has processed the choice. It does not simulate or replace the API.
final class LoseOneChoiceReply implements TransportInterface
{
    public int $choiceRequests = 0;
    private bool $loseReply = true;

    public function __construct(private TransportInterface $inner) {}

    public function request(string $method, string $uri, array $payload = [], array $headers = []): array
    {
        if ($method === 'POST' && $uri === '/execkernel/session/next') {
            ++$this->choiceRequests;
        }
        $reply = $this->inner->request($method, $uri, $payload, $headers);
        if ($this->loseReply && $method === 'POST'
            && $uri === '/execkernel/session/next' && $reply['status'] < 300) {
            $this->loseReply = false;
            throw new ExecKernelConnectionException(
                'EK-SYS-002',
                'The example discarded the successful choice reply.',
                ['retryable_transport' => false],
            );
        }
        return $reply;
    }
}

$baseUrl = getenv('EXECKERNEL_BASE_URL');
if (!is_string($baseUrl) || $baseUrl === '') {
    throw new RuntimeException('Set EXECKERNEL_BASE_URL to your API base URL.');
}
$token = getenv('EXECKERNEL_API_TOKEN');
$lang = $argv[1] ?? 'en';
$config = new Config(
    baseUrl: $baseUrl,
    authToken: is_string($token) && $token !== '' ? $token : null,
    retryPolicy: new RetryPolicy(retries: 2, backoffMs: 25),
    timeoutSeconds: 3,
    correlationId: 'learning-recovery',
);
$events = new SdkEventDispatcher();
$diagnostics = [];
$events->on(SdkEventDispatcher::EVENT_SESSION_ERROR,
    static function (array $event) use (&$diagnostics): void {
        $diagnostics[] = $event['error']; // Already projected diagnostic fields.
    });
$client = new ExecKernelHttpClient($config, dispatcher: $events);
$state = $client->start('learning-path', ['practiceEnabled' => false], $lang);

try {
    try {
        $client->navigate($state, 102);
    } catch (ExecKernelException $error) {
        $rejection = [
            'code' => $error->code(),
            'http' => $error->details()['http'] ?? null,
        ];
    }
    $current = $client->resume($state->sessionId, $lang);

    $loss = new LoseOneChoiceReply(new HttpTransport($config));
    $uncertainClient = new ExecKernelHttpClient($config, $loss);
    try {
        $current = $uncertainClient->navigate($current, 102, ['practiceEnabled' => true]);
    } catch (ExecKernelConnectionException $error) {
        $uncertainCode = $error->code();
        // The known ID lets the application ask what the API actually kept.
        $status = $client->status($state->sessionId);
        $recovered = $client->resume($state->sessionId, $lang);
    }

    echo json_encode([
        'rejected_choice' => $rejection ?? null,
        'node_after_rejection' => $current->nodeId,
        'uncertain_code' => $uncertainCode ?? null,
        'choice_requests_after_rejection' => $loss->choiceRequests,
        'status_node' => $status->currentNode ?? null,
        'recovered_node' => $recovered->nodeId ?? null,
        'recovered_terminal' => $recovered->isTerminal ?? null,
        'recovered_context' => $recovered->context ?? null,
        'diagnostic_events' => $diagnostics,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
} finally {
    $client->destroy($state->sessionId); // Remove this example's temporary session.
}
