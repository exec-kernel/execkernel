<?php

declare(strict_types=1);

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\SessionIntegrityException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Infrastructure\Security\HmacSessionIntegrity;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\SessionStore\HashStateVersioning;
use ExecKernel\SessionStore\InMemorySessionSignatureStore;
use ExecKernel\SessionStore\SessionStatePersistenceSerializer;
use ExecKernel\SessionStore\SignedSessionStore;

require __DIR__ . '/vendor/autoload.php';

$graph = (new JsonGraphLoader())->load(__DIR__ . '/learning-path.json');
$state = (new ExecKernelFactory())->build()->start(
    $graph,
    'en',
    new Context(['practiceEnabled' => true, 'quantity' => 1, 'ratio' => 1.0]),
    timestamp: 1700000000,
)->state;

$codec = new SessionStatePersistenceSerializer();
$representation = $codec->serialize($state);
$json = $codec->encode($representation);
$restored = $codec->deserialize($codec->decode($json));

// One-process demonstration. An application injects its stable secret instead.
$key = random_bytes(32);
$integrity = new HmacSessionIntegrity($key);
$backingStates = new InMemorySessionStore();
$seals = new InMemorySessionSignatureStore();
$signed = new SignedSessionStore($backingStates, $seals, $integrity);
$sessionId = 'learning-session';
$receipt = $signed->save($sessionId, $restored);
if (!$receipt->persisted) {
    throw new RuntimeException('The signed state was not confirmed.');
}
$verified = $signed->load($sessionId);
$seal = $seals->loadSignature($sessionId);
if ($seal === null) {
    throw new RuntimeException('The session seal is missing.');
}

$changed = $restored->withContext(new Context([
    ...$restored->context->toArray(),
    'practiceEnabled' => false,
]));
$versioning = new HashStateVersioning($backingStates);

// Deliberately bypass the signed wrapper to simulate a changed stored value.
$backingStates->save($sessionId, $changed);
try {
    $signed->load($sessionId);
    throw new RuntimeException('Altered state was unexpectedly accepted.');
} catch (SessionIntegrityException $error) {
    $tamperRejection = [
        'code' => $error->ekCode,
        'reason' => $error->context['reason'],
    ];
}

echo json_encode([
    'roundtrip_equal' => $restored->toArray() === $state->toArray(),
    'ratio_remains_float' => is_float($restored->context->toArray()['ratio']),
    'verified_node' => $verified?->currentNodeId,
    'same_state_under_other_session' => $integrity->verifyForSession('other-session', $restored, $seal),
    'hash_changed' => $versioning->hash($restored) !== $versioning->hash($changed),
    'tamper_rejection' => $tamperRejection,
    'serialized_state' => $representation,
], JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), "\n";
