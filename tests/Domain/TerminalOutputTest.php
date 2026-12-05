<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\TerminalOutput;
use ExecKernel\Exception\InvalidOutputFormatException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class TerminalOutputTest extends TestCase
{
    public function testTerminalOutputConstruction(): void
    {
        $output = new TerminalOutput(
            type: 'redirect',
            url: 'https://example.com',
            label: 'Abrir',
            openBehavior: 'new_tab',
            lang: 'es',
            content: null,
        );

        self::assertSame('redirect', $output->type);
        self::assertSame('https://example.com', $output->url);
        self::assertSame('Abrir', $output->label);
        self::assertSame('new_tab', $output->openBehavior);
        self::assertSame('es', $output->lang);
        self::assertNull($output->content);
    }

    public function testTerminalOutputRejectsEmptyType(): void
    {
        $this->expectException(InvalidOutputFormatException::class);

        new TerminalOutput(type: '');
    }
}
