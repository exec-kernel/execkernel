<?php
declare(strict_types=1);

namespace ExecKernel\Infrastructure\Versioning\Pipeline;

use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Versioning\Pipeline\PublishStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\PublishedGraphReference;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;
use InvalidArgumentException;
use RuntimeException;

final class PublishStage implements PublishStageInterface
{
    public function __construct(private readonly ?PublishedGraphRepositoryInterface $repository=null)
    {
    }

    public function publish(UpgradeGraphExport $export,?MigrationPlan $plan=null):PublishedGraphReference
    {
        $export->assertRunnable($plan);
        if(!$this->repository instanceof ConfirmedPublishedGraphRepositoryInterface)
            throw new InvalidArgumentException('Se requiere repositorio de publicación con lectura de confirmación.');
        $version=$export->versions->graphVersion;
        $hash=$export->snapshotHash();
        if($this->repository->readPublished($export->graphCode,$version)!==null)
            throw new InvalidArgumentException('La revisión publicada ya existe; no se permite sobrescribirla.');
        // A failure after invoking publish is an uncertain outcome, not
        // proof that no write occurred. Never retry or delete automatically.
        try{
            $reference=$this->repository->publish($export,$plan);
            $stored=$this->repository->readPublished($export->graphCode,$version);
            if($reference->graphCode!==$export->graphCode||$reference->graphVersion!==$version
                ||$reference->snapshotHash!==$hash||$stored===null)
                throw new RuntimeException('Referencia de publicación no confirmada.');
            $stored->assertEnvelope();
            if($stored->graphCode!==$export->graphCode||$stored->versions->graphVersion!==$version
                ||$stored->graphSnapshot!==$export->graphSnapshot||$stored->snapshotHash()!==$hash)
                throw new RuntimeException('Lectura de publicación no coincide.');
            return $reference;
        }catch(\Throwable){
            throw new RuntimeException('Publicación no confirmada; verificar repositorio antes de reintentar.');
        }
    }
}
