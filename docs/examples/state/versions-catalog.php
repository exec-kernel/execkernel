<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Exception\InvalidSessionStateException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

$loader = new JsonGraphLoader();
$old = $loader->load(__DIR__ . '/versions-expense-1.0.json');
$new = $loader->load(__DIR__ . '/versions-expense-1.1.json');
$engine = (new ExecKernelFactory())->build(
    timeProvider: FixedTimeProvider::fromTimestamp(1700000000),
);
$oldSession = $engine->start($old, 'en')->state;
$newSession = $engine->start($new, 'en')->state;

$definition = json_decode(file_get_contents(__DIR__ . '/versions-expense-1.0.json'), true, 512, JSON_THROW_ON_ERROR);
$revisionOnly = $definition;
$revisionOnly['graph_version'] = '1.1.0';
$sameProjection = (new ArrayGraphLoader($revisionOnly))->load('expense-approval');
$languageChange = $definition;
$languageChange['default_lang'] = 'es';
$differentLanguagePolicy = (new ArrayGraphLoader($languageChange))->load('expense-approval');

$otherDefinition = $definition;
$otherDefinition['graph_code'] = 'another-process';
$other = (new ArrayGraphLoader($otherDefinition))->load('another-process');
try {
    $engine->resume($other, $oldSession, 'en');
    throw new RuntimeException('Expected a graph identity mismatch.');
} catch (InvalidSessionStateException $error) {
    $identityError = $error->ekCode;
}
echo json_encode([
    'graph_code' => $old->graphCode,
    'old_session_version' => $oldSession->graphVersion,
    'new_session_version' => $newSession->graphVersion,
    'title_change_changes_checksum' => GraphChecksumCalculator::calculate($old) !== GraphChecksumCalculator::calculate($new),
    'revision_only_preserves_checksum' => GraphChecksumCalculator::calculate($old) === GraphChecksumCalculator::calculate($sameProjection),
    'default_language_change_preserves_checksum' => GraphChecksumCalculator::calculate($old) === GraphChecksumCalculator::calculate($differentLanguagePolicy),
    'another_graph_error' => $identityError,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
