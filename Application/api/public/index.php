<?php

declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);

$autoload = $projectRoot . '/vendor/autoload.php';
if (file_exists($autoload)) {
    require_once $autoload;
}

require_once $projectRoot . '/tests/Runtime/bootstrap.php';
require_once $projectRoot . '/Application/api/Middleware/ExecKernelHttpMiddleware.php';
require_once $projectRoot . '/Application/api/Middleware/HttpRequest.php';
require_once $projectRoot . '/Infrastructure/SessionStore/InMemorySessionStore.php';
require_once $projectRoot . '/src/Domain/Graph/GraphLoaderInterface.php';
require_once $projectRoot . '/tests/Fixtures/Benchmarks/GraphFixtures.php';

use ExecKernel\Application\Api\Middleware\ExecKernelHttpMiddleware;
use ExecKernel\Application\Api\Middleware\HttpRequest;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\Tests\Fixtures\Benchmarks\GraphFixtures;

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$query = $_GET ?? [];

$rawBody = file_get_contents('php://input') ?: '';
$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    $payload = [];
}

$engine = (new ExecKernelFactory())->build();
$sessionStore = new InMemorySessionStore();
$loader = new class implements GraphLoaderInterface {
    public function load(string|int $graphCode): \ExecKernel\Domain\Graph\Graph
    {
        return GraphFixtures::smallGraph();
    }
};

$middleware = new ExecKernelHttpMiddleware($engine, $loader, $sessionStore);
$request = new HttpRequest($method, $path, $payload, $query);
$response = $middleware->handle($request);

foreach($response->getHeaders() as $name=>$value) header($name.': '.$value);
http_response_code($response->getStatus());
echo $response->toJson();
