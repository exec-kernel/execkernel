<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

use ExecKernel\Domain\Graph\DeclarativeArray;

/** Shared preparation for queue adapters and the HTTP delivery boundary. */
final class WebhookDelivery
{
    public const SIGNATURE_HEADER = 'X-ExecKernel-Signature';

    /** @return array{array,array} */
    public static function prepare(array $config,array $payload): array
    {
        $config=DeclarativeArray::snapshot($config);
        $payload=DeclarativeArray::snapshot($payload);
        self::validateUrl($config['url'] ?? null);
        if (array_key_exists('secret',$config) && $config['secret']!==null
            && (!is_string($config['secret']) || $config['secret']==='')) {
            throw new WebhookDispatchException('Invalid webhook signing secret.');
        }
        self::headers($config);
        foreach (['event_id','delivery_id'] as $key) {
            if (array_key_exists($key,$payload) && (!is_string($payload[$key]) || trim($payload[$key])==='')) {
                throw new WebhookDispatchException('Invalid webhook delivery identity.');
            }
        }
        // A direct dispatch without identity is a new occurrence, not an
        // accidental deduplication of every identical JSON payload.
        $payload['event_id'] ??= bin2hex(random_bytes(16));
        $payload['delivery_id'] ??= hash('sha256',serialize([
            $payload['event_id'],$payload['subscription_id'] ?? null,$config['url'],
        ]));
        self::encode($payload);
        return [$config,$payload];
    }

    public static function encode(array $payload): string
    {
        try {
            return json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new WebhookDispatchException('Webhook payload is not JSON encodable.',0,$e);
        }
    }

    public static function validateUrl(mixed $url): void
    {
        if (!is_string($url) || $url==='' || preg_match('/[\x00-\x20\x7f]/',$url)===1) {
            throw new WebhookDispatchException('Invalid webhook URL.');
        }
        $parts=parse_url($url);
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''),['http','https'],true)
            || !is_string($parts['host'] ?? null) || $parts['host']===''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new WebhookDispatchException('Webhook URL must be HTTP(S), without userinfo or fragment.');
        }
    }

    public static function validateHeader(string $name,string $value): void
    {
        if (preg_match("/^[!#$%&'*+.^_\x60|~0-9A-Za-z-]+$/D",$name)!==1
            || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/',$value)===1) {
            throw new WebhookDispatchException('Invalid webhook header.');
        }
    }

    /** Case-insensitive names; managed headers cannot be forged by config. */
    public static function headers(array $config): array
    {
        $raw=$config['headers'] ?? [];
        if (!is_array($raw)) {
            throw new WebhookDispatchException('Webhook headers must be a map.');
        }
        $headers=[];
        $seen=[];
        foreach ($raw as $name=>$value) {
            if (!is_string($name) || !is_string($value)) {
                throw new WebhookDispatchException('Webhook headers must be strings.');
            }
            self::validateHeader($name,$value);
            $key=strtolower($name);
            if (isset($seen[$key])) {
                throw new WebhookDispatchException('Duplicate webhook header.');
            }
            $seen[$key]=true;
            $headers[$name]=$value;
        }
        self::setHeader($headers,'Content-Type','application/json');
        self::setHeader($headers,'Accept','application/json',false);
        self::removeHeader($headers,self::SIGNATURE_HEADER);
        return $headers;
    }

    public static function setHeader(array &$headers,string $name,string $value,bool $replace=true): void
    {
        self::validateHeader($name,$value);
        foreach (array_keys($headers) as $existing) {
            if (strcasecmp($existing,$name)===0) {
                if (!$replace) {
                    return;
                }
                unset($headers[$existing]);
            }
        }
        $headers[$name]=$value;
    }

    private static function removeHeader(array &$headers,string $name): void
    {
        foreach (array_keys($headers) as $key) {
            if (strcasecmp($key,$name)===0) {
                unset($headers[$key]);
            }
        }
    }

    public static function request(array $config,array $payload,int $timeoutMs,WebhookIdempotencyConfig $idempotency): WebhookRequest
    {
        $body=self::encode($payload);
        $headers=self::headers($config);
        if ($idempotency->enabled) {
            self::setHeader($headers,$idempotency->headerName,$idempotency->generator->generate($payload,$config));
        }
        if (is_string($config['secret'] ?? null)) {
            self::setHeader($headers,self::SIGNATURE_HEADER,'sha256='.hash_hmac('sha256',$body,$config['secret']));
        }
        return new WebhookRequest($config['url'],$headers,$body,$timeoutMs);
    }
}
