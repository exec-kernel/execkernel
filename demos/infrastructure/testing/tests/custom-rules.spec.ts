import {test,expect,type APIRequestContext} from '@playwright/test';
import {readFileSync} from 'node:fs';
import {resolve} from 'node:path';
const p='/custom-rules/api/';
const pace=()=>new Promise<void>(r=>setTimeout(r,75));
async function get(c:APIRequestContext,path:string,status=200){
 await pace();const r=await c.get(p+path);expect(r.status(),path+' '+await r.text()).toBe(status);return r.json();
}
async function post(c:APIRequestContext,path:string,data:object,h:Record<string,string>,status=200){
 await pace();const r=await c.post(p+path,{data,headers:h});expect(r.status(),path+' '+JSON.stringify(data)+' '+await r.text()).toBe(status);expect(r.headers()['cache-control']).toBe('no-store');return r.json();
}
const id=(r:any,lang='en')=>({workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,lang});
const ctx=(quantity=1)=>({quantity});
const safe=(r:any)=>expect(JSON.stringify(r)).not.toMatch(/sessionId|session_id|engine_id|owner_hash|token_hash|api-token|\/app\//);
const rawText=readFileSync(resolve('../../custom-rules/graphs/custom-rules.v1.json'),'utf8');
const handler=readFileSync(resolve('../../custom-rules/backend/src/full_boxes.rule'),'utf8');
const registration=readFileSync(resolve('../../custom-rules/backend/src/RuleRegistration.php'),'utf8');
const raw=JSON.parse(rawText);
function identity(p:any,r:any,quantity:number,lang:string,provenance:string){
 expect(p).toMatchObject({...id(r,lang),graphCode:r.graphCode,graphRevision:r.graphRevision,definitionChecksum:r.definitionChecksum,extensionChecksum:r.extensionChecksum,nodeId:r.state.nodeId,history:r.state.history,provenance,confirmedContext:r.state.context,candidateContext:ctx(quantity)});safe(p);
}
function verifyPreview(p:any,r:any,q:number,lang:string){
 identity(p,r,q,lang,'candidate-preview');
 const statuses=['available',q>=6?'available':'blocked',q>=6?'pending':'blocked'];
 expect(p.edges.map((e:any)=>e.id)).toEqual([101,102,103]);expect(p.edges.map((e:any)=>e.availability)).toEqual(statuses);
 expect(p.observations.map((e:any)=>e.edgeId)).toEqual([101,102,103]);expect(p.observations.map((e:any)=>e.availability)).toEqual(statuses);
 expect(p.observations.map((e:any)=>e.conditions.map((c:any)=>c.result))).toEqual([[],[q>=6?'pass':'fail'],q>=6?['pass','pending']:['fail']]);
 for(const [i,o] of p.observations.entries()){
  expect(o.allowed).toBe(statuses[i]==='available'?true:statuses[i]==='blocked'?false:null);
  expect(p.edges[i].enabled).toBe(statuses[i]!=='blocked');
  expect(p.edges[i].labels[0].text).toBe(raw.labels.find((l:any)=>l.edge_id===o.edgeId&&l.lang===lang).text);
  if(statuses[i]==='blocked'){
   const context={key:'quantity',operator:'>=',value:6,actual:q,has_key:true};
   expect(o.blocked).toEqual({type:'condition',rule:'context_value',reason:'context_value_failed',ek_code:'EK-RULE-003',context});
   expect(o.pendingReason).toBeNull();
  }else{
   expect(o.blocked).toBeNull();expect(o.pendingReason).toBe(statuses[i]==='pending'?'evaluation_deferred':null);
  }
 }
}
function verifyTrial(p:any,r:any,q:number,lang:string){
 identity(p,r,q,lang,'isolated-trial-navigation');expect(p.edgeId).toBe(103);
 if(q>=6&&q%6===0){
  expect(p.outcome).toBe('accepted');expect(p.rejection).toBeNull();
  expect(p.observed).toEqual({nodeId:92,context:ctx(q),history:{nodes:[10,92],edges:[103],overflow_policy:'preserve'}});
 }else{
  expect(p.outcome).toBe('rejected');expect(p.observed).toBeNull();
  expect(p.rejection).toEqual({ekCode:'EK-SEC-NAV-002',rule:q<6?'context_value':'custom_rule',reason:q<6?'context_value_failed':'custom_rule_failed',blockedEkCode:'EK-RULE-003',details:q<6?{key:'quantity',operator:'>=',value:6,actual:q,has_key:true}:{handler:'full_boxes',args:{box_size:6}}});
 }
}
test('A01 fixed handler registration, declarations and exact source boundary',async({request})=>{
 expect(await get(request,'healthz')).toEqual({status:'ok',app:'custom-rules',mode:'local'});
 const d=await get(request,'definition');safe(d);
 expect(d.graphCode).toBe('custom-rules');expect(d.rootNodeId).toBe(10);expect(d.initialContext).toEqual(ctx());
 expect(d.nodes).toEqual([10,90,91,92].map(id=>({id,isTerminal:id!==10})));
 expect(d.edges).toEqual([90,91,92].map((toNode,i)=>({id:101+i,fromNode:10,toNode})));
 expect(d.conditions).toEqual(raw.conditions.map(({edge_id,...c}:any)=>({edgeId:edge_id,...c})));
 expect(d.extension).toEqual({rule:'custom_rule',handler:'full_boxes',args:{box_size:6},driver:'FiberTimeoutDriver',execution:'trusted-fixed-handler'});
 const s=await get(request,'source');for(const k of ['graphCode','graphRevision','checksum','extensionChecksum'])expect(s[k]).toBe(d[k]);
 expect(s.json).toBe(rawText);expect(s.handler).toBe(handler);expect(s.registration).toBe(registration);expect(s.dsl).toContain('custom_rule');expect(s.dsl).toContain('full_boxes');expect(s.dsl).toContain('box_size');
 for(const q of ['?path=/etc/passwd','?graph=context-conditions','?handler=other','?debug=1'])await get(request,'source'+q,400);
 expect((await request.post(p+'source',{data:{path:'x'}})).status()).toBe(405);
});
test('A01 actual deferred preview, isolated trial and independent navigation commit for three paths',async({request,baseURL})=>{
 const h={Origin:new URL(baseURL!).origin};
 const wres=await request.get(p+'workspace'),cookie=wres.headers()['set-cookie'];
 expect(cookie).toMatch(/^ek_custom_rules_v=/);expect(cookie).toContain('Path=/custom-rules/');expect(cookie).toContain('HttpOnly');expect(cookie).toContain('SameSite=Strict');
 const w=await wres.json();
 let r=(await post(request,'run/start',{workspaceId:w.workspaceId,lang:'en'},h)).run;
 expect(r.state.context).toEqual(ctx());
 for(const q of [1,5,6,10,12,23,24]){
  for(const lang of ['en','es']){
   verifyPreview((await post(request,'run/preview',{...id(r,lang),candidate:ctx(q)},h)).preview,r,q,lang);
   verifyTrial((await post(request,'run/trial',{...id(r,lang),candidate:ctx(q)},h)).trial,r,q,lang);
  }
  expect((await get(request,'run')).run).toEqual(r);
 }
 // Trial is an observation only. Changing the candidate cannot bypass re-evaluation.
 const t=(await post(request,'run/trial',{...id(r),candidate:ctx(12)},h)).trial;expect(t.outcome).toBe('accepted');
 expect(await post(request,'run/choose',{...id(r),edgeId:103,candidate:ctx(13)},h,422)).toEqual({error:'transition_rejected',ekCode:'EK-SEC-NAV-002'});
 expect((await get(request,'run')).run).toEqual(r);
 for(const [edgeId,q] of [[101,3],[102,10],[103,12]]){
  const before=r;
  r=(await post(request,'run/choose',{...id(r,'es'),edgeId,candidate:ctx(q)},h)).run;
  expect(r.runId).toBe(before.runId);expect(r.revision).not.toBe(before.revision);
  expect(r.state).toMatchObject({nodeId:edgeId-11,isTerminal:true,history:{nodes:[10,edgeId-11],edges:[edgeId],overflow_policy:'preserve'},context:ctx(q)});
  expect(r.payload.edges).toEqual([]);expect(r.payload.outputs).toEqual([]);safe(r);
  const en=(await get(request,'run?lang=en')).run;expect(en.state).toEqual(r.state);expect(en.revision).toBe(r.revision);
  await post(request,'run/trial',{...id(before),candidate:ctx(q)},h,409);
  expect(await post(request,'run/trial',{...id(r),candidate:ctx(q)},h,409)).toEqual({error:'run_terminal'});
  const old=r;r=(await post(request,'run/reset',id(r),h)).run;
  expect(r.runId).not.toBe(old.runId);expect(r.workspaceId).toBe(old.workspaceId);expect(r.state.context).toEqual(ctx());
  await post(request,'run/trial',{...id(old),candidate:ctx(q)},h,404);
 }
});
test('A01 HTTP limits, no visitor rule inputs, origin and ownership, concurrent commits and B01–B04 isolation',async({request,playwright,baseURL})=>{
 const h={Origin:new URL(baseURL!).origin},outside=await playwright.request.newContext({baseURL});
 try{
  await get(request,'run',409);
  const w=await get(request,'workspace'),wo=await get(outside,'workspace');
  const r=(await post(request,'run/start',{workspaceId:w.workspaceId,lang:'en'},h)).run;
  const other=(await post(outside,'run/start',{workspaceId:wo.workspaceId,lang:'en'},h)).run;
  const neighbors:any[]=[];
  for(const prefix of ['/graph-basics/api/','/labels-metadata/api/','/terminal-outputs/api/','/context-conditions/api/']){
   const ws=(await (await request.get(prefix+'workspace')).json());
   const run=(await (await request.post(prefix+'run/start',{data:{workspaceId:ws.workspaceId,lang:'en'},headers:h})).json()).run;
   expect(run.workspaceId).not.toBe(w.workspaceId);neighbors.push({prefix,run});
  }
  for(const candidate of [null,[],{},ctx(0),ctx(25),{quantity:6.1},{quantity:'6'},{quantity:true},{quantity:6,box_size:3},{quantity:6,handler:'other'}]){
   for(const action of ['preview','trial','choose'])await post(request,'run/'+action,{...id(r),candidate,...(action==='choose'?{edgeId:101}:{})},h,400);
  }
  for(const extra of [{debug:true},{handler:'other'},{args:{box_size:3}},{edgeId:102},{code:'return true;'}])await post(request,'run/trial',{...id(r),candidate:ctx(12),...extra},h,400);
  await post(request,'run/trial',{...id(r),candidate:ctx(12)}, {},403);
  await post(outside,'run/trial',{...id(r),workspaceId:wo.workspaceId,candidate:ctx(12)},h,404);
  await post(outside,'run/trial',{...id(r),candidate:ctx(12)},h,409);
  await post(request,'run/trial',{...id(r),revision:'0'.repeat(64),candidate:ctx(12)},h,409);
  expect((await get(request,'run')).run).toEqual(r);
  const choices=[{edgeId:102,candidate:ctx(10)},{edgeId:103,candidate:ctx(12)}];
  const responses=await Promise.all(choices.map(c=>request.post(p+'run/choose',{data:{...id(r),...c},headers:h})));
  expect(responses.map(x=>x.status()).sort()).toEqual([200,409]);
  const index=responses.findIndex(x=>x.status()===200),winner=(await responses[index].json()).run;
  expect(winner.state.context).toEqual(choices[index].candidate);expect(winner.state.history.edges).toEqual([choices[index].edgeId]);
  expect((await get(request,'run')).run).toEqual(winner);
  const reset=(await post(request,'run/reset',id(winner),h)).run;
  expect((await get(outside,'run')).run).toEqual(other);
  for(const {prefix,run} of neighbors){
   expect((await (await request.get(prefix+'run')).json()).run).toEqual(run);
   expect((await request.post(prefix+'run/reset',{data:id(run),headers:h})).ok()).toBe(true);
   expect((await get(request,'run')).run).toEqual(reset);
  }
 }finally{await outside.dispose();}
});
