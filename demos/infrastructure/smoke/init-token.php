<?php
declare(strict_types=1);

$path = '/run/showcase/api-token';
umask(0077);
if (file_exists($path)) {
    if (is_link($path) || !is_file($path) || !preg_match('/^[a-f0-9]{64}$/D', trim(file_get_contents($path)))) {
        throw new RuntimeException('Invalid existing token');
    }
    if (!chmod($path, 0444)) throw new RuntimeException('Token permissions');
    exit(0);
}
$tmp = $path . '.tmp-' . bin2hex(random_bytes(8));
try {
    if (file_put_contents($tmp, bin2hex(random_bytes(32)) . PHP_EOL, LOCK_EX) !== 65 ||
        !chmod($tmp, 0444) || !rename($tmp, $path)) {
        throw new RuntimeException('Token initialization failed');
    }
} finally {
    if (is_file($tmp)) unlink($tmp);
}
