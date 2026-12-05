<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\NoopPayloadSanitizer;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Engine\PayloadSanitizerInterface;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class PayloadSanitizerTest extends TestCase
{
    public function testSanitizerAppliesToMetadataAndLabels(): void
    {
        $graph = $this->buildGraph();
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $builder = new PayloadBuilder(null, new TestPayloadSanitizer());
        $payload = $builder->build($graph, $state, 'es');

        self::assertSame('Hola &lt;b&gt;mundo&lt;/b&gt;', $payload['title']);
        self::assertSame('Sub &lt;tag&gt;', $payload['subtitle']);
        self::assertSame('Desc &lt;i&gt;detalle&lt;/i&gt;', $payload['description']);
        self::assertSame('Elegir &lt;opcion&gt;', $payload['edges'][0]['labels'][0]['text']);
    }

    public function testNoopPayloadSanitizerLeavesContentUntouched(): void
    {
        $graph = $this->buildGraph();
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $builder = new PayloadBuilder(null, new NoopPayloadSanitizer());
        $payload = $builder->build($graph, $state, 'es');

        self::assertSame('Hola <b>mundo</b>', $payload['title']);
        self::assertSame('Sub <tag>', $payload['subtitle']);
        self::assertSame('Desc <i>detalle</i>', $payload['description']);
        self::assertSame('Elegir <opcion>', $payload['edges'][0]['labels'][0]['text']);
    }

    private function buildGraph(): Graph
    {
        $payload = [
            'graph_id' => 1,
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            'labels' => [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Elegir <opcion>'],
            ],
            'metadata' => [
                [
                    'id' => 1,
                    'node_id' => 1,
                    'lang' => 'es',
                    'title' => 'Hola <b>mundo</b>',
                    'subtitle' => 'Sub <tag>',
                    'description' => 'Desc <i>detalle</i>',
                ],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Continuar'],
            ],
            'default_lang' => 'es',
            'allowed_langs' => ['es'],
        ];

        return (new ArrayGraphLoader($payload))->load(1);
    }
}

final class TestPayloadSanitizer implements PayloadSanitizerInterface
{
    public function title(string $title): string
    {
        return $this->sanitize($title);
    }

    public function subtitle(?string $subtitle): ?string
    {
        return $this->sanitizeNullable($subtitle);
    }

    public function description(?string $description): ?string
    {
        return $this->sanitizeNullable($description);
    }

    public function labels(array $labels): array
    {
        foreach ($labels as $index => $label) {
            if (!is_array($label)) {
                continue;
            }

            if (isset($label['text']) && is_string($label['text'])) {
                $label['text'] = $this->sanitize($label['text']);
            }

            if (isset($label['description']) && is_string($label['description'])) {
                $label['description'] = $this->sanitize($label['description']);
            }

            $labels[$index] = $label;
        }

        return $labels;
    }

    private function sanitizeNullable(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return $this->sanitize($value);
    }

    private function sanitize(string $value): string
    {
        return str_replace(['<', '>'], ['&lt;', '&gt;'], $value);
    }
}
