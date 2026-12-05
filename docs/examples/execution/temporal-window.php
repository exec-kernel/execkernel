<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Importer\SchemaImporter;

$lang = $argv[1] ?? 'en';
if (!in_array($lang, ['en', 'es'], true)) {
    throw new InvalidArgumentException('Use en or es.');
}

$source = file_get_contents(__DIR__ . '/temporal-learning-window.json');
if ($source === false) {
    throw new RuntimeException('Could not read the temporal graph.');
}
$graph = (new SchemaImporter(strict: true))->importJson(
    json_decode($source, true, 512, JSON_THROW_ON_ERROR),
);
$clock = new FixedTimeProvider(
    new DateTimeImmutable('2026-12-07T08:59:00+01:00'),
);
$engine = (new ExecKernelFactory())->build(
    timeProvider: $clock,
    dateTimeEvaluator: new DateTimeEvaluator('Europe/Madrid'),
);
$state = $engine->start(
    $graph,
    $lang,
    new Context(['practiceEnabled' => true]),
)->state;
$before = $state->toArray();

$checks = [
    '2026-12-07T08:59:00+01:00',
    '2026-12-07T09:00:00+01:00',
    '2026-12-07T12:00:00+01:00',
    '2026-12-07T17:00:59+01:00',
    '2026-12-07T17:01:00+01:00',
];
$results = [];
foreach ($checks as $instant) {
    $payload = $engine->getPayload(
        $graph,
        $state,
        $lang,
        timestamp: (new DateTimeImmutable($instant))->getTimestamp(),
    );
    $choices = array_column($payload['edges'], null, 'id');
    $practice = $choices[102];
    $results[] = [
        'instant' => $instant,
        'node_id' => $state->currentNodeId,
        'practice' => [
            'availability' => $practice['availability'],
            'enabled' => $practice['enabled'],
        ],
        'guide_enabled' => $choices[101]['enabled'],
    ];
}
if ($state->toArray() !== $before) {
    throw new RuntimeException('A read-only check changed the session.');
}
echo json_encode(
    ['checks' => $results, 'state_unchanged' => true],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
) . PHP_EOL;
