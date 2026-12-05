<?php
declare(strict_types=1);
umask(0077);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/shared/VisitorStore.php';
foreach(['Delivery','WebhookLabService','Http'] as $name)require dirname(__DIR__).'/src/'.$name.'.php';
\Showcase\WebhookLab\Http::run(new \Showcase\WebhookLab\WebhookLabService('/var/lib/showcase/webhook-lab',dirname(__DIR__)));
