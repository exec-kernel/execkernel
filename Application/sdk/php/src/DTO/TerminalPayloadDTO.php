<?php
declare(strict_types=1);

namespace ExecKernel\DTO;

use ExecKernel\Utils\SdkData;

final class TerminalPayloadDTO
{
    public readonly array $outputs;
    public readonly ?array $extras;

    public function __construct(
        public readonly int $nodeId,
        array $outputs,
        public readonly ?string $title=null,
        public readonly ?string $subtitle=null,
        public readonly ?string $description=null,
        ?array $extras=null,
    ) {
        $this->outputs=SdkData::rows($outputs,'outputs');
        foreach($this->outputs as $row) {
            if (array_key_exists('type',$row)&&(!is_string($row['type'])||$row['type']==='')) SdkData::invalid('output.type');
            foreach (['url','label','lang','content'] as $field) SdkData::text($row[$field]??null,'output.'.$field);
            SdkData::text(SdkData::alias($row,['open_behavior','openBehavior']),'output.open_behavior');
        }
        $this->extras=$extras===null?null:SdkData::snapshot($extras,'payload.extras');
    }
}
