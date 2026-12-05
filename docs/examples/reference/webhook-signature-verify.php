<?php

declare(strict_types=1);

function verifyWebhookSignature(
    string $rawBody,
    string $signatureHeader,
    string $secret,
): bool {
    $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $secret);

    return hash_equals($expected, $signatureHeader);
}
