<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

use ExecKernel\Domain\Engine\WebhookDispatcherInterface;

final class ResilientWebhookDispatcher implements WebhookDispatcherInterface
{
    private WebhookTransportInterface $transport;
    private WebhookCircuitBreaker $circuitBreaker;
    private WebhookSleeperInterface $sleeper;

    public function __construct(
        private readonly ResilientWebhookDispatcherConfig $config,
        ?WebhookTransportInterface $transport = null,
        ?WebhookClockInterface $clock = null,
        ?WebhookSleeperInterface $sleeper = null,
    ) {
        $this->transport=$transport ?? new CurlWebhookTransport();
        $this->circuitBreaker=new WebhookCircuitBreaker($config->circuitBreaker,$clock ?? new SystemWebhookClock());
        $this->sleeper=$sleeper ?? new UsleepWebhookSleeper();
    }

    public function dispatch(array $webhookConfig,array $payload): void
    {
        // Validate/serialize/sign before claiming a circuit trial. A local
        // configuration error is not a remote endpoint failure.
        [$config,$payload]=WebhookDelivery::prepare($webhookConfig,$payload);
        $request=WebhookDelivery::request($config,$payload,$this->config->timeoutMs,$this->config->idempotency);
        $url=$request->url;
        $halfOpen=$this->circuitBreaker->allowRequest($url);
        $maxAttempts=$halfOpen ? 1 : $this->config->retryPolicy->maxAttempts;
        try {
            for ($attempt=1;$attempt<=$maxAttempts;++$attempt) {
                $failure=null;
                try {
                    $response=$this->transport->send($request);
                    $status=$response->statusCode;
                    if ($status>=200 && $status<300) {
                        $this->circuitBreaker->recordSuccess($url);
                        return;
                    }
                    if (!$this->isRetryableStatus($status)) {
                        throw new WebhookRetryExceededException('Webhook returned a non-retryable HTTP status: '.$status);
                    }
                    $failure=new WebhookRetryExceededException('Webhook returned a retryable HTTP status: '.$status);
                } catch (WebhookTimeoutException|WebhookTransportException $e) {
                    $failure=$e;
                }
                if ($attempt===$maxAttempts) {
                    throw new WebhookRetryExceededException('Webhook delivery attempts exhausted.',0,$failure);
                }
                $this->sleeper->sleepMs($this->config->retryPolicy->delayForAttempt($attempt));
            }
        } catch (\Throwable $failure) {
            // Exactly one terminal outcome per delivery, not per attempt.
            $this->circuitBreaker->recordFailure($url);
            throw $failure;
        }
    }

    private function isRetryableStatus(int $status): bool
    {
        return ($status>=500 && $status<=599) || $status===408 || $status===429;
    }
}
