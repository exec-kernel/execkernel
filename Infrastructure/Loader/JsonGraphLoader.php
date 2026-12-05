<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Loader;

use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Domain\Engine\PluginRegistry;

use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\ImporterParseException;

/**
 * Loader que convierte un JSON (string o fichero) en un Graph válido.
 *
 * Reutiliza ArrayGraphLoader para aplicar el contrato de carga y validación.
 */
final class JsonGraphLoader implements GraphLoaderInterface
{
    /**
     * @param array<string>|null $allowedCustomHandlers Allowlist de handlers para custom_rule (opcional).
     */
    public function __construct(
        private readonly ?FlowEventsDispatcher $dispatcher = null,
        private readonly ?GraphLoadEventContext $eventContext = null,
        /**
         * @var string[]|null
         */
        private readonly ?array $allowedCustomHandlers = null,
        private readonly string $engineVersion = '1.0.0',
        private readonly CompatibilityMode $compatibilityMode = CompatibilityMode::LOOSE,
        private readonly ?PluginRegistry $pluginRegistry = null,
    )
    {
    }

    /**
     * Carga un Graph desde un JSON o desde un path a fichero JSON.
     *
     * @param string|int $graphCode JSON bruto o ruta a fichero.
     *
     * @throws ImporterParseException Si el JSON es inválido o no puede leerse.
     * @throws LoaderInvalidArrayException Si el payload resultante no cumple el formato.
     * @throws GraphValidationException Si el grafo contiene referencias inválidas.
     * @throws InvalidGraphStructureException Si la validación estructural detecta errores.
     */
    public function load(string|int $graphCode, string|int|null $expectedIdentity = null): Graph
    {
        if (!is_string($graphCode) || $graphCode === '') {
            throw new ImporterParseException(['graph_code' => $graphCode]);
        }

        $json = $this->loadJson($graphCode);
        $data = json_decode($json, true);

        if (!is_array($data)) {
            throw new ImporterParseException([
                'graph_code' => $graphCode,
                'json_error' => json_last_error_msg(),
            ]);
        }

        GraphJsonRootGuard::assertUnique($json);
        $data = self::normalizePayload($data);
        if ($expectedIdentity !== null) {
            GraphIdentityGuard::assertMatches($expectedIdentity, $data['graph_code'] ?? null, $data['graph_id'] ?? null);
        }


        return (new ArrayGraphLoader(
            payload: $data,
            dispatcher: $this->dispatcher,
            eventContext: $this->eventContext,
            pluginRegistry: $this->pluginRegistry,
            allowedCustomHandlers: $this->allowedCustomHandlers,
            logger: null,
            engineVersion: $this->engineVersion,
            compatibilityMode: $this->compatibilityMode,
        ))->load('');
    }

    /**
     * Translate the canonical flat JSON model to the ArrayGraphLoader wire shape.
     * Never silently select one of two contradictory representations.
     * Shared by the JSON loader and schema importer.
     * @internal
     */
    public static function normalizePayload(array $data): array
    {
        if (array_key_exists('root_node_id',$data) && array_key_exists('rootNodeId',$data)) {
            throw new ImporterParseException(['reason'=>'multiple_roots']);
        }
        $data = self::renameAliases($data, [
            'graphCode' => 'graph_code', 'graphId' => 'graph_id', 'rootNodeId' => 'root_node_id',
            'defaultLang' => 'default_lang', 'allowedLangs' => 'allowed_langs',
            'graphVersion' => 'graph_version', 'dslVersion' => 'dsl_version',
            'schemaVersion' => 'schema_version',
        ]);
        $maps = [
            'nodes' => ['isTerminal' => 'is_terminal'],
            'edges' => ['fromNode' => 'from', 'toNode' => 'to'],
            'labels' => ['edgeId' => 'edge_id'],
            'metadata' => ['nodeId' => 'node_id'],
            'outputs' => ['nodeId' => 'node_id', 'openBehavior' => 'open_behavior'],
            'conditions' => ['edgeId' => 'edge_id'],
        ];
        foreach ($maps as $collection => $map) {
            if (!is_array($data[$collection] ?? null)) {
                continue;
            }
            foreach ($data[$collection] as $key => $row) {
                if (is_array($row)) {
                    $data[$collection][$key] = self::renameAliases($row, $map);
                }
            }
        }

        return $data;
    }

    private static function renameAliases(array $data, array $aliases): array
    {
        foreach ($aliases as $source => $target) {
            if (!array_key_exists($source, $data)) {
                continue;
            }
            if (array_key_exists($target, $data) && $data[$target] !== $data[$source]) {
                throw new ImporterParseException(['reason' => 'conflicting_aliases', 'field' => $target]);
            }
            $data[$target] = $data[$source];
            unset($data[$source]);
        }

        return $data;
    }

    private function loadJson(string $graphCode): string
    {
        if (is_file($graphCode)) {
            $contents = file_get_contents($graphCode);
            if ($contents === false) {
                throw new ImporterParseException(['graph_code' => $graphCode, 'reason' => 'read_failed']);
            }

            return $contents;
        }

        return $graphCode;
    }
}
