<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning;

interface SessionVersionUpgradePolicyInterface
{
    public function resolve(SessionVersionMismatch $mismatch): SessionVersionUpgradeDecision;
}
