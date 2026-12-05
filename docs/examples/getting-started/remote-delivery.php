<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;
use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\TerminalPayloadDTO;
use ExecKernel\Exceptions\ExecKernelException;

function deliveryView(NodePayloadDTO|TerminalPayloadDTO|null $payload): array
{
    if ($payload instanceof NodePayloadDTO) {
        return [
            'heading' => $payload->title,
            'choices' => array_map(static fn (array $edge): array => [
                'edgeId' => $edge['id'],
                'label' => $edge['labels'][0]['text'],
                'enabled' => $edge['enabled'],
            ], $payload->edges),
        ];
    }

    if ($payload instanceof TerminalPayloadDTO) {
        $messages = [];
        foreach ($payload->outputs as $output) {
            if ($output['type'] === 'content' && isset($output['content'])) {
                $messages[] = $output['content'];
            }
        }
        return [
            'heading' => $payload->title,
            'messages' => $messages,
        ];
    }

    throw new RuntimeException('The service did not return a displayable payload.');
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
));

try {
    $state = $client->start('delivery-options', ['delivery_available' => true], $lang);
    $sessionId = $state->sessionId;
    $choices = deliveryView($state->payload);

    $state = $client->navigate($state, 20);
    $confirmation = deliveryView($state->payload);

    $resumed = $client->resume($sessionId, $lang);

    echo json_encode([
        'sessionId' => $sessionId,
        'choices' => $choices,
        'confirmation' => $confirmation,
        'resumedNode' => $resumed->nodeId,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (ExecKernelException $error) {
    fwrite(STDERR, $error->code() . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
