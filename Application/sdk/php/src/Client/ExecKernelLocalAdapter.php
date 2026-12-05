<?php

declare(strict_types=1);

namespace ExecKernel\Client;

use ExecKernel\Client\Contracts\LocalEngineInterface;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\EngineResult;
use ExecKernel\Exception\DependencyFailureException;
use ExecKernel\Exception\NodeNotFoundException;
use ExecKernel\Utils\SdkData;
use ExecKernel\Application\GraphInspection;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\DTO\ErrorDTO;
use ExecKernel\Exception\ExecKernelException as DomainExecKernelException;
use ExecKernel\Exception\InvalidSessionStateException;
use ExecKernel\Exception\SessionNotFoundException;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\SessionStore\SessionStoreInterface;
use ExecKernel\SessionStore\ConditionalSessionStoreInterface;
use ExecKernel\Utils\ExecKernelErrorMapper;

final class ExecKernelLocalAdapter implements LocalEngineInterface
{
    private ExecKernelErrorMapper $errorMapper;

    /**
     * @var callable(): string
     */
    private $sessionIdFactory;

    /**
     * @param callable(): string|null $sessionIdFactory
     */
    public function __construct(
        private readonly ExecKernel $engine,
        private readonly GraphLoaderInterface $loader,
        private readonly SessionStoreInterface $sessionStore,
        ?callable $sessionIdFactory = null,
    ) {
        $this->errorMapper = new ExecKernelErrorMapper();
        $this->sessionIdFactory = $sessionIdFactory ?? static fn (): string => bin2hex(random_bytes(10));
    }

    public function start(string $flowId, array $context = [], ?string $lang = null): array
    {
        try {
            $sessionId = $this->generateSessionId();
            if ($this->readSession($sessionId)!==null) {
                throw new InvalidSessionStateException(['reason'=>'session_id_collision']);
            }
            $graph = $this->loader->load($flowId);

            $resolvedLang = $this->resolveLang($graph,$lang);

            $result = $this->engine->start(
                $graph,
                $resolvedLang,
                new Context($context),
                false,
                $sessionId,
                deferEvents: true,
            );

            $this->persist($sessionId,$result,create:true,conditional:$this->conditionalStore());
            return $this->buildStatePayload($sessionId, $result->state, $result->payload,$resolvedLang);
        } catch (DomainExecKernelException $exception) {
            throw $this->mapDomainException($exception);
        } catch (\Throwable $throwable) {
            throw $this->errorMapper->fromThrowable($throwable);
        }
    }

    public function next(array $state, int $edgeId, array $context = []): array
    {
        try {
            $sessionId = $this->extractSessionId($state);
            $storedState = $this->loadSession($sessionId);
            $conditional = $this->conditionalStore();
            $expectedHash = $conditional?->getStateHash($storedState);
            $graph = $this->loader->load($storedState->graphCode);
            $resolvedLang = $this->resolveLang($graph,SdkData::text($state['lang']??null,'lang'));
            $contextUpdates = $context === [] ? null : new Context($context);

            $result = $this->engine->choose(
                $graph,
                $storedState,
                $edgeId,
                $resolvedLang,
                $contextUpdates,
                false,
                $sessionId,
                deferEvents: true,
            );

            $this->persist($sessionId,$result,$expectedHash,conditional:$conditional);
            return $this->buildStatePayload($sessionId, $result->state, $result->payload,$resolvedLang);
        } catch (DomainExecKernelException $exception) {
            throw $this->mapDomainException($exception);
        } catch (\Throwable $throwable) {
            throw $this->errorMapper->fromThrowable($throwable);
        }
    }

    public function restore(string $sessionId, ?string $lang = null): array
    {
        try {
            $state = $this->loadSession($sessionId);
            $graph = $this->loader->load($state->graphCode);
            $resolvedLang = $this->resolveLang($graph,$lang);

            $result = $this->engine->resume($graph, $state, $resolvedLang, false, $sessionId);

            return $this->buildStatePayload($sessionId, $result->state, $result->payload,$resolvedLang);
        } catch (DomainExecKernelException $exception) {
            throw $this->mapDomainException($exception);
        } catch (\Throwable $throwable) {
            throw $this->errorMapper->fromThrowable($throwable);
        }
    }

