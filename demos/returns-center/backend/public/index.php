<?php
declare(strict_types=1);
umask(0077);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/shared/VisitorStore.php';
require dirname(__DIR__).'/src/CaseService.php';
require dirname(__DIR__).'/src/Http.php';

\Showcase\Returns\Http::run(new \Showcase\Returns\CaseService(
    '/var/lib/showcase/returns-center',dirname(__DIR__).'/graphs/returns-center.v1.json',
    dirname(__DIR__).'/fixtures/orders.v1.json'
));
