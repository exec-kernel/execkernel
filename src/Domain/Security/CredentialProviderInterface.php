<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Security;

interface CredentialProviderInterface
{
    /**
     * Obtiene un secreto por nombre lógico.
     *
     * @throws CredentialNotFoundException si el secreto no existe
     */
    public function get(string $key): string;
}
