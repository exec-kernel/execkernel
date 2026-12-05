<?php

declare(strict_types=1);

namespace ExecKernel\Application\Api\Middleware;

use ExecKernel\Observability\HttpTraceId;

use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\MalformedRequestException;
use ExecKernel\Exception\SessionNotFoundException;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Observability\ExecKernelLoggerInterface;
use ExecKernel\Observability\MetricsAdapterInterface;
use ExecKernel\Observability\NullExecKernelLogger;
use ExecKernel\Observability\NullRuntimeMetricsCollector;
use ExecKernel\SessionStore\SessionStoreInterface;
use ExecKernel\SessionStore\ConditionalSessionStoreInterface;

final class ExecKernelHttpMiddleware
{
    private const API_REQUESTS_TOTAL = 'ek_api_requests_total';

    private FlowHttpResponseFactory $responses;
    private SdkApiCompatibilityValidator $versionValidator;
    private ExecKernelLoggerInterface $logger;
    private MetricsAdapterInterface $metricsCollector;

    public function __construct(
        private readonly ExecKernel $engine,
        private readonly GraphLoaderInterface $loader,
        private readonly SessionStoreInterface $sessionStore,
        private readonly HttpRequestNormalizer $normalizer = new HttpRequestNormalizer(),
        private readonly FlowRequestValidator $validator = new FlowRequestValidator(),
        ?FlowHttpResponseFactory $responses = null,
        ?SdkApiCompatibilityValidator $versionValidator = null,
        ?ExecKernelLoggerInterface $logger = null,
        ?MetricsAdapterInterface $metricsCollector = null,
    ) {
        $this->responses = $responses ?? new FlowHttpResponseFactory($this->engine, new ErrorHttpMapper());
        $this->versionValidator = $versionValidator ?? new SdkApiCompatibilityValidator();
        $this->logger = $logger ?? new NullExecKernelLogger();
        $this->metricsCollector = $metricsCollector ?? new NullRuntimeMetricsCollector();
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $traceId = $this->resolveTraceId($request);
        $action = 'unknown';

        try {
            $normalized = $this->normalizer->normalize($request);
            $action = $normalized['action'];
            $this->versionValidator->validate($request, $normalized['payload']);
            $response = match ($normalized['action']) {
                'start' => $this->handleStart($this->validator->validateStart($normalized['payload']), $traceId),
                'next' => $this->handleNext($this->validator->validateNext($normalized['payload']), $traceId),
                'resume' => $this->handleResume($this->validator->validateResume($normalized['payload']), $traceId),
                'destroy' => $this->handleDestroy($this->validator->validateDestroy($normalized['payload']), $traceId),
                default => $this->responses->error(new MalformedRequestException('Ruta no soportada.'), $traceId),
            };
        } catch (\Throwable $exception) {
            $response = $this->responses->error($exception, $traceId);
        }

        $this->logResponse($request, $response, $traceId, $action);
        $this->recordEndpointMetric($request, $response, $action);

        return $response;
    }

    public function start(HttpRequest $request): HttpResponse
    {
        $traceId = $this->resolveTraceId($request);

        try {
            $payload = $this->payloadFromRequest($request);
            $this->versionValidator->validate($request, $payload);

            $response = $this->handleStart($this->validator->validateStart($payload), $traceId);
        } catch (\Throwable $exception) {
            $response = $this->responses->error($exception, $traceId);
        }

        $this->logResponse($request, $response, $traceId, 'start');
        $this->recordEndpointMetric($request, $response, 'start');

        return $response;
    }

    public function next(HttpRequest $request): HttpResponse
    {
        $traceId = $this->resolveTraceId($request);

        try {
            $payload = $this->payloadFromRequest($request);
            $this->versionValidator->validate($request, $payload);

            $response = $this->handleNext($this->validator->validateNext($payload), $traceId);
        } catch (\Throwable $exception) {
            $response = $this->responses->error($exception, $traceId);
        }

        $this->logResponse($request, $response, $traceId, 'next');
        $this->recordEndpointMetric($request, $response, 'next');

        return $response;
    }

