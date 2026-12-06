<?php

declare(strict_types=1);

use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Exception\VersionCompatibilityException;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Validation\GraphValidationPipeline;
use ExecKernel\Infrastructure\Validation\GraphValidationResult;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class VersionCompatibilityTest extends TestCase
{
    private const BASE_FIXTURE = 'compatible_versions.json';

    public function testCompatibleVersionsPassValidation(): void
    {
        $data = $this->loadFixture(self::BASE_FIXTURE);

        $this->validate($data, '1.0.0', CompatibilityMode::LOOSE);

        self::assertTrue(true);
    }

    public function testIncompatibleGraphVersionThrowsException(): void
    {
        $data = $this->loadFixture('incompatible_graph_version.json');

        try {
            $this->validate($data, '1.0.0', CompatibilityMode::LOOSE);
            self::fail('Expected VersionCompatibilityException for graph version mismatch.');
        } catch (VersionCompatibilityException $exception) {
            self::assertSame('Graph version is incompatible with the engine.', $exception->getMessage());
            self::assertSame(
                [
                    'graph_version' => '2.0.0',
                    'engine_version' => '1.0.0',
                ],
                $exception->context
            );
        }
    }

    public function testIncompatibleGraphVersionIncludesEkCode(): void
    {
        $data = $this->loadFixture('incompatible_graph_version.json');

        try {
            $this->validate($data, '1.0.0', CompatibilityMode::LOOSE);
            self::fail('Expected VersionCompatibilityException for graph version mismatch.');
        } catch (VersionCompatibilityException $exception) {
            self::assertSame('EK-GRAPH-060', $exception->ekCode);
        }
    }

    public function testIncompatibleDslVersionThrowsException(): void
    {
        $data = $this->loadFixture('incompatible_dsl_version.json');

        try {
            $this->validate($data, '1.0.0', CompatibilityMode::LOOSE);
            self::fail('Expected VersionCompatibilityException for DSL version mismatch.');
        } catch (VersionCompatibilityException $exception) {
            self::assertSame('DSL version is incompatible with the engine.', $exception->getMessage());
            self::assertSame(
                [
                    'dsl_version' => '3.0',
                    'engine_version' => '1.0.0',
                ],
                $exception->context
            );
        }
    }

    public function testIncompatibleSchemaVersionThrowsException(): void
    {
        $data = $this->loadFixture('incompatible_schema_version.json');

        try {
            $this->validate($data, '1.0.0', CompatibilityMode::LOOSE);
            self::fail('Expected VersionCompatibilityException for schema version mismatch.');
        } catch (VersionCompatibilityException $exception) {
            self::assertSame('Schema version is incompatible with the engine.', $exception->getMessage());
            self::assertSame(
                [
                    'schema_version' => '3.0',
                    'engine_version' => '1.0.0',
                ],
                $exception->context
            );
        }
    }

    public function testStrictModeRejectsDslWarnings(): void
    {
        $data = $this->withVersions(graphVersion: '1.0.0', dslVersion: '2.1', schemaVersion: '1.0');

        $this->expectException(InvalidGraphStructureException::class);
        $this->expectExceptionMessage('DSL version is incompatible with strict mode.');

        $this->validate($data, '1.0.0', CompatibilityMode::STRICT);
    }

    public function testLooseModeAllowsDslWarnings(): void
    {
        $data = $this->withVersions(graphVersion: '1.0.0', dslVersion: '2.1', schemaVersion: '1.0');

        $this->validate($data, '1.0.0', CompatibilityMode::LOOSE);

        self::assertTrue(true);
    }

    public function testLooseModeReturnsCompatibilityWarnings(): void
    {
        $data = $this->withVersions(graphVersion: '1.0.0', dslVersion: '2.1', schemaVersion: '1.0');

        $result = $this->validate($data, '1.0.0', CompatibilityMode::LOOSE);
        $warnings = $result->warnings();

        self::assertCount(1, $warnings);
        self::assertSame('DSL version is compatible with a warning.', $warnings[0]->message);
        self::assertSame(
            [
                'dsl_version' => '2.1',
                'engine_version' => '1.0.0',
                'compatibility_mode' => CompatibilityMode::LOOSE->value,
                'compatibility_level' => 'warning',
            ],
            $warnings[0]->context,
        );
    }

    public function testStrictModeRejectsSchemaWarnings(): void
    {
        $data = $this->withVersions(graphVersion: '1.0.0', dslVersion: '1.0', schemaVersion: '2.1');

        $this->expectException(InvalidGraphStructureException::class);
        $this->expectExceptionMessage('Schema version is incompatible with strict mode.');

        $this->validate($data, '1.0.0', CompatibilityMode::STRICT);
    }

    public function testStrictModeRequiresSchemaVersion(): void
    {
        $data = $this->withVersions(graphVersion: '1.0.0', dslVersion: '1.0', schemaVersion: null);

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Schema version is required in strict mode.');

        $this->validate($data, '1.0.0', CompatibilityMode::STRICT);
    }

    public function testStrictModeRequiresGraphVersion(): void
    {
        $payload = $this->loadFixturePayload(self::BASE_FIXTURE);
        $payload['graph_version'] = null;
        $payload['dsl_version'] = '1.0';
        $payload['schema_version'] = '1.0';

        $data = new RawGraphData(
            rootNodeId: 1,
            graphCode: $payload['graph_code'],
            nodes: $payload['nodes'],
            edges: $payload['edges'],
            labels: $payload['labels'],
            metadata: $payload['metadata'],
            outputs: $payload['outputs'],
            conditions: $payload['conditions'],
            graphVersion: $payload['graph_version'],
            dslVersion: $payload['dsl_version'],
            defaultLang: $payload['default_lang'] ?? null,
            allowedLangs: $payload['allowed_langs'] ?? [],
            schemaVersion: $payload['schema_version'] ?? null,
        );

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Graph version is required in strict mode.');

        $this->validate($data, '1.0.0', CompatibilityMode::STRICT);
    }

    /**
     * @dataProvider forwardOnlyFixtures
     */
    public function testForwardOnlyFixturesRespectCompatibility(
        string $fixture,
        string $engineVersion,
        CompatibilityMode $mode,
        ?string $expectedException,
    ): void
    {
        $data = $this->loadFixture($fixture);

        if ($expectedException !== null) {
            $this->expectException($expectedException);
        }

        $this->validate($data, $engineVersion, $mode);

        if ($expectedException === null) {
            self::assertTrue(true);
        }
    }

    /**
     * @dataProvider matrixScenarios
     */
    public function testCompatibilityMatrixScenarios(
        string $engineVersion,
        string $dslVersion,
        CompatibilityMode $mode,
        ?string $expectedException,
    ): void
    {
        $schemaVersion = $mode->isStrict() ? '1.0' : null;
        $data = $this->withVersions(graphVersion: $engineVersion, dslVersion: $dslVersion, schemaVersion: $schemaVersion);

        if ($expectedException !== null) {
            $this->expectException($expectedException);
        }

        $this->validate($data, $engineVersion, $mode);

        if ($expectedException === null) {
            self::assertTrue(true);
        }
    }

    private function loadFixture(string $filename): RawGraphData
    {
        $payload = $this->loadFixturePayload($filename);

        return new RawGraphData(
            rootNodeId: 1,
            graphCode: $payload['graph_code'],
            nodes: $payload['nodes'],
            edges: $payload['edges'],
            labels: $payload['labels'],
            metadata: $payload['metadata'],
            outputs: $payload['outputs'],
            conditions: $payload['conditions'],
            graphVersion: $payload['graph_version'] ?? null,
            dslVersion: $payload['dsl_version'] ?? null,
            defaultLang: $payload['default_lang'] ?? null,
            allowedLangs: $payload['allowed_langs'] ?? [],
            schemaVersion: $payload['schema_version'] ?? null,
        );
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: CompatibilityMode, 3: class-string<Throwable>|null}>
     */
    public static function matrixScenarios(): array
    {
        return [
            ['1.0.0', '1.0', CompatibilityMode::LOOSE, null],
            ['1.0.0', '2.3', CompatibilityMode::LOOSE, null],
            ['1.0.0', '3.0', CompatibilityMode::LOOSE, VersionCompatibilityException::class],
            ['2.0.0', '1.0', CompatibilityMode::LOOSE, null],
            ['2.0.0', '3.0', CompatibilityMode::STRICT, InvalidGraphStructureException::class],
            ['3.0.0', '4.0', CompatibilityMode::LOOSE, null],
            ['3.0.0', '4.0', CompatibilityMode::STRICT, InvalidGraphStructureException::class],
        ];
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: CompatibilityMode, 3: class-string<Throwable>|null}>
     */
    public static function forwardOnlyFixtures(): array
    {
        return [
            ['legacy_graph_v1_dsl1.json', '1.0.0', CompatibilityMode::STRICT, null],
            ['forward_only_graph_v1_1_dsl2_3.json', '1.0.0', CompatibilityMode::LOOSE, null],
            ['forward_only_graph_v1_1_dsl2_3.json', '1.0.0', CompatibilityMode::STRICT, InvalidGraphStructureException::class],
        ];
    }

    private function withVersions(string $graphVersion, string $dslVersion, ?string $schemaVersion = null): RawGraphData
    {
        $payload = $this->loadFixturePayload(self::BASE_FIXTURE);
        $payload['graph_version'] = $graphVersion;
        $payload['dsl_version'] = $dslVersion;
        $payload['schema_version'] = $schemaVersion;

        return new RawGraphData(
            rootNodeId: 1,
            graphCode: $payload['graph_code'],
            nodes: $payload['nodes'],
            edges: $payload['edges'],
            labels: $payload['labels'],
            metadata: $payload['metadata'],
            outputs: $payload['outputs'],
            conditions: $payload['conditions'],
            graphVersion: $payload['graph_version'] ?? null,
            dslVersion: $payload['dsl_version'] ?? null,
            defaultLang: $payload['default_lang'] ?? null,
            allowedLangs: $payload['allowed_langs'] ?? [],
            schemaVersion: $payload['schema_version'] ?? null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function loadFixturePayload(string $filename): array
    {
        $path = __DIR__ . '/fixtures/' . $filename;

        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    private function validate(RawGraphData $data, string $engineVersion, CompatibilityMode $mode): GraphValidationResult
    {
        return GraphValidationPipeline::default(
            engineVersion: $engineVersion,
            compatibilityMode: $mode,
        )->validate($data);
    }
}
