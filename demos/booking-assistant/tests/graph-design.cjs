// Real frozen SDK/API, fixture facts from trusted test only. No clock manipulation or API changes.
const assert=require('node:assert/strict');
const {readFileSync}=require('node:fs');
const {ExecKernelClient,ExecKernelError}=require('/app/booking-assistant/node_modules/@execkernel/sdk');
const fixture=JSON.parse(process.env.BOOKING_FIXTURES_JSON);
const token=readFileSync('/run/showcase/api-token','utf8').trim();
const make=lang=>new ExecKernelClient({baseUrl:'http://showcase-engine-http:8081',flowId:'booking-assistant',apiKey:token,lang});
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
const call=async fn=>{await sleep(120);return fn();};
const now=()=>Math.floor(Date.now()/1000);
const stable=s=>JSON.parse(JSON.stringify(s.state));
const allowed=s=>s.currentNode.edges.filter(e=>e.availability==='available').map(e=>e.id).sort((a,b)=>a-b);
const root=service=>({service_code:service,slot_id:'',slot_start_epoch:0,slot_service_available:false,lead_seconds:-1,slot_reselected:false});
const seen=new Set(),terminals=new Set(),open=new Map();
let rejections=0,resumes=0;
async function start(service,lang='en'){
 const s=await call(()=>make(lang).startSession(root(service)));
 assert.ok(s.sessionId);assert.equal(s.currentNode.nodeId,10);
 assert.ok(Number.isSafeInteger(s.state.created_at));assert.ok(s.state.created_at>0);
 open.set(s.sessionId,lang);return s;
}
function candidate(s,id,revised=false){
 const row=fixture.slots.find(x=>x.id===id);assert.ok(row);
 const date=new Date(s.state.created_at*1000);date.setUTCHours(0,0,0,0);
 const [h,m]=row.time_utc.split(':').map(Number);
 const epoch=Math.floor(date.getTime()/1000)+row.day_offset*86400+h*3600+m*60;
 return {slot_id:id,slot_start_epoch:epoch,slot_service_available:row.available_services.includes(s.context.service_code),lead_seconds:epoch-now(),slot_reselected:revised};
}
async function restore(s,lang=open.get(s.sessionId)){
 const t=await call(()=>make(lang).restoreSession(s.sessionId));resumes++;
 assert.equal(t.sessionId,s.sessionId);return t;
}
async function reject(s,edge,updates={},code='EK-SEC-NAV-002'){
 const before=stable(s);
 await assert.rejects(call(()=>s.selectEdge(edge,updates)),e=>e instanceof ExecKernelError&&e.ekCode===code,`expected ${code} on edge ${edge}`);
 const restored=await restore(s);assert.deepEqual(stable(restored),before);rejections++;return restored;
}
async function move(s,edge,updates={}){
 const history=[...s.history.edges,edge],service=s.context.service_code;
 const target=s.currentNode.edges.find(e=>e.id===edge).to;
 await call(()=>s.selectEdge(edge,updates));seen.add(edge);
 const t=await restore(s);assert.deepEqual(t.history.edges,history);assert.equal(t.context.service_code,service);assert.equal(t.currentPayload.nodeId,target);
 return t;
}
async function end(s,node){
 assert.equal(s.currentPayload.type,'terminal');assert.equal(s.currentPayload.nodeId,node);terminals.add(node);
 const lang=open.get(s.sessionId),other=lang==='en'?'es':'en';
 assert.equal(s.currentPayload.outputs[0].lang,lang);
 const before=stable(s);const translated=await restore(s,other);
 assert.deepEqual(stable(translated),before);assert.equal(translated.currentPayload.outputs[0].lang,other);
 assert.equal(await call(()=>make(lang).destroy(s.sessionId)),true);open.delete(s.sessionId);
}
async function selected(s,id,revised=false){
 const patch=candidate(s,id,revised);
 assert.ok(patch.slot_service_available&&patch.lead_seconds>=86400);
 const t=await move(s,revised?301:101,patch);
 for(const [key,value] of Object.entries(patch))assert.equal(t.context[key],value);
 return t;
}
async function main(){
 assert.equal(fixture.timezone,'UTC');assert.equal(fixture.services.length,3);assert.equal(fixture.slots.length,12);
 const graph=await call(()=>make('en').inspect());
 assert.equal(graph.nodes.length,7);assert.equal(graph.edges.length,13);assert.equal(graph.labels.length,26);
 // Begin the four expiry sessions first; other real routes run while the real clock advances.
 const expiry=[];
 let x=await start('oil-service');expiry.push([x,103,101,candidate(x,'D2-0900')]);
 x=await selected(await start('vehicle-check','es'),'D2-0900');expiry.push([x,204,201,{}]);
 x=await selected(await start('diagnostics'),'D3-0900');x=await move(x,202);expiry.push([x,303,301,candidate(x,'D2-0900',true)]);
 x=await selected(await start('oil-service','es'),'D2-0900');x=await move(x,202);x=await selected(x,'D3-0900',true);expiry.push([x,403,401,{}]);
 for(const [s,close] of expiry){assert.ok(!allowed(s).includes(close));await reject(s,close);}
 let s=await start('oil-service');
 assert.deepEqual(allowed(s),[102]);await reject(s,101);
 const soon=candidate(s,'D0-0900');assert.ok(soon.lead_seconds<86400);
 s=await reject(s,101,soon);
 const unavailable=candidate(s,'D2-1100');assert.equal(unavailable.slot_service_available,false);assert.ok(unavailable.lead_seconds>=86400);
 s=await reject(s,101,unavailable);
 const mismatch=candidate(s,'D3-1500');assert.equal(mismatch.slot_service_available,false);
 s=await reject(s,101,mismatch);
 // Exact lead boundary tested as trusted numeric facts, not as a fabricated server clock.
 const patch=candidate(s,'D2-0900');
 s=await reject(s,101,{...patch,lead_seconds:86399});
 s=await move(s,101,{...patch,lead_seconds:86400});
 assert.deepEqual(allowed(s),[201,202,203]);
 s=await reject(s,201,{lead_seconds:86399});assert.equal(s.context.lead_seconds,86400);
 s=await move(s,201,{lead_seconds:86400});await end(s,90);
 console.log('BOOKING_LEAD_BOUNDARY_AND_UNAVAILABLE_PASS');
 s=await start('diagnostics','es');s=await selected(s,'D2-0900');
 const before=stable(s);const translated=await restore(s,'en');assert.deepEqual(stable(translated),before);assert.equal(translated.currentNode.nodeId,20);
 s=await move(s,202);assert.deepEqual(allowed(s),[302]);
 s=await reject(s,301,candidate(s,'D3-0900',false));
 s=await selected(s,'D3-0900',true);assert.deepEqual(allowed(s),[401,402]);
 s=await reject(s,202,{},'EK-SEC-NAV-001');
 s=await move(s,401,{lead_seconds:s.context.slot_start_epoch-now()});await end(s,90);
 console.log('BOOKING_RESELECT_AND_RESUME_PASS');
 for(const [node,edge] of [[10,102],[20,203],[30,302],[40,402]]){
  s=await start('vehicle-check',node%20===0?'es':'en');
  if(node>=20)s=await selected(s,'D2-0900');
  if(node>=30)s=await move(s,202);
  if(node>=40)s=await selected(s,'D3-0900',true);
  assert.equal(s.currentNode.nodeId,node);
  s=await move(s,edge);await end(s,92);
 }
 console.log('BOOKING_CANCEL_ALL_STAGES_PASS');
 // Same synthetic slot can be chosen independently. There is no inventory lock or real appointment.
 const a=await selected(await start('oil-service'),'D3-0900'),b=await selected(await start('oil-service'),'D3-0900');
 const bBefore=stable(b);const aEnd=await move(a,201,{lead_seconds:a.context.slot_start_epoch-now()});
 await end(aEnd,90);assert.deepEqual(stable(await restore(b)),bBefore);
 await end(await move(b,201,{lead_seconds:b.context.slot_start_epoch-now()}),90);
 console.log('BOOKING_NO_INVENTORY_LOCK_SESSION_ISOLATION_PASS');
 // Real elapsed time; no fake clock, no TTL change. Poll engine availability rather than trusting host timestamp.
 const deadline=performance.now()+150000;
 for(const [original,close,action,updates] of expiry){
  let current=await restore(original);
  while(!allowed(current).includes(close)){
   if(performance.now()>deadline)throw new Error('real session_age did not expire');
   await sleep(900);current=await restore(current);
  }
  assert.equal(current.currentPayload.type,'node');assert.deepEqual(stable(current),stable(original));
  assert.ok(!allowed(current).includes(action));
  const blocked=current.currentNode.edges.find(e=>e.id===action);
  assert.equal(blocked.availability,'blocked');
  // Root/reselect also have context conditions; provide an otherwise valid slot candidate.
  // Review/confirmation has a valid committed candidate.
  current=await reject(current,action,updates);
  current=await move(current,close);await end(current,91);
  console.log('BOOKING_REAL_EXPIRY_PASS',original.currentNode.nodeId,close);
 }
 assert.deepEqual([...seen].sort((a,b)=>a-b),graph.edges.map(e=>e.id).sort((a,b)=>a-b));
 assert.deepEqual([...terminals].sort(),[90,91,92]);
 console.log('BOOKING_GRAPH_DESIGN_PASS',seen.size,terminals.size,'rejections',rejections,'resumes',resumes);
}
main().catch(e=>{console.error(e instanceof assert.AssertionError?e.message:e.name+': '+(e.ekCode??e.message));process.exitCode=1;}).finally(async()=>{
 for(const [id,lang] of open){try{await call(()=>make(lang).destroy(id));}catch{process.exitCode=1;}}
});