    public function resume(HttpRequest $request): HttpResponse
    {
        $traceId = $this->resolveTraceId($request);

        try {
            $payload = $this->payloadFromRequest($request);
            $this->versionValidator->validate($request, $payload);

            $response = $this->handleResume($this->validator->validateResume($payload), $traceId);
        } catch (\Throwable $exception) {
            $response = $this->responses->error($exception, $traceId);
        }

        $this->logResponse($request, $response, $traceId, 'resume');
        $this->recordEndpointMetric($request, $response, 'resume');

        return $response;
    }

    public function destroy(HttpRequest $request): HttpResponse
    {
        $traceId = $this->resolveTraceId($request);

        try {
            $normalized = $this->normalizer->normalize($request);
            if($normalized['action']!=='destroy')throw new \ExecKernel\Exception\RequestInputException('Ruta o método de borrado inválido.');
            $payload=$normalized['payload'];
            $this->versionValidator->validate($request, $payload);

            $response = $this->handleDestroy($this->validator->validateDestroy($payload), $traceId);
        } catch (\Throwable $exception) {
            $response = $this->responses->error($exception, $traceId);
        }

        $this->logResponse($request, $response, $traceId, 'destroy');
        $this->recordEndpointMetric($request, $response, 'destroy');

        return $response;
    }

    private function handleStart(StartRequest $request, string $traceId): HttpResponse
    {
        $graph = $this->loader->load($request->flowId);

        $lang = $request->lang ?? ($graph->defaultLang ?? ($graph->allowedLangs[array_key_first($graph->allowedLangs)]??''));
        $context = new Context($request->context);
        $sessionId = $request->sessionId ?? $this->generateSessionId();
        if($this->sessionStore->load($sessionId)!==null)throw new \ExecKernel\Exception\InvalidSessionStateException(['reason'=>'session_id_collision']);

        $result = $this->engine->start($graph, $lang, $context, false, $sessionId, $request->timestamp, deferEvents: true);
        $persisted=$this->persist($sessionId,$result,create:true,conditional:$this->conditionalStore());
        return $this->responses->success($result,$sessionId,$traceId,$persisted);
    }

    private function handleNext(NextRequest $request, string $traceId): HttpResponse
    {
        $state = $this->loadSession($request->sessionId);
        $conditional=$this->conditionalStore();
        $expectedHash=$conditional?->getStateHash($state);
        $graph = $this->loader->load($state->graphCode);
        $lang = $graph->defaultLang ?? ($graph->allowedLangs[array_key_first($graph->allowedLangs)]??'');
        $contextUpdates = $request->context === [] ? null : new Context($request->context);

        $result = $this->engine->choose(
            $graph,
            $state,
            $request->edgeId,
            $lang,
            $contextUpdates,
            false,
            $request->sessionId,
            $request->timestamp,
            deferEvents: true,
        );

        $persisted=$this->persist($request->sessionId,$result,$expectedHash,conditional:$conditional);
        return $this->responses->success($result,$request->sessionId,$traceId,$persisted);
    }

    private function handleResume(ResumeRequest $request, string $traceId): HttpResponse
    {
        $state = $this->loadSession($request->sessionId);
        $graph = $this->loader->load($state->graphCode);
        $lang = $request->lang ?? ($graph->defaultLang ?? ($graph->allowedLangs[array_key_first($graph->allowedLangs)]??''));

        $result = $this->engine->resume($graph, $state, $lang, false, $request->sessionId, $request->timestamp);

        return $this->responses->resumeSuccess($result->state, $result->payload, $request->sessionId, $traceId);
    }

