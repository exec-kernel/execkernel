import { test, expect, type APIRequestContext } from '@playwright/test';
const prefix='/support/api/';
const pace=()=>new Promise<void>(r=>setTimeout(r,310));
const origin=(baseURL?:string)=>({Origin:new URL(baseURL!).origin});
async function get(client:APIRequestContext,path:string){
 await pace();const r=await client.get(prefix+path);expect(r.status(),path+' '+await r.text()).toBe(200);return r.json();
}
async function post(client:APIRequestContext,path:string,data:object,headers:Record<string,string>,status:number){
 await pace();const r=await client.post(prefix+path,{data,headers});
 expect(r.status(),path+' '+await r.text()).toBe(status);return r.json();
}
function identity(c:any,lang='en'){return {caseId:c.caseId,revision:c.revision,lang};}
function allowed(c:any):number[]{return c.payload.edges.filter((e:any)=>e.availability==='available').map((e:any)=>e.id).sort((a:number,b:number)=>a-b);}
async function start(client:APIRequestContext,scenarioId:string,h:Record<string,string>,lang='en'){
 return (await post(client,'case',{scenarioId,lang},h,201)).case;
}
async function next(client:APIRequestContext,c:any,edgeId:number,h:Record<string,string>,lang='en'){
 return (await post(client,'case/next',{...identity(c,lang),edgeId},h,200)).case;
}
test('Support public catalog, graph, input allowlists and origin',async({request,baseURL})=>{
 const h=origin(baseURL);
 const catalog=await get(request,'scenarios');
 expect(catalog.scenarios).toHaveLength(7);
 expect(JSON.stringify(catalog)).not.toMatch(/wifi_connected|operator_incident|connection_restored|router_online|dns_ok/);
 expect(await get(request,'case')).toEqual({case:null,recovery:null});
 const graph=await get(request,'inspection?lang=es');
 expect(graph.provenance).toBe('sdk-inspect');expect(graph.graphCode).toBe('technical-support');
 expect(graph.graph.nodes).toHaveLength(12);expect(graph.graph.edges).toHaveLength(19);expect(graph.state).toBeUndefined();
 expect((await request.get(prefix+'inspection?sessionId=forged')).status()).toBe(400);
 await post(request,'case',{scenarioId:'wifi-reconnect',lang:'en'},h,409);
 await get(request,'workspace');
 await post(request,'case',{scenarioId:'wifi-reconnect',lang:'en'},{},403);
 await post(request,'case',{scenarioId:'wifi-reconnect',lang:'en'},{Origin:'https://invalid.example'},403);
 for(const field of [{context:{scope:'network'}},{facts:{scope:'network'}},{sessionId:'forged'},{graphCode:'other'},{snapshot:{}}]){
  await post(request,'case',{scenarioId:'wifi-reconnect',lang:'en',...field},h,400);
 }
 await post(request,'case',{scenarioId:'not-a-case',lang:'en'},h,404);
 await post(request,'case',{scenarioId:'wifi-reconnect',lang:'fr'},h,400);
 expect(await get(request,'case')).toEqual({case:null,recovery:null});
});
test('Support real cycle rejection, state recovery, language and terminal',async({request,baseURL})=>{
 const h=origin(baseURL);await get(request,'workspace');
 let c=await start(request,'device-persistent',h);
 expect(c.state.nodeId).toBe(10);expect(allowed(c)).toEqual([101]);
 expect(c.caseId).toMatch(/^[a-f0-9]{32}$/);expect(c.revision).toMatch(/^[a-f0-9]{64}$/);
 expect(JSON.stringify(c)).not.toMatch(/sessionId|session_id|engine_id|token_hash|api-token/);
 const first=c;
 expect(await post(request,'case/next',{...identity(c),edgeId:102},h,422)).toEqual({error:'transition_rejected',ekCode:'EK-SEC-NAV-002'});
 expect((await get(request,'case')).case).toEqual(first);
 c=await next(request,c,101,h,'es');
 expect(c.payload.title).toBe('Comprobar el dispositivo y el Wi-Fi');
 expect((await get(request,'case?lang=en')).case.revision).toBe(c.revision);
 await post(request,'case/next',{...identity(first),edgeId:101},h,409);
 await post(request,'case/next',{...identity(c),edgeId:201,context:{wifi_connected:true}},h,400);
 c=await next(request,c,201,h);c=await next(request,c,211,h);
 expect(allowed(c)).toEqual([502,504]);
 c=await next(request,c,502,h);
 expect(c.state.nodeId).toBe(20);expect(allowed(c)).toEqual([203]);
 expect(c.payload.edges.find((e:any)=>e.id===201)).toMatchObject({availability:'blocked',disabledReason:'cycle_blocked'});
 const before=c;
 expect(await post(request,'case/next',{...identity(c),edgeId:201},h,422)).toEqual({error:'transition_rejected',ekCode:'EK-SEC-CYC-001'});
 expect((await get(request,'case')).case).toEqual(before);
 const ins=await get(request,'inspection');
 expect(ins.provenance).toBe('active-session');expect(ins.state).toEqual(c.state);expect(ins.payload).toEqual(c.payload);
 expect(JSON.stringify(ins)).not.toMatch(/sessionId|session_id|engine_id|api-token/);
 c=await next(request,c,203,h,'es');
 expect(c.state.isTerminal).toBe(true);expect(c.state.nodeId).toBe(93);
 expect(c.state.history.edges).toEqual([101,201,211,502,203]);
 expect(c.payload.outputs[0].lang).toBe('es');
 await post(request,'case/next',{...identity(c),edgeId:203},h,409);
 await post(request,'case',{scenarioId:'dns-refresh',lang:'en'},h,409);
 await post(request,'workspace/reset',{},h,200);
 expect(await get(request,'case')).toEqual({case:null,recovery:null});
});
test('Support network and operator scenarios through the BFF',async({request,baseURL})=>{
 test.setTimeout(45000);const h=origin(baseURL);await get(request,'workspace');
 for(const row of [
 ['wifi-reconnect',[101,201,211,501],90],
 ['dns-refresh',[101,202,401,411,501],90],
 ['router-restart',[102,302,321,501],90],
 ['operator-incident',[102,301,311],92],
 ['network-persistent',[102,302,321,503,304],93],
 ['dns-ok',[102,303,402,501],90]
 ] as const){
  let c=await start(request,row[0],h);
  for(const edge of row[1])c=await next(request,c,edge,h);
  expect(c.state.nodeId).toBe(row[2]);expect(c.state.isTerminal).toBe(true);
  expect(c.state.history.edges).toEqual([...row[1]]);
  await post(request,'workspace/reset',{},h,200);
 }
});
test('Support ownership, reset and concurrent starts and transitions',async({playwright,baseURL})=>{
 const h=origin(baseURL),a=await playwright.request.newContext({baseURL}),b=await playwright.request.newContext({baseURL});
 try{
  await get(a,'workspace');await get(b,'workspace');
  const both=await Promise.all([1,2].map(()=>a.post(prefix+'case',{headers:h,data:{scenarioId:'wifi-reconnect',lang:'en'}})));
  expect(both.map(r=>r.status()).sort()).toEqual([201,409]);
  const one=(await get(a,'case')).case,two=await start(b,'dns-refresh',h);
  await post(b,'case/next',{...identity(one),edgeId:101},h,404);
  const attempt={...identity(one),edgeId:101};
  const nexts=await Promise.all([1,2].map(()=>a.post(prefix+'case/next',{headers:h,data:attempt})));
  expect(nexts.map(r=>r.status()).sort()).toEqual([200,409]);
  const actual=(await get(a,'case')).case;expect(actual.state.history.edges).toEqual([101]);
  await post(a,'case/next',attempt,h,409);
  await post(a,'workspace/reset',{},h,200);
  expect((await get(a,'case')).case).toBeNull();expect((await get(b,'case')).case).toEqual(two);
  await post(a,'case/next',{...identity(one),edgeId:101},h,404);
 }finally{await a.dispose();await b.dispose();}
});
