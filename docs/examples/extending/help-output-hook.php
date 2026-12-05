<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;

final class HelpOutputHook implements PayloadOutputHookInterface
{
    public function apply(Graph $graph, SessionState $state, string $lang, array $payload): array
    {
        if ($graph->graphCode !== 'learning-path' || ($payload['type'] ?? null) !== 'node') {
            return $payload;
        }

        $count = count(array_filter(
            $payload['edges'],
            static fn (array $edge): bool => ($edge['enabled'] ?? false) === true,
        ));
        $message = $lang === 'es'
            ? match ($count) {
                0 => 'No hay opciones disponibles en este momento.',
                1 => 'Hay 1 opción disponible. Elígela para continuar.',
                default => "Hay {$count} opciones disponibles. Elige una para continuar.",
            }
            : match ($count) {
                0 => 'No options are currently available.',
                1 => '1 option is available. Choose it to continue.',
                default => "{$count} options are available. Choose one to continue.",
            };

        $payload['extras'] ??= [];
        if (!is_array($payload['extras']) || array_key_exists('learningHelp', $payload['extras'])) {
            throw new \RuntimeException('The learningHelp presentation key is already in use.');
        }
        $payload['extras']['learningHelp'] = [
            'availableChoices' => $count,
            'text' => $message,
        ];

        return $payload;
    }
}

final class HelpOutputPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addOutputHook(HelpOutputHook::class);
    }

    public function boot(): void {}
}

$plugins = new PluginRegistry(
    engineVersion: '0.2.0',
    compatibilityMode: CompatibilityMode::STRICT,
);
$plugins->registerPlugin(new HelpOutputPlugin(), [
    'name' => 'learning-help',
    'version' => '1.0.0',
    'requires' => ['execkernel' => '0.2.0'],
    'provides' => ['outputs' => [HelpOutputHook::class]],
]);

// Use your project's Composer autoloader above. Place learning-path.json
// beside this file, or supply its path as the second CLI argument.
$lang = $argv[1] ?? 'en';
$graphFile = $argv[2] ?? __DIR__ . '/learning-path.json';
$definition = json_decode(file_get_contents($graphFile), true, 512, JSON_THROW_ON_ERROR);
$graph = (new ArrayGraphLoader(
    $definition,
    pluginRegistry: $plugins,
    engineVersion: '0.2.0',
))->load('learning-path');

$plainEngine = (new ExecKernelFactory())->build();
$engine = (new ExecKernelFactory())->build(pluginRegistry: $plugins);
$started = $plainEngine->start($graph, $lang, new Context(['practiceEnabled' => false]));
$state = $started->state;
$before = $started->payload;
$after = $engine->getPayload($graph, $state, $lang);

echo json_encode(
    ['before' => $before, 'after' => $after],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
), "\n";
