<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Loader;

use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Domain\Engine\PluginRegistry;

use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\GraphException;
use ExecKernel\Exception\ImporterParseException;
use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Observability\LoggerAdapterInterface;
use ExecKernel\Observability\NullExecKernelLogger;

/**
 * Loader que importa un grafo desde DSL (string o fichero) mediante SchemaImporter.
 *
 * Convierte la definición DSL en un Graph indexado con validación estructural.
 */
final class DslGraphLoader implements GraphLoaderInterface
{
    private readonly SchemaImporter $importer;
    private LoggerAdapterInterface $logger;

    /**
     * @param SchemaImporter|null $importer Importador de DSL (opcional; se crea por defecto).
     * @param array<string>|null $allowedCustomHandlers Allowlist de handlers para custom_rule (opcional).
     */
    public function __construct(
        ?SchemaImporter $importer = null,
        private readonly bool $strict = false,
        private readonly ?FlowEventsDispatcher $dispatcher = null,
        private readonly ?GraphLoadEventContext $eventContext = null,
        /**
         * @var string[]|null
         */
        private readonly ?array $allowedCustomHandlers = null,
        private readonly string $engineVersion = '1.0.0',
        private readonly CompatibilityMode $compatibilityMode = CompatibilityMode::LOOSE,
        ?LoggerAdapterInterface $logger = null,
        ?PluginRegistry $pluginRegistry = null,
    ) {
        if ($importer!==null && $pluginRegistry!==null) {
            throw new \InvalidArgumentException('Configure plugins in the supplied SchemaImporter, not twice.');
        }
        $this->importer = $importer ?? new SchemaImporter(
            pluginRegistry: $pluginRegistry,
            strict: $this->strict,
            allowedCustomHandlers: $this->allowedCustomHandlers,
            engineVersion: $this->engineVersion,
            compatibilityMode: $this->compatibilityMode,
        );
        $this->logger = $logger ?? new NullExecKernelLogger();
    }

    /**
     * Carga un Graph desde un DSL en memoria o desde un fichero.
     *
     * @param string|int $graphCode DSL bruto o ruta a fichero.
     *
     * @throws ImporterParseException Si el DSL no puede leerse o es inválido.
     * @throws InvalidGraphStructureException Si el DSL produce una estructura no válida.
     */
    public function load(string|int $graphCode, string|int|null $expectedIdentity = null): Graph
    {
        if (!is_string($graphCode) || $graphCode === '') {
            throw new ImporterParseException([
                'graph_code' => $graphCode,
                'loader' => 'DslGraphLoader',
            ]);
        }

        $loadStart = hrtime(true);
        $dsl = $this->loadDslSource($graphCode);

        try {
            $graph = $this->importer->importDsl($dsl);
        } catch (GraphException|InvalidGraphStructureException $exception) {
            $context = $exception->context;
            if (!array_key_exists('graph_code', $context)) {
                $extractedGraphCode = $this->extractGraphCode($dsl);
                if ($extractedGraphCode !== null) {
                    $context['graph_code'] = $extractedGraphCode;
                }
            }

            $wrapped = new InvalidGraphStructureException($exception->getMessage(), $context);
            $this->dispatchGraphInvalid($wrapped);
            throw $wrapped;
        } catch (ImporterParseException|\ExecKernel\Exception\TimeDslException $exception) {
            $this->dispatchGraphInvalid($exception);
            throw $exception;
        }

        if ($expectedIdentity !== null) {
            GraphIdentityGuard::assertMatches($expectedIdentity, $graph->graphCode, $graph->graphId);
        }

        $checksum = GraphChecksumCalculator::calculate($graph);
        $this->dispatchGraphEvents($graph, $checksum,(hrtime(true)-$loadStart)/1_000_000);
        $this->dispatchChecksumMismatch($graph, $checksum);

        $this->safeLog('debug', 'Graph loaded', [
            'flow_id' => $graph->graphId,
            'graph_code' => $graph->graphCode,
            'loader' => static::class,
            'nodes_count' => count($graph->nodesById),
            'edges_count' => count($graph->edgesById),
            'languages' => $this->normalizeLanguages($graph->defaultLang, $graph->allowedLangs),
        ]);

        return $graph;
    }

    private function loadDslSource(string $graphCode): string
    {
        if (!is_file($graphCode)) {
            return $graphCode;
        }

        $contents = file_get_contents($graphCode);
        if ($contents === false) {
            throw new ImporterParseException([
                'graph_code' => $graphCode,
                'loader' => 'DslGraphLoader',
                'reason' => 'dsl_read_failed',
            ]);
        }

        return $contents;
    }

