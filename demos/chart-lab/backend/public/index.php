<?php
declare(strict_types=1);
umask(0077);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/shared/VisitorStore.php';
foreach (['ChartPayloadHook','ChartPlugin','PluginRegistration','ChartLabService','Http'] as $name) require dirname(__DIR__).'/src/'.$name.'.php';
\Showcase\ChartLab\Http::run(new \Showcase\ChartLab\ChartLabService('/var/lib/showcase/chart-lab',dirname(__DIR__)));
