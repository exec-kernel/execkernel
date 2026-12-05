import {test,expect,type APIRequestContext} from '@playwright/test';
import {readFileSync} from 'node:fs';
import {resolve} from 'node:path';
const p='/terminal-outputs/api/';
const pace=()=>new Promise<void>(r=>setTimeout(r,75));
async function get(c:APIRequestContext,path:string,status=200){
 await pace();const r=await c.get(p+path);expect(r.status(),path+' '+await r.text()).toBe(status);return r.json();
}
async function post(c:APIRequestContext,path:string,data:object,h:Record<string,string>,status=200){
 await pace();const r=await c.post(p+path,{data,headers:h});expect(r.status(),path+' '+await r.text()).toBe(status);return r.json();
}
const id=(r:any,lang='en')=>({workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,lang});
const safe=(r:any)=>expect(JSON.stringify(r)).not.toMatch(/sessionId|session_id|engine_id|owner_hash|token_hash|api-token|\/app\//);
const rawText=readFileSync(resolve('../../terminal-outputs/graphs/terminal-outputs.v1.json'),'utf8');
const raw=JSON.parse(rawText);
const output=(o:any)=>({type:o.type,url:o.url??null,label:o.label??null,open_behavior:o.open_behavior??null,lang:o.lang??null,content:o.content??null});
function invariant(r:any){
 return {workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,graphCode:r.graphCode,graphRevision:r.graphRevision,definitionChecksum:r.definitionChecksum,state:r.state,
 payload:{nodeId:r.payload.nodeId,type:r.payload.type,edges:r.payload.edges.map(({labels,...e}:any)=>e)}};
}
function verify(r:any,lang:string,node:number,edge?:number){
 expect(r.lang).toBe(lang);expect(r.state.nodeId).toBe(node);expect(r.payload.nodeId).toBe(node);
 expect(r.state.history.nodes).toEqual(edge?[10,node]:[10]);expect(r.state.history.edges).toEqual(edge?[edge]:[]);
 expect(r.state.history.overflow_policy).toBe('preserve');expect(r.state.context).toEqual([]);
 expect(r.state.isTerminal).toBe(node!==10);expect(r.payload.type).toBe(node===10?'node':'terminal');
 expect(r.payload.title).toBe(raw.metadata.find((m:any)=>m.node_id===node&&m.lang===lang).title);
 expect(r.payload.edges.map((e:any)=>e.id)).toEqual(node===10?[101,102,103,104]:[]);
 for(const e of r.payload.edges){
  expect(e.enabled).toBe(true);expect(e.availability).toBe('available');
  const label=raw.labels.find((l:any)=>l.edge_id===e.id&&l.lang===lang);
  expect(e.labels).toEqual([{text:label.text,description:label.description,extras:null}]);
 }
 const expected=raw.outputs.filter((o:any)=>o.node_id===node&&(!o.lang||o.lang===lang)).map(output);
 expect(r.payload.outputs).toEqual(expected);
 expect(r.payload.outputs).toHaveLength(node===10?0:1);
 safe(r);
}
test('B03 definition and fixed source: actual four built-in types, exact nullable fields and canonical export',async({request})=>{
 expect(await get(request,'healthz')).toEqual({status:'ok',app:'terminal-outputs',mode:'local'});
 const d=await get(request,'definition');safe(d);
 expect(d.graphCode).toBe('terminal-outputs');expect(d.rootNodeId).toBe(10);
 expect(d.nodes).toEqual([10,90,91,92,93].map(id=>({id,isTerminal:id!==10})));
 expect(d.edges).toEqual([90,91,92,93].map((toNode,i)=>({id:101+i,fromNode:10,toNode})));
 expect(d.labels).toHaveLength(8);expect(d.metadata).toHaveLength(10);
 expect(d.outputDefinitions).toEqual(raw.outputs.map((o:any)=>({nodeId:o.node_id,...output(o)})));
 const response=await request.get(p+'source');expect(response.ok()).toBe(true);expect(response.headers()['cache-control']).toBe('no-store');
 const s=await response.json();expect(Object.keys(s).sort()).toEqual(['checksum','dsl','graphCode','graphRevision','json']);
 expect(s.checksum).toBe(d.checksum);expect(s.graphCode).toBe(d.graphCode);expect(s.graphRevision).toBe(d.graphRevision);expect(s.json).toBe(rawText);
 expect(s.dsl).toContain('node 10 root');expect(s.dsl).toContain('edge 104: 10 -> 93');
 for(const type of ['redirect','url','content','mixed'])expect(s.dsl).toContain(type);
 expect(s.dsl).toContain('/terminal-outputs/destination/');
 for(const query of ['?path=/etc/passwd','?graph=labels-metadata','?lang=es','?file=other'])await get(request,'source'+query,400);
 expect((await request.post(p+'source',{data:{path:'x'}})).status()).toBe(405);
});
test('B03 all four real terminal payloads, neutral URL and optional label, locale read and reset',async({request,baseURL})=>{
 const h={Origin:new URL(baseURL!).origin};
 const wres=await request.get(p+'workspace'),cookie=wres.headers()['set-cookie'];
 expect(cookie).toMatch(/^ek_terminal_outputs_v=/);expect(cookie).toContain('Path=/terminal-outputs/');expect(cookie).toContain('HttpOnly');expect(cookie).toContain('SameSite=Strict');
 const w=await wres.json(),d=await get(request,'definition');
 expect((await get(request,'run')).run).toBeNull();
 let r=(await post(request,'run/start',{workspaceId:w.workspaceId,lang:'en'},h)).run;
 for(const [i,type] of ['redirect','url','content','mixed'].entries()){
  verify(r,'en',10);const rootES=(await get(request,'run?lang=es')).run;verify(rootES,'es',10);expect(invariant(rootES)).toEqual(invariant(r));
  const root=r,edge=101+i,node=90+i;
  r=(await post(request,'run/choose',{...id(r,'en'),edgeId:edge},h)).run;
  verify(r,'en',node,edge);expect(r.runId).toBe(root.runId);expect(r.revision).not.toBe(root.revision);expect(r.payload.outputs[0].type).toBe(type);
  const es=(await get(request,'run?lang=es')).run;verify(es,'es',node,edge);expect(invariant(es)).toEqual(invariant(r));
  if(type==='url'){expect(es.payload.outputs).toEqual(r.payload.outputs);expect(es.payload.outputs[0].label).toBeNull();expect(es.payload.outputs[0].lang).toBeNull();}
  else expect(es.payload.outputs).not.toEqual(r.payload.outputs);
  expect((await post(request,'run/start',{workspaceId:w.workspaceId,lang:'es'},h)).run).toEqual(es);
  expect((await get(request,'run')).run).toEqual(r);expect(await get(request,'definition')).toEqual(d);
  await post(request,'run/choose',{...id(root),edgeId:edge},h,409);
  expect(await post(request,'run/choose',{...id(r),edgeId:101},h,409)).toEqual({error:'run_terminal'});
  const old=r;r=(await post(request,'run/reset',id(r),h)).run;
  expect(r.runId).not.toBe(old.runId);expect(r.workspaceId).toBe(old.workspaceId);verify(r,'en',10);
  await post(request,'run/reset',id(old),h,404);
 }
});
test('B03 strict ownership and inputs, concurrent transitions and mutual B01/B02 isolation',async({request,playwright,baseURL})=>{
 const h={Origin:new URL(baseURL!).origin},outside=await playwright.request.newContext({baseURL});
 try{
  await get(request,'run',409);
  const w=await get(request,'workspace'),wo=await get(outside,'workspace');
  const neighbors:any[]=[];
  for(const path of ['/graph-basics/api/','/labels-metadata/api/']){
   const ws=(await (await request.get(path+'workspace')).json());
   const run=(await (await request.post(path+'run/start',{data:{workspaceId:ws.workspaceId,lang:'en'},headers:h})).json()).run;
   expect(run.workspaceId).not.toBe(w.workspaceId);neighbors.push({path,run});
  }
  const input={workspaceId:w.workspaceId,lang:'en'};
  await post(request,'run/start',input,{},403);
  await post(request,'run/start',{...input,lang:'fr'},h,400);
  await post(request,'run/start',{...input,outputs:[]},h,400);
  await post(outside,'run/start',input,h,409);
  const r=(await post(request,'run/start',input,h)).run;
  const other=(await post(outside,'run/start',{workspaceId:wo.workspaceId,lang:'es'},h)).run;
  await post(outside,'run/choose',{...id(r),workspaceId:wo.workspaceId,edgeId:101},h,404);
  await post(outside,'run/reset',{...id(r),workspaceId:wo.workspaceId},h,404);
  await post(request,'run/choose',{...id(r),edgeId:'101'},h,400);
  await post(request,'run/choose',{...id(r),edgeId:101,url:'https://example.invalid/'},h,400);
  await post(request,'run/choose',{...id(r),edgeId:101,sessionId:'x'},h,400);
  await post(request,'run/choose',{...id(r),edgeId:999},h,400);
  await get(request,'run?lang=fr',400);
  expect((await get(request,'run')).run).toEqual(r);
  const responses=await Promise.all([101,104].map((edgeId,i)=>request.post(p+'run/choose',{data:{...id(r,i?'es':'en'),edgeId},headers:h})));
  expect(responses.map(x=>x.status()).sort()).toEqual([200,409]);
  const winner=(await responses.find(x=>x.status()===200)!.json()).run;
  expect((await get(request,'run?lang='+winner.lang)).run).toEqual(winner);
  verify(winner,winner.lang,winner.state.nodeId,winner.state.history.edges[0]);
  await post(request,'run/reset',id(r),h,409);
  const current=(await post(request,'run/reset',id(winner),h)).run;
  expect((await get(outside,'run?lang=es')).run).toEqual(other);
  for(const {path,run} of neighbors){
   expect((await (await request.get(path+'run')).json()).run).toEqual(run);
   expect((await request.post(path+'run/reset',{data:id(run),headers:h})).ok()).toBe(true);
   expect((await get(request,'run')).run).toEqual(current);
  }
 }finally{await outside.dispose();}
});
