<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Graph\Graph;

final class WebhookRuntimeListenerFactory
{
    public function __construct(
        private readonly ?WebhookPayloadBuilder $payloadBuilder = null,
    ) {
    }

    public function attachToEngine(
        ExecKernel $engine,
        Graph $graph,
        PluginRegistry $registry,
    ): ?WebhookRuntimeListener {
        $dispatchers = $registry->instantiateWebhookDispatchers();
        if ($dispatchers === []) {
            return null;
        }

        $dispatcher = $this->resolveDispatcher($dispatchers);
        $listener = new WebhookRuntimeListener($graph, $dispatcher, $this->payloadBuilder);

        $engine->attachRuntimeListener($listener);

        return $listener;
    }

    /**
     * @param list<\ExecKernel\Domain\Engine\WebhookDispatcherInterface> $dispatchers
     */
    private function resolveDispatcher(array $dispatchers): \ExecKernel\Domain\Engine\WebhookDispatcherInterface
    {
        if (count($dispatchers) === 1) {
            return $dispatchers[0];
        }

        return new CompositeWebhookDispatcher($dispatchers);
    }
}