    public function destroy(string $sessionId): array
    {
        try {
            SdkData::sessionId($sessionId);
            // SessionStoreInterface::delete is idempotent, normal return confirms.
            $this->sessionStore->delete($sessionId);
            return ['session_id'=>$sessionId,'deleted'=>true];
        } catch (DomainExecKernelException $e) {
            throw $this->mapDomainException($e);
        } catch (\ExecKernel\Exceptions\ExecKernelException $e) {
            throw $e;
        } catch (\Throwable) {
            throw $this->mapDomainException(new DependencyFailureException(['reason'=>'session_delete_unconfirmed']));
        }
    }

    public function inspect(string $flowId): array
    {
        try {
            $graph = $this->loader->load($flowId);
            return GraphInspection::fromGraph($graph);
        } catch (DomainExecKernelException $exception) {
            throw $this->mapDomainException($exception);
        } catch (\Throwable $throwable) {
            throw $this->errorMapper->fromThrowable($throwable);
        }
    }

    public function status(string $sessionId): array
    {
        try {
            $state = $this->loadSession($sessionId);
            $nodeStatus = null;

            $graph = $this->loader->load($state->graphCode);
            $graph=$this->engine->resolveSessionGraph($graph,$state);
            $node = $graph->nodesById[$state->currentNodeId] ?? null;
            if (!$node instanceof Node) throw new NodeNotFoundException($state->currentNodeId);
            $nodeStatus = $node->isTerminal ? 'terminal' : 'active';

            return [
                'currentNode' => $state->currentNodeId,
                'nodeStatus' => $nodeStatus,
                'logsTail' => null,
            ];
        } catch (DomainExecKernelException $exception) {
            throw $this->mapDomainException($exception);
        } catch (\Throwable $throwable) {
            throw $this->errorMapper->fromThrowable($throwable);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function buildStatePayload(string $sessionId, SessionState $state, array $payload,string $lang): array
    {
        return array_merge($state->toArray(), [
            'session_id' => $sessionId,
            'payload' => $payload,
            'lang' => $lang,
        ]);
    }

    /**
     * @param array<string, mixed> $state
     */
    private function extractSessionId(array $state): string
    {
        $sessionId = SdkData::alias($state,['session_id','sessionId']);

        if (!is_string($sessionId) || trim($sessionId) === '') {
            throw new InvalidSessionStateException([
                'reason' => 'session_id_missing',
                'session' => $state,
            ]);
        }

        return $sessionId;
    }

    private function loadSession(string $sessionId): SessionState
    {
        SdkData::sessionId($sessionId);
        $state = $this->readSession($sessionId);
        if ($state === null) {
            throw new SessionNotFoundException($sessionId);
        }

        return $state;
    }


    private function readSession(string $sessionId): ?SessionState
    {
        try {
            return $this->sessionStore->load($sessionId);
        } catch (DomainExecKernelException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new DependencyFailureException(['reason'=>'session_load_failed']);
        }
    }

    private function generateSessionId(): string
    {
        $factory = $this->sessionIdFactory;

        return SdkData::sessionId($factory());
    }

    private function resolveLang(Graph $graph,?string $lang): string
    {
        return $lang??$graph->defaultLang??($graph->allowedLangs[array_key_first($graph->allowedLangs)]??'');
    }

    private function conditionalStore(): ?ConditionalSessionStoreInterface
    {
        return $this->sessionStore instanceof ConditionalSessionStoreInterface
            && $this->sessionStore->supportsConditionalWrites() ? $this->sessionStore : null;
    }

    private function persist(string $sessionId,EngineResult $result,?string $expectedHash=null,bool $create=false,?ConditionalSessionStoreInterface $conditional=null): void
    {
        try {
            $saved=$conditional===null?$this->sessionStore->save($sessionId,$result->state)
                :($create?$conditional->createIfAbsent($sessionId,$result->state)
                    :$conditional->saveWithExpectedHash($sessionId,$result->state,$expectedHash));
            if (!$saved->persisted || $saved->state->toArray()!==$result->state->toArray()) {
                throw new DependencyFailureException(['reason'=>'session_save_unconfirmed']);
            }
        } catch (DomainExecKernelException $e) {
            $result->eventBatch?->discard();
            throw $e;
        } catch (\Throwable) {
            $result->eventBatch?->discard();
            throw new DependencyFailureException(['reason'=>'session_save_unconfirmed']);
        }
        $result->eventBatch?->publish();
    }

    private function mapDomainException(DomainExecKernelException $exception): \ExecKernel\Exceptions\ExecKernelException
    {
        $error = new ErrorDTO(
            $exception->ekCode,
            $exception->getMessage(),
            $exception->severity,
            $exception->context,
            $exception->hint,
        );

        return $this->errorMapper->fromErrorDto($error);
    }
}
