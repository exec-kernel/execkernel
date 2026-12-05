<?php
declare(strict_types=1);

namespace Showcase\CustomRules;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Factory\AppFactory;
use Throwable;

final class Http
{
    private const COOKIE = 'ek_custom_rules_v';
    private static function json(Response $res, array $data, int $status = 200): Response
    {
        $res->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        return $res->withStatus($status)->withHeader('Content-Type','application/json')->withHeader('Cache-Control','no-store');
    }
    private static function token(Request $req): ?string
    {
        $token = $req->getCookieParams()[self::COOKIE] ?? null;
        return is_string($token) ? $token : null;
    }
    private static function fields(array $data, array $required, array $optional = []): array
    {
        if (array_diff($required,array_keys($data)) || array_diff(array_keys($data),array_merge($required,$optional))) throw new Problem(400,'invalid_fields');
        return $data;
    }
    private static function lang(mixed $lang): string
    {
        if (!in_array($lang,['en','es'],true)) throw new Problem(400,'invalid_language');
        return $lang;
    }
    private static function identity(mixed $v,int $length): string
    {
        if (!is_string($v) || strlen($v) !== $length || !preg_match('/^[a-f0-9]+$/D',$v)) throw new Problem(400,'invalid_identifier');
        return $v;
    }
    private static function mutation(Request $req,bool $secure,array $fields): array
    {
        self::fields($req->getQueryParams(),[]);
        $host = $req->getServerParams()['SHOWCASE_REQUEST_HOST'] ?? null;
        if (!is_string($host) || $host === '' || $req->getHeaderLine('Origin') !== ($secure?'https://':'http://').$host) throw new Problem(403,'origin_required');
        if (strtolower(trim(explode(';',$req->getHeaderLine('Content-Type'))[0])) !== 'application/json') throw new Problem(415,'json_required');
        $raw = (string)$req->getBody();
        if (strlen($raw) > 4096) throw new Problem(413,'body_too_large');
        try { $v = json_decode($raw,false,8,JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new Problem(400,'invalid_json'); }
        if (!$v instanceof \stdClass) throw new Problem(400,'invalid_body');
        return self::fields(get_object_vars($v),$fields);
    }
    public static function run(CustomRulesService $service): void
    {
        $secure = getenv('SHOWCASE_SECURE_COOKIES') === '1';
        $app = AppFactory::create();
        $app->setBasePath('/custom-rules/api');
        $app->get('/healthz',static function(Request $req,Response $res) use ($service) {
            self::fields($req->getQueryParams(),[]);
            $service->health();
            return self::json($res,['status'=>'ok','app'=>'custom-rules','mode'=>'local']);
        });
        $app->get('/definition',static function(Request $req,Response $res) use ($service) {
            self::fields($req->getQueryParams(),[]);
            return self::json($res,$service->definition());
        });
        $app->get('/source',static function(Request $req,Response $res) use ($service) {
            self::fields($req->getQueryParams(),[]);
            return self::json($res,$service->source());
        });
        $app->get('/workspace',static function(Request $req,Response $res) use ($service,$secure) {
            self::fields($req->getQueryParams(),[]);
            $r = $service->workspace(self::token($req));
            $res = self::json($res,['app'=>'custom-rules']+$r['workspace']);
            return !$r['created'] ? $res : $res->withAddedHeader('Set-Cookie',self::COOKIE.'='.$r['token'].'; Path=/custom-rules/; Max-Age='.max(0,$r['workspace']['expiresAt']-time()).'; HttpOnly; SameSite=Strict'.($secure?'; Secure':''));
        });
        $app->get('/run',static function(Request $req,Response $res) use ($service) {
            $q = self::fields($req->getQueryParams(),[],['lang']);
            return self::json($res,['run'=>$service->read(self::token($req),self::lang($q['lang']??'en'))]);
        });
        $app->post('/run/start',static function(Request $req,Response $res) use ($service,$secure) {
            $d = self::mutation($req,$secure,['workspaceId','lang']);
            return self::json($res,['run'=>$service->start(self::token($req),self::identity($d['workspaceId'],32),self::lang($d['lang']))]);
        });
        $app->post('/run/preview',static function(Request $req,Response $res) use ($service,$secure) {
            $d=self::mutation($req,$secure,['workspaceId','runId','revision','lang','candidate']);
            if (!$d['candidate'] instanceof \stdClass) throw new Problem(400,'invalid_candidate');
            return self::json($res,['preview'=>$service->preview(self::token($req),self::identity($d['workspaceId'],32),
                self::identity($d['runId'],32),self::identity($d['revision'],64),self::lang($d['lang']),get_object_vars($d['candidate']))]);
        });
        $app->post('/run/trial',static function(Request $req,Response $res) use ($service,$secure) {
            $d=self::mutation($req,$secure,['workspaceId','runId','revision','lang','candidate']);
            if (!$d['candidate'] instanceof \stdClass) throw new Problem(400,'invalid_candidate');
            return self::json($res,['trial'=>$service->trial(self::token($req),self::identity($d['workspaceId'],32),
                self::identity($d['runId'],32),self::identity($d['revision'],64),self::lang($d['lang']),get_object_vars($d['candidate']))]);
        });
        foreach (['choose','reset'] as $action) {
            $app->post('/run/'.$action,static function(Request $req,Response $res) use ($service,$secure,$action) {
                $fields = ['workspaceId','runId','revision','lang'];
                if ($action === 'choose') $fields = [...$fields,'edgeId','candidate'];
                $d = self::mutation($req,$secure,$fields);
                $args = [self::token($req),self::identity($d['workspaceId'],32),self::identity($d['runId'],32),self::identity($d['revision'],64)];
                $lang = self::lang($d['lang']);
                if ($action === 'choose') {
                    if (!is_int($d['edgeId'])) throw new Problem(400,'invalid_integer');
                    if (!$d['candidate'] instanceof \stdClass) throw new Problem(400,'invalid_candidate');
                    $run = $service->choose(...[...$args,$d['edgeId'],$lang,get_object_vars($d['candidate'])]);
                } else $run = $service->reset(...[...$args,$lang]);
                return self::json($res,['run'=>$run]);
            });
        }
        $app->addRoutingMiddleware();
        $errors = $app->addErrorMiddleware(false,false,false);
        $errors->setDefaultErrorHandler(static function(Request $req,Throwable $e) use ($app) {
            $status = 503; $body = ['error'=>'run_reconciliation_required'];
            if ($e instanceof Problem) {
                $status = $e->status; $body = ['error'=>$e->error];
                if ($e->ekCode !== null) $body['ekCode'] = $e->ekCode;
            } elseif ($e instanceof \Slim\Exception\HttpNotFoundException) { $status=404; $body=['error'=>'not_found']; }
            elseif ($e instanceof \Slim\Exception\HttpMethodNotAllowedException) { $status=405; $body=['error'=>'method_not_allowed']; }
            return self::json($app->getResponseFactory()->createResponse(),$body,$status);
        });
        $app->run();
    }
}
