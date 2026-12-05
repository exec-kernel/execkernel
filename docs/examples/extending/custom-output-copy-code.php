<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;

final class CopyCodeType
{
    public const TYPE = 'copy-code';

    public static function validate(array $output): bool
    {
        $allowed = array_fill_keys(
            ['node_id', 'type', 'url', 'label', 'open_behavior', 'lang', 'content'],
            true,
        );

        return array_diff_key($output, $allowed) === []
            && ($output['type'] ?? null) === self::TYPE
            && is_string($output['content'] ?? null)
            && preg_match('/\A[A-Z0-9-]{4,32}\z/D', $output['content']) === 1
            && is_string($output['label'] ?? null)
            && trim($output['label']) !== ''
            && strlen($output['label']) <= 80
            && in_array($output['lang'] ?? null, ['en', 'es'], true)
            && ($output['url'] ?? null) === null
            && ($output['open_behavior'] ?? null) === null;
    }

    public static function output(int $nodeId, string $code, string $label, string $lang): array
    {
        $output = [
            'node_id' => $nodeId,
            'type' => self::TYPE,
            'lang' => $lang,
            'content' => $code,
            'label' => $label,
        ];
        if (!self::validate($output)) {
            throw new \InvalidArgumentException('Invalid copy-code output.');
        }

        return $output;
    }
}

final class CopyCodePlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addTerminalOutputType(CopyCodeType::TYPE, [CopyCodeType::class, 'validate']);
    }

    public function boot(): void {}
}

$plugins = new PluginRegistry(
    engineVersion: '0.2.0',
    compatibilityMode: CompatibilityMode::STRICT,
);
$plugins->registerPlugin(new CopyCodePlugin(), [
    'name' => 'copy-code-output',
    'version' => '1.0.0',
    'requires' => ['execkernel' => '0.2.0'],
    'provides' => ['terminal_outputs' => [CopyCodeType::TYPE]],
]);

// Use your project's Composer autoloader above. Place the JSON download
// beside this file, or supply its path as the second CLI argument.
$lang = $argv[1] ?? 'en';
$graphFile = $argv[2] ?? __DIR__ . '/custom-output-copy-code.json';
$definition = json_decode(file_get_contents($graphFile), true, 512, JSON_THROW_ON_ERROR);
$graph = (new ArrayGraphLoader(
    $definition,
    pluginRegistry: $plugins,
    engineVersion: '0.2.0',
))->load('welcome-code');

$engine = (new ExecKernelFactory())->build(pluginRegistry: $plugins);
$started = $engine->start($graph, $lang);
$finished = $engine->choose($graph, $started->state, 101, $lang);

echo json_encode(
    $finished->payload,
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
), "\n";
