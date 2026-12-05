<?php
declare(strict_types=1);

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Factory\AppFactory;
use Showcase\Infrastructure\VisitorStore;

require_once __DIR__.'/VisitorStore.php';
require_once __DIR__.'/InspectionPreview.php';

function runShowcase(string $id, string $prefix): void
{
    umask(0077);
    $store = new VisitorStore(new PDO('sqlite:/var/lib/showcase/'.$id.'/workspace.sqlite'));
    $secure = getenv('SHOWCASE_SECURE_COOKIES') === '1';
    $cookie = 'ek_' . str_replace('-', '_', $id) . '_v';
    $path = $prefix.'/';
    $app = AppFactory::create();
    $app->setBasePath($prefix.'/api');
    $json = static function (Response $response, array $body, int $status=200): Response {
        $response->getBody()->write(json_encode($body, JSON_THROW_ON_ERROR));
        return $response->withStatus($status)->withHeader('Content-Type','application/json')->withHeader('Cache-Control','no-store');
    };
    $workspace = static function (Request $request, Response $response, bool $reset) use ($store,$secure,$cookie,$path,$id,$json): Response {
        $cookies = $request->getCookieParams();
        $token = is_string($cookies[$cookie] ?? null) ? $cookies[$cookie] : null;
        if ($reset) {
            // Trusted FastCGI parameter from the gateway preserves the browser-facing port.
            $host = $request->getServerParams()['SHOWCASE_REQUEST_HOST'] ?? null;
            $expected = is_string($host) && $host !== '' ? ($secure?'https://':'http://').$host : null;
            if ($expected === null || $request->getHeaderLine('Origin') !== $expected) return $json($response,['error'=>'origin_required'],403);
        }
        $result = $reset ? $store->reset($token) : $store->open($token);
        $response = $json($response, ['app'=>$id] + $result['workspace']);
        if ($result['created']) {
            $maxAge = max(0,$result['workspace']['expiresAt']-time());
            $response = $response->withAddedHeader('Set-Cookie', $cookie.'='.$result['token'].'; Path='.$path.'; Max-Age='.$maxAge.'; HttpOnly; SameSite=Strict'.($secure?'; Secure':''));
        }
        return $response;
    };
    $app->get('/healthz', static function (Request $request, Response $response) use ($store,$id,$json): Response {
        $store->health();
        if (!class_exists(\ExecKernel\Client\ExecKernelLocalClient::class)) throw new RuntimeException('SDK unavailable');
        return $json($response,['status'=>'ok','app'=>$id,'mode'=>'local']);
    });
    $app->get('/inspection',static function(Request $req,Response $res) use ($json):Response {
        $query=$req->getQueryParams();
        $lang=($query['lang']??'en')==='es'?'es':'en';
        $terminal=($query['sample']??'root')==='terminal';
        return $json($res,\Showcase\Infrastructure\InspectionPreview::read($lang,$terminal));
    });
    $app->get('/workspace',static fn(Request $req,Response $res)=>$workspace($req,$res,false));
    $app->post('/workspace/reset',static fn(Request $req,Response $res)=>$workspace($req,$res,true));
    $app->addRoutingMiddleware();
    $errors = $app->addErrorMiddleware(false,false,false);
    $errors->setDefaultErrorHandler(static function (Request $request, Throwable $error) use ($app,$json): Response {
        $status = $error instanceof \Slim\Exception\HttpNotFoundException ? 404 : ($error instanceof \Slim\Exception\HttpMethodNotAllowedException ? 405 : 503);
        return $json($app->getResponseFactory()->createResponse(),['error'=>$status === 503 ? 'workspace_unavailable' : 'not_found'], $status);
    });
    $app->run();
}
