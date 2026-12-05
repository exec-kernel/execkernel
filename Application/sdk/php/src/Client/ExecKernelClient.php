<?php

declare(strict_types=1);

namespace ExecKernel\Client;

use ExecKernel\Client\Contracts\ExecKernelClientInterface;
use ExecKernel\Client\Contracts\LocalEngineInterface;
use ExecKernel\Client\Contracts\TransportInterface;
use ExecKernel\Config\Config;
use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\Utils\SdkEventDispatcher;

final class ExecKernelClient implements ExecKernelClientInterface
{
    private readonly ExecKernelClientInterface $delegate;

    public function __construct(
        Config $config,
        ?LocalEngineInterface $engine = null,
        ?TransportInterface $transport = null,
        ?SdkEventDispatcher $dispatcher = null
    )
    {
        $this->delegate = $config->isLocal()
            ? new ExecKernelLocalClient(
                $engine ?? throw new \InvalidArgumentException('Local engine required'),
                $dispatcher
            )
            : new ExecKernelHttpClient($config, $transport, $dispatcher);
    }

    public function start(string $flowId, array $context = [], ?string $lang = null): SessionStateDTO
    {
        return $this->delegate->start($flowId, $context, $lang);
    }

    public function navigate(SessionStateDTO $state, int $edgeId, array $context = []): SessionStateDTO
    {
        return $this->delegate->navigate($state, $edgeId, $context);
    }

    public function resume(string $sessionId, ?string $lang = null): SessionStateDTO
    {
        return $this->delegate->resume($sessionId, $lang);
    }

    public function destroy(string $sessionId): bool
    {
        return $this->delegate->destroy($sessionId);
    }

    public function inspect(string $flowId): \ExecKernel\DTO\GraphInspectionDTO
    {
        return $this->delegate->inspect($flowId);
    }

    public function status(string $sessionId): \ExecKernel\DTO\SessionStatusDTO
    {
        return $this->delegate->status($sessionId);
    }
}
