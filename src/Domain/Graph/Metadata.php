<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Graph;

/**
 * Metadata is a value object with localized descriptive content for a node.
 */
final class Metadata
{
    public readonly ?array $extras;

    /**
     * @param int $id Internal metadata identifier when available.
     * @param int $nodeId Node identifier the metadata describes.
     * @param string $lang Language code for the metadata (e.g. 'es', 'en').
     * @param string $title Title text for the node.
     * @param string|null $subtitle Optional subtitle text.
     * @param string|null $description Optional long description text.
     * @param array<string, mixed>|null $extras Optional metadata payload.
     */
    public function __construct(
        public readonly int $id,
        public readonly int $nodeId,
        public readonly string $lang,
        public readonly string $title,
        public readonly ?string $subtitle = null,
        public readonly ?string $description = null,
        /** @var array<string, mixed>|null */
        ?array $extras = null,
    ) {
        $this->extras = $extras === null ? null : DeclarativeArray::snapshot($extras);
    }
}
