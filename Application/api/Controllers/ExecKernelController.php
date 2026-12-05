<?php

declare(strict_types=1);

namespace ExecKernel\Application\Api\Controllers;

use ExecKernel\Application\Api\DTO\ExecKernelRequest;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\SessionStore\SessionStoreInterface;
use ExecKernel\SessionStore\ConditionalSessionStoreInterface;
use ExecKernel\Exception\DependencyFailureException;
use InvalidArgumentException;

final class ExecKernelController
{
    public function __construct(
        private readonly ExecKernel $engine,
        private readonly string $projectRoot,
        private readonly SessionStoreInterface $sessionStore,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status:int, body: array<string, mixed>}
     */
    public function handleNext(array $payload): array
    {
        $started = null;
        $result = null;
        try {
            $request = ExecKernelRequest::fromArray($payload);
            $graph = $this->loadScenarioGraph($request->scenario);


            $state = null;
            $conditional = null;
            $expectedHash = null;
            if ($request->persist) {
                $state = $this->sessionStore->load($request->sessionId);
                if ($this->sessionStore instanceof ConditionalSessionStoreInterface
                    && $this->sessionStore->supportsConditionalWrites()) {
                    $conditional = $this->sessionStore;
                    if ($state !== null) $expectedHash = $conditional->getStateHash($state);
                }
            }

            if ($state === null) {
                $started = $this->engine->start(
                    $graph,
                    $request->lang,
                    null,
                    false,
                    $request->sessionId,
                    $request->timestamp,
                    deferEvents: true,
                );
                $state = $started->state;
            }

            $result = $this->engine->choose(
                $graph,
                $state,
                $request->edgeId,
                $request->lang,
                null,
                false,
                $request->sessionId,
                $request->timestamp,
                deferEvents: true,
            );

            // This endpoint may compose creation and navigation into one
            // logical request. Do not publish the initial creation if its
            // subsequent transition or requested persistence fails.
            $confirmed = true;
            if ($request->persist) {
                $saved = $conditional === null
                    ? $this->sessionStore->save($request->sessionId, $result->state)
                    : ($started !== null
                        ? $conditional->createIfAbsent($request->sessionId, $result->state)
                        : $conditional->saveWithExpectedHash($request->sessionId, $result->state, $expectedHash));
                if ($saved->persisted && $saved->state->toArray() !== $result->state->toArray()) {
                    throw new DependencyFailureException(['reason'=>'session_save_unconfirmed']);
                }
                $confirmed = $saved->persisted;
            }
            if ($confirmed) {
                $started?->eventBatch?->publish();
                $result->eventBatch?->publish();
            } else {
                $started?->eventBatch?->discard();
                $result->eventBatch?->discard();
            }

            return [
                'status' => 200,
                'body' => [
                    'session' => $result->state->toArray(),
                    'payload' => $result->payload,
                ],
            ];
        } catch (InvalidArgumentException $exception) {
            $started?->eventBatch?->discard();
            $result?->eventBatch?->discard();
            return $this->inputErrorResponse($exception);
        } catch (ExecKernelException $exception) {
            $started?->eventBatch?->discard();
            $result?->eventBatch?->discard();
            return $this->engineErrorResponse($exception, $payload);
        } catch (\Throwable $exception) {
            $started?->eventBatch?->discard();
            $result?->eventBatch?->discard();
            return $this->fatalErrorResponse($exception, $payload);
        }
    }


    private function loadScenarioGraph(string $scenario): Graph
    {
        $scenarioKey = strtoupper(trim($scenario));
        $map = [
            'S1' => 'benchmarks/scenarios/s1_simple_graph.php',
            'S2' => 'benchmarks/scenarios/s2_medium_graph.php',
            'S3' => 'benchmarks/scenarios/s3_complex_graph.php',
            'S4' => 'benchmarks/scenarios/s4_heavy_rules_graph.php',
            'S5' => 'benchmarks/scenarios/s5_persistence_graph.php',
        ];

        $path = $map[$scenarioKey] ?? null;
        if ($path === null) {
            throw new InvalidArgumentException('Unsupported scenario.');
        }

        $fullPath = $this->projectRoot . '/' . $path;
        if (!is_file($fullPath)) {
            throw new InvalidArgumentException('Scenario file not found.');
        }

        $graph = require $fullPath;
        if (!$graph instanceof Graph) {
            throw new InvalidArgumentException('Scenario did not return a valid Graph instance.');
        }

        return $graph;
    }

    /**
     * @return array{status:int, body: array<string, mixed>}
     */
    private function inputErrorResponse(InvalidArgumentException $exception): array
    {
        return [
            'status' => 400,
            'body' => [
                'error' => [
                    'ek_code' => 'EK-API-400',
                    'message' => 'Invalid request payload.',
                    'severity' => 'ERROR',
                    'context' => [
                        'reason' => $exception->getMessage(),
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status:int, body: array<string, mixed>}
     */
    private function engineErrorResponse(ExecKernelException $exception, array $payload): array
    {
        $timestamp = $this->extractTimestamp($payload);
        $sessionId = $this->extractSessionId($payload);

        return [
            'status' => $exception->httpStatus(),
            'body' => $this->engine->toErrorResponse($exception, null, $sessionId, $timestamp),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status:int, body: array<string, mixed>}
     */
    private function fatalErrorResponse(\Throwable $exception, array $payload): array
    {
        $timestamp = $this->extractTimestamp($payload);
        $sessionId = $this->extractSessionId($payload);

        return [
            'status' => 500,
            'body' => $this->engine->toErrorResponse($exception, null, $sessionId, $timestamp),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function extractTimestamp(array $payload): ?int
    {
        $timestamp = $payload['timestamp'] ?? null;
        if (is_numeric($timestamp)) {
            return (int) $timestamp;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function extractSessionId(array $payload): ?string
    {
        $session = $payload['session'] ?? null;
        if (is_string($session) && trim($session) !== '') {
            return $session;
        }

        return null;
    }
}
