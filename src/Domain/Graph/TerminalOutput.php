<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Graph;

use ExecKernel\Exception\InvalidOutputFormatException;

/**
 * TerminalOutput is a value object describing the output of a terminal node.
 */
final class TerminalOutput
{
    /**
     * @param int|null $nodeId Terminal node identifier the output belongs to.
     * @param string $type Output type identifier (e.g. 'redirect', 'content').
     * @param string|null $url Optional URL target for redirect outputs.
     * @param string|null $label Optional label for buttons or links.
     * @param string|null $openBehavior Optional behavior for opening links.
     * @param string|null $lang Optional language code for localized outputs.
     * @param string|null $content Optional inline content for the output.
     *
     * @throws InvalidOutputFormatException When the output type is empty.
     */
    public function __construct(
        public readonly ?int $nodeId = null,
        public readonly string $type = '',
        public readonly ?string $url = null,
        public readonly ?string $label = null,
        public readonly ?string $openBehavior = null,
        public readonly ?string $lang = null,
        public readonly ?string $content = null,
    ) {
        if ($type === '') {
            throw new InvalidOutputFormatException('Output con tipo vacío.');
        }
        if ($label !== null && trim($label) === '') {
            throw new InvalidOutputFormatException('Label de output inválido.');
        }
    }
}
