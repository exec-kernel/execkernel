<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning;

final class SdkApiCompatibilityMatrix
{
    /**
     * @var array<int, string[]>
     */
    private array $sdkApiMatrix;

    public function __construct(CompatibilityMatrixLoaderInterface $loader)
    {
        $this->sdkApiMatrix = $loader->loadSdkApiMatrix();
    }

    /**
     * @return string[]
     */
    public function supportedApiVersionsForSdkMajor(int $sdkMajor): array
    {
        return $this->sdkApiMatrix[$sdkMajor] ?? [];
    }

    public function normalizeApiVersion(string $version): ?string
    {
        return \ExecKernel\Domain\Versioning\VersionNumber::api($version);
    }

    public function parseSdkMajor(string $version): ?int
    {
        return \ExecKernel\Domain\Versioning\VersionNumber::major($version);
    }
}
