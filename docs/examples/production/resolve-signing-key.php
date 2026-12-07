<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Infrastructure\Security\EnvCredentialProvider;
use ExecKernel\Infrastructure\Security\HmacSessionIntegrity;

$credentials = new EnvCredentialProvider();
$integrity = new HmacSessionIntegrity($credentials->get('APP_SESSION_SIGNING_KEY'));

echo get_class($integrity), PHP_EOL;
