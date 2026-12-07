<?php
declare(strict_types=1);

$client = require __DIR__ . '/client.php';

$state = $client->resume($argv[1], 'en');
echo 'Node ', $state->nodeId, ': ', $state->payload->title, PHP_EOL;

$state = $client->navigate($state, 20);
echo 'Node ', $state->nodeId, ': ', $state->payload->title, PHP_EOL;
