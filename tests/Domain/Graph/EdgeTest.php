<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Edge;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';

final class EdgeTest extends TestCase
{
    public function testEdgeConstruction(): void
    {
        $edge = new Edge(10, 1, 2);

        self::assertSame(10, $edge->id);
        self::assertSame(1, $edge->fromNode);
        self::assertSame(2, $edge->toNode);
    }
}
