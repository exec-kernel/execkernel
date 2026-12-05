<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\GraphValidatorInterface;
use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;

final class RequiredTitleValidator implements GraphValidatorInterface
{
    public function __construct(private readonly string $language)
    {
    }

    public function validate(array $graphDefinition): void
    {
        $translated = [];
        foreach ($graphDefinition['metadata'] ?? [] as $entry) {
            if (($entry['lang'] ?? null) === $this->language
                && is_int($entry['node_id'] ?? null)
                && is_string($entry['title'] ?? null)
                && trim($entry['title']) !== '') {
                $translated[$entry['node_id']] = true;
            }
        }

        foreach ($graphDefinition['nodes'] as $node) {
            if (!isset($translated[$node['id']])) {
                throw new GraphValidationException(
                    sprintf('Node %d requires a title in %s.', $node['id'], $this->language),
                    [
                        'graph_code' => $graphDefinition['graph_code'],
                        'node_id' => $node['id'],
                        'lang' => $this->language,
                        'field' => 'metadata',
                        'requirement' => 'translated_title',
                    ],
                );
            }
        }
    }
}

final class PresentationPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addValidator(
            RequiredTitleValidator::class,
            static fn (): RequiredTitleValidator => new RequiredTitleValidator('es'),
        );
    }

    public function boot(): void
    {
    }
}

$plugins = new PluginRegistry(
    engineVersion: '0.2.0',
    compatibilityMode: CompatibilityMode::STRICT,
);
$plugins->registerPlugin(new PresentationPlugin(), [
    'name' => 'app-presentation',
    'version' => '1.0.0',
    'requires' => ['execkernel' => '0.2.0'],
    'provides' => ['validators' => [RequiredTitleValidator::class]],
]);

$definition = [
    'graph_code' => 'account-help',
    'root_node_id' => 1,
    'strict_validation' => true,
    'default_lang' => 'en',
    'allowed_langs' => ['en', 'es'],
    'nodes' => [['id' => 1], ['id' => 2, 'is_terminal' => true]],
    'edges' => [['id' => 11, 'from' => 1, 'to' => 2]],
    'metadata' => [
        ['node_id' => 1, 'lang' => 'en', 'title' => 'Review the account guide'],
        ['node_id' => 1, 'lang' => 'es', 'title' => 'Consulta la guía de tu cuenta'],
        ['node_id' => 2, 'lang' => 'en', 'title' => 'Account guide ready'],
    ],
    'labels' => [
        ['edge_id' => 11, 'lang' => 'en', 'text' => 'Open the guide'],
        ['edge_id' => 11, 'lang' => 'es', 'text' => 'Abrir la guía'],
    ],
    'outputs' => [
        ['node_id' => 2, 'type' => 'content', 'lang' => 'en', 'content' => 'Review your account settings.'],
        ['node_id' => 2, 'type' => 'content', 'lang' => 'es', 'content' => 'Revisa la configuración de tu cuenta.'],
    ],
];

$lang = $argv[1] ?? 'en';
if (!in_array($lang, ['en', 'es'], true)) {
    throw new InvalidArgumentException('Use en or es.');
}

$results = [];
try {
    (new ArrayGraphLoader(
        $definition,
        pluginRegistry: $plugins,
        engineVersion: '0.2.0',
    ))->load('account-help');
    throw new RuntimeException('The missing translation should have been rejected.');
} catch (InvalidGraphStructureException $error) {
    $results[] = [
        'result' => 'rejected',
        'ek_code' => $error->ekCode,
        'message' => $error->getMessage(),
        'context' => $error->context,
        'editor_message' => $lang === 'es'
            ? 'Añade un título en español al nodo 2 antes de publicar este grafo.'
            : 'Add a Spanish title for node 2 before publishing this graph.',
    ];
}

$definition['metadata'][] = [
    'node_id' => 2,
    'lang' => 'es',
    'title' => 'Guía de tu cuenta preparada',
];

$loader = new ArrayGraphLoader(
    $definition,
    pluginRegistry: $plugins,
    engineVersion: '0.2.0',
);
$graph = $loader->load('account-help');
$engine = (new ExecKernelFactory())->build(pluginRegistry: $plugins);
$start = $engine->start($graph, $lang);
$result = $engine->choose($graph, $start->state, 11, $lang);
$results[] = [
    'result' => 'accepted',
    'graph_code' => $graph->graphCode,
    'node_id' => $result->state->currentNodeId,
    'title' => $result->payload['title'],
    'warnings' => count($loader->validationResult()?->warnings() ?? []),
];

echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
