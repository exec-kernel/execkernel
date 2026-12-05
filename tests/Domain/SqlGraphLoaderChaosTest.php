<?php

declare(strict_types=1);

use ExecKernel\Exception\LoaderInvalidArrayException;
use ExecKernel\Infrastructure\Loader\SqlGraphLoader;
use ExecKernel\Infrastructure\Repository\SqlGraphRepository;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class SqlGraphLoaderChaosTest extends TestCase
{
    /**
     * @dataProvider pdoFailureProvider
     */
    public function testSqlGraphLoaderTranslatesPdoFailure(string $failure): void
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('getAttribute')->willReturnMap([
            [PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION],
            [PDO::ATTR_DRIVER_NAME, 'sqlite'],
        ]);
        $pdo->expects(self::exactly(2))->method('inTransaction')->willReturnOnConsecutiveCalls(false, true);
        $pdo->expects(self::once())->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::once())->method('rollBack')->willReturn(true);
        $pdo->expects(self::never())->method('commit');


        if ($failure === 'prepare') {
            $pdo->expects(self::once())
                ->method('prepare')
                ->willThrowException(new \PDOException('prepare failed'));
        } else {
            $statement = $this->createMock(\PDOStatement::class);
            $statement->expects(self::once())
                ->method('bindValue')
                ->with(':code', 'graph-1', \PDO::PARAM_STR)
                ->willReturn(true);
            $statement->expects(self::once())
                ->method('execute')
                ->willThrowException(new \PDOException('execute failed'));

            $pdo->expects(self::once())
                ->method('prepare')
                ->willReturn($statement);
        }

        $loader = new SqlGraphLoader(new SqlGraphRepository($pdo));

        try {
            $loader->load('graph-1');
            self::fail('Expected LoaderInvalidArrayException.');
        } catch (LoaderInvalidArrayException $exception) {
            self::assertSame('EK-LOADER-001', $exception->ekCode);
        }
    }

    public static function pdoFailureProvider(): array
    {
        return [
            'prepare failure' => ['prepare'],
            'execute failure' => ['execute'],
        ];
    }
}
