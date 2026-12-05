<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

use ExecKernel\Exception\GraphValidationException;

/** Canonical persisted subscription; transport options belong to adapters. */
final class WebhookConfig
{
    /** @param list<string> $events */
    public function __construct(
        public readonly string $url,
        public readonly array $events,
        public readonly ?string $secret = null,
    ) {
        try {
            WebhookDelivery::validateUrl($url);
        } catch (WebhookDispatchException) {
            throw new GraphValidationException('Webhook URL inválida.', ['reason'=>'invalid_webhook_url']);
        }
        if (!array_is_list($events) || $events===[]) {
            throw new GraphValidationException('Webhook requiere una lista de eventos.', ['reason'=>'invalid_webhook_events']);
        }
        foreach ($events as $event) {
            if (!is_string($event) || trim($event)==='' || trim($event)!==$event) {
                throw new GraphValidationException('Evento webhook inválido.', ['reason'=>'invalid_webhook_events']);
            }
        }
        if ($secret==='') {
            throw new GraphValidationException('Secreto webhook inválido.', ['reason'=>'invalid_webhook_secret']);
        }
    }

    public static function fromArray(array $config): self
    {
        if (array_diff_key($config,['url'=>true,'events'=>true,'secret'=>true])!==[]) {
            throw new GraphValidationException('Campo de suscripción webhook no soportado.', ['reason'=>'unknown_webhook_field']);
        }
        if (!is_string($config['url'] ?? null) || !is_array($config['events'] ?? null)
            || (isset($config['secret']) && !is_string($config['secret']))) {
            throw new GraphValidationException('Configuración webhook inválida.', ['reason'=>'invalid_webhook_config']);
        }
        return new self($config['url'],$config['events'],$config['secret'] ?? null);
    }

    public function toArray(): array
    {
        return ['url'=>$this->url,'events'=>$this->events,'secret'=>$this->secret];
    }
}
