<?php

declare(strict_types=1);

namespace ExecKernel\Application\Api\Middleware;

use ExecKernel\Exception\RequestInputException;

final class FlowRequestValidator
{
    /**
     * @param array<string, mixed> $payload
     */
    public function validateStart(array $payload): StartRequest
    {
        $flow = $payload['flow'] ?? null;
        if ((!is_string($flow) && !is_int($flow))||(is_string($flow)&&trim($flow)==='')) {
            throw $this->missingParameter('flow');
        }

        $context = array_key_exists('context',$payload)?$payload['context']:[];
        if (!is_array($context)) {
            throw new RequestInputException('El contexto debe ser un objeto.', ['context' => $context]);
        }

        $lang = $payload['lang'] ?? null;
        if ($lang !== null && !is_string($lang)) {
            throw new RequestInputException('Lang debe ser string.', ['lang' => $lang]);
        }

        $sessionId = $payload['session_id'] ?? null;
        if ($sessionId !== null && (!is_string($sessionId) || (trim($sessionId) === ''||trim($sessionId)!==$sessionId))) {
            throw new RequestInputException('session_id debe ser string no vacío.', ['session_id' => $sessionId]);
        }

        $timestamp = $this->normalizeTimestamp($payload['timestamp'] ?? null);

        return new StartRequest($flow, $context, $lang, $sessionId, $timestamp);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function validateNext(array $payload): NextRequest
    {
        $sessionId = $payload['session_id'] ?? null;
        if (!is_string($sessionId) || (trim($sessionId) === ''||trim($sessionId)!==$sessionId)) {
            throw $this->missingParameter('session_id');
        }

        $edge = $payload['edge_id'] ?? null;
        if (!is_int($edge)) {
            throw $this->missingParameter('edge_id');
        }

        $context = array_key_exists('context',$payload)?$payload['context']:[];
        if (!is_array($context)) {
            throw new RequestInputException('El contexto debe ser un objeto.', ['context' => $context]);
        }

        $timestamp = $this->normalizeTimestamp($payload['timestamp'] ?? null);

        return new NextRequest($sessionId, $edge, $context, $timestamp);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function validateResume(array $payload): ResumeRequest
    {
        $sessionId = $payload['session_id'] ?? null;
        if (!is_string($sessionId) || (trim($sessionId) === ''||trim($sessionId)!==$sessionId)) {
            throw $this->missingParameter('session_id');
        }

        $lang = $payload['lang'] ?? null;
        if ($lang !== null && !is_string($lang)) {
            throw new RequestInputException('lang debe ser string.', ['lang' => $lang]);
        }

        $timestamp = $this->normalizeTimestamp($payload['timestamp'] ?? null);

        return new ResumeRequest($sessionId, $lang, $timestamp);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function validateDestroy(array $payload): DestroyRequest
    {
        $sessionId = $payload['session_id'] ?? null;
        if (!is_string($sessionId) || (trim($sessionId) === ''||trim($sessionId)!==$sessionId)) {
            throw $this->missingParameter('session_id');
        }

        return new DestroyRequest($sessionId);
    }

    private function normalizeTimestamp(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        throw new RequestInputException('timestamp debe ser un entero.', ['timestamp' => $value]);
    }

    private function missingParameter(string $parameter): RequestInputException
    {
        return new RequestInputException('Falta un parámetro requerido.', ['parameter' => $parameter]);
    }
}

final class StartRequest
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly string|int $flowId,
        public readonly array $context,
        public readonly ?string $lang,
        public readonly ?string $sessionId,
        public readonly ?int $timestamp,
    ) {
    }
}

final class NextRequest
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly string $sessionId,
        public readonly int $edgeId,
        public readonly array $context,
        public readonly ?int $timestamp,
    ) {
    }
}

final class ResumeRequest
{
    public function __construct(
        public readonly string $sessionId,
        public readonly ?string $lang,
        public readonly ?int $timestamp,
    ) {
    }
}

final class DestroyRequest
{
    public function __construct(public readonly string $sessionId)
    {
    }
}
