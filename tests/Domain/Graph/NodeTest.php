<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Node;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';

final class NodeTest extends TestCase
{
    public function testNodeRequiresIdAndDefaultsToNonTerminal(): void
    {
        $node = new Node(1);

        self::assertSame(1, $node->id);
        self::assertFalse($node->isTerminal);
    }

    public function testNodeCanBeTerminal(): void
    {
        $node = new Node(2, true);

        self::assertSame(2, $node->id);
        self::assertTrue($node->isTerminal);
    }
}
