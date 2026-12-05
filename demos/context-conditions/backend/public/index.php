<?php
declare(strict_types=1);
umask(0077);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/shared/VisitorStore.php';
require dirname(__DIR__).'/src/ContextConditionsService.php';
require dirname(__DIR__).'/src/Http.php';
\Showcase\ContextConditions\Http::run(new \Showcase\ContextConditions\ContextConditionsService('/var/lib/showcase/context-conditions',dirname(__DIR__)));
