<?php
declare(strict_types=1);

$client = require __DIR__ . '/client.php';

$state = $client->start('delivery-options', ['delivery_available' => true], 'en');
echo $state->sessionId, PHP_EOL;
