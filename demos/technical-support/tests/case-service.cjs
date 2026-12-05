// Real RC2 HTTP SDK with isolated SQLite and test-only transport fault injection.
// No production fault switches, network listener or access to another workspace.
const assert=require('node:assert/strict');
const {DatabaseSync}=require('node:sqlite');
const {readFileSync,mkdtempSync,rmSync}=require('node:fs');
const {tmpdir}=require('node:os');
const {join}=require('node:path');
const {CaseService,Problem}=require('/app/technical-support/build/case-service.js');
const {ExecKernelClient}=require('/app/technical-support/node_modules/@execkernel/sdk');
const scenarios=JSON.parse(readFileSync('/app/technical-support/fixtures/scenarios.v1.json','utf8')).scenarios;
const apiKey=readFileSync('/run/showcase/api-token','utf8').trim();
const baseUrl='http://showcase-engine-http:8081';
const root=mkdtempSync(join(tmpdir(),'support-case-test-'));
const path=join(root,'workspace.sqlite');
let now=1700000000,fault=null;
const created=new Set();
let startCalls=0,nextCalls=0,deleteCalls=0;
const pace=()=>new Promise(r=>setTimeout(r,130));
async function injectedFetch(url,init){
 await pace();
 const action=new URL(url).pathname;
 const method=init.method;
 const kind=action.endsWith('/start')?'start':action.endsWith('/next')?'next':method==='DELETE'?'delete':'read';
 if(kind==='start')startCalls++;
 if(kind==='next')nextCalls++;
 if(kind==='delete')deleteCalls++;
 if(fault===kind+'-before'){fault=null;throw new Error('Injected transport failure before request');}
 const r=await fetch(url,{...init,signal:AbortSignal.timeout(4000)});
 if(kind==='start'&&r.ok){const j=await r.clone().json();if(j.session_id)created.add(j.session_id);}
 if(fault===kind+'-after'&&r.ok){fault=null;throw new Error('Injected lost response after committed request');}
 return r;
}
const engine=lang=>new ExecKernelClient({baseUrl,flowId:'technical-support',apiKey,lang,fetchImpl:injectedFetch});
let db,s;
function reopen(){if(db)db.close();db=new DatabaseSync(path);s=new CaseService(db,scenarios,engine,()=>now);}
const run=fn=>s.run(fn);
const problem=(fn,status,code)=>assert.rejects(fn,e=>e instanceof Problem&&e.status===status&&e.code===code);
const rows=()=>db.prepare('SELECT o.engine_id,c.phase,c.expected_revision FROM owned_sessions o JOIN support_cases c ON o.handle=c.handle').all();
async function main(){
 reopen();
 let token=(await run(()=>s.workspace())).token;
 // Start may commit remotely, but the response (and server-generated ID) is lost.
 fault='start-after';
 await problem(()=>run(()=>s.start(token,'device-persistent','en')),503,'start_uncertain');
 assert.equal(startCalls,1);
 assert.equal(rows().length,1);assert.ok(rows()[0].engine_id.startsWith('intent:'));
 reopen();
 assert.deepEqual(await run(()=>s.read(token,'en')),{case:null,recovery:'start_uncertain'});
 await problem(()=>run(()=>s.start(token,'wifi-reconnect','en')),409,'start_uncertain');
 await problem(()=>run(()=>s.reset(token,false)),409,'start_uncertain');
 assert.equal(startCalls,1);
 token=(await run(()=>s.reset(token,true))).token;
 assert.equal(rows().length,0);
 assert.equal(db.prepare('SELECT abandoned FROM support_unknown_starts WHERE id=1').get().abandoned,1);
 console.log('UNKNOWN_REMOTE_START_FAIL_CLOSED_PASS');
 // Known ID: the response to next is lost after the remote commit.
 let c=(await run(()=>s.start(token,'device-persistent','en'))).case;
 const first=c;
 fault='next-after';
 await problem(()=>run(()=>s.next(token,c.caseId,c.revision,101,'en')),503,'case_reconciliation_required');
 assert.equal(rows()[0].phase,'advancing');
 reopen();
 const recovered=await run(()=>s.read(token,'es'));
 assert.equal(recovered.recovery,null);c=recovered.case;
 assert.equal(c.state.nodeId,20);assert.deepEqual(c.state.history.edges,[101]);
 assert.equal(c.payload.title,'Comprobar el dispositivo y el Wi-Fi');
 await problem(()=>run(()=>s.next(token,first.caseId,first.revision,101,'en')),409,'stale_revision');
 assert.equal(nextCalls,1);
 console.log('KNOWN_REMOTE_NEXT_AFTER_COMMIT_RECONCILED');
 // Same revision after an ambiguous failure is NOT proof the write will never arrive.
 fault='next-before';
 await problem(()=>run(()=>s.next(token,c.caseId,c.revision,201,'en')),503,'case_reconciliation_required');
 reopen();
 const uncertain=await run(()=>s.read(token,'en'));
 assert.equal(uncertain.recovery,'transition_uncertain');assert.equal(uncertain.case.revision,c.revision);
 await problem(()=>run(()=>s.next(token,c.caseId,c.revision,201,'en')),409,'transition_uncertain');
 assert.equal(nextCalls,2);
 console.log('UNCHANGED_REMOTE_REVISION_REMAINS_UNCERTAIN_PASS');
 // An explicit reset is safe with the RC2 conditional store; uncertain delete retains mapping.
 fault='delete-after';
 await problem(()=>run(()=>s.reset(token,false)),503,'case_reconciliation_required');
 assert.equal(rows()[0].phase,'deleting');
 reopen();
 assert.deepEqual(await run(()=>s.read(token,'en')),{case:null,recovery:'delete_uncertain'});
 token=(await run(()=>s.reset(token,false))).token;
 assert.equal(rows().length,0);
 console.log('REMOTE_DELETE_AFTER_COMMIT_RECONCILED_PASS');
 c=(await run(()=>s.start(token,'dns-refresh','en'))).case;
 fault='delete-before';
 await problem(()=>run(()=>s.reset(token,false)),503,'case_reconciliation_required');
 assert.equal(rows()[0].phase,'deleting');
 token=(await run(()=>s.reset(token,false))).token;
 assert.equal(rows().length,0);
 console.log('REMOTE_DELETE_BEFORE_COMMIT_RECONCILED_PASS');
 // Real visitor TTL is tested with an isolated clock; the remote API clock is unchanged.
 c=(await run(()=>s.start(token,'wifi-reconnect','en'))).case;
 now+=3599;
 assert.equal((await run(()=>s.read(token,'en'))).case.revision,c.revision);
 now+=1;
 assert.deepEqual(await run(()=>s.read(token,'en')),{case:null,recovery:null});
 await problem(()=>run(()=>s.next(token,c.caseId,c.revision,101,'en')),409,'workspace_required');
 fault='delete-before';
 const fresh=await run(()=>s.workspace(token));
 assert.notEqual(fresh.token,token);assert.equal(rows().length,1);
 await run(()=>s.workspace(fresh.token));
 assert.equal(rows().length,0);
 console.log('SUPPORT_WORKSPACE_TTL_CLEANUP_PASS');
 // The cap is durable and fail-closed, not a claim that unknown remote sessions have expired.
 db.prepare('UPDATE support_unknown_starts SET abandoned=20 WHERE id=1').run();
 reopen();
 await problem(()=>run(()=>s.start(fresh.token,'wifi-reconnect','en')),503,'start_capacity_reached');
 assert.equal(rows().length,0);
 console.log('UNKNOWN_START_BUDGET_PASS');
 console.log('SUPPORT_CASE_SERVICE_PASS');
}
main().catch(e=>{console.error(e instanceof assert.AssertionError?e.message:e.name+': '+(e.code??e.ekCode??'test failed'));process.exitCode=1;}).finally(async()=>{
 // Only test-owned IDs captured by the fault injector, never production discovery.
 for(const id of created){try{await engine('en').destroy(id);}catch{process.exitCode=1;}}
 if(db)db.close();rmSync(root,{recursive:true,force:true});
});
