<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ReplayIncompatibleEngineVersionException extends ReplayException
{
    public function __construct(string $expectedVersion, string $actualVersion)
    {
        parent::__construct(
            ekCode: 'EK-REPLAY-002',
            message: 'Incompatible engine version for replay.',
            context: [
                'expected_version' => $expectedVersion,
                'actual_version' => $actualVersion,
            ],
            severity: 'BLOCKER',
        );
    }
}
