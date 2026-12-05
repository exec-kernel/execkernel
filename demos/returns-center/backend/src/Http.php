<?php
declare(strict_types=1);

namespace Showcase\Returns;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Factory\AppFactory;
use ExecKernel\Exceptions\ExecKernelException;
use Throwable;

final class Http
{
    private const COOKIE='ek_returns_center_v';

    private static function json(Response $response,array $body,int $status=200):Response
    {
        $response->getBody()->write(json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        return $response->withStatus($status)->withHeader('Content-Type','application/json')->withHeader('Cache-Control','no-store');
    }
    private static function token(Request $request):?string
    {
        $value=$request->getCookieParams()[self::COOKIE]??null;
        return is_string($value)?$value:null;
    }
    private static function origin(Request $request,bool $secure):void
    {
        $host=$request->getServerParams()['SHOWCASE_REQUEST_HOST']??null;
        if(!is_string($host)||$host===''||$request->getHeaderLine('Origin')!==($secure?'https://':'http://').$host){
            throw new Problem(403,'origin_required');
        }
    }
    private static function body(Request $req,array $required,array $optional=[]):array
    {
        if(strtolower(trim(explode(';',$req->getHeaderLine('Content-Type'))[0]))!=='application/json')throw new Problem(415,'json_required');
        $raw=(string)$req->getBody();
        if(strlen($raw)>8192)throw new Problem(413,'body_too_large');
        try{$data=json_decode($raw,false,8,JSON_THROW_ON_ERROR);}
        catch(\JsonException){throw new Problem(400,'invalid_json');}
        if(!($data instanceof \stdClass))throw new Problem(400,'invalid_body');
        $fields=get_object_vars($data);
        if(array_diff($required,array_keys($fields))||array_diff(array_keys($fields),array_merge($required,$optional)))throw new Problem(400,'invalid_fields');
        return $fields;
    }
    private static function queryLang(Request $req):string
    {
        $query=$req->getQueryParams();
        if(array_diff(array_keys($query),['lang']))throw new Problem(400,'invalid_query');
        return self::lang($query['lang']??'en');
    }
    private static function lang(mixed $v):string
    {
        if(!in_array($v,['en','es'],true))throw new Problem(400,'invalid_language');
        return $v;
    }
    private static function reason(mixed $v):string
    {
        if(!in_array($v,['changed_mind','defective'],true))throw new Problem(400,'invalid_reason');
        return $v;
    }
    private static function identifier(mixed $v,string $pattern):string
    {
        if(!is_string($v)||preg_match($pattern,$v)!==1)throw new Problem(400,'invalid_identifier');
        return $v;
    }
    private static function handle(mixed $v):string{return self::identifier($v,'/^[a-f0-9]{32}$/D');}
    private static function revision(mixed $v):string{return self::identifier($v,'/^[a-f0-9]{64}$/D');}
    private static function workspaceResponse(Response $res,array $opened,bool $secure):Response
    {
        $res=self::json($res,['app'=>'returns-center']+$opened['workspace']);
        if(!$opened['created'])return $res;
        return $res->withAddedHeader('Set-Cookie',self::COOKIE.'='.$opened['token'].'; Path=/returns/; Max-Age='.max(0,$opened['workspace']['expiresAt']-time()).'; HttpOnly; SameSite=Strict'.($secure?'; Secure':''));
    }
    public static function run(CaseService $service):void
    {
        $secure=getenv('SHOWCASE_SECURE_COOKIES')==='1';
        $app=AppFactory::create();$app->setBasePath('/returns/api');
        $app->get('/healthz',static function(Request $req,Response $res)use($service):Response{
            $service->health();return self::json($res,['status'=>'ok','app'=>'returns-center','mode'=>'local']);
        });
        $app->get('/workspace',static fn(Request $req,Response $res)=>$service->withLock(
            static fn(CaseService $s)=>self::workspaceResponse($res,$s->workspace(self::token($req)),$secure)));
        $app->post('/workspace/reset',static function(Request $req,Response $res)use($service,$secure):Response{
            self::origin($req,$secure);
            // Reset has no business inputs. Accept empty body for existing shared infrastructure clients.
            if((string)$req->getBody()!=='')self::body($req,[]);
            return $service->withLock(static fn(CaseService $s)=>self::workspaceResponse($res,$s->reset(self::token($req)),$secure));
        });
        $app->get('/orders',static fn(Request $req,Response $res)=>self::json($res,$service->orders()));
        $app->get('/case',static function(Request $req,Response $res)use($service):Response{
            $lang=self::queryLang($req);
            return $service->withLock(static fn(CaseService $s)=>self::json($res,['case'=>$s->get(self::token($req),$lang)]));
        });
        $app->get('/inspection',static function(Request $req,Response $res)use($service):Response{
            $lang=self::queryLang($req);
            return $service->withLock(static fn(CaseService $s)=>self::json($res,$s->inspect(self::token($req),$lang)));
        });
        $app->post('/case',static function(Request $req,Response $res)use($service,$secure):Response{
            self::origin($req,$secure);$d=self::body($req,['orderId','itemId','lang']);
            $order=self::identifier($d['orderId'],'/^RC-[0-9]{4}$/D');
            $item=self::identifier($d['itemId'],'/^[0-9]{4}-[A-Z]$/D');$lang=self::lang($d['lang']);
            return $service->withLock(static fn(CaseService $s)=>self::json($res,['case'=>$s->start(self::token($req),$order,$item,$lang)],201));
        });
        $app->post('/case/preview',static function(Request $req,Response $res)use($service,$secure):Response{
            self::origin($req,$secure);$d=self::body($req,['caseId','revision','reason','lang']);
            $id=self::handle($d['caseId']);$revision=self::revision($d['revision']);$reason=self::reason($d['reason']);$lang=self::lang($d['lang']);
            return $service->withLock(static fn(CaseService $s)=>self::json($res,$s->preview(self::token($req),$id,$revision,$reason,$lang)));
        });
        $app->post('/case/next',static function(Request $req,Response $res)use($service,$secure):Response{
            self::origin($req,$secure);$d=self::body($req,['caseId','revision','edgeId','lang'],['reason']);
            $id=self::handle($d['caseId']);$revision=self::revision($d['revision']);$lang=self::lang($d['lang']);
            if(!is_int($d['edgeId'])||$d['edgeId']<1)throw new Problem(400,'invalid_edge');
            $reason=array_key_exists('reason',$d)?self::reason($d['reason']):null;
            return $service->withLock(static fn(CaseService $s)=>self::json($res,['case'=>$s->next(self::token($req),$id,$revision,$d['edgeId'],$reason,$lang)]));
        });
        $app->addRoutingMiddleware();
        $errors=$app->addErrorMiddleware(false,false,false);
        $errors->setDefaultErrorHandler(static function(Request $req,Throwable $error)use($app):Response{
            $status=503;$body=['error'=>'workspace_unavailable'];
            if($error instanceof Problem){
                $status=$error->status;$body=['error'=>$error->error];
                if($error->ekCode!==null)$body['ekCode']=$error->ekCode;
            }elseif($error instanceof ExecKernelException){
                $body=['error'=>'case_reconciliation_required','ekCode'=>$error->code()];
            }elseif($error instanceof \Slim\Exception\HttpNotFoundException){
                $status=404;$body=['error'=>'not_found'];
            }elseif($error instanceof \Slim\Exception\HttpMethodNotAllowedException){
                $status=405;$body=['error'=>'method_not_allowed'];
            }
            // No internal exception details, raw session IDs or tokens are serialized.
            return self::json($app->getResponseFactory()->createResponse(),$body,$status);
        });
        $app->run();
    }
}
