<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Graph;

use ExecKernel\Exception\MissingLabelException;

/**
 * EdgeLabel is a value object that provides the localized text for an edge.
 */
final class EdgeLabel
{
    public readonly ?array $extras;

    /**
     * @param int $edgeId Edge identifier the label belongs to.
     * @param string $lang Language code for the label (e.g. 'es', 'en').
     * @param string $text Display text for the edge.
     * @param string|null $description Optional descriptive text for the edge label.
     * @param array<string, mixed>|null $extras Optional metadata payload for the label.
     *
     * @throws MissingLabelException When the label text is empty.
     */
    public function __construct(
        public readonly int $edgeId,
        public readonly string $lang,
        public readonly string $text,
        public readonly ?string $description = null,
        /** @var array<string, mixed>|null */
        ?array $extras = null,
    ) {
        if ($text === '') {
            throw new MissingLabelException($edgeId, $lang);
        }
        $this->extras = $extras === null ? null : DeclarativeArray::snapshot($extras);
    }
}
