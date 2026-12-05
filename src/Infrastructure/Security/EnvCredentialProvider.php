<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Security;

use ExecKernel\Domain\Security\CredentialNotFoundException;
use ExecKernel\Domain\Security\CredentialProviderInterface;

final class EnvCredentialProvider implements CredentialProviderInterface
{
    public function get(#[\SensitiveParameter] string $key): string
    {
        if ($key === '' || preg_match('/[\x00-\x1f\x7f=]/', $key) === 1) {
            throw new CredentialNotFoundException('Credential unavailable.');
        }
        $value = getenv($key);
        if ($value === false || $value === '') {
            throw new CredentialNotFoundException('Credential unavailable.');
        }

        return $value;
    }
}
