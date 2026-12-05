<?php

declare(strict_types=1);

use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\VersionCompatibilityException;
use ExecKernel\Infrastructure\Validation\GraphValidationPipeline;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class RuleVersionCompatibilityTest extends TestCase
{
    public function testRuleVersionAcceptsSupportedMajor(): void
    {
        $data = $this->buildData([
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
                'version' => '1.0.0',
            ],
        ]);

        $this->validate($data);

        self::assertTrue(true);
    }

    public function testRuleVersionRejectsInvalidSemver(): void
    {
        $data = $this->buildData([
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
                'version' => '1.0',
            ],
        ]);

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Versión de regla inválida.');

        $this->validate($data);
    }

    public function testRuleVersionRejectsUnsupportedMajor(): void
    {
        $data = $this->buildData([
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
                'version' => '2.0.0',
            ],
        ]);

        try {
            $this->validate($data);
            self::fail('Expected VersionCompatibilityException for unsupported rule major.');
        } catch (VersionCompatibilityException $exception) {
            self::assertSame('Versión de regla incompatible.', $exception->getMessage());
            self::assertSame(
                [
                    'rule' => 'context_value',
                    'version' => '2.0.0',
                    'supported_majors' => [1],
                ],
                $exception->context
            );
        }
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     */
    private function buildData(array $conditions): RawGraphData
    {
        return new RawGraphData(
            rootNodeId: 1,
            graphCode: 'rule_version_graph',
            nodes: [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            edges: [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            labels: [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
            ],
            metadata: [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            outputs: [
                ['node_id' => 2, 'type' => 'content', 'label' => 'Finalizar', 'content' => 'Listo'],
            ],
            conditions: $conditions,
            graphVersion: '1.0.0',
            dslVersion: '1.0',
            defaultLang: 'es',
            allowedLangs: ['es'],
            schemaVersion: '1.0',
        );
    }

    private function validate(RawGraphData $data): void
    {
        GraphValidationPipeline::default(
            engineVersion: '1.0.0',
            compatibilityMode: CompatibilityMode::LOOSE,
        )->validate($data);
    }
}
