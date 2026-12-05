<?php

declare(strict_types=1);

namespace ExecKernel\Utils;

final class SdkEventDispatcher
{
    public const EVENT_SESSION_START = 'session:start';
    public const EVENT_SESSION_NODE = 'session:node';
    public const EVENT_SESSION_TERMINAL = 'session:terminal';
    public const EVENT_SESSION_ERROR = 'session:error';
    public const EVENT_HTTP_REQUEST = 'http:request';
    public const EVENT_HTTP_RESPONSE = 'http:response';

    /**
     * @var array<string, list<callable>>
     */
    private array $listeners = [];

    public function on(string $event, callable $listener): void
    {
        $this->listeners[$event][] = $listener;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function emit(string $event, array $payload = []): void
    {
        if (($this->listeners[$event]??[])===[]) return;
        try {
            $payload = SdkDiagnostic::project($event, $payload);
        } catch (\Throwable) {
            return; // Diagnostic projection is best-effort too.
        }
        foreach ($this->listeners[$event] ?? [] as $listener) {
            try {
                $listener($payload);
            } catch (\Throwable) {
                // SDK observers are best-effort, never part of a decision.
            }
        }
    }
}
