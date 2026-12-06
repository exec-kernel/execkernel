<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class UnknownLanguageException extends MetadataException
{
    /**
     * @param string[] $allowedLangs
     */
    public function __construct(string $lang, array $allowedLangs = [])
    {
        parent::__construct(
            ekCode: 'EK-META-003',
            message: 'Unrecognized language.',
            context: ['lang' => $lang, 'allowed_langs' => $allowedLangs],
        );
    }
}
