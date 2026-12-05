<?php
declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Versioning\SessionVersionMismatch;
use ExecKernel\Domain\Versioning\SessionVersionUpgradeDecision;
use ExecKernel\Domain\Versioning\SessionVersionUpgradePolicyInterface;

/** The application supplies the exact target Graph it has reviewed. */
final class VersionsReviewedUpgrade implements SessionVersionUpgradePolicyInterface
{
    public function __construct(
        private readonly string $sourceVersion,
        private readonly Graph $target,
    ) {
    }

    public function resolve(SessionVersionMismatch $mismatch): SessionVersionUpgradeDecision
    {
        if ($mismatch->graph !== $this->target
            || $mismatch->state->graphCode !== $this->target->graphCode
            || $mismatch->sessionGraphVersion !== $this->sourceVersion
            || $mismatch->sessionDslVersion !== $this->target->dslVersion
            || $this->target->graphVersion === null) {
            return SessionVersionUpgradeDecision::block('No reviewed upgrade for this session.');
        }

        $data = $mismatch->state->toArray();
        $data['graph_version'] = $this->target->graphVersion;

        return SessionVersionUpgradeDecision::allow(state: SessionState::fromArray($data));
    }
}
