<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Security;

use ExecKernel\Domain\Security\CredentialNotFoundException;
use ExecKernel\Domain\Security\CredentialProviderInterface;

final class InMemoryCredentialProvider implements CredentialProviderInterface
{
    /** @var array<string,string> */
    private readonly array $secrets;

    /** @param array<string,string> $secrets */
    public function __construct(#[\SensitiveParameter] array $secrets)
    {
        $snapshot = [];
        foreach ($secrets as $name => $value) {
            if ((string) $name === '' || preg_match('/[\x00-\x1f\x7f=]/', (string) $name) === 1 || !is_string($value)) {
                throw new \InvalidArgumentException('Invalid credential configuration.');
            }
            $snapshot[$name] = $value;
        }
        $this->secrets = $snapshot;
    }

    public function get(#[\SensitiveParameter] string $key): string
    {
        $value = $this->secrets[$key] ?? null;
        if ($value === null || $value === '') {
            throw new CredentialNotFoundException('Credential unavailable.');
        }

        return $value;
    }

    public function __debugInfo(): array
    {
        return ['configured' => true];
    }

    public function __serialize(): array
    {
        throw new \LogicException('Credential providers must not be serialized.');
    }

    public function __unserialize(array $data): void
    {
        throw new \LogicException('Credential providers must be configured explicitly.');
    }
}
