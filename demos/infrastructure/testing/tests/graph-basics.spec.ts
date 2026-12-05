import {test,expect,type APIRequestContext} from '@playwright/test';
const p='/graph-basics/api/';
const pace=()=>new Promise<void>(r=>setTimeout(r,75));
async function get(c:APIRequestContext,path:string,status=200) {
 await pace(); const r=await c.get(p+path); expect(r.status(),path+' '+await r.text()).toBe(status);return r.json();
}
async function post(c:APIRequestContext,path:string,data:object,h:Record<string,string>,status=200) {
 await pace();const r=await c.post(p+path,{data,headers:h});expect(r.status(),path+' '+await r.text()).toBe(status);return r.json();
}
const id=(r:any)=>({workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,lang:'en'});
const allowed=(r:any)=>r.payload.edges.filter((e:any)=>e.availability==='available').map((e:any)=>e.id);
const safe=(r:any)=>expect(JSON.stringify(r)).not.toMatch(/sessionId|session_id|engine_id|owner_hash|token_hash|api-token|\/app\//);
test('B01 actual topology, auto-entry contract and all three paths, reset and locale',async({request,baseURL})=>{
 const h={Origin:new URL(baseURL!).origin};
 expect(await get(request,'healthz')).toEqual({status:'ok',app:'graph-basics',mode:'local'});
 const d=await get(request,'definition');
 expect(d.rootNodeId).toBe(10);expect(d.nodes).toEqual([{id:10,isTerminal:false},{id:20,isTerminal:false},{id:90,isTerminal:true},{id:91,isTerminal:true}]);
 expect(d.edges).toEqual([{id:101,fromNode:10,toNode:20},{id:102,fromNode:10,toNode:91},{id:201,fromNode:20,toNode:90},{id:202,fromNode:20,toNode:91}]);
 expect(d.labels).toHaveLength(8);safe(d);
 const w=await get(request,'workspace');
 expect((await get(request,'run')).run).toBeNull();
 const start=async()=> (await post(request,'run/start',{workspaceId:w.workspaceId,lang:'en'},h)).run;
 let r=await start();expect(await start()).toEqual(r);safe(r);
 for(const [edges,nodes] of [[[102],[10,91]],[[101,201],[10,20,90]],[[101,202],[10,20,91]]]){
  expect(r.state.history.nodes).toEqual([10]);expect(allowed(r)).toEqual([101,102]);expect(r.definitionChecksum).toBe(d.checksum);
  for(const [i,edgeId] of edges.entries()){
   const old=r;r=(await post(request,'run/choose',{...id(r),edgeId},h)).run;
   expect(r.state.nodeId).toBe(nodes[i+1]);expect(r.state.history.nodes).toEqual(nodes.slice(0,i+2));expect(r.state.history.edges).toEqual(edges.slice(0,i+1));expect(r.revision).not.toBe(old.revision);expect(r.runId).toBe(old.runId);
   expect(await start()).toEqual(r);
   const es=(await get(request,'run?lang=es')).run;expect(es.state).toEqual(r.state);expect(es.revision).toBe(r.revision);
   if(r.state.nodeId===20){expect(allowed(r)).toEqual([201,202]);expect(es.payload.title).toBe('Nodo ordinario');}
   safe(r);
  }
  expect(r.state.isTerminal).toBe(true);expect(r.payload.edges).toEqual([]);expect(r.payload.outputs).toEqual([]);
  await post(request,'run/choose',{...id(r),edgeId:101},h,409);
  expect((await get(request,'run')).run).toEqual(r);
  const old=r;r=(await post(request,'run/reset',id(r),h)).run;expect(r.runId).not.toBe(old.runId);expect(r.workspaceId).toBe(w.workspaceId);
  await post(request,'run/reset',id(old),h,404);
 }
});
test('B01 ownership, input allowlist, stale writes, concurrent choose and other demo isolation',async({request,playwright,baseURL})=>{
 const h={Origin:new URL(baseURL!).origin};
 const outsider=await playwright.request.newContext({baseURL});
 try{
  await get(request,'run',409);
  const w=await get(request,'workspace'),w2=await get(outsider,'workspace');
  const entry={workspaceId:w.workspaceId,lang:'en'};
  await post(request,'run/start',entry,{},403);
  await post(request,'run/start',{...entry,lang:'fr'},h,400);
  await post(request,'run/start',{...entry,context:{}},h,400);
  await post(outsider,'run/start',entry,h,409);
  const r=(await post(request,'run/start',entry,h)).run;
  const r2=(await post(outsider,'run/start',{workspaceId:w2.workspaceId,lang:'en'},h)).run;
  const otherMetadata=(await (await request.get('/labels-metadata/api/workspace')).json()).workspaceId;
  const returns=(await (await request.get('/returns/api/workspace')).json()).workspaceId;
  await post(outsider,'run/choose',{...id(r),workspaceId:w2.workspaceId,edgeId:101},h,404);
  await post(outsider,'run/reset',{...id(r),workspaceId:w2.workspaceId},h,404);
  await post(request,'run/choose',{...id(r),edgeId:'101'},h,400);
  await post(request,'run/choose',{...id(r),edgeId:101,sessionId:'x'},h,400);
  await post(request,'run/choose',{...id(r),edgeId:999},h,400);
  expect(await post(request,'run/choose',{...id(r),edgeId:201},h,422)).toEqual({error:'transition_rejected',ekCode:'EK-SEC-NAV-001'});
  expect((await get(request,'run')).run).toEqual(r);
  const responses=await Promise.all([101,102].map(edgeId=>request.post(p+'run/choose',{data:{...id(r),edgeId},headers:h})));
  expect(responses.map(x=>x.status()).sort()).toEqual([200,409]);
  const winner=(await responses.find(x=>x.status()===200)!.json()).run;
  expect((await get(request,'run')).run).toEqual(winner);
  await post(request,'run/choose',{...id(r),edgeId:101},h,409);
  await post(request,'run/reset',id(r),h,409);
  await post(request,'run/reset',id(winner),h);
  expect((await get(outsider,'run')).run).toEqual(r2);
  expect((await (await request.get('/labels-metadata/api/workspace')).json()).workspaceId).toBe(otherMetadata);
  expect((await (await request.get('/returns/api/workspace')).json()).workspaceId).toBe(returns);
 }finally{await outsider.dispose();}
});
