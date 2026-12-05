<?php
declare(strict_types=1);
umask(0077);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/shared/VisitorStore.php';
require dirname(__DIR__).'/src/LabelsMetadataService.php';
require dirname(__DIR__).'/src/Http.php';
\Showcase\LabelsMetadata\Http::run(new \Showcase\LabelsMetadata\LabelsMetadataService('/var/lib/showcase/labels-metadata',dirname(__DIR__)));
