<?php
declare(strict_types=1);
umask(0077);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/shared/VisitorStore.php';
require dirname(__DIR__).'/src/RuleRegistration.php';
require dirname(__DIR__).'/src/CustomRulesService.php';
require dirname(__DIR__).'/src/Http.php';
\Showcase\CustomRules\Http::run(new \Showcase\CustomRules\CustomRulesService('/var/lib/showcase/custom-rules',dirname(__DIR__)));
