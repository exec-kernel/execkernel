<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Loader;

use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Exception\LoaderInvalidArrayException;

/**
 * Loader local que resuelve grafos desde ficheros o desde un repositorio en memoria.
 *
 * Prioridad de carga:
 * 1) Path directo a fichero.
 * 2) Base path + graphCode (+ extensiones .json/.dsl/.flowdsl).
 * 3) Repositorio local (arrays).
 */
final class LocalGraphLoader implements GraphLoaderInterface
{
    /**
     * @param array<string|int, array<string, mixed>> $graphRepository
     * @param array<string>|null $allowedCustomHandlers
     */
    public function __construct(
        private readonly array $graphRepository = [],
        private readonly ?string $basePath = null,
        private readonly ?FlowEventsDispatcher $dispatcher = null,
        private readonly ?GraphLoadEventContext $eventContext = null,
        private readonly ?PluginRegistry $pluginRegistry = null,
        private readonly ?array $allowedCustomHandlers = null,
        private readonly string $engineVersion = '1.0.0',
        private readonly CompatibilityMode $compatibilityMode = CompatibilityMode::LOOSE,
    ) {
    }

    public function load(string|int $graphCode): Graph
    {
        // A direct file path requests the source itself, not its internal code.
        if (is_string($graphCode) && is_file($graphCode)) {
            return $this->loadFromFile($graphCode);
        }
        $filePath = $this->resolveFilePath($graphCode);
        if ($filePath !== null) {
            $expectedIdentity = is_string($graphCode)
                && in_array(strtolower(pathinfo($graphCode, PATHINFO_EXTENSION)), ['json', 'dsl', 'flowdsl'], true)
                ? null : $graphCode;
            return $this->loadFromFile($filePath, $expectedIdentity);
        }

        $payload = $this->resolveRepositoryPayload($graphCode);
        if ($payload !== null) {
            return $this->loadFromPayload($payload, $graphCode);
        }

        throw new GraphValidationException('Grafo no encontrado.', ['graph_code' => $graphCode]);
    }

    private function loadFromFile(string $filePath, string|int|null $expectedIdentity = null): Graph
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        if (in_array($extension, ['dsl', 'flowdsl'], true)) {
            return (new DslGraphLoader(
                dispatcher: $this->dispatcher,
                eventContext: $this->eventContext,
                pluginRegistry: $this->pluginRegistry,
                allowedCustomHandlers: $this->allowedCustomHandlers,
                engineVersion: $this->engineVersion,
                compatibilityMode: $this->compatibilityMode,
            ))->load($filePath, $expectedIdentity);
        }

        return (new JsonGraphLoader(
            dispatcher: $this->dispatcher,
            eventContext: $this->eventContext,
            pluginRegistry: $this->pluginRegistry,
            allowedCustomHandlers: $this->allowedCustomHandlers,
            engineVersion: $this->engineVersion,
            compatibilityMode: $this->compatibilityMode,
        ))->load($filePath, $expectedIdentity);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function loadFromPayload(array $payload, string|int $graphCode): Graph
    {
        GraphIdentityGuard::assertMatches($graphCode, $payload['graph_code'] ?? null, $payload['graph_id'] ?? null);
        return (new ArrayGraphLoader(
            payload: $payload,
            dispatcher: $this->dispatcher,
            eventContext: $this->eventContext,
            pluginRegistry: $this->pluginRegistry,
            allowedCustomHandlers: $this->allowedCustomHandlers,
            logger: null,
            engineVersion: $this->engineVersion,
            compatibilityMode: $this->compatibilityMode,
        ))->load($graphCode);
    }

    private function resolveFilePath(string|int $graphCode): ?string
    {
        if (is_int($graphCode)) {
            $basePath = $this->normalizeBasePath();
            if ($basePath === null) {
                return null;
            }

            $candidates = glob($basePath . DIRECTORY_SEPARATOR . '*.{json,dsl,flowdsl}', GLOB_BRACE) ?: [];
            $match = null;
            foreach ($candidates as $candidate) {
                if (!is_file($candidate) || !$this->fileMatchesNumericGraphIdentifier($candidate, $graphCode)) {
                    continue;
                }
                if ($match !== null) {
                    throw new LoaderInvalidArrayException(['reason' => 'ambiguous_graph_id', 'graph_id' => $graphCode]);
                }
                $match = $candidate;
            }
            return $match;
        }

        if (!is_string($graphCode) || trim($graphCode) === '') {
            return null;
        }

        $basePath = $this->normalizeBasePath();
        if ($basePath === null) {
            return null;
        }

        $candidate = $basePath . DIRECTORY_SEPARATOR . $graphCode;
        if (is_file($candidate)) {
            return $candidate;
        }

        if (in_array(strtolower(pathinfo($graphCode, PATHINFO_EXTENSION)), ['json', 'dsl', 'flowdsl'], true)) {
            return null;
        }

        $jsonCandidate = $candidate . '.json';
        if (is_file($jsonCandidate)) {
            return $jsonCandidate;
        }

        foreach (['.dsl', '.flowdsl'] as $extension) {
            $dslCandidate = $candidate . $extension;
            if (is_file($dslCandidate)) {
                return $dslCandidate;
            }
        }

        return null;
    }

    private function fileMatchesNumericGraphIdentifier(string $filePath, int $graphId): bool
    {
        $contents = file_get_contents($filePath);
        if ($contents === false) {
            return false;
        }

        if (in_array(strtolower(pathinfo($filePath, PATHINFO_EXTENSION)), ['dsl', 'flowdsl'], true)) {
            try {
                $dsl = (new \ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslParser())->parse($contents);
                return $dsl['graph_id'] === $graphId;
            } catch (\ExecKernel\Exception\ExecKernelException) {
                return false;
            }
        }

        $payload = json_decode($contents, true);
        return is_array($payload) && ($payload['graph_id'] ?? $payload['graphId'] ?? null) === $graphId;
    }

    private function normalizeBasePath(): ?string
    {
        if (!is_string($this->basePath) || trim($this->basePath) === '') {
            return null;
        }

        return rtrim($this->basePath, DIRECTORY_SEPARATOR);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveRepositoryPayload(string|int $graphCode): ?array
    {
        $payload = null;

        if (array_key_exists($graphCode, $this->graphRepository)) {
            $payload = $this->graphRepository[$graphCode];
        } else {
            $graphKey = is_string($graphCode) ? $graphCode : (string) $graphCode;
            if (array_key_exists($graphKey, $this->graphRepository)) {
                $payload = $this->graphRepository[$graphKey];
            }
        }

        if ($payload === null) {
            return null;
        }

        if (!is_array($payload)) {
            throw new LoaderInvalidArrayException([
                'graph_code' => $graphCode,
                'payload' => $payload,
            ]);
        }

        return $payload;
    }
}
