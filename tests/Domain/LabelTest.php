<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\EdgeLabel;
use ExecKernel\Exception\MissingLabelException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class LabelTest extends TestCase
{
    public function testLabelConstruction(): void
    {
        $label = new EdgeLabel(10, 'es', 'Continuar', 'Hint opcional');

        self::assertSame(10, $label->edgeId);
        self::assertSame('es', $label->lang);
        self::assertSame('Continuar', $label->text);
        self::assertSame('Hint opcional', $label->description);
    }

    public function testLabelAllowsNullHint(): void
    {
        $label = new EdgeLabel(11, 'en', 'Continue');

        self::assertNull($label->description);
    }

    public function testLabelRejectsEmptyText(): void
    {
        $this->expectException(MissingLabelException::class);

        new EdgeLabel(12, 'es', '');
    }
}
