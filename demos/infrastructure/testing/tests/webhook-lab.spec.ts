import {test,expect,type APIRequestContext} from '@playwright/test';
import {readFileSync} from 'node:fs';
import {resolve} from 'node:path';
const p='/webhook-lab/api/';
const pace=()=>new Promise<void>(r=>setTimeout(r,75));
const product={product:'monitor-27',quantity:4},dispatch={warehouse:'valencia',priority:'urgent'};
const empty={status:'not_triggered',attemptsObserved:0,request:null,httpStatus:null,receivedBody:null};
async function get(c:APIRequestContext,path:string,status=200){
 await pace();const r=await c.get(p+path);expect(r.status(),path+' '+await r.text()).toBe(status);return r.json();
}
async function post(c:APIRequestContext,path:string,data:object,h:Record<string,string>,status=200){
 await pace();const r=await c.post(p+path,{data,headers:h});expect(r.status(),path+' '+await r.text()).toBe(status);expect(r.headers()['cache-control']).toBe('no-store');return r.json();
}
const id=(r:any,lang='en')=>({workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,lang});
function verifyReceipt(r:any,context:object){
 expect(r.state).toMatchObject({nodeId:90,isTerminal:true,history:{nodes:[10,20,90],edges:[101,201],overflow_policy:'preserve'},context});
 expect(r.payload.edges).toEqual([]);expect(r.payload.outputs).toEqual([]);
 const d=r.delivery;
 expect(d).toMatchObject({status:'received',attemptsObserved:1,httpStatus:200,request:{method:'POST',url:'http://showcase-webhook-http:8082/webhook/receive',contentType:'application/json'}});
 expect(d.receivedBody).toBe(d.request.body);
 const body=JSON.parse(d.receivedBody);
 expect(body).toMatchObject({event:'execkernel.node.terminal',version:'1.0',graph:'webhook-lab',graph_version:'1.0.0',session_id:r.runId,context_scope:'result',context,node_id:90,outputs:[]});
 expect(Object.keys(body).sort()).toEqual(['event','version','graph','graph_version','event_id','runtime_event_id','operation_id','timestamp','session_id','context_scope','context','node_id','outputs','subscription_id','delivery_id'].sort());
 for(const key of ['event_id','runtime_event_id','subscription_id','delivery_id'])expect(body[key]).toMatch(/^[a-f0-9]{64}$/);
 expect(body.operation_id).toMatch(/^[a-f0-9]{32}$/);expect(body.timestamp).toMatch(/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/);
 expect(JSON.stringify(r)).not.toMatch(/owner_hash|token_hash|api-token|engine_id|\/app\//);
 return body;
}
test('A03 fixed bilingual definition, exact sources and private receiver not publicly routable',async({request,baseURL})=>{
 expect(await get(request,'healthz')).toEqual({status:'ok',app:'webhook-lab',mode:'local'});
 const d=await get(request,'definition'),s=await get(request,'source');
 expect(d.nodes).toEqual([10,20,90].map(id=>({id,isTerminal:id===90})));
 expect(d.edges).toEqual([{id:101,fromNode:10,toNode:20},{id:201,fromNode:20,toNode:90}]);
 expect(d.webhook).toEqual({nodeId:90,event:'execkernel.node.terminal',url:'http://showcase-webhook-http:8082/webhook/receive'});
 expect(d.metadata).toHaveLength(6);expect(d.conditions).toEqual([]);expect(d.initialContext).toEqual([]);
 expect(s.checksum).toBe(d.checksum);expect(s.json).toBe(readFileSync(resolve('../../webhook-lab/graphs/webhook-lab.v1.json'),'utf8'));
 expect(s.dsl).toContain('execkernel.node.terminal');
 await get(request,'source?file=../index.php',400);await get(request,'definition?graph=other',400);
 for(const path of ['/webhook/receive','/__webhook-lab/receive','/webhook-lab/api/receive']){
  expect((await request.get(path)).status()).toBe(404);
  expect((await request.post(path,{data:{event:'execkernel.node.terminal'},headers:{Origin:new URL(baseURL!).origin}})).status()).toBe(404);
 }
});
test('A03 real terminal HTTP receipt, byte-exact JSON, language, reload, reset and workspace isolation',async({request,baseURL,playwright})=>{
 const origin={Origin:new URL(baseURL!).origin},other=await playwright.request.newContext({baseURL});
 try{
  const w=await get(request,'workspace'),v=await get(other,'workspace');
  expect(w.workspaceId).not.toBe(v.workspaceId);expect(await get(request,'run')).toEqual({run:null});
  const root=(await post(request,'run/start',{workspaceId:w.workspaceId,lang:'en'},origin)).run;
  expect(root.state).toMatchObject({nodeId:10,context:[]});expect(root.delivery).toEqual(empty);
  expect(root.payload.extras.inputs.map((i:any)=>i.key)).toEqual(['product','quantity']);
  const middle=(await post(request,'run/choose',{...id(root,'es'),edgeId:101,values:product},origin)).run;
  expect(middle.state).toMatchObject({nodeId:20,context:product});expect(middle.delivery).toEqual(empty);
  expect(middle.payload.extras.inputs.map((i:any)=>i.key)).toEqual(['warehouse','priority']);
  expect((await get(request,'run?lang=es')).run).toEqual(middle);
  const terminal=(await post(request,'run/choose',{...id(middle),edgeId:201,values:dispatch},origin)).run;
  const body=verifyReceipt(terminal,{...product,...dispatch});
  expect((await get(request,'run')).run).toEqual(terminal);
  const es=(await get(request,'run?lang=es')).run;expect(es.delivery).toEqual(terminal.delivery);expect(es.revision).toBe(terminal.revision);expect(es.state).toEqual(terminal.state);
  expect((await post(request,'run/start',{workspaceId:w.workspaceId,lang:'en'},origin)).run).toEqual(terminal);
  await post(request,'run/choose',{...id(middle),edgeId:201,values:dispatch},origin,409);
  expect((await get(request,'run')).run.delivery).toEqual(terminal.delivery);
  const otherRoot=(await post(other,'run/start',{workspaceId:v.workspaceId,lang:'en'},origin)).run;
  const otherMiddle=(await post(other,'run/choose',{...id(otherRoot),edgeId:101,values:{product:'mouse',quantity:1}},origin)).run;
  const otherTerminal=(await post(other,'run/choose',{...id(otherMiddle),edgeId:201,values:{warehouse:'madrid',priority:'standard'}},origin)).run;
  const otherBody=verifyReceipt(otherTerminal,{product:'mouse',quantity:1,warehouse:'madrid',priority:'standard'});
  expect(otherBody.delivery_id).not.toBe(body.delivery_id);
  const fresh=(await post(request,'run/reset',id(terminal),origin)).run;
  expect(fresh.runId).not.toBe(terminal.runId);expect(fresh.delivery).toEqual(empty);expect(fresh.state.context).toEqual([]);
  expect((await get(other,'run')).run).toEqual(otherTerminal);
 }finally{await other.dispose();}
});
test('A03 allowlists, origin, revision concurrency and one logical terminal delivery',async({request,baseURL,playwright})=>{
 const origin={Origin:new URL(baseURL!).origin},other=await playwright.request.newContext({baseURL});
 try{
  const w=await get(request,'workspace'),v=await get(other,'workspace');
  const root=(await post(request,'run/start',{workspaceId:w.workspaceId,lang:'en'},origin)).run;
  const next={...id(root),edgeId:101,values:product};
  for(const quantity of [0,101,-1,1.5,'4',true,null])await post(request,'run/choose',{...next,values:{...product,quantity}},origin,400);
  await post(request,'run/choose',{...next,values:{...product,url:'https://elsewhere.test/'}},origin,400);
  await post(request,'run/choose',{...next,values:{product:'unknown',quantity:4}},origin,400);
  await post(request,'run/choose',{...next,values:[]},origin,400);
  await post(request,'run/choose',{...next,edgeId:201},origin,400);
  await post(request,'run/choose',{...next,url:'http://other'},origin,400);
  await post(request,'run/choose',next,{},403);
  await post(request,'run/choose',{...next,workspaceId:v.workspaceId},origin,409);
  await post(other,'run/choose',{...next,workspaceId:v.workspaceId},origin,404);
  expect((await get(request,'run')).run).toEqual(root);
  const middle=(await post(request,'run/choose',next,origin)).run;
  for(const values of [{warehouse:'bad',priority:'urgent'},{warehouse:'valencia',priority:'bad'},{...dispatch,quantity:8}])await post(request,'run/choose',{...id(middle),edgeId:201,values},origin,400);
  expect((await get(request,'run')).run).toEqual(middle);
  const results=await Promise.all([
   request.post(p+'run/choose',{data:{...id(middle),edgeId:201,values:dispatch},headers:origin}),
   request.post(p+'run/choose',{data:{...id(middle),edgeId:201,values:{warehouse:'madrid',priority:'standard'}},headers:origin})
  ]);
  expect(results.map(r=>r.status()).sort()).toEqual([200,409]);
  const final=(await get(request,'run')).run;const b=verifyReceipt(final,final.state.context);
  expect(['valencia','madrid']).toContain(b.context.warehouse);
  const success=await results.find(r=>r.status()===200)!.json();expect(success.run).toEqual(final);
  const chartW=await (await request.get('/chart-lab/api/workspace')).json();
  const chart=await (await request.post('/chart-lab/api/run/start',{data:{workspaceId:chartW.workspaceId,lang:'en',mode:'plugin'},headers:origin})).json();
  await post(request,'run/reset',id(final),origin);
  expect(await (await request.get('/chart-lab/api/run')).json()).toEqual(chart);
 }finally{await other.dispose();}
});
