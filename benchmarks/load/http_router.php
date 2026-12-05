<?php
declare(strict_types=1);

/* Private benchmark fixture only. Never route production traffic here. */
if (getenv('EXECKERNEL_BENCH_ACK')!=='isolated' || PHP_SAPI!=='cli-server') {
    http_response_code(403); exit;
}
$directory=getenv('EXECKERNEL_BENCH_DIR');
if (!is_string($directory) || !is_dir($directory) || !str_starts_with($directory,'/tmp/execkernel-http.')) {
    http_response_code(503); exit;
}
require_once __DIR__.'/../bootstrap.php';

use ExecKernel\Application\Api\Controllers\ExecKernelController;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\SessionStore\FilesystemSessionStore;
use ExecKernel\SessionStore\TimeoutAwareSessionStore;

header('Content-Type: application/json');
header('X-EK-Audit-Worker: '.getmypid());
if ($_SERVER['REQUEST_METHOD']==='GET' && $_SERVER['REQUEST_URI']==='/healthz') {
    echo '{"status":"ok"}'; exit;
}
if ($_SERVER['REQUEST_METHOD']!=='POST' || $_SERVER['REQUEST_URI']!=='/execkernel/next') {
    http_response_code(404); echo '{}'; exit;
}
try {
    $body=json_decode(file_get_contents('php://input'),true,512,JSON_THROW_ON_ERROR);
    if (!is_array($body)) throw new InvalidArgumentException('Expected JSON object');
    $controller=new ExecKernelController((new ExecKernelFactory())->build(),dirname(__DIR__,2),
        new TimeoutAwareSessionStore(new FilesystemSessionStore($directory.'/states')));
    $result=$controller->handleNext($body);
    http_response_code($result['status']);
    echo json_encode($result['body'],JSON_THROW_ON_ERROR);
} catch(Throwable $e) {
    http_response_code(500); echo '{"error":{"ek_code":"AUDIT-ROUTER"}}';
    error_log($e::class.': '.$e->getMessage());
}
