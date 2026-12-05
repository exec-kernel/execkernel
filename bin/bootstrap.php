<?php

declare(strict_types=1);

// Composer's binary proxy supplies the consumer's autoloader. For a source
// checkout, use the checkout's own installed dependencies.
$autoload = $GLOBALS['_composer_autoload_path'] ?? __DIR__ . '/../vendor/autoload.php';
if (!is_string($autoload) || !is_file($autoload)) {
    fwrite(STDERR, "Composer autoloader not found. Install dependencies or use the Composer binary proxy.\n");
    exit(5);
}
require_once $autoload;
