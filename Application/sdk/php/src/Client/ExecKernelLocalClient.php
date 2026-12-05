<?php

declare(strict_types=1);

namespace ExecKernel\Client;

use ExecKernel\Client\Contracts\ExecKernelClientInterface;
use ExecKernel\Client\Contracts\LocalEngineInterface;
use ExecKernel\DTO\GraphInspectionDTO;
use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\DTO\SessionStatusDTO;
use ExecKernel\Exceptions\ExecKernelException;
use ExecKernel\Exceptions\ExecKernelInvalidStateException;
use ExecKernel\Serializer\PayloadHydrator;
use ExecKernel\Serializer\StateSerializer;
use ExecKernel\Utils\SdkData;
use ExecKernel\Utils\ExecKernelErrorMapper;
use ExecKernel\Utils\SdkEventDispatcher;

final class ExecKernelLocalClient implements ExecKernelClientInterface
{
    private readonly PayloadHydrator $hydrator;
    private readonly ExecKernelErrorMapper $errorMapper;

    public function __construct(
        private readonly LocalEngineInterface $engine,
        private readonly ?SdkEventDispatcher $dispatcher = null
    )
    {
        $this->hydrator = new PayloadHydrator();
        $this->errorMapper = new ExecKernelErrorMapper();
    }

    public function start(string $flowId, array $context = [], ?string $lang = null): SessionStateDTO
    {
        $state = $this->wrap(fn () => $this->engine->start($flowId, $context, $lang));

        $this->emitSessionStart($flowId, $state);
        $this->emitSessionOutcome($state);

        return $state;
    }

    public function navigate(SessionStateDTO $state, int $edgeId, array $context = []): SessionStateDTO
    {
        $nextState = $this->wrap(fn () => $this->engine->next($this->toArray($state), $edgeId, $context),$state->sessionId);

        $this->emitSessionOutcome($nextState);

        return $nextState;
    }

    public function resume(string $sessionId, ?string $lang = null): SessionStateDTO
    {
        $state = $this->wrap(fn () => $this->engine->restore(SdkData::sessionId($sessionId), $lang),$sessionId);

        $this->emitSessionOutcome($state);

        return $state;
    }

    public function destroy(string $sessionId): bool
    {
        $data=$this->wrapRaw(fn()=> $this->engine->destroy(SdkData::sessionId($sessionId)));
        return ($data['deleted']??null)===true;
    }

    public function inspect(string $flowId): GraphInspectionDTO
    {
        return $this->wrapRaw(fn()=> $this->hydrator->hydrateInspection($this->engine->inspect($flowId)));
    }

    public function status(string $sessionId): SessionStatusDTO
    {
        return $this->wrapRaw(fn()=> $this->hydrator->hydrateStatus($this->engine->status(SdkData::sessionId($sessionId))));
    }

    /**
     * @param callable(): array<string, mixed> $operation
     */
    private function wrap(callable $operation,?string $expectedId=null): SessionStateDTO
    {
        try {
            $payload = $operation();
            $state=$this->hydrator->hydrateSessionState($payload);
            if ($expectedId!==null && $state->sessionId!==$expectedId) SdkData::invalid('session_id');
            return $state;
        } catch (ExecKernelException $exception) {
            $this->emitSessionError($exception);
            throw $exception;
        } catch (\Throwable $throwable) {
            $exception = $this->errorMapper->fromThrowable($throwable);
            $this->emitSessionError($exception);
            throw $exception;
        }
    }

    /**
     * @param callable(): mixed $operation
     */
    private function wrapRaw(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (ExecKernelException $exception) {
            $this->emitSessionError($exception);
            throw $exception;
        } catch (\Throwable $throwable) {
            $exception = $this->errorMapper->fromThrowable($throwable);
            $this->emitSessionError($exception);
            throw $exception;
        }
    }

    private function toArray(SessionStateDTO $state): array
    {
        return StateSerializer::toArray($state);
    }

    private function emitSessionStart(string $flowId, SessionStateDTO $state): void
    {
        if ($this->dispatcher === null) {
            return;
        }

        $this->dispatcher->emit(SdkEventDispatcher::EVENT_SESSION_START, [
            'flow_id' => $flowId,
            'session_id' => $state->sessionId,
            'node_id' => $state->nodeId,
            'is_terminal' => $state->isTerminal,
            'context' => $state->context,
            'history' => $state->history,
            'payload' => $state->payload,
        ]);
    }

    private function emitSessionOutcome(SessionStateDTO $state): void
    {
        if ($this->dispatcher === null) {
            return;
        }

        $event = $state->isTerminal
            ? SdkEventDispatcher::EVENT_SESSION_TERMINAL
            : SdkEventDispatcher::EVENT_SESSION_NODE;

        $this->dispatcher->emit($event, [
            'session_id' => $state->sessionId,
            'node_id' => $state->nodeId,
            'is_terminal' => $state->isTerminal,
            'context' => $state->context,
            'history' => $state->history,
            'payload' => $state->payload,
        ]);
    }

    private function emitSessionError(ExecKernelException $exception): void
    {
        if ($this->dispatcher === null) {
            return;
        }

        $this->dispatcher->emit(SdkEventDispatcher::EVENT_SESSION_ERROR, [
            'error' => $exception->toArray(),
        ]);
    }
}
