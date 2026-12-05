<?php

declare(strict_types=1);

namespace ExecKernel\Application\Api\Middleware;

use ExecKernel\Exception\RequestInputException;

final class HttpRequestNormalizer
{
    /**
     * @return array{action: string, payload: array<string, mixed>}
     */
    public function normalize(HttpRequest $request): array
    {
        $method = strtoupper(trim($request->getMethod()));
        $path = '/' . ltrim($request->getPath(), '/');
        $normalizedPath = rtrim($path, '/');

        if ($normalizedPath === '') {
            $normalizedPath = '/';
        }

        if ($method === 'DELETE' && str_starts_with($normalizedPath, '/execkernel/session/')) {
            $action = 'destroy';
        } else {
            $action = match ([$method, $normalizedPath]) {
                ['POST', '/execkernel/session/start'] => 'start',
                ['POST', '/execkernel/session/next'],
                ['POST', '/execkernel/session/navigate'] => 'next',
                ['POST', '/execkernel/session/resume'] => 'resume',
                default => throw new RequestInputException('Ruta o método no soportado.', [
                    'method' => $method,
                    'path' => $normalizedPath,
                ]),
            };
        }

        $payload = $request->getBody();
        if ($method === 'GET') {
            $payload = array_merge($request->getQuery(), $payload);
        }

        if ($action === 'destroy') {
            $encoded=substr($normalizedPath,strlen('/execkernel/session/'));
            if ($encoded===''||str_contains($encoded,'/')||preg_match('/%(?![0-9a-fA-F]{2})/',$encoded)) {
                throw new RequestInputException('Ruta de sesión inválida.');
            }
            $sessionId=rawurldecode($encoded);
            if(array_key_exists('session_id',$payload)&&$payload['session_id']!==$sessionId) {
                throw new RequestInputException('Identidad de sesión contradictoria.');
            }
            $payload['session_id']=$sessionId;
        }

        return [
            'action' => $action,
            'payload' => $payload,
        ];
    }
}
