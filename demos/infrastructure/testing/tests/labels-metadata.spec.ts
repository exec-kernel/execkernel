import {test,expect,type APIRequestContext} from '@playwright/test';
import {readFileSync} from 'node:fs';
import {resolve} from 'node:path';
const p='/labels-metadata/api/';
const pace=()=>new Promise<void>(r=>setTimeout(r,75));
async function get(c:APIRequestContext,path:string,status=200){
 await pace();const r=await c.get(p+path);expect(r.status(),path+' '+await r.text()).toBe(status);return r.json();
}
async function post(c:APIRequestContext,path:string,data:object,h:Record<string,string>,status=200){
 await pace();const r=await c.post(p+path,{data,headers:h});expect(r.status(),path+' '+await r.text()).toBe(status);return r.json();
}
const id=(r:any,lang='en')=>({workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,lang});
const available=(r:any)=>r.payload.edges.filter((e:any)=>e.availability==='available').map((e:any)=>e.id);
const safe=(r:any)=>expect(JSON.stringify(r)).not.toMatch(/sessionId|session_id|engine_id|owner_hash|token_hash|api-token|\/app\//);
function invariant(r:any){
 return {workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,graphCode:r.graphCode,graphRevision:r.graphRevision,definitionChecksum:r.definitionChecksum,state:r.state,
 payload:{nodeId:r.payload.nodeId,type:r.payload.type,outputs:r.payload.outputs,edges:r.payload.edges.map(({labels,...e}:any)=>e)}};
}
const rawText=readFileSync(resolve('../../labels-metadata/graphs/labels-metadata.v1.json'),'utf8');
const raw=JSON.parse(rawText);
function fields(r:any,lang:string){
 expect(r.lang).toBe(lang);
 const m=raw.metadata.find((m:any)=>m.node_id===r.state.nodeId&&m.lang===lang);
 expect(m).toBeTruthy();
 for(const k of ['title','subtitle','description','extras'])expect(r.payload[k]).toEqual(m[k]);
 for(const e of r.payload.edges){
  const l=raw.labels.find((l:any)=>l.edge_id===e.id&&l.lang===lang);
  expect(l).toBeTruthy();expect(e.labels).toHaveLength(1);
  for(const k of ['text','description','extras'])expect(e.labels[0][k]).toEqual(l[k]);
 }
 expect(r.payload.outputs).toEqual([]);safe(r);
}
test('B02 strict real definition, complete metadata and labels, exact sources and fixed read-only endpoint',async({request})=>{
 expect(await get(request,'healthz')).toEqual({status:'ok',app:'labels-metadata',mode:'local'});
 const d=await get(request,'definition');safe(d);
 expect(d.graphCode).toBe('labels-metadata');expect(d.rootNodeId).toBe(10);
 expect(d.nodes).toEqual([{id:10,isTerminal:false},{id:20,isTerminal:false},{id:90,isTerminal:true}]);
 expect(d.edges).toEqual([{id:101,fromNode:10,toNode:20},{id:102,fromNode:10,toNode:90},{id:201,fromNode:20,toNode:90}]);
 expect(d.metadata).toEqual(raw.metadata.map(({id,node_id,...m}:any)=>({nodeId:node_id,...m})));
 expect(d.labels).toEqual(raw.labels.map(({edge_id,...l}:any)=>({edgeId:edge_id,...l})));
 const response=await request.get(p+'source');expect(response.ok()).toBe(true);
 expect(response.headers()['cache-control']).toBe('no-store');
 const s=await response.json();
 expect(Object.keys(s).sort()).toEqual(['checksum','dsl','graphCode','graphRevision','json']);
 expect(s.checksum).toBe(d.checksum);expect(s.graphCode).toBe(d.graphCode);expect(s.graphRevision).toBe(d.graphRevision);expect(s.json).toBe(rawText);
 expect(s.dsl).toContain('node 10 root');expect(s.dsl).toContain('edge 201: 20 -> 90');expect(s.dsl).toContain('Bienvenida');
 expect(s.dsl).toContain('extras {"icon":"compass","tone":"blue"}');
 for(const query of ['?path=/etc/passwd','?graph=graph-basics','?lang=es','?file=other']){
  await get(request,'source'+query,400);
 }
 expect((await request.post(p+'source',{data:{path:'x'}})).status()).toBe(405);
});
test('B02 actual localized payload at every node, both paths, immutable locale read and isolated reset',async({request,baseURL})=>{
 const h={Origin:new URL(baseURL!).origin};
 const d=await get(request,'definition');
 const workspace=await request.get(p+'workspace');
 const cookie=workspace.headers()['set-cookie'];
 expect(cookie).toMatch(/^ek_labels_metadata_v=/);expect(cookie).toContain('Path=/labels-metadata/');expect(cookie).toContain('HttpOnly');expect(cookie).toContain('SameSite=Strict');
 const w=await workspace.json();
 expect((await get(request,'run')).run).toBeNull();
 const start=async(lang:string)=>(await post(request,'run/start',{workspaceId:w.workspaceId,lang},h)).run;
 let r=await start('en');fields(r,'en');
 async function verifyLocale(r:any){
  fields(r,r.lang);
  const next=r.lang==='en'?'es':'en';
  const alternate=(await get(request,'run?lang='+next)).run;
  fields(alternate,next);expect(invariant(alternate)).toEqual(invariant(r));expect(alternate.payload.title).not.toBe(r.payload.title);
  expect(await start(next)).toEqual(alternate);
  expect((await get(request,'run?lang='+r.lang)).run).toEqual(r);
  expect(await get(request,'definition')).toEqual(d);
 }
 for(const [edges,nodes] of [[[102],[10,90]],[[101,201],[10,20,90]]]){
  expect(r.state.history.nodes).toEqual([10]);expect(available(r)).toEqual([101,102]);await verifyLocale(r);
  for(const [i,edgeId] of edges.entries()){
   const old=r,lang=i===0?'es':'en';
   r=(await post(request,'run/choose',{...id(r,lang),edgeId},h)).run;
   expect(r.state.nodeId).toBe(nodes[i+1]);expect(r.state.history.nodes).toEqual(nodes.slice(0,i+2));expect(r.state.history.edges).toEqual(edges.slice(0,i+1));
   expect(r.runId).toBe(old.runId);expect(r.revision).not.toBe(old.revision);expect(r.state.context).toEqual([]);
   expect(available(r)).toEqual(r.state.nodeId===20?[201]:[]);
   await verifyLocale(r);
  }
  expect(r.state.isTerminal).toBe(true);expect(r.payload.type).toBe('terminal');expect(r.payload.extras).toEqual({icon:'check-circle',tone:'green'});
  await post(request,'run/choose',{...id(r),edgeId:101},h,409);
  expect((await get(request,'run?lang='+r.lang)).run).toEqual(r);
  const old=r;r=(await post(request,'run/reset',id(r),h)).run;
  expect(r.runId).not.toBe(old.runId);expect(r.workspaceId).toBe(old.workspaceId);expect(r.state.history.edges).toEqual([]);
  await post(request,'run/reset',id(old),h,404);
 }
});
test('B02 ownership, strict inputs, concurrent writes, B01 isolation and locale invariance',async({request,playwright,baseURL})=>{
 const h={Origin:new URL(baseURL!).origin};
 const outsider=await playwright.request.newContext({baseURL});
 try{
  await get(request,'run',409);
  const w=await get(request,'workspace'),w2=await get(outsider,'workspace');
  const b01w=(await (await request.get('/graph-basics/api/workspace')).json());
  const b01=(await (await request.post('/graph-basics/api/run/start',{data:{workspaceId:b01w.workspaceId,lang:'en'},headers:h})).json()).run;
  const entry={workspaceId:w.workspaceId,lang:'en'};
  await post(request,'run/start',entry,{},403);
  await post(request,'run/start',{...entry,lang:'fr'},h,400);
  await post(request,'run/start',{...entry,metadata:{}},h,400);
  await post(request,'run/start',{...entry,context:{}},h,400);
  await post(outsider,'run/start',entry,h,409);
  const r=(await post(request,'run/start',entry,h)).run;
  const other=(await post(outsider,'run/start',{workspaceId:w2.workspaceId,lang:'es'},h)).run;
  expect(r.workspaceId).not.toBe(b01.workspaceId);
  await post(outsider,'run/choose',{...id(r),workspaceId:w2.workspaceId,edgeId:101},h,404);
  await post(outsider,'run/reset',{...id(r),workspaceId:w2.workspaceId},h,404);
  await post(request,'run/choose',{...id(r),edgeId:'101'},h,400);
  await post(request,'run/choose',{...id(r),edgeId:101,extras:{icon:'other'}},h,400);
  await post(request,'run/choose',{...id(r),edgeId:101,sessionId:'x'},h,400);
  await post(request,'run/choose',{...id(r),edgeId:999},h,400);
  await get(request,'run?lang=fr',400);
  expect(await post(request,'run/choose',{...id(r),edgeId:201},h,422)).toEqual({error:'transition_rejected',ekCode:'EK-SEC-NAV-001'});
  expect((await get(request,'run')).run).toEqual(r);
  const responses=await Promise.all([101,102].map((edgeId,i)=>request.post(p+'run/choose',{data:{...id(r,i?'es':'en'),edgeId},headers:h})));
  expect(responses.map(x=>x.status()).sort()).toEqual([200,409]);
  const winner=(await responses.find(x=>x.status()===200)!.json()).run;
  expect((await get(request,'run?lang='+winner.lang)).run).toEqual(winner);
  const alternate=(await get(request,'run?lang='+(winner.lang==='en'?'es':'en'))).run;
  expect(invariant(alternate)).toEqual(invariant(winner));
  await post(request,'run/reset',id(r),h,409);
  await post(request,'run/reset',id(winner),h);
  expect((await get(outsider,'run?lang=es')).run).toEqual(other);
  expect((await (await request.get('/graph-basics/api/run')).json()).run).toEqual(b01);
  const current=(await get(request,'run')).run;
  const b01Reset=await request.post('/graph-basics/api/run/reset',{data:id(b01),headers:h});
  expect(b01Reset.ok()).toBe(true);
  expect((await get(request,'run')).run).toEqual(current);
 }finally{await outsider.dispose();}
});