    private function dispatchGraphEvents(Graph $graph, string $checksum,float $durationMs): void
    {
        if (!$this->dispatcher instanceof FlowEventsDispatcher) {
            return;
        }

        $flowId = $graph->graphId;
        $summary = [
            'loader' => static::class,
            'nodes_count' => count($graph->nodesById),
            'edges_count' => count($graph->edgesById),
            'checksum' => $checksum,
            'graph_code' => $graph->graphCode,
            'graph_version' => $graph->graphVersion,
            'duration_ms' => $durationMs,
        ];

        $this->dispatcher->dispatch(
            'graph.load.start',
            $summary,
            $flowId,
            $this->eventContext?->sessionId,
            $this->eventContext?->timestamp,
        );
        $this->dispatcher->dispatch(
            'graph.load.nodes.indexed',
            $summary,
            $flowId,
            $this->eventContext?->sessionId,
            $this->eventContext?->timestamp,
        );
        $this->dispatcher->dispatch(
            'graph.load.edges.indexed',
            $summary,
            $flowId,
            $this->eventContext?->sessionId,
            $this->eventContext?->timestamp,
        );
        $this->dispatcher->dispatch(
            'graph.load.metadata.ready',
            $summary,
            $flowId,
            $this->eventContext?->sessionId,
            $this->eventContext?->timestamp,
        );
        $this->dispatcher->dispatch(
            'graph.load.complete',
            $summary,
            $flowId,
            $this->eventContext?->sessionId,
            $this->eventContext?->timestamp,
        );
    }

    private function dispatchChecksumMismatch(Graph $graph, string $checksum): void
    {
        if (!$this->dispatcher instanceof FlowEventsDispatcher) {
            return;
        }

        $expected = $this->eventContext?->expectedChecksum;
        if (!is_string($expected) || $expected === '') {
            return;
        }

        if ($checksum === $expected) {
            return;
        }

        $this->dispatcher->dispatch(
            'graph_checksum_mismatch',
            [
                'checksum' => $checksum,
                'expected_checksum' => $expected,
                'loader' => static::class,
                'graph_code' => $graph->graphCode,
            ],
            $graph->graphId,
            $this->eventContext?->sessionId,
            $this->eventContext?->timestamp,
        );
    }

    private function dispatchGraphInvalid(ExecKernelException $exception): void
    {
        if (!$this->dispatcher instanceof FlowEventsDispatcher) {
            return;
        }

        $flowId = $this->resolveGraphIdForInvalid($exception);
        $graphCode = $this->resolveGraphCodeForInvalid($exception);
        $payload = $this->buildGraphInvalidPayload($flowId, $graphCode, $exception);

        $this->dispatcher->dispatch(
            'graph_invalid',
            $payload,
            $flowId,
            $this->eventContext?->sessionId,
            $this->eventContext?->timestamp,
        );
    }

    private function resolveGraphIdForInvalid(ExecKernelException $exception): ?int
    {
        $graphId = $exception->context['graph_id'] ?? $exception->context['flow_id'] ?? null;
        if (is_int($graphId)) {
            return $graphId;
        }

        return null;
    }

    private function resolveGraphCodeForInvalid(ExecKernelException $exception): ?string
    {
        $graphCode = $exception->context['graph_code'] ?? null;
        if (is_string($graphCode) && $graphCode !== '') {
            return $graphCode;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildGraphInvalidPayload(?int $flowId, ?string $graphCode, ExecKernelException $exception): array
    {
        $payload = [
            'flow_id' => $flowId,
            'ek_code' => $exception->ekCode,
            'reason' => $exception->getMessage(),
            'loader' => static::class,
        ];

        if (is_string($graphCode) && $graphCode !== '') {
            $payload['graph_code'] = $graphCode;
        }

        if ($exception instanceof ExecKernelException && $exception->context !== []) {
            $payload['context'] = $exception->context;
        }

        return $payload;
    }

    /**
     * @param string[] $allowedLangs
     * @return string[]
     */
    private function normalizeLanguages(?string $defaultLang, array $allowedLangs): array
    {
        $languages = [];

        if (is_string($defaultLang) && $defaultLang !== '') {
            $languages[] = $defaultLang;
        }

        foreach ($allowedLangs as $lang) {
            if (!is_string($lang) || $lang === '') {
                continue;
            }

            $languages[] = $lang;
        }

        return array_values(array_unique($languages));
    }

    private function extractGraphCode(string $dsl): ?string
    {
        try {
            $tokens = (new \ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslLexer())->tokenize($dsl);
            if ($tokens[0]['value'] === 'flow' && in_array($tokens[1]['kind'] ?? null, ['atom', 'string'], true)) {
                return $tokens[1]['value'];
            }
        } catch (ExecKernelException) {
            // Do not hide the original parse/validation error when telemetry cannot read the source.
        }
        return null;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function safeLog(string $level, string $message, array $context = []): void
    {
        try {
            $this->logger->log($level, $message, \ExecKernel\Observability\ObservationData::fields($context));
        } catch (\Throwable) {
            // Logging must never block loader execution.
        }
    }
}
