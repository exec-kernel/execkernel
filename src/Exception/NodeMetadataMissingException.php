<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class NodeMetadataMissingException extends NodeException
{
    public function __construct(int $nodeId, string $lang)
    {
        parent::__construct(
            ekCode: 'EK-META-004',
            message: 'Metadata requerido no disponible.',
            context: ['node_id' => $nodeId, 'lang' => $lang],
        );
    }
}
