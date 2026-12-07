<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Exception\FlowNotFoundException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;

final class ShopGraphLoader implements GraphLoaderInterface
{
    public function __construct(private readonly Closure $fetch)
    {
    }

    public function load(string|int $graphCode): Graph
    {
        return (new ArrayGraphLoader(($this->fetch)($graphCode)))->load($graphCode);
    }
}

// This application owns the mapping from graph identity to a trusted source.
$loader = new ShopGraphLoader(static function (string|int $code): array {
    if ($code !== 'delivery-options') {
        throw new FlowNotFoundException((string) $code);
    }
    return json_decode(
        file_get_contents(__DIR__ . '/graphs/delivery-options.json'),
        true, 512, JSON_THROW_ON_ERROR,
    );
});

echo $loader->load('delivery-options')->graphCode, PHP_EOL;
