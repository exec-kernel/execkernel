import {test,expect,type APIRequestContext} from '@playwright/test';
const prefix='/booking/api/';
const pace=()=>new Promise<void>(r=>setTimeout(r,250));
const origin=(baseURL?:string)=>({Origin:new URL(baseURL!).origin});
async function get(c:APIRequestContext,path:string,status=200){
 await pace();const r=await c.get(prefix+path);expect(r.status(),path+' '+await r.text()).toBe(status);return r.json();
}
async function post(c:APIRequestContext,path:string,data:object,headers:Record<string,string>,status=200){
 await pace();const r=await c.post(prefix+path,{data,headers});expect(r.status(),path+' '+await r.text()).toBe(status);return r.json();
}
const read=(c:APIRequestContext,lang='en')=>get(c,'case?lang='+lang);
const start=async(c:APIRequestContext,id:string,h:Record<string,string>,lang='en')=>(await post(c,'case',{serviceId:id,lang},h,201)).case;
const action=(c:any,edgeId:number,extra:object={})=>({caseId:c.caseId,revision:c.revision,edgeId,lang:'en',...extra});
const next=async(c:APIRequestContext,cs:any,e:number,h:Record<string,string>,extra:object={})=>(await post(c,'case/next',action(cs,e,extra),h)).case;
const allowed=(c:any)=>c.payload.edges.filter((e:any)=>e.availability==='available').map((e:any)=>e.id).sort((a:number,b:number)=>a-b);
const safe=(x:unknown)=>expect(JSON.stringify(x)).not.toMatch(/sessionId|session_id|engine_id|owner_hash|token_hash|api-token/);
test('Booking catalog, strict inputs, Origin and real graph before start',async({request,baseURL})=>{
 test.setTimeout(45000);const h=origin(baseURL),catalog=await get(request,'services');
 expect(catalog.timezone).toBe('UTC');expect(catalog.services.map((s:any)=>s.id)).toEqual(['oil-service','vehicle-check','diagnostics']);
 expect(catalog.services.map((s:any)=>s.duration_minutes)).toEqual([45,60,90]);
 expect(catalog.policy).toEqual({minimumLeadSeconds:86400,windowSeconds:120});expect(catalog.slots).toBeUndefined();safe(catalog);
 const empty=await read(request);expect(empty.case).toBeNull();expect(empty.recovery).toBeNull();expect(Number.isSafeInteger(empty.serverNow)).toBe(true);
 const graph=await get(request,'inspection?lang=es&sample=root');
 expect(graph.graphCode).toBe('booking-assistant');expect(graph.graph.nodes).toHaveLength(7);expect(graph.graph.edges).toHaveLength(13);
 expect(graph.state).toBeUndefined();expect(graph.provenance).toBe('sdk-inspect');safe(graph);
 await get(request,'inspection?flow=forged',400);await get(request,'inspection?sessionId=forged',400);
 await post(request,'case',{serviceId:'oil-service',lang:'en'},h,409);
 await get(request,'workspace');
 await post(request,'case',{serviceId:'oil-service',lang:'en'},{},403);
 await post(request,'case',{serviceId:'oil-service',lang:'en'},{Origin:'https://invalid.example'},403);
 for(const forbidden of [{context:{lead_seconds:999999}},{clock:1},{date:'2026-01-01'},{graphCode:'forged'},{sessionId:'forged'},{snapshot:{}}])
  await post(request,'case',{serviceId:'oil-service',lang:'en',...forbidden},h,400);
 await post(request,'case',{serviceId:'unknown',lang:'en'},h,404);
 await post(request,'case',{serviceId:'oil-service',lang:'fr'},h,400);
 expect((await read(request)).case).toBeNull();
});
test('Booking actual UTC agenda, unavailable slots, candidate/committed facts, confirmation',async({request,baseURL})=>{
 test.setTimeout(45000);const h=origin(baseURL);await get(request,'workspace');let c=await start(request,'oil-service',h);
 expect(c.state.nodeId).toBe(10);expect(c.agenda.slots).toHaveLength(12);
 expect(c.agenda.anchorDate).toBe(new Date(c.createdAt*1000).toISOString().slice(0,10));
 expect(c.state.context).toEqual({service_code:'oil-service',slot_id:'',slot_start_epoch:0,slot_service_available:false,lead_seconds:-1,slot_reselected:false});
 expect(allowed(c)).toEqual([102]);
 const initial=c;
 for(const id of ['D0-0900','D2-1100','D3-1500']){
  expect(await post(request,'case/next',action(c,101,{slotId:id}),h,422)).toEqual({error:'transition_rejected',ekCode:'EK-SEC-NAV-002'});
  expect((await read(request)).case).toEqual(initial);
 }
 await post(request,'case/next',action(c,101),h,400);
 await post(request,'case/next',action(c,101,{slotId:'D2-9999'}),h,404);
 await post(request,'case/next',action(c,101,{slotId:'D2-0900',lead_seconds:999999}),h,400);
 const s=c.agenda.slots.find((x:any)=>x.id==='D2-0900');
 expect(s.offered).toBe(true);expect(s.startEpoch).toBe(Date.parse(s.date+'T09:00:00Z')/1000);
 c=await next(request,c,101,h,{slotId:s.id,lang:'es'});
 expect(c.state.nodeId).toBe(20);expect(c.payload.title).toBe('Revisa tu cita');
 expect(c.state.context.slot_id).toBe(s.id);expect(c.state.context.slot_start_epoch).toBe(s.startEpoch);
 expect(c.state.context.lead_seconds).toBeGreaterThanOrEqual(86400);
 expect(c.agenda).toEqual(initial.agenda);expect(c.createdAt).toBe(initial.createdAt);
 const en=(await read(request)).case;expect(en.revision).toBe(c.revision);expect(en.state).toEqual(c.state);expect(en.agenda).toEqual(c.agenda);
 const inspector=await get(request,'inspection?lang=en');expect(inspector.provenance).toBe('active-session');expect(inspector.state).toEqual(c.state);safe(inspector);
 await post(request,'case/next',action(c,201,{slotId:'D3-0900'}),h,400);
 c=await next(request,c,201,h);expect(c.state.nodeId).toBe(90);expect(c.state.history.edges).toEqual([101,201]);expect(c.payload.outputs[0].content).toContain('simulated');
 expect(c.state.context.lead_seconds).toBeLessThanOrEqual(en.state.context.lead_seconds);safe(c);
 await post(request,'case/next',action(c,102),h,409);
});
test('Booking bounded reselection, cancellation and same-slot independent workspaces',async({playwright,baseURL})=>{
 test.setTimeout(45000);const h=origin(baseURL),a=await playwright.request.newContext({baseURL}),b=await playwright.request.newContext({baseURL});
 try{
  const w=await get(a,'workspace');await get(b,'workspace');
  let c=await start(a,'diagnostics',h),d=await start(b,'diagnostics',h);
  await post(b,'case/next',action(c,101,{slotId:'D2-0900'}),h,404);
  c=await next(a,c,101,h,{slotId:'D2-0900'});d=await next(b,d,101,h,{slotId:'D2-0900'});
  expect(c.state.context.slot_start_epoch).toBe(d.state.context.slot_start_epoch);
  c=await next(a,c,202,h);expect(c.state.nodeId).toBe(30);expect(c.state.context.slot_id).toBe('D2-0900');
  c=await next(a,c,301,h,{slotId:'D3-1500'});
  expect(c.state.nodeId).toBe(40);expect(c.state.context.slot_reselected).toBe(true);
  expect(await post(a,'case/next',action(c,202),h,422)).toEqual({error:'transition_rejected',ekCode:'EK-SEC-NAV-001'});
  c=await next(a,c,401,h);expect(c.state.nodeId).toBe(90);
  expect((await read(b)).case).toEqual(d);
  d=await next(b,d,203,h);expect(d.state.nodeId).toBe(92);
  expect((await post(a,'workspace/reset',{},h)).workspaceId).not.toBe(w.workspaceId);
  expect((await read(a)).case).toBeNull();expect((await read(b)).case).toEqual(d);
 }finally{await a.dispose();await b.dispose();}
});
test('Booking concurrent starts and transitions do not duplicate state',async({request,baseURL})=>{
 test.setTimeout(45000);const h=origin(baseURL);await get(request,'workspace');
 const starts=await Promise.all([request.post(prefix+'case',{data:{serviceId:'oil-service',lang:'en'},headers:h}),request.post(prefix+'case',{data:{serviceId:'oil-service',lang:'en'},headers:h})]);
 expect(starts.map(r=>r.status()).sort()).toEqual([201,409]);
 const c=(await read(request)).case;
 const writes=await Promise.all([request.post(prefix+'case/next',{data:action(c,101,{slotId:'D2-0900'}),headers:h}),request.post(prefix+'case/next',{data:action(c,101,{slotId:'D3-0900'}),headers:h})]);
 expect(writes.map(r=>r.status()).sort()).toEqual([200,409]);expect((await read(request)).case.state.history.edges).toEqual([101]);
});
