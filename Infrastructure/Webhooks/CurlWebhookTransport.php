<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

final class CurlWebhookTransport implements WebhookTransportInterface
{
    public function send(WebhookRequest $request): WebhookTransportResponse
    {
        WebhookDelivery::validateUrl($request->url);
        if (!function_exists('curl_init')) {
            throw new WebhookTransportException('cURL no está disponible para enviar webhooks.');
        }

        $headers = [];
        foreach ($request->headers as $name => $value) {
            WebhookDelivery::validateHeader($name,$value);
            $headers[] = $name . ': ' . $value;
        }

        $handle = curl_init($request->url);
        if ($handle === false) {
            throw new WebhookTransportException('No se pudo inicializar cURL.');
        }

        $options = [
            CURLOPT_POST => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_POSTFIELDS => $request->body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => $request->timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $request->timeoutMs,
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[constant('CURLOPT_PROTOCOLS_STR')]='HTTP,HTTPS';
        } else {
            $options[CURLOPT_PROTOCOLS]=CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if (!curl_setopt_array($handle,$options)) {
            curl_close($handle);
            throw new WebhookTransportException('Webhook transport options could not be configured.');
        }

        $responseBody = curl_exec($handle);
        if ($responseBody === false) {
            $errno = curl_errno($handle);
            curl_close($handle);

            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                throw new WebhookTimeoutException('Webhook request timed out.');
            }

            throw new WebhookTransportException('Webhook transport failed (cURL code '.$errno.').');
        }

        $statusCode = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return new WebhookTransportResponse($statusCode, is_string($responseBody) ? $responseBody : '');
    }
}
