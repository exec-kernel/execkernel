<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;
use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\DTO\TerminalPayloadDTO;
use ExecKernel\Exceptions\ExecKernelException;

function learningView(SessionStateDTO $state): array
{
    $payload = $state->payload;
    $view = [
        'sessionId' => $state->sessionId,
        'nodeId' => $state->nodeId,
        'title' => $payload?->title,
    ];

    if ($payload instanceof NodePayloadDTO) {
        return $view + [
            'kind' => 'choices',
            'choices' => array_map(static fn (array $edge): array => [
                'edgeId' => $edge['id'],
                'label' => $edge['labels'][0]['text'] ?? (string) $edge['id'],
                'enabled' => $edge['enabled'],
            ], $payload->edges),
        ];
    }

    if ($payload instanceof TerminalPayloadDTO) {
        $messages = [];
        $links = [];
        $redirect = null;

        foreach ($payload->outputs as $output) {
            if ($output['type'] === 'content' && is_string($output['content'] ?? null)) {
                $messages[] = $output['content'];
            } elseif ($output['type'] === 'url' && is_string($output['url'] ?? null)) {
                $links[] = [
                    'url' => $output['url'],
                    'label' => $output['label'] ?? $output['url'],
                ];
            } elseif ($output['type'] === 'redirect' && is_string($output['url'] ?? null)) {
                $redirect = $output['url'];
            }
        }

        return $view + [
            'kind' => 'result',
            'messages' => $messages,
            'links' => $links,
            'redirect' => $redirect,
        ];
    }

    throw new RuntimeException('The API did not return a displayable payload.');
}

$baseUrl = getenv('EXECKERNEL_BASE_URL');
$token = getenv('EXECKERNEL_API_TOKEN');
$lang = getenv('EXECKERNEL_LANG') ?: 'en';

if (!$baseUrl || !$token) {
    throw new RuntimeException('Set EXECKERNEL_BASE_URL and EXECKERNEL_API_TOKEN.');
}

$client = new ExecKernelHttpClient(new Config(
    baseUrl: $baseUrl,
    authToken: $token,
    timeoutSeconds: 5,
));

$sessionId = null;

try {
    $state = $client->start('learning-path', ['practiceEnabled' => false], $lang);
    $sessionId = $state->sessionId;
    $choices = learningView($state);

    // In a request handler, take the edge ID from the validated submitted choice.
    $state = $client->navigate($state, 101);
    $result = learningView($state);

    // A later request needs the retained identifier, not the previous DTO.
    $resumed = $client->resume($sessionId);
    $status = $client->status($sessionId);

    // This demonstration removes its session after reading the result.
    $deleted = $client->destroy($sessionId);

    echo json_encode([
        'choices' => $choices,
        'result' => $result,
        'resumedView' => learningView($resumed),
        'status' => [
            'currentNode' => $status->currentNode,
            'nodeStatus' => $status->nodeStatus,
        ],
        'deleted' => $deleted,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (ExecKernelException $error) {
    fwrite(STDERR, json_encode([
        'sessionId' => $sessionId,
        'code' => $error->code(),
        'message' => $error->getMessage(),
        'http' => $error->details()['http'] ?? null,
        'traceId' => $error->details()['trace_id'] ?? null,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
    exit(1);
}
