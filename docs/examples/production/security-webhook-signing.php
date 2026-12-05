<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\WebhookDispatcherInterface;
use ExecKernel\Domain\Security\CredentialProviderInterface;
use ExecKernel\Infrastructure\Security\EnvCredentialProvider;
use ExecKernel\Infrastructure\Webhooks\DefaultWebhookIdempotencyKeyGenerator;
use ExecKernel\Infrastructure\Webhooks\ResilientWebhookDispatcher;
use ExecKernel\Infrastructure\Webhooks\ResilientWebhookDispatcherConfig;
use ExecKernel\Infrastructure\Webhooks\WebhookCircuitBreakerConfig;
use ExecKernel\Infrastructure\Webhooks\WebhookDispatchException;
use ExecKernel\Infrastructure\Webhooks\WebhookIdempotencyConfig;
use ExecKernel\Infrastructure\Webhooks\WebhookRequest;
use ExecKernel\Infrastructure\Webhooks\WebhookRetryPolicy;
use ExecKernel\Infrastructure\Webhooks\WebhookTransportInterface;
use ExecKernel\Infrastructure\Webhooks\WebhookTransportResponse;

// Application adapter: the destination-to-key mapping is trusted configuration.
final class SigningWebhookDispatcher implements WebhookDispatcherInterface
{
    /** @param array<string, string> $credentialKeysByUrl */
    public function __construct(
        private readonly WebhookDispatcherInterface $next,
        private readonly CredentialProviderInterface $credentials,
        private readonly array $credentialKeysByUrl,
    ) {
    }

    public function dispatch(array $webhookConfig, array $payload): void
    {
        $url = $webhookConfig['url'] ?? null;
        $key = is_string($url) ? ($this->credentialKeysByUrl[$url] ?? null) : null;
        if ($key === null) {
            throw new WebhookDispatchException('Webhook destination is not configured.');
        }

        $webhookConfig['secret'] = $this->credentials->get($key);
        $this->next->dispatch($webhookConfig, $payload);
    }
}

// This inspection transport makes no HTTP request. It checks the signed bytes
// locally, like a receiver, and prints only an application-facing summary.
final class PreviewWebhookTransport implements WebhookTransportInterface
{
    public function __construct(
        #[\SensitiveParameter] private readonly string $verificationKey,
    ) {
    }

    public function send(WebhookRequest $request): WebhookTransportResponse
    {
        $expected = 'sha256=' . hash_hmac('sha256', $request->body, $this->verificationKey);
        $body = json_decode($request->body, true, 512, JSON_THROW_ON_ERROR);
        echo json_encode([
            'destination' => $request->url,
            'signature_valid' => hash_equals(
                $expected,
                $request->headers['X-ExecKernel-Signature'] ?? '',
            ),
            'body_fields' => array_keys($body),
            'credential_in_body' => str_contains($request->body, $this->verificationKey),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
        return new WebhookTransportResponse(204, '');
    }
}

$credentials = new EnvCredentialProvider();
$httpDispatcher = new ResilientWebhookDispatcher(
    new ResilientWebhookDispatcherConfig(
        retryPolicy: new WebhookRetryPolicy(1, 0, 1.0, 0),
        timeoutMs: 1000,
        circuitBreaker: new WebhookCircuitBreakerConfig(3, 1000, 1),
        idempotency: new WebhookIdempotencyConfig(
            true,
            'Idempotency-Key',
            new DefaultWebhookIdempotencyKeyGenerator(),
        ),
    ),
    transport: new PreviewWebhookTransport($credentials->get('APP_WEBHOOK_SECRET')),
);
$dispatcher = new SigningWebhookDispatcher(
    $httpDispatcher,
    $credentials,
    ['https://receiver.example.test/events' => 'APP_WEBHOOK_SECRET'],
);

// A graph subscription or application configuration contains no secret value.
$subscription = ['url' => 'https://receiver.example.test/events'];
$payload = [
    'event' => 'document.reviewed',
    'context' => ['documentRef' => 'DOC-42'],
    'event_id' => 'security-example-event',
];
$dispatcher->dispatch($subscription, $payload);

try {
    $dispatcher->dispatch(['url' => 'https://other.example.test/events'], $payload);
} catch (WebhookDispatchException $error) {
    echo json_encode(['destination_rejected' => true], JSON_THROW_ON_ERROR), "\n";
}
