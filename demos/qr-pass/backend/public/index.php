<?php
declare(strict_types=1);
umask(0077);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/shared/VisitorStore.php';
foreach(['QrPassType','QrPassPayloadHook','QrPassPlugin','PluginRegistration','QrPassService','Http'] as $name)require dirname(__DIR__).'/src/'.$name.'.php';
try{
    $origin=getenv('SHOWCASE_QR_ORIGIN');
    if($origin===false||$origin==='')throw new RuntimeException('QR origin missing');
    $service=new \Showcase\QrPass\QrPassService('/var/lib/showcase/qr-pass',dirname(__DIR__),new \Showcase\QrPass\QrPassType($origin));
}catch(Throwable){
    http_response_code(503);header('Content-Type: application/json');header('Cache-Control: no-store');
    echo '{"error":"application_unavailable"}';return;
}
\Showcase\QrPass\Http::run($service);
