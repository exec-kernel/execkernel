<?php

declare(strict_types=1);

namespace ExecKernel\Config;

use ExecKernel\Utils\RetryPolicy;

final class Config
{
    public function __construct(
        private readonly string $baseUrl,
        #[\SensitiveParameter] private readonly ?string $authToken = null,
        private readonly ?RetryPolicy $retryPolicy = null,
        private readonly int $timeoutSeconds = 10,
        private readonly bool $local = false,
        private readonly ?string $correlationId = null,
    ) {
        if ($timeoutSeconds<=0) throw new \InvalidArgumentException('timeoutSeconds must be positive.');
        if (!$local) {
            $parts=parse_url($baseUrl);
            if ($parts===false||!in_array(strtolower($parts['scheme']??''),['http','https'],true)
                || empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])
                || isset($parts['query'])||isset($parts['fragment'])
                || preg_match('/[\x00-\x20\x7f]/',$baseUrl)===1) {
                throw new \InvalidArgumentException('A valid HTTP(S) base URL is required.');
            }
        }
    }

    public static function local(): self
    {
        return new self(baseUrl: 'local', local: true);
    }

    public function baseUrl(): string
    {
        return rtrim($this->baseUrl, '/');
    }

    public function authToken(): ?string
    {
        return $this->authToken;
    }

    public function retryPolicy(): RetryPolicy
    {
        return $this->retryPolicy ?? RetryPolicy::noRetries();
    }

    public function timeoutSeconds(): int
    {
        return $this->timeoutSeconds;
    }

    public function isLocal(): bool
    {
        return $this->local;
    }

    public function correlationId(): ?string
    {
        return $this->correlationId;
    }
    public function __debugInfo():array
    {
        return ['local'=>$this->local,'timeoutSeconds'=>$this->timeoutSeconds,'configured'=>true];
    }

    public function __serialize():array
    {
        throw new \LogicException('SDK configuration must be supplied explicitly.');
    }

    public function __unserialize(array $data):void
    {
        throw new \LogicException('SDK configuration must be supplied explicitly.');
    }

}
