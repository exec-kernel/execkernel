import type {FastifyInstance,FastifyRequest,FastifyReply} from 'fastify';
import cookiePlugin from '@fastify/cookie';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {ExecKernelClient,ExecKernelError} from '@execkernel/sdk';
import {CaseService,Problem,type Scenario,type Lang,type EngineFactory} from './case-service';

const prefix='/support/api',cookie='ek_technical_support_v';
const fail=(code:string):never=>{throw new Problem(400,code);};
function fields(value:unknown,required:string[],optional:string[]=[]):Record<string,unknown>{
 if(value===null||typeof value!=='object'||Array.isArray(value))return fail('invalid_body');
 const v=value as Record<string,unknown>;
 if(required.some(k=>!Object.hasOwn(v,k))||Object.keys(v).some(k=>![...required,...optional].includes(k)))return fail('invalid_fields');
 return v;
}
function lang(v:unknown):Lang{return v==='en'||v==='es'?v:fail('invalid_language');}
function text(v:unknown,re:RegExp):string{return typeof v==='string'&&re.test(v)?v:fail('invalid_identifier');}
function queryLang(req:FastifyRequest):Lang{
 const q=fields(req.query??{},[],['lang']);return lang(q.lang??'en');
}
function body(req:FastifyRequest,required:string[],optional:string[]=[]){
 if(req.headers['content-type']?.split(';')[0]?.trim().toLowerCase()!=='application/json')throw new Problem(415,'json_required');
 return fields(req.body,required,optional);
}
function fixtureData():Scenario[]{
 const file=JSON.parse(readFileSync('/app/technical-support/fixtures/scenarios.v1.json','utf8'));
 const rows:Scenario[]=file.scenarios;
 if(!Array.isArray(rows)||rows.length!==7||new Set(rows.map(r=>r.id)).size!==7)throw new Error('Invalid scenarios');
 for(const r of rows){
  if(!/^[a-z-]+$/.test(r.id)||!r.name.en||!r.name.es||!r.description.en||!r.description.es)throw new Error('Invalid scenario');
  const f=r.facts;
  if(!['device','network'].includes(String(f.scope))||Object.keys(f).length!==6||
   ['wifi_connected','operator_incident','router_online','dns_ok','connection_restored'].some(k=>typeof f[k]!=='boolean'))throw new Error('Invalid fixture facts');
 }
 return rows;
}
export async function register(app:FastifyInstance):Promise<void>{
 const db=new DatabaseSync('/var/lib/showcase/technical-support/workspace.sqlite');
 const secret=readFileSync('/run/showcase/api-token','utf8').trim();
 if(!/^[a-f0-9]{64}$/.test(secret))throw new Error('Service credential unavailable');
 const bounded:typeof fetch=(input,init)=>fetch(input,{...init,signal:AbortSignal.timeout(4000)});
 const engine:EngineFactory=l=>new ExecKernelClient({baseUrl:'http://showcase-engine-http:8081',flowId:'technical-support',apiKey:secret,lang:l,fetchImpl:bounded});
 const service=new CaseService(db,fixtureData(),engine);
 const secure=process.env.SHOWCASE_SECURE_COOKIES==='1';
 await app.register(cookiePlugin);
 app.addHook('onClose',async()=>{db.close();});
 app.addHook('onSend',async(_req,reply,payload)=>{reply.header('Cache-Control','no-store');return payload;});
 app.addHook('preHandler',async req=>{
  if(req.method==='POST'&&(!req.headers.host||req.headers.origin!==(secure?'https://':'http://')+req.headers.host))throw new Problem(403,'origin_required');
 });
 app.setErrorHandler((err,_req,reply)=>{
  if(err instanceof Problem){void reply.code(err.status).send({error:err.code,...(err.ekCode?{ekCode:err.ekCode}:{})});return;}
  if(err instanceof ExecKernelError){void reply.code(503).send({error:'case_reconciliation_required',ekCode:err.ekCode});return;}
  const status=err!==null&&typeof err==='object'&&'statusCode' in err?err.statusCode:undefined;
  const code=typeof status==='number'&&status>=400&&status<500?status:503;
  void reply.code(code).send({error:code===503?'workspace_unavailable':'invalid_request'});
 });
 const token=(req:FastifyRequest)=>req.cookies[cookie];
 const opened=(reply:FastifyReply,r:Awaited<ReturnType<CaseService['workspace']>>)=>{
  if(r.created)reply.setCookie(cookie,r.token,{path:'/support/',httpOnly:true,sameSite:'strict',secure,maxAge:Math.max(0,r.workspace.expiresAt-Math.floor(Date.now()/1000))});
  return {app:'technical-support',...r.workspace};
 };
 app.get(prefix+'/healthz',async()=>{service.health();await engine('en').inspect();return {status:'ok',app:'technical-support',mode:'remote'};});
 app.get(prefix+'/workspace',(req,reply)=>service.run(async()=>opened(reply,await service.workspace(token(req)))));
 app.post(prefix+'/workspace/reset',(req,reply)=>{
  const d=req.body===undefined?{}:body(req,[],['acknowledgeUnknown']);
  if(d.acknowledgeUnknown!==undefined&&typeof d.acknowledgeUnknown!=='boolean')fail('invalid_fields');
  return service.run(async()=>opened(reply,await service.reset(token(req),d.acknowledgeUnknown===true)));
 });
 app.get(prefix+'/scenarios',()=>service.catalog());
 app.get(prefix+'/case',req=>service.run(()=>service.read(token(req),queryLang(req))));
 app.get(prefix+'/inspection',req=>service.run(()=>service.inspect(token(req),queryLang(req))));
 app.post(prefix+'/case',(req,reply)=>{
  const d=body(req,['scenarioId','lang']);const id=text(d.scenarioId,/^[a-z-]{1,40}$/),l=lang(d.lang);
  return service.run(async()=>{const result=await service.start(token(req),id,l);reply.code(201);return result;});
 });
 app.post(prefix+'/case/next',req=>{
  const d=body(req,['caseId','revision','edgeId','lang']);const id=text(d.caseId,/^[a-f0-9]{32}$/),rev=text(d.revision,/^[a-f0-9]{64}$/),l=lang(d.lang);
  if(typeof d.edgeId!=='number'||!Number.isSafeInteger(d.edgeId)||d.edgeId<1)throw new Problem(400,'invalid_edge');
  const edge=d.edgeId;
  return service.run(()=>service.next(token(req),id,rev,edge,l));
 });
}
