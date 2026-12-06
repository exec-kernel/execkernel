<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class MissingMetadataException extends MetadataException
{
    public function __construct(int $nodeId, string $lang)
    {
        parent::__construct(
            ekCode: 'EK-META-004',
            message: 'Required metadata unavailable.',
            context: ['node_id' => $nodeId, 'lang' => $lang],
        );
    }
}
