<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;
use ExecKernel\Exceptions\ExecKernelException;

$client = new ExecKernelHttpClient(new Config(
    baseUrl: getenv('EXECKERNEL_BASE_URL'),
    authToken: getenv('EXECKERNEL_API_TOKEN'),
));

try {
    $state = $client->start('delivery-options', ['delivery_available' => true], 'en');
    echo $state->payload->title, PHP_EOL;

    $state = $client->navigate($state, 20);
    echo $state->payload->title, PHP_EOL;

    $resumed = $client->resume($state->sessionId, 'en');
    echo 'Resumed at node ', $resumed->nodeId, PHP_EOL;
} catch (ExecKernelException $error) {
    fwrite(STDERR, $error->code() . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
