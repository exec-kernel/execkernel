<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Metadata;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class MetadataTest extends TestCase
{
    public function testMetadataConstruction(): void
    {
        $metadata = new Metadata(1, 10, 'es', 'Título', 'Subtítulo', 'Descripción');

        self::assertSame(1, $metadata->id);
        self::assertSame(10, $metadata->nodeId);
        self::assertSame('es', $metadata->lang);
        self::assertSame('Título', $metadata->title);
        self::assertSame('Subtítulo', $metadata->subtitle);
        self::assertSame('Descripción', $metadata->description);
    }

    public function testMetadataAllowsNullOptionalFields(): void
    {
        $metadata = new Metadata(2, 11, 'en', 'Title');

        self::assertNull($metadata->subtitle);
        self::assertNull($metadata->description);
    }

    public function testMetadataAllowsEmptyTitle(): void
    {
        $metadata = new Metadata(3, 12, 'es', '');

        self::assertSame('', $metadata->title);
    }
}
