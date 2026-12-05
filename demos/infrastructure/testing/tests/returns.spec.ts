import { test, expect, type APIRequestContext } from '@playwright/test';

const prefix='/returns/api/';
// Stay below the real gateway's 30 req/s limit during long sequential scenario loops.
const pace=()=>new Promise<void>(resolve=>setTimeout(resolve,45));
test.beforeEach(async()=>{await new Promise<void>(resolve=>setTimeout(resolve,350));});
const startInput={orderId:'RC-1042',itemId:'1042-A',lang:'en'};
function origin(baseURL:string|undefined){return {Origin:new URL(baseURL!).origin};}
function available(payload:any):number[]{return payload.edges.filter((e:any)=>e.availability==='available').map((e:any)=>e.id).sort((a:number,b:number)=>a-b);}
function keys(c:any){return {caseId:c.caseId,revision:c.revision,lang:'en'};}
async function open(client:APIRequestContext){
  await pace();const r=await client.get(prefix+'workspace');expect(r.status(),'workspace '+await r.text()).toBe(200);return r.json();
}
async function read(client:APIRequestContext,lang='en'){
  await pace();const r=await client.get(prefix+'case?lang='+lang);expect(r.status(),'case '+await r.text()).toBe(200);return (await r.json()).case;
}
async function post(client:APIRequestContext,path:string,data:object,headers:Record<string,string>,status:number){
  await pace();const r=await client.post(prefix+path,{data,headers});
  expect(r.status(),path+' '+await r.text()).toBe(status);return r.json();
}
async function next(client:APIRequestContext,c:any,edgeId:number,headers:Record<string,string>,reason?:string){
  return (await post(client,'case/next',{...keys(c),edgeId,...(reason===undefined?{}:{reason})},headers,200)).case;
}
test('Returns catalog is synthetic and read-only; inputs and mutation origins are allowlisted',async({request,baseURL})=>{
  const h=origin(baseURL);
  const catalog=await (await request.get(prefix+'orders')).json();
  expect(catalog.orders).toHaveLength(6);
  expect(catalog.orders.flatMap((o:any)=>o.items)).toHaveLength(7);
  expect(catalog.simulationClock).toBe('2026-11-20T12:00:00Z');
  expect(JSON.stringify(catalog)).not.toMatch(/ordinary_returnable|exception_available|replacement_available/);
  expect(await read(request)).toBeNull();
  expect((await request.get(prefix+'inspection?lang=en')).ok()).toBe(true);
  const empty=await (await request.get(prefix+'inspection')).json();
  expect(empty.provenance).toBe('sdk-inspect');expect(empty.graph.nodes).toHaveLength(12);expect(empty.graph.edges).toHaveLength(15);expect(empty.state).toBeUndefined();
  expect((await request.get(prefix+'inspection?sessionId=forged')).status()).toBe(400);
  await post(request,'case',startInput,h,409);
  await open(request);
  await post(request,'case',startInput,{},403);
  await post(request,'case',startInput,{Origin:'https://invalid.example'},403);
  await post(request,'case',{...startInput,context:{replacement_available:true}},h,400);
  await post(request,'case',{...startInput,price_minor:1},h,400);
  await post(request,'case',{...startInput,delivered_at:0},h,400);
  await post(request,'case',{...startInput,lang:'fr'},h,400);
  await post(request,'case',{...startInput,itemId:'1031-A'},h,404);
  const plain=await request.post(prefix+'case',{headers:{...h,'Content-Type':'text/plain'},data:'{}'});
  expect(plain.status()).toBe(415);
  expect(await read(request)).toBeNull();
});
test('Returns candidate preview and rejected decisions preserve exact revision, state and history',async({request,baseURL})=>{
  const h=origin(baseURL);await open(request);
  const c=(await post(request,'case',startInput,h,201)).case;
  expect(c.state.nodeId).toBe(10);
  expect(available(c.payload)).toEqual([]);
  expect(c.caseId).toMatch(/^[a-f0-9]{32}$/);expect(c.revision).toMatch(/^[a-f0-9]{64}$/);
  expect(JSON.stringify(c)).not.toMatch(/session_id|sessionId|engine_id|api-token|token_hash/);
  const p=await post(request,'case/preview',{...keys(c),reason:'changed_mind'},h,200);
  expect(p.provenance).toBe('candidate-preview');expect(available(p.payload)).toEqual([101]);
  expect(p.revision).toBe(c.revision);
  const q=await post(request,'case/preview',{...keys(c),reason:'defective'},h,200);
  expect(available(q.payload)).toEqual([102]);
  expect(await read(request)).toEqual(c);
  const bad=await post(request,'case/next',{...keys(c),edgeId:102,reason:'changed_mind'},h,422);
  expect(bad).toEqual({error:'transition_rejected',ekCode:'EK-SEC-NAV-002'});
  expect(await read(request)).toEqual(c);
  const a=await next(request,c,101,h,'changed_mind');
  expect(a.state.nodeId).toBe(20);expect(a.state.context.reason).toBe('changed_mind');expect(a.revision).not.toBe(c.revision);
  expect(available(a.payload)).toEqual([201]);
  await post(request,'case/next',{...keys(c),edgeId:101,reason:'changed_mind'},h,409);
  await post(request,'case/preview',{...keys(a),reason:'defective'},h,409);
  await post(request,'case/next',{...keys(a),edgeId:202},h,422);
  await post(request,'case/next',{...keys(a),edgeId:201,reason:'defective'},h,400);
  expect(await read(request)).toEqual(a);
  const b=await next(request,a,201,h);
  expect(available(b.payload)).toEqual([401,402]);
  const end=await next(request,b,401,h);
  expect(end.state.isTerminal).toBe(true);expect(end.state.nodeId).toBe(90);
  expect(end.state.history.edges).toEqual([101,201,401]);
  expect((await read(request,'es')).payload.title).toBe('Solicitud de devolución aceptada');
  expect((await read(request,'es')).revision).toBe(end.revision);
  await post(request,'case/next',{...keys(end),edgeId:401},h,409);
  await post(request,'case',startInput,h,409);
  const ins=await (await request.get(prefix+'inspection')).json();
  expect(ins.provenance).toBe('active-session');expect(ins.state).toEqual(end.state);expect(ins.payload).toEqual(end.payload);
  expect(ins.graph.nodes).toHaveLength(12);expect(ins.graph.edges).toHaveLength(15);
  expect(JSON.stringify(ins)).not.toMatch(/sessionId|engine_id|api-token/);
});
test('Returns fixtures cover ordinary, exception, restriction, repair and late defect via HTTP',async({playwright,baseURL})=>{
  const h=origin(baseURL);
  const examples=[
    ['RC-1042','1042-B','changed_mind',101,201,[401],401,90],
    ['RC-1031','1031-A','changed_mind',101,202,[502],502,95],
    ['RC-1028','1028-A','changed_mind',101,202,[501],501,93],
    ['RC-1040','1040-A','changed_mind',101,203,[],null,95],
    ['RC-1042','1042-A','defective',102,301,[601,602,603],601,91],
    ['RC-1015','1015-A','defective',102,301,[602,603],602,92],
    ['RC-1003','1003-A','defective',102,302,[701],701,93]
  ] as const;
  for(const [orderId,itemId,reason,first,gate,choices,last,terminal] of examples){
    const client=await playwright.request.newContext({baseURL});
    try{
      await open(client);let c=(await post(client,'case',{orderId,itemId,lang:'en'},h,201)).case;
      c=await next(client,c,first,h,reason);expect(available(c.payload)).toEqual([gate]);
      c=await next(client,c,gate,h);
      if(last!==null){expect(available(c.payload)).toEqual([...choices]);c=await next(client,c,last,h);}
      expect(c.state.nodeId).toBe(terminal);expect(c.state.isTerminal).toBe(true);
      expect(c.payload.outputs).toHaveLength(1);
      expect(await read(client)).toEqual(c);
      const reset=await client.post(prefix+'workspace/reset',{headers:h});expect(reset.ok()).toBeTruthy();
      expect(await read(client)).toBeNull();
    }finally{await client.dispose();}
  }
});
test('Returns case ownership isolates visitors and reset removes only the owner case',async({playwright,baseURL})=>{
  const h=origin(baseURL);const a=await playwright.request.newContext({baseURL});const b=await playwright.request.newContext({baseURL});
  try{
    const wa=await open(a);const wb=await open(b);
    const one=(await post(a,'case',startInput,h,201)).case;
    const two=(await post(b,'case',{orderId:'RC-1015',itemId:'1015-A',lang:'en'},h,201)).case;
    expect(wa.workspaceId).not.toBe(wb.workspaceId);expect(one.caseId).not.toBe(two.caseId);
    await post(b,'case/preview',{...keys(one),reason:'defective'},h,404);
    await post(b,'case/next',{...keys(one),edgeId:101,reason:'changed_mind'},h,404);
    expect(await read(b)).toEqual(two);expect(await read(a)).toEqual(one);
    expect((await a.post(prefix+'workspace/reset',{headers:h})).ok()).toBe(true);
    expect(await read(a)).toBeNull();expect(await read(b)).toEqual(two);
    await post(a,'case/next',{...keys(one),edgeId:101,reason:'changed_mind'},h,404);
    const replacement=(await post(a,'case',startInput,h,201)).case;
    expect(replacement.caseId).not.toBe(one.caseId);
  }finally{await a.dispose();await b.dispose();}
});
test('Returns concurrent submissions and lost response reconcile through persisted revision',async({request,baseURL})=>{
  const h=origin(baseURL);await open(request);
  const starts=await Promise.all([1,2].map(()=>request.post(prefix+'case',{headers:h,data:startInput})));
  expect(starts.map(r=>r.status()).sort()).toEqual([201,409]);
  const c=await read(request);
  const attempt={...keys(c),edgeId:101,reason:'changed_mind'};
  // Simulate a caller that loses the successful response and submits the same stale request.
  const results=await Promise.all([1,2].map(()=>request.post(prefix+'case/next',{headers:h,data:attempt})));
  expect(results.map(r=>r.status()).sort()).toEqual([200,409]);
  const actual=await read(request);expect(actual.state.nodeId).toBe(20);
  expect(actual.state.history.edges).toEqual([101]);
  await post(request,'case/next',attempt,h,409);
  expect(await read(request)).toEqual(actual);
});
