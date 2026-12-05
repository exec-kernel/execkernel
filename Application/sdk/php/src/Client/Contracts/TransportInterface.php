<?php

declare(strict_types=1);

namespace ExecKernel\Client\Contracts;

interface TransportInterface
{
    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     * @return array{status:int,body:array<string,mixed>,headers?:array<string,list<string>>}
     */
    public function request(string $method, string $uri, array $payload = [], array $headers = []): array;
}