    private function handleDestroy(DestroyRequest $request, string $traceId): HttpResponse
    {
        $this->sessionStore->delete($request->sessionId);

        return $this->responses->destroySuccess($request->sessionId, $traceId);
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadFromRequest(HttpRequest $request): array
    {
        $payload = $request->getBody();

        if (strtoupper(trim($request->getMethod())) === 'GET') {
            $payload = array_merge($request->getQuery(), $payload);
        }

        return $payload;
    }

    private function conditionalStore(): ?ConditionalSessionStoreInterface
    {
        return $this->sessionStore instanceof ConditionalSessionStoreInterface
            && $this->sessionStore->supportsConditionalWrites() ? $this->sessionStore : null;
    }

    private function persist(string $id,\ExecKernel\Domain\Engine\EngineResult $result,?string $expectedHash=null,bool $create=false,?ConditionalSessionStoreInterface $conditional=null):bool
    {
        try {
            $saved=$conditional===null?$this->sessionStore->save($id,$result->state)
                :($create?$conditional->createIfAbsent($id,$result->state)
                    :$conditional->saveWithExpectedHash($id,$result->state,$expectedHash));
            if ($saved->persisted&&$saved->state->toArray()!==$result->state->toArray()) {
                throw new \ExecKernel\Exception\DependencyFailureException(['reason'=>'session_save_unconfirmed']);
            }
        } catch (\Throwable $e) {
            $result->eventBatch?->discard();
            if($e instanceof \ExecKernel\Exception\ExecKernelException)throw $e;
            throw new \ExecKernel\Exception\DependencyFailureException(['reason'=>'session_save_unconfirmed']);
        }
        if ($saved->persisted) $result->eventBatch?->publish();
        else $result->eventBatch?->discard();
        return $saved->persisted;
    }

    private function loadSession(string $sessionId): SessionState
    {
        $state = $this->sessionStore->load($sessionId);
        if ($state === null) {
            throw new SessionNotFoundException($sessionId);
        }

        return $state;
    }


    private function resolveTraceId(HttpRequest $request): string
    {
        return HttpTraceId::fromHeaders($request->getHeaders());
    }

    private function logResponse(HttpRequest $request, HttpResponse $response, string $traceId, string $action): void
    {
        $body = $response->getBody();
        $ekCode = null;
        if (isset($body['error']) && is_array($body['error']) && is_string($body['error']['ek_code'] ?? null)) {
            $ekCode = $body['error']['ek_code'];
        }

        $level = $this->resolveLogLevel($response->getStatus());
        $context = [
            'event' => 'api.' . $action,
            'endpoint' => $this->normalizeEndpoint($request->getPath()),
            'method' => strtoupper(trim($request->getMethod())),
            'status' => $response->getStatus(),
            'correlation_id' => $traceId,
            'ek_code' => $ekCode,
        ];

        if (isset($body['session_id']) && is_string($body['session_id']) && $body['session_id'] !== '') {
            $context['session_id'] = $body['session_id'];
        }

        try {
            $this->logger->log($level,'api.request',\ExecKernel\Observability\ObservationData::fields($context));
        } catch (\Throwable) {
            // An optional logger cannot replace the HTTP response.
        }
    }

    private function recordEndpointMetric(HttpRequest $request, HttpResponse $response, string $action): void
    {
        $labels = [
            'endpoint' => $this->normalizeEndpoint($request->getPath()),
            'method' => strtoupper(trim($request->getMethod())),
            'status' => (string) $response->getStatus(),
            'action' => $action,
        ];

        try {
            $this->metricsCollector->incrementCounter(self::API_REQUESTS_TOTAL, $labels);
        } catch (\Throwable $exception) {
            // Metrics must never affect API flow.
        }
    }

    private function resolveLogLevel(int $status): string
    {
        if ($status >= 500) {
            return 'error';
        }

        if ($status >= 400) {
            return 'warning';
        }

        return 'info';
    }

    private function normalizeEndpoint(string $path): string
    {
        $normalized = '/' . ltrim($path, '/');
        $normalized = rtrim($normalized, '/');

        return $normalized === '' ? '/' : $normalized;
    }

    private function generateSessionId(): string
    {
        return bin2hex(random_bytes(10));
    }
}
