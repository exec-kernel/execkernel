<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Infrastructure\Sandbox\FiberTimeoutDriver;
use ExecKernel\Infrastructure\Sandbox\PHPDisabledFunctionsDriver;

// Trusted, finite arithmetic only: no files, network, subprocesses or sleep.
// The same rule and context are used in both modes.
$code = <<<'PHP'
$total = 0;
for ($i = 0; $i < 30000000; ++$i) {
    $total = ($total + $i) % 97;
}
return $total >= 0;
PHP;

$timeoutMs = 50;
$tempRoot = sys_get_temp_dir() . '/sandbox-example-' . bin2hex(random_bytes(6));
if (!mkdir($tempRoot, 0700)) {
    throw new RuntimeException('Cannot create example temporary directory.');
}

try {
    $drivers = [
        'fiber' => new FiberTimeoutDriver(timeoutMs: $timeoutMs),
        'php_process' => new PHPDisabledFunctionsDriver(
            timeoutMs: $timeoutMs,
            memoryLimit: '16M',
            phpBinary: PHP_BINARY,
            openBasedir: $tempRoot,
        ),
    ];

    foreach ($drivers as $mode => $driver) {
        $start = hrtime(true);
        $result = $driver->execute($code, ['context' => []]);
        echo json_encode([
            'mode' => $mode,
            'budget_ms' => $timeoutMs,
            'allowed' => $result->allowed,
            'error_code' => $result->errorCode,
            'elapsed_ms' => round((hrtime(true) - $start) / 1e6, 1),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
    }

    echo json_encode([
        'temporary_files_remaining' => count(glob($tempRoot . '/*') ?: []),
    ], JSON_THROW_ON_ERROR), "\n";
} finally {
    if (!rmdir($tempRoot)) {
        throw new RuntimeException('Inspect the example temporary directory.');
    }
}
