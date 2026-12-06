<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Domain\Engine\TerminalOutputRegistry;
use ExecKernel\Exception\InvalidOutputFormatException;
use ExecKernel\Exception\NonTerminalOutputException;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\RawGraphData;

final class OutputValidationRule implements GraphValidationRuleInterface
{
    public function __construct(private readonly ?TerminalOutputRegistry $terminalOutputRegistry = null)
    {
    }

    public function validate(RawGraphData $data): void
    {
        $nodesById = $data->nodesById();
        $registry = $this->terminalOutputRegistry ?? TerminalOutputRegistry::default();

        foreach ($data->outputs() as $output) {
            $nodeId = $output['node_id'] ?? null;
            if (!is_int($nodeId) || !array_key_exists($nodeId, $nodesById)) {
                throw new InvalidOutputFormatException('Output has an invalid node.', ['output' => $output]);
            }

            $node = $nodesById[$nodeId];
            $isTerminal = (bool) ($node['is_terminal'] ?? false);
            if (!$isTerminal) {
                throw new NonTerminalOutputException($nodeId);
            }

            $type = $output['type'] ?? null;
            if (!is_string($type) || $type === '') {
                throw new InvalidOutputFormatException('Output has no valid type.', ['output' => $output]);
            }

            $label = $output['label'] ?? null;
            if ($label !== null && (!is_string($label) || trim($label) === '')) {
                throw new InvalidOutputFormatException('Invalid output label.', ['output' => $output]);
            }

            foreach (['url', 'content', 'open_behavior', 'lang'] as $field) {
                if (isset($output[$field]) && !is_string($output[$field])) {
                    throw new InvalidOutputFormatException('Invalid output field.', ['node_id' => $nodeId, 'field' => $field]);
                }
            }
            if (in_array($type, ['redirect', 'url', 'mixed'], true)) {
                $url = $output['url'] ?? null;
                if (!is_string($url) || $url === '') {
                    throw new InvalidOutputFormatException('Output has no valid URL.', ['output' => $output]);
                }
            }

            if (!$registry->hasType($type)) {
                throw new InvalidOutputFormatException('Unknown output type.', [
                    'node_id' => $nodeId,
                    'output_type' => $type,
                ]);
            }

            if (!$registry->validate($output)) {
                throw new InvalidOutputFormatException('Output rejected by its type validator.', [
                    'node_id' => $nodeId,
                    'output_type' => $type,
                ]);
            }
        }
    }
}
