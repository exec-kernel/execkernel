<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\Exceptions\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;

$client = new ExecKernelLocalClient(new ExecKernelLocalAdapter(
    (new ExecKernelFactory())->build(),
    new LocalGraphLoader(basePath: __DIR__ . '/graphs'),
    new InMemorySessionStore()
));

$state = $client->start('delivery-options', ['delivery_available' => false], 'en');

echo $state->payload->title, PHP_EOL;
foreach ($state->payload->edges as $edge) {
    printf("  [%d] %s%s\n", $edge['id'], $edge['labels'][0]['text'], $edge['enabled'] ? '' : ' (blocked)');
}

try {
    $state = $client->navigate($state, 10);
} catch (ExecKernelException $error) {
    fwrite(STDERR, $error->code() . PHP_EOL);
    exit(1);
}

echo PHP_EOL, $state->payload->title, PHP_EOL;
echo $state->payload->outputs[0]['content'], PHP_EOL;
