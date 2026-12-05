import type {FastifyInstance,FastifyRequest,FastifyReply} from 'fastify';
import cookiePlugin from '@fastify/cookie';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {ExecKernelClient,ExecKernelError} from '@execkernel/sdk';
import {BookingService,Problem,type Lang,type EngineFactory} from './case-service';
import {parseAgenda} from './agenda';

const prefix='/booking/api',cookie='ek_booking_assistant_v';
const fail=(code:string):never=>{throw new Problem(400,code);};
function fields(value:unknown,required:string[],optional:string[]=[]):Record<string,unknown>{
 if(value===null||typeof value!=='object'||Array.isArray(value))return fail('invalid_body');
 const v=value as Record<string,unknown>;
 if(required.some(k=>!Object.hasOwn(v,k))||Object.keys(v).some(k=>![...required,...optional].includes(k)))return fail('invalid_fields');
 return v;
}
function lang(v:unknown):Lang{return v==='en'||v==='es'?v:fail('invalid_language');}
function text(v:unknown,re:RegExp):string{return typeof v==='string'&&re.test(v)?v:fail('invalid_identifier');}
function queryLang(req:FastifyRequest,preview=false):Lang{
 const q=fields(req.query??{},[],preview?['lang','sample']:['lang']);
 if(q.sample!==undefined&&q.sample!=='root')fail('invalid_fields');
 return lang(q.lang??'en');
}
function body(req:FastifyRequest,required:string[],optional:string[]=[]){
 if(req.headers['content-type']?.split(';')[0]?.trim().toLowerCase()!=='application/json')throw new Problem(415,'json_required');
 return fields(req.body,required,optional);
}
function fixtureData(){
 return parseAgenda(JSON.parse(readFileSync('/app/booking-assistant/fixtures/agenda.v1.json','utf8')));
}
export async function register(app:FastifyInstance):Promise<void>{
 const db=new DatabaseSync('/var/lib/showcase/booking-assistant/workspace.sqlite');
 const secret=readFileSync('/run/showcase/api-token','utf8').trim();
 if(!/^[a-f0-9]{64}$/.test(secret))throw new Error('Service credential unavailable');
 const bounded:typeof fetch=(input,init)=>fetch(input,{...init,signal:AbortSignal.timeout(2500)});
 const engine:EngineFactory=l=>new ExecKernelClient({baseUrl:'http://showcase-engine-http:8081',flowId:'booking-assistant',apiKey:secret,lang:l,fetchImpl:bounded});
 const service=new BookingService(db,fixtureData(),engine);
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
 const opened=(reply:FastifyReply,r:Awaited<ReturnType<BookingService['workspace']>>)=>{
  if(r.created)reply.setCookie(cookie,r.token,{path:'/booking/',httpOnly:true,sameSite:'strict',secure,maxAge:Math.max(0,r.workspace.expiresAt-Math.floor(Date.now()/1000))});
  return {app:'booking-assistant',...r.workspace};
 };
 app.get(prefix+'/healthz',async()=>{service.health();await engine('en').inspect();return {status:'ok',app:'booking-assistant',mode:'remote'};});
 app.get(prefix+'/workspace',(req,reply)=>service.run(async()=>opened(reply,await service.workspace(token(req)))));
 app.post(prefix+'/workspace/reset',(req,reply)=>{
  const d=req.body===undefined?{}:body(req,[],['acknowledgeUnknown']);
  if(d.acknowledgeUnknown!==undefined&&typeof d.acknowledgeUnknown!=='boolean')fail('invalid_fields');
  return service.run(async()=>opened(reply,await service.reset(token(req),d.acknowledgeUnknown===true)));
 });
 app.get(prefix+'/services',req=>{fields(req.query??{},[]);return service.catalog();});
 app.get(prefix+'/case',req=>service.run(()=>service.read(token(req),queryLang(req))));
 app.get(prefix+'/inspection',req=>service.run(()=>service.inspect(token(req),queryLang(req,true))));
 app.post(prefix+'/case',(req,reply)=>{
  const d=body(req,['serviceId','lang']);const id=text(d.serviceId,/^[a-z-]{1,40}$/),l=lang(d.lang);
  return service.run(async()=>{const result=await service.start(token(req),id,l);reply.code(201);return result;});
 });
 app.post(prefix+'/case/next',req=>{
  const d=body(req,['caseId','revision','edgeId','lang'],['slotId']);const id=text(d.caseId,/^[a-f0-9]{32}$/),rev=text(d.revision,/^[a-f0-9]{64}$/),l=lang(d.lang);
  if(typeof d.edgeId!=='number'||!Number.isSafeInteger(d.edgeId)||d.edgeId<1)throw new Problem(400,'invalid_edge');
  const edge=d.edgeId;const slotId=d.slotId===undefined?undefined:text(d.slotId,/^D[0-3]-[0-9]{4}$/);
  if(([101,301].includes(edge))!==(slotId!==undefined))fail('invalid_slot');
  return service.run(()=>service.next(token(req),id,rev,edge,l,slotId));
 });
}
