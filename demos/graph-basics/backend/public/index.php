<?php
declare(strict_types=1);
umask(0077);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/shared/VisitorStore.php';
require dirname(__DIR__).'/src/GraphBasicsService.php';
require dirname(__DIR__).'/src/Http.php';
\Showcase\GraphBasics\Http::run(new \Showcase\GraphBasics\GraphBasicsService('/var/lib/showcase/graph-basics',dirname(__DIR__)));
