<?php
declare(strict_types=1);
umask(0077);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/shared/VisitorStore.php';
require dirname(__DIR__).'/src/CaseService.php';
require dirname(__DIR__).'/src/Http.php';

\Showcase\Configurator\Http::run(new \Showcase\Configurator\CaseService(
    '/var/lib/showcase/product-configurator',dirname(__DIR__).'/graphs/product-configurator.v1.json',
    dirname(__DIR__).'/fixtures/catalog.v1.json'
));
