<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ComposerAutoloadTest extends TestCase
{
    public function testExceptionClassesAreAvailableWithoutPhpUnitBootstrap(): void
    {
        $root = dirname(__DIR__, 3);
        $script = <<<'PHP'
require 'vendor/autoload.php';
$classes = [
    'MissingMetadataException', 'DuplicateMetadataException', 'UnknownLanguageException', 'InvalidMetadataException',
    'InvalidOutputException', 'MissingOutputException', 'NonTerminalOutputException', 'InvalidOutputFormatException',
    'SandboxDriverUnavailableException', 'SandboxRuntimeException', 'SandboxInvalidReturnException',
    'SessionLockNotAcquiredException', 'SessionPersistenceConflictException', 'ConcurrentNavigationException',
    'UnexpectedException', 'DependencyFailureException', 'SerializationException',
];
foreach ($classes as $name) {
    $class = 'ExecKernel\\Exception\\' . $name;
    if (!class_exists($class) || basename((new ReflectionClass($class))->getFileName()) !== $name . '.php') {
        fwrite(STDERR, 'PSR-4 resolution failed: ' . $class . PHP_EOL);
        exit(1);
    }
}
try {
    new ExecKernel\Domain\Graph\TerminalOutput(type: '');
    exit(2);
} catch (ExecKernel\Exception\InvalidOutputFormatException $e) {
    if ($e->ekCode !== 'EK-OUTPUT-002') {
        exit(3);
    }
}
echo count($classes);
PHP;
        $process = proc_open([PHP_BINARY, '-r', $script], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, $root);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $stderr);
        self::assertSame('17', $stdout);
    }
}
