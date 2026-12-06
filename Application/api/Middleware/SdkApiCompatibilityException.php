<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class SdkApiCompatibilityException extends ExecKernelException
{
    /**
     * @param string[] $supportedApiVersions
     */
    public function __construct(string $sdkVersion, string $apiVersion, array $supportedApiVersions)
    {
        parent::__construct(
            ekCode: 'EK-VERSION-100',
            message: 'Incompatible SDK/API version.',
            context: [
                'sdk_version' => $sdkVersion,
                'api_version' => $apiVersion,
                'supported_api_versions' => $supportedApiVersions,
            ],
            httpStatus: 400,
            hint: 'Update the SDK or use a compatible API version.',
        );
    }
}
