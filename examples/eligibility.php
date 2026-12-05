<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;

$age = filter_var($argv[1] ?? '21', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
$lang = $argv[2] ?? 'en';
if ($age === false || !in_array($lang, ['en', 'es'], true)) {
    fwrite(STDERR, "Usage: php examples/eligibility.php [age >= 0] [en|es]\n");
    exit(2);
}

$graph = json_decode(file_get_contents(__DIR__ . '/eligibility.json'), true, 512, JSON_THROW_ON_ERROR);
$client = new ExecKernelLocalClient(new ExecKernelLocalAdapter(
    (new ExecKernelFactory())->build(),
    new ArrayGraphLoader($graph, compatibilityMode: CompatibilityMode::STRICT),
    new InMemorySessionStore(),
));

$start = $client->start('eligibility', ['age' => $age], $lang);
$available = array_values(array_filter(
    $start->payload->edges,
    static fn (array $edge): bool => $edge['availability'] === 'available',
));
if (count($available) !== 1) {
    throw new RuntimeException('Expected exactly one available transition.');
}

// The consumer chooses an available edge; the engine validates it again.
$end = $client->navigate($start, $available[0]['id']);
$restored = $client->resume($end->sessionId, $lang);
if (!$restored->isTerminal || $restored->nodeId !== $end->nodeId) {
    throw new RuntimeException('Unexpected terminal state.');
}
echo $restored->payload->outputs[0]['content'], PHP_EOL;
$client->destroy($end->sessionId);
