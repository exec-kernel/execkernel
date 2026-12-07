<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/src/LoanApplication.php';

use ExecKernel\Bootstrap\ExecKernelLocalBootstrap;
use ExecKernel\Client\ExecKernelLocalClient;

$dataDirectory = __DIR__ . '/var';
foreach (['http', 'requests'] as $directory) {
    $path = $dataDirectory . '/' . $directory;
    if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
        throw new RuntimeException('Cannot create application storage.');
    }
}

$client = new ExecKernelLocalClient(
    ExecKernelLocalBootstrap::fromFilesystem(
        __DIR__ . '/graphs',
        $dataDirectory . '/engine',
    ),
);

return new LoanApplication($client, $dataDirectory . '/requests');
