<?php
declare(strict_types=1);

require getenv('SHOWCASE_SMOKE_AUTOLOAD') ?: __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$graph = json_decode(getenv('SHOWCASE_SMOKE_GRAPH_JSON') ?: file_get_contents(__DIR__ . '/graphs/smoke.json'), true, 512, JSON_THROW_ON_ERROR);
$client = new ExecKernelLocalClient(new ExecKernelLocalAdapter(
    (new ExecKernelFactory())->build(),
    new ArrayGraphLoader($graph, compatibilityMode: CompatibilityMode::STRICT),
    new InMemorySessionStore()
));

foreach ([[15, 10, 20, 2, 'Passed'], [5, 20, 10, 3, 'Review']] as [$score, $allowed, $blocked, $node, $output]) {
    $s = $client->start('showcase-prep-smoke', ['score' => $score], 'en');
    $id = $s->sessionId;
    try {
        $edges = array_column($s->payload->edges, null, 'id');
        check($edges[$allowed]['availability'] === 'available', 'Allowed edge unavailable');
        check($edges[$blocked]['availability'] === 'blocked', 'Blocked edge not blocked');
        $rejected = false;
        try { $client->navigate($s, $blocked); }
        catch (\ExecKernel\Exceptions\ExecKernelException $e) {
            $rejected = true;
            check($e->code() === 'EK-SEC-NAV-002', 'Unexpected error code: ' . $e->code());
        }
        check($rejected, 'Blocked edge accepted');
        $restored = $client->resume($id, 'en');
        check($restored->nodeId === 1 && !$restored->isTerminal, 'State changed after rejected transition');
        $end = $client->navigate($restored, $allowed);
        check($end->isTerminal && $end->nodeId === $node, 'Unexpected terminal');
        check($end->payload->outputs[0]['content'] === $output, 'Unexpected output');
        check($client->resume($id, 'en')->nodeId === $node, 'Resume mismatch');
    } finally {
        check($client->destroy($id), 'Destroy failed');
    }
}
echo "PHP_LOCAL_SMOKE_PASS\n";
