import {test,expect,type APIRequestContext} from '@playwright/test';
import {readFileSync} from 'node:fs';
import {resolve} from 'node:path';
const p='/context-conditions/api/';
const pace=()=>new Promise<void>(r=>setTimeout(r,75));
async function get(c:APIRequestContext,path:string,status=200){
 await pace();const r=await c.get(p+path);expect(r.status(),path+' '+await r.text()).toBe(status);return r.json();
}
async function post(c:APIRequestContext,path:string,data:object,h:Record<string,string>,status=200){
 await pace();const r=await c.post(p+path,{data,headers:h});expect(r.status(),path+' '+await r.text()).toBe(status);expect(r.headers()['cache-control']).toBe('no-store');return r.json();
}
const id=(r:any,lang='en')=>({workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,lang});
const ctx=(score=0,bonus=false)=>({score,bonus});
const safe=(r:any)=>expect(JSON.stringify(r)).not.toMatch(/sessionId|session_id|engine_id|owner_hash|token_hash|api-token|\/app\//);
const rawText=readFileSync(resolve('../../context-conditions/graphs/context-conditions.v1.json'),'utf8');
const raw=JSON.parse(rawText);
function verifyPreview(p:any,r:any,candidate:ReturnType<typeof ctx>,lang:string){
 expect(p).toMatchObject({...id(r,lang),graphCode:r.graphCode,graphRevision:r.graphRevision,definitionChecksum:r.definitionChecksum,nodeId:r.state.nodeId,history:r.state.history,provenance:'candidate-preview',confirmedContext:r.state.context,candidateContext:candidate});
 const {score,bonus}=candidate;
 const availability=['available',score>=10?'available':'blocked',score>=20&&bonus?'available':'blocked'];
 expect(p.edges.map((e:any)=>e.id)).toEqual([101,102,103]);expect(p.edges.map((e:any)=>e.availability)).toEqual(availability);
 expect(p.observations.map((e:any)=>e.edgeId)).toEqual([101,102,103]);expect(p.observations.map((e:any)=>e.availability)).toEqual(availability);
 expect(p.observations.map((e:any)=>e.conditions.map((c:any)=>c.result))).toEqual([[],[score>=10?'pass':'fail'],score<20?['fail']:['pass',bonus?'pass':'fail']]);
 for(const [i,o] of p.observations.entries()){
  expect(o.allowed).toBe(availability[i]==='available');
  expect(p.edges[i].enabled).toBe(o.allowed);
  expect(p.edges[i].labels[0].text).toBe(raw.labels.find((l:any)=>l.edge_id===o.edgeId&&l.lang===lang).text);
  if(o.allowed)expect(o.blocked).toBeNull();
  else{
   const key=i===2&&score>=20?'bonus':'score',operator=key==='bonus'?'==':'>=',value=key==='bonus'?true:i===1?10:20;
   const context={key,operator,value,actual:candidate[key],has_key:true};
   expect(o.blocked).toEqual({type:'condition',rule:'context_value',reason:'context_value_failed',ek_code:'EK-RULE-003',context});
   expect(o.conditions.at(-1)).toEqual({rule:'context_value',result:'fail',reason:'context_value_failed',ek_code:'EK-RULE-003',context});
  }
 }
 safe(p);
}
test('B04 fixed graph, real declarations and source, strict read-only source boundary',async({request})=>{
 expect(await get(request,'healthz')).toEqual({status:'ok',app:'context-conditions',mode:'local'});
 const d=await get(request,'definition');safe(d);
 expect(d.graphCode).toBe('context-conditions');expect(d.rootNodeId).toBe(10);expect(d.initialContext).toEqual(ctx());
 expect(d.nodes).toEqual([10,90,91,92].map(id=>({id,isTerminal:id!==10})));
 expect(d.edges).toEqual([90,91,92].map((toNode,i)=>({id:101+i,fromNode:10,toNode})));
 expect(d.conditions).toEqual(raw.conditions.map(({edge_id,...c}:any)=>({edgeId:edge_id,...c})));
 expect(d.metadata).toHaveLength(8);expect(d.labels).toHaveLength(6);
 const s=await get(request,'source');expect(s.checksum).toBe(d.checksum);expect(s.graphCode).toBe(d.graphCode);expect(s.graphRevision).toBe(d.graphRevision);expect(s.json).toBe(rawText);
 expect(s.dsl).toContain('context_value');expect(s.dsl).toContain('score');expect(s.dsl).toContain('bonus');
 for(const q of ['?path=/etc/passwd','?graph=terminal-outputs','?debug=1'])await get(request,'source'+q,400);
 expect((await request.post(p+'source',{data:{path:'x'}})).status()).toBe(405);
});
test('B04 actual candidate previews, confirmed context invariant, all three routes and actual rejects',async({request,baseURL})=>{
 const h={Origin:new URL(baseURL!).origin};
 const wres=await request.get(p+'workspace'),cookie=wres.headers()['set-cookie'];
 expect(cookie).toMatch(/^ek_context_conditions_v=/);expect(cookie).toContain('Path=/context-conditions/');expect(cookie).toContain('HttpOnly');expect(cookie).toContain('SameSite=Strict');
 const w=await wres.json();
 let r=(await post(request,'run/start',{workspaceId:w.workspaceId,lang:'en'},h)).run;
 expect(r.state.context).toEqual(ctx());expect(r.payload.edges.map((e:any)=>e.availability)).toEqual(['available','blocked','blocked']);
 const initial=r;
 for(const candidate of [ctx(0,true),ctx(9,true),ctx(10),ctx(19,true),ctx(20),ctx(20,true),ctx(30,true)]){
  for(const lang of ['en','es']){
   const preview=(await post(request,'run/preview',{...id(r,lang),candidate},h)).preview;
   verifyPreview(preview,r,candidate,lang);
  }
  expect((await get(request,'run')).run).toEqual(initial);
 }
 const available=(await post(request,'run/preview',{...id(r),candidate:ctx(30,true)},h)).preview;
 expect(available.observations.map((x:any)=>x.allowed)).toEqual([true,true,true]);
 for(const [edgeId,candidate] of [[102,ctx(9,true)],[103,ctx(19,true)],[103,ctx(30)]] as const){
  expect(await post(request,'run/choose',{...id(r),edgeId,candidate},h,422)).toEqual({error:'transition_rejected',ekCode:'EK-SEC-NAV-002'});
  expect((await get(request,'run')).run).toEqual(r);
 }
 for(const [edgeId,candidate] of [[101,ctx(30,true)],[102,ctx(10)],[103,ctx(20,true)]] as const){
  const before=r,preview=(await post(request,'run/preview',{...id(r),candidate},h)).preview;
  verifyPreview(preview,r,candidate,'en');
  r=(await post(request,'run/choose',{...id(r,'es'),edgeId,candidate},h)).run;
  expect(r.runId).toBe(before.runId);expect(r.revision).not.toBe(before.revision);
  expect(r.state).toMatchObject({nodeId:edgeId-11,isTerminal:true,history:{nodes:[10,edgeId-11],edges:[edgeId],overflow_policy:'preserve'},context:candidate});
  expect(r.payload.edges).toEqual([]);expect(r.payload.outputs).toEqual([]);
  const en=(await get(request,'run?lang=en')).run;expect(en.state).toEqual(r.state);expect(en.revision).toBe(r.revision);
  expect(en.payload.title).not.toBe(r.payload.title);safe(r);
  await post(request,'run/preview',{...id(before),candidate},h,409);
  expect(await post(request,'run/preview',{...id(r),candidate},h,409)).toEqual({error:'run_terminal'});
  await post(request,'run/choose',{...id(r),edgeId:101,candidate:ctx()},h,409);
  const old=r;r=(await post(request,'run/reset',id(r),h)).run;
  expect(r.runId).not.toBe(old.runId);expect(r.workspaceId).toBe(old.workspaceId);expect(r.state.context).toEqual(ctx());
  expect(r.state.history.nodes).toEqual([10]);await post(request,'run/preview',{...id(old),candidate},h,404);
 }
});
test('B04 HTTP candidate validation, origin, ownership, concurrent commits and B01/B02/B03 isolation',async({request,playwright,baseURL})=>{
 const h={Origin:new URL(baseURL!).origin},outside=await playwright.request.newContext({baseURL});
 try{
  await get(request,'run',409);
  const w=await get(request,'workspace'),wo=await get(outside,'workspace');
  const r=(await post(request,'run/start',{workspaceId:w.workspaceId,lang:'en'},h)).run;
  const other=(await post(outside,'run/start',{workspaceId:wo.workspaceId,lang:'en'},h)).run;
  const neighbors:any[]=[];
  for(const prefix of ['/graph-basics/api/','/labels-metadata/api/','/terminal-outputs/api/']){
   const ws=(await (await request.get(prefix+'workspace')).json());
   const run=(await (await request.post(prefix+'run/start',{data:{workspaceId:ws.workspaceId,lang:'en'},headers:h})).json()).run;
   expect(run.workspaceId).not.toBe(w.workspaceId);neighbors.push({prefix,run});
  }
  for(const candidate of [null,[],{},ctx(-1),ctx(31),{score:10.1,bonus:true},{score:'10',bonus:true},{score:10,bonus:'true'},{score:true,bonus:false},{score:10,bonus:false,extra:1}]){
   await post(request,'run/preview',{...id(r),candidate},h,400);
   await post(request,'run/choose',{...id(r),edgeId:101,candidate},h,400);
  }
  await post(request,'run/preview',{...id(r),candidate:ctx(30,true)}, {},403);
  await post(request,'run/preview',{...id(r),candidate:ctx(30,true),debug:true},h,400);
  await post(request,'run/preview',{...id(r),candidate:ctx(30,true),context:{}},h,400);
  await post(request,'run/preview',{...id(r),candidate:ctx(30,true),lang:'fr'},h,400);
  await post(outside,'run/preview',{...id(r),workspaceId:wo.workspaceId,candidate:ctx()},h,404);
  await post(outside,'run/preview',{...id(r),candidate:ctx()},h,409);
  await post(request,'run/preview',{...id(r),revision:'0'.repeat(64),candidate:ctx()},h,409);
  await post(request,'run/choose',{...id(r),edgeId:101,candidate:ctx(),conditions:[]},h,400);
  await post(request,'run/choose',{...id(r),edgeId:'101',candidate:ctx()},h,400);
  await post(request,'run/choose',{...id(r),edgeId:999,candidate:ctx()},h,400);
  expect((await get(request,'run')).run).toEqual(r);
  const choices=[{edgeId:102,candidate:ctx(10)},{edgeId:103,candidate:ctx(30,true)}];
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
