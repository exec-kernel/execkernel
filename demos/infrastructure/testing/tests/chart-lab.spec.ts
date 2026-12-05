import {test,expect,type APIRequestContext} from '@playwright/test';
import {readFileSync} from 'node:fs';
import {resolve} from 'node:path';
const p='/chart-lab/api/';
const pace=()=>new Promise<void>(r=>setTimeout(r,75));
async function get(c:APIRequestContext,path:string,status=200){
 await pace();const r=await c.get(p+path);expect(r.status(),path+' '+await r.text()).toBe(status);return r.json();
}
async function post(c:APIRequestContext,path:string,data:object,h:Record<string,string>,status=200){
 await pace();const r=await c.post(p+path,{data,headers:h});expect(r.status(),path+' '+JSON.stringify(data)+' '+await r.text()).toBe(status);expect(r.headers()['cache-control']).toBe('no-store');return r.json();
}
const id=(r:any,lang='en')=>({workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,lang});
const nodes=[10,20,30,40,90],edges=[101,201,301,401],keys=['department_a','department_b','department_c','department_d'];
function verify(r:any,mode:string,values:number[],lang:string){
 const count=values.length,total=values.reduce((a,b)=>a+b,0);
 expect(r.mode).toBe(mode);expect(r.lang).toBe(lang);
 expect(r.state).toMatchObject({nodeId:nodes[count],isTerminal:count===4,history:{nodes:nodes.slice(0,count+1),edges:edges.slice(0,count),overflow_policy:'preserve'},context:{dataset:'production',...Object.fromEntries(values.map((q,i)=>[keys[i],q]))}});
 expect(r.payload.nodeId).toBe(nodes[count]);expect(r.payload.outputs).toEqual([]);
 expect(r.payload.edges.map((e:any)=>e.id)).toEqual(count===4?[]:[edges[count]]);
 expect(JSON.stringify(r)).not.toMatch(/sessionId|session_id|engine_id|owner_hash|token_hash|api-token|\/app\//);
 if(count<4)expect(r.payload.extras.inputs).toEqual([{key:keys[count],type:'number',min:0,max:1000,step:1,label:lang==='en'?'Units produced':'Unidades producidas'}]);
 if(mode==='plugin'){
  const round=(n:number)=>Math.round(n*100)/100;
  expect(r.payload.extras.chart).toEqual({schema:'chart-lab.v1',unit:'units',series:values.map((quantity,i)=>({department:'ABCD'[i],quantity,sharePercent:total===0?null:round(quantity*100/total)})),statistics:{count,total,average:count===0?null:round(total/count),max:count===0?null:Math.max(...values)},complete:count===4});
 }else expect(r.payload.extras?.chart).toBeUndefined();
}
test('A02 fixed graph, exact installed extension sources and read-only source boundary',async({request})=>{
 expect(await get(request,'healthz')).toEqual({status:'ok',app:'chart-lab',mode:'local'});
 const d=await get(request,'definition'),source=await get(request,'source');
 expect(d.nodes).toEqual(nodes.map(id=>({id,isTerminal:id===90})));
 expect(d.edges).toEqual(edges.map((id,i)=>({id,fromNode:nodes[i],toNode:nodes[i+1]})));expect(d.conditions).toEqual([]);
 expect(d.initialContext).toEqual({dataset:'production'});expect(d.extension.modes).toEqual(['base','plugin']);
 expect(source.checksum).toBe(d.checksum);expect(source.extensionChecksum).toBe(d.extensionChecksum);
 expect(source.json).toBe(readFileSync(resolve('../../chart-lab/graphs/chart-lab.v1.json'),'utf8'));
 expect(Object.keys(source.files)).toEqual(['chart-plugin.json','ChartPlugin.php','ChartPayloadHook.php','PluginRegistration.php']);
 for(const [name,data] of Object.entries(source.files))expect(data).toBe(readFileSync(resolve('../../chart-lab/backend/src',name),'utf8'));
 expect(source.dsl).toContain('chart-lab');expect(source.dsl).toContain('department_a');
 await get(request,'source?file=../index.php',400);
 await get(request,'definition?graph=other',400);
});
test('A02 real same-graph contrast, incremental charts, zero versus absent, terminal and reload',async({request,baseURL,playwright})=>{
 const origin={Origin:new URL(baseURL!).origin},other=await playwright.request.newContext({baseURL});
 try{
  const w=await get(request,'workspace'),v=await get(other,'workspace');
  expect(w.workspaceId).not.toBe(v.workspaceId);expect(await get(request,'run')).toEqual({run:null});
  const quantities=[120,280,190,260],hist:any[]=[];
  let b=(await post(other,'run/start',{workspaceId:v.workspaceId,lang:'en',mode:'base'},origin)).run;
  let r=(await post(request,'run/start',{workspaceId:w.workspaceId,lang:'en',mode:'plugin'},origin)).run;
  for(let i=0;i<=4;i++){
   const values=quantities.slice(0,i);verify(b,'base',values,'en');verify(r,'plugin',values,'en');
   expect(b.state).toEqual(r.state);const payload=structuredClone(r.payload);delete payload.extras.chart;if(Object.keys(payload.extras).length===0)payload.extras=null;expect(payload).toEqual(b.payload);
   const es=(await get(request,'run?lang=es')).run;verify(es,'plugin',values,'es');expect(es.state).toEqual(r.state);expect(es.revision).toBe(r.revision);expect(es.payload.extras.chart).toEqual(r.payload.extras.chart);
   expect((await post(request,'run/start',{workspaceId:w.workspaceId,lang:'en',mode:'plugin'},origin)).run).toEqual(r);
   hist.push(r);
   if(i===4)break;
   b=(await post(other,'run/choose',{...id(b),edgeId:edges[i],quantity:quantities[i]},origin)).run;
   r=(await post(request,'run/choose',{...id(r),edgeId:edges[i],quantity:quantities[i]},origin)).run;
  }
  expect(r.payload.extras.chart.statistics).toEqual({count:4,total:850,average:212.5,max:280});
  expect(await post(request,'run/start',{workspaceId:w.workspaceId,lang:'en',mode:'base'},origin,409)).toEqual({error:'mode_changed'});
  expect((await get(request,'run')).run).toEqual(r);
  const old=r;
  r=(await post(request,'run/reset',{...id(r),mode:'plugin'},origin)).run;
  expect(r.runId).not.toBe(old.runId);verify(r,'plugin',[],'en');
  for(let i=0;i<4;i++){r=(await post(request,'run/choose',{...id(r),edgeId:edges[i],quantity:0},origin)).run;verify(r,'plugin',Array(i+1).fill(0),'en');}
  expect(r.payload.extras.chart.series.every((v:any)=>v.sharePercent===null)).toBe(true);
  r=(await post(request,'run/reset',{...id(r),mode:'base'},origin)).run;verify(r,'base',[],'en');
  expect((await get(other,'run')).run).toEqual(b);
 }finally{await other.dispose();}
});
test('A02 strict mutation limits, revision-bound modes, concurrent commits and app isolation',async({request,baseURL,playwright})=>{
 const origin={Origin:new URL(baseURL!).origin},other=await playwright.request.newContext({baseURL});
 try{
  const w=await get(request,'workspace'),v=await get(other,'workspace');
  const r=(await post(request,'run/start',{workspaceId:w.workspaceId,lang:'en',mode:'plugin'},origin)).run;
  const choose={...id(r),edgeId:101,quantity:12};
  for(const quantity of [-1,1001,1.5,'12',true,null])await post(request,'run/choose',{...choose,quantity},origin,400);
  await post(request,'run/choose',{...choose,mode:'base'},origin,400);
  await post(request,'run/choose',{...choose,candidate:{department_d:12}},origin,400);
  await post(request,'run/choose',{...choose,edgeId:201},origin,400);
  await post(request,'run/choose',choose,{},403);
  await post(request,'run/choose',{...choose,workspaceId:v.workspaceId},origin,409);
  await post(other,'run/choose',{...choose,workspaceId:v.workspaceId},origin,404);
  await post(request,'run/reset',{...id(r),mode:'other'},origin,400);
  expect((await get(request,'run')).run).toEqual(r);
  const oldApps=[];
  for(const name of ['graph-basics','labels-metadata','terminal-outputs','context-conditions','custom-rules']){
   const ws=await (await request.get('/'+name+'/api/workspace')).json();const res=await request.post('/'+name+'/api/run/start',{data:{workspaceId:ws.workspaceId,lang:'en'},headers:origin});expect(res.ok()).toBe(true);oldApps.push([name,(await res.json()).run]);
  }
  const both=await Promise.all([request.post(p+'run/choose',{data:choose,headers:origin}),request.post(p+'run/choose',{data:{...choose,quantity:24},headers:origin})]);
  expect(both.map(x=>x.status()).sort()).toEqual([200,409]);
  const committed=(await get(request,'run')).run;expect([12,24]).toContain(committed.state.context.department_a);verify(committed,'plugin',[committed.state.context.department_a],'en');
  const fresh=(await post(request,'run/reset',{...id(committed),mode:'base'},origin)).run;verify(fresh,'base',[],'en');
  await post(request,'run/choose',{...id(committed),edgeId:201,quantity:1},origin,404);
  for(const [name,old] of oldApps)expect((await (await request.get('/'+name+'/api/run')).json()).run).toEqual(old);
 }finally{await other.dispose();}
});
