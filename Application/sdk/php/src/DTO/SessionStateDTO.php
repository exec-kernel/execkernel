<?php
declare(strict_types=1);

namespace ExecKernel\DTO;

use ExecKernel\Utils\SdkData;

final class SessionStateDTO
{
    public readonly array $context;
    public readonly array $history;

    public function __construct(
        public readonly string $sessionId,
        public readonly int $nodeId,
        array $context = [],
        array $history = [],
        public readonly bool $isTerminal = false,
        public readonly NodePayloadDTO|TerminalPayloadDTO|null $payload = null,
        public readonly ?string $lang = null,
    ) {
        SdkData::sessionId($sessionId);
        if ($payload!==null&&($payload->nodeId!==$nodeId||($payload instanceof TerminalPayloadDTO)!==$isTerminal)) {
            SdkData::invalid('payload.identity');
        }
        $this->context=SdkData::context($context);
        $this->history=SdkData::history($history);
    }
}
