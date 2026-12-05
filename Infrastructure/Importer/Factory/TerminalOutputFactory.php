<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Importer\Factory;

use ExecKernel\Domain\Engine\TerminalOutputRegistry;
use ExecKernel\Domain\Graph\TerminalOutput;
use ExecKernel\Exception\ImporterInvalidTerminalOutputException;

final class TerminalOutputFactory
{
    public function __construct(private readonly ?TerminalOutputRegistry $terminalOutputRegistry = null)
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): TerminalOutput
    {
        $type = $data['type'] ?? null;
        if (!is_string($type) || $type === '') {
            throw new ImporterInvalidTerminalOutputException([
                'output' => $data,
            ]);
        }

        foreach (['url', 'label', 'open_behavior', 'lang', 'content'] as $field) {
            if (isset($data[$field]) && !is_string($data[$field])) {
                throw new ImporterInvalidTerminalOutputException(['field' => $field, 'node_id' => $data['node_id'] ?? null]);
            }
        }
        if (isset($data['label']) && trim($data['label']) === '') {
            throw new ImporterInvalidTerminalOutputException(['field' => 'label', 'node_id' => $data['node_id'] ?? null]);
        }

        $output = new TerminalOutput(
            nodeId: is_int($data['node_id'] ?? null) ? $data['node_id'] : null,
            type: $type,
            url: is_string($data['url'] ?? null) ? $data['url'] : null,
            label: is_string($data['label'] ?? null) ? $data['label'] : null,
            openBehavior: is_string($data['open_behavior'] ?? null) ? $data['open_behavior'] : null,
            lang: is_string($data['lang'] ?? null) ? $data['lang'] : null,
            content: is_string($data['content'] ?? null) ? $data['content'] : null,
        );

        $registry = $this->terminalOutputRegistry ?? TerminalOutputRegistry::default();
        if (!$registry->validate($data)) {
            throw new ImporterInvalidTerminalOutputException([
                'output' => $data,
            ]);
        }

        return $output;
    }
}
