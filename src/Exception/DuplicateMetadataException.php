<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class DuplicateMetadataException extends MetadataException
{
    public function __construct(int $nodeId, string $lang)
    {
        parent::__construct(
            ekCode: 'EK-META-001',
            message: 'Duplicate metadata for the node and language.',
            context: ['node_id' => $nodeId, 'lang' => $lang],
        );
    }
}
