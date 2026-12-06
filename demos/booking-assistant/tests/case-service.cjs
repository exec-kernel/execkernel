// Test-only transport/clock injection. The SDK and private engine are real RC2.
const assert=require('node:assert/strict');
const {DatabaseSync}=require('node:sqlite');
const {readFileSync,mkdtempSync,rmSync}=require('node:fs');
const {tmpdir}=require('node:os');
const {join}=require('node:path');
const {BookingService,Problem}=require('/app/booking-assistant/build/case-service.js');
const {parseAgenda,materialize,slotFacts}=require('/app/booking-assistant/build/agenda.js');
const {ExecKernelClient}=require('/app/booking-assistant/node_modules/@execkernel/sdk');
const agenda=parseAgenda(JSON.parse(readFileSync('/app/booking-assistant/fixtures/agenda.v1.json','utf8')));
const apiKey=readFileSync('/run/showcase/api-token','utf8').trim(),baseUrl='http://showcase-engine-http:8081';
const root=mkdtempSync(join(tmpdir(),'booking-case-test-')),path=join(root,'workspace.sqlite');
const realNow=()=>Math.floor(Date.now()/1000);
let ownerNow=1700000000,factNow=null,fault=null,db,s;
const created=new Set(),calls={start:0,next:0,delete:0,read:0};
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
async function injectedFetch(url,init){
 await sleep(130);
 const endpoint=new URL(url).pathname;
 const kind=endpoint.endsWith('/start')?'start':endpoint.endsWith('/next')?'next':init.method==='DELETE'?'delete':'read';
 calls[kind]++;
 if(fault===kind+'-before'){fault=null;throw new Error('Injected transport failure before request');}
 const r=await fetch(url,{...init,signal:AbortSignal.timeout(4000)});
 if(kind==='start'&&r.ok){const j=await r.clone().json();if(j.session_id)created.add(j.session_id);}
 if(fault===kind+'-after'&&r.ok){fault=null;throw new Error('Injected lost response after request');}
 return r;
}
const engine=lang=>new ExecKernelClient({baseUrl,flowId:'booking-assistant',apiKey,lang,fetchImpl:injectedFetch});
function reopen(){if(db)db.close();db=new DatabaseSync(path);s=new BookingService(db,agenda,engine,()=>ownerNow,()=>factNow??realNow());}
const run=fn=>s.run(fn),problem=(fn,status,code,ekCode)=>assert.rejects(fn,e=>e instanceof Problem&&e.status===status&&e.code===code&&(!ekCode||e.ekCode===ekCode));
const rows=()=>db.prepare('SELECT o.engine_id,o.owner_hash,c.service_id,c.phase,c.confirmed_revision,c.intent FROM owned_sessions o JOIN booking_cases c ON c.handle=o.handle').all();
const workspace=async()=> (await run(()=>s.workspace())).token;
const read=(t,l='en')=>run(()=>s.read(t,l));
const start=async(t,service='oil-service')=>(await run(()=>s.start(t,service,'en'))).case;
const next=async(t,c,edge,slot,lang='en')=>(await run(()=>s.next(t,c.caseId,c.revision,edge,lang,slot))).case;
const reset=async(t,ack=false)=>(await run(()=>s.reset(t,ack))).token;
const getSlot=(c,id)=>c.agenda.slots.find(x=>x.id===id);
const available=c=>c.payload.edges.filter(e=>e.availability==='available').map(e=>e.id).sort((a,b)=>a-b);
async function main(){
 reopen();
 const midnight=Date.parse('2026-12-31T23:59:59Z')/1000;
 const calendar=materialize(agenda,'oil-service',midnight);
 assert.equal(calendar.anchorDate,'2026-12-31');
 assert.equal(calendar.slots.find(x=>x.id==='D1-0900').date,'2027-01-01');
 assert.equal(calendar.slots.find(x=>x.id==='D1-0900').startEpoch,Date.parse('2027-01-01T09:00:00Z')/1000);
 assert.equal(calendar.slots.find(x=>x.id==='D2-1100').offered,false);
 assert.equal(calendar.slots.find(x=>x.id==='D3-1500').offered,false);
 console.log('BOOKING_UTC_ANCHOR_YEAR_BOUNDARY_PASS');
 // Prepare two real expiry cases early. Only the engine's clock governs session_age.
 const expiryToken=await workspace(),ambiguousToken=await workspace();
 let exp=await start(expiryToken);exp=await next(expiryToken,exp,101,'D3-0900');
 let amb=await start(ambiguousToken);amb=await next(ambiguousToken,amb,101,'D3-0900');
 fault='next-before';
 await problem(()=>next(ambiguousToken,amb,201),503,'case_reconciliation_required');
 const expiryBaseline=exp,ambBaseline=amb;
 let t=await workspace();
 fault='start-after';
 const count=calls.start;
 await problem(()=>start(t),503,'start_uncertain');
 reopen();assert.equal((await read(t)).recovery,'start_uncertain');
 assert.equal((await read(t)).case,null);
 await problem(()=>start(t),409,'start_uncertain');assert.equal(calls.start,count+1);
 await problem(()=>reset(t),409,'start_uncertain');
 t=await reset(t,true);
 assert.equal(db.prepare('SELECT abandoned FROM booking_unknown_starts WHERE id=1').get().abandoned,1);
 console.log('BOOKING_UNKNOWN_START_PASS');
 // Exact lead boundary with a controlled BFF observation; engine wall clock is untouched.
 let c=await start(t);const slot=getSlot(c,'D3-0900');
 factNow=slot.startEpoch-86399;
 await problem(()=>next(t,c,101,slot.id),422,'transition_rejected','EK-SEC-NAV-002');
 assert.equal((await read(t)).case.revision,c.revision);
 factNow=slot.startEpoch-86400;
 c=await next(t,c,101,slot.id);assert.equal(c.state.context.lead_seconds,86400);
 assert.ok(available(c).includes(201));
 factNow++;
 const before=c;
 await problem(()=>next(t,c,201),422,'transition_rejected','EK-SEC-NAV-002');
 assert.deepEqual((await read(t)).case,before);
 assert.equal((await read(t)).serverNow,factNow);
 factNow=null;t=await reset(t);
 console.log('BOOKING_CONFIRM_RECOMPUTES_LEAD_PASS');
 // Candidate persistence after loss, with a different current BFF observation.
 c=await start(t,'diagnostics');const initial=c;
 const chosen=getSlot(c,'D2-0900');factNow=chosen.startEpoch-86450;
 fault='next-after';const n=calls.next;
 await problem(()=>next(t,c,101,chosen.id),503,'case_reconciliation_required');
 let row=rows().find(r=>r.service_id==='diagnostics');
 assert.equal(row.phase,'advancing');assert.equal(JSON.parse(row.intent).context.lead_seconds,86450);
 factNow+=5;reopen();c=(await read(t,'es')).case;
 assert.equal(c.state.nodeId,20);assert.equal(c.state.context.lead_seconds,86450);
 assert.equal(c.state.context.slot_start_epoch,chosen.startEpoch);
 assert.deepEqual(c.agenda,initial.agenda);assert.deepEqual(c.state.history.edges,[101]);
 assert.equal(c.payload.title,'Revisa tu cita');assert.equal(calls.next,n+1);
 await problem(()=>next(t,initial,101,chosen.id),409,'stale_revision');
 c=await next(t,c,202);const revised=getSlot(c,'D3-0900');
 factNow=revised.startEpoch-86470;fault='next-after';
 await problem(()=>next(t,c,301,revised.id),503,'case_reconciliation_required');
 factNow+=6;reopen();c=(await read(t)).case;
 assert.equal(c.state.context.lead_seconds,86470);assert.equal(c.state.context.slot_reselected,true);
 assert.deepEqual(c.state.history.edges,[101,202,301]);
 factNow+=1;fault='next-after';
 await problem(()=>next(t,c,401),503,'case_reconciliation_required');
 factNow+=4;reopen();c=(await read(t,'es')).case;
 assert.equal(c.state.nodeId,90);assert.equal(c.state.context.lead_seconds,86463);
 assert.deepEqual(c.state.history.edges,[101,202,301,401]);
 factNow=null;
 console.log('BOOKING_EXACT_CANDIDATE_RESELECT_CONFIRM_RECOVERY_PASS');
 fault='delete-after';await problem(()=>reset(t),503,'case_reconciliation_required');
 reopen();assert.equal((await read(t)).recovery,'delete_uncertain');
 t=await reset(t);
 c=await start(t);
 fault='delete-before';await problem(()=>reset(t),503,'case_reconciliation_required');
 reopen();assert.equal((await read(t)).recovery,'delete_uncertain');t=await reset(t);
 console.log('BOOKING_DELETE_BEFORE_AFTER_COMMIT_PASS');
 // Unexpected actual progress on the expected edge but with a different candidate must not reconcile.
 c=await start(t,'vehicle-check');
 fault='next-before';await problem(()=>next(t,c,101,'D2-0900'),503,'case_reconciliation_required');
 row=rows().find(r=>r.service_id==='vehicle-check');const remote=await engine('en').restoreSession(row.engine_id);
 await remote.selectEdge(101,slotFacts(getSlot(c,'D3-0900'),realNow(),false));
 reopen();assert.equal((await read(t)).recovery,'case_reconciliation_required');assert.equal((await read(t)).case,null);
 await problem(()=>next(t,c,101,'D2-0900'),503,'case_reconciliation_required');
 t=await reset(t);
 console.log('BOOKING_UNEXPECTED_CANDIDATE_FAIL_CLOSED_PASS');
 // Missing session is not an expired business terminal.
 c=await start(t,'vehicle-check');row=rows().find(r=>r.service_id==='vehicle-check');
 await engine('en').destroy(row.engine_id);reopen();
 assert.equal((await read(t)).recovery,'case_reconciliation_required');
 await problem(()=>start(t),409,'case_exists');
 t=await reset(t);
 console.log('BOOKING_MISSING_REMOTE_SESSION_PASS');
 // Real session_age expiry changes availability but not the committed revision or the uncertainty.
 const deadline=performance.now()+140000;
 for(;;){
  const r=await read(expiryToken);
  assert.equal(r.recovery,null);assert.equal(r.case.revision,expiryBaseline.revision);
  assert.deepEqual(r.case.state,expiryBaseline.state);assert.deepEqual(r.case.agenda,expiryBaseline.agenda);
  if(available(r.case).includes(204)){exp=r.case;break;}
  if(performance.now()>deadline)throw new Error('real booking window failed to expire');
  await sleep(1000);
 }
 assert.ok(!available(exp).includes(201));
 await problem(()=>next(expiryToken,exp,201),422,'transition_rejected','EK-SEC-NAV-002');
 assert.equal((await read(expiryToken)).case.revision,exp.revision);
 exp=await next(expiryToken,exp,204);assert.equal(exp.state.nodeId,91);
 const still=await read(ambiguousToken);
 assert.equal(still.recovery,'transition_uncertain');assert.equal(still.case.revision,ambBaseline.revision);
 assert.ok(available(still.case).includes(204));
 const noReplay=calls.next;
 await problem(()=>next(ambiguousToken,still.case,204),409,'transition_uncertain');
 assert.equal(calls.next,noReplay);
 await reset(expiryToken);await reset(ambiguousToken);
 console.log('BOOKING_REAL_EXPIRY_AND_UNCERTAINTY_PASS');
 // Workspace TTL uses its own test clock, without changing engine TTL or age.
 c=await start(t);ownerNow+=3599;
 assert.equal((await read(t)).case.revision,c.revision);
 ownerNow++;
 assert.equal((await read(t)).case,null);
 await problem(()=>next(t,c,102),409,'workspace_required');
 fault='delete-before';const fresh=await run(()=>s.workspace(t));
 assert.notEqual(fresh.token,t);assert.equal(rows().length,1);
 await run(()=>s.workspace(fresh.token));assert.equal(rows().length,0);
 db.prepare('UPDATE booking_unknown_starts SET abandoned=20 WHERE id=1').run();reopen();
 await problem(()=>start(fresh.token),503,'start_capacity_reached');assert.equal(rows().length,0);
 console.log('BOOKING_WORKSPACE_TTL_AND_UNKNOWN_BUDGET_PASS');
 console.log('BOOKING_CASE_SERVICE_PASS');
}
main().catch(e=>{console.error(e instanceof assert.AssertionError?e.message:e.name+': '+(e.code??e.ekCode??e.message));process.exitCode=1;}).finally(async()=>{
 for(const id of created){try{await engine('en').destroy(id);}catch{process.exitCode=1;}}
 if(db)db.close();rmSync(root,{recursive:true,force:true});
});
