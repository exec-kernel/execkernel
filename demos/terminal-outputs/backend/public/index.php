<?php
declare(strict_types=1);
umask(0077);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/shared/VisitorStore.php';
require dirname(__DIR__).'/src/TerminalOutputsService.php';
require dirname(__DIR__).'/src/Http.php';
\Showcase\TerminalOutputs\Http::run(new \Showcase\TerminalOutputs\TerminalOutputsService('/var/lib/showcase/terminal-outputs',dirname(__DIR__)));
