const assert=require('node:assert/strict');
const {readFileSync}=require('node:fs');
const {ExecKernelClient,ExecKernelError}=require('/app/technical-support/node_modules/@execkernel/sdk');

const fixtures=JSON.parse(process.env.SUPPORT_FIXTURES_JSON);
const token=readFileSync('/run/showcase/api-token','utf8').trim();
const baseUrl='http://showcase-engine-http:8081';
const pause=()=>new Promise(resolve=>setTimeout(resolve,110));
const call=async(fn)=>{await pause();return fn();};
const cases=[
 {id:'wifi-reconnect',lang:'en',steps:[[10,[101],101],[20,[201,203],201],[21,[211],211],[50,[501],501]],end:90},
 {id:'dns-refresh',lang:'es',steps:[[10,[101],101],[20,[202,203],202],[40,[401],401],[41,[411],411],[50,[501],501]],end:90},
 {id:'router-restart',lang:'en',steps:[[10,[102],102],[30,[302,304],302],[32,[321],321],[50,[501],501]],end:90},
 {id:'operator-incident',lang:'es',steps:[[10,[102],102],[30,[301,304],301],[31,[311],311]],end:92},
 {id:'device-persistent',lang:'en',steps:[[10,[101],101],[20,[201,203],201],[21,[211],211],[50,[502,504],502],[20,[203],203]],cycle:201,end:93},
 {id:'network-persistent',lang:'es',steps:[[10,[102],102],[30,[302,304],302],[32,[321],321],[50,[503,504],503],[30,[304],304]],cycle:302,end:93},
 {id:'dns-ok',lang:'en',steps:[[10,[102],102],[30,[303,304],303],[40,[402],402],[50,[501],501]],end:90},
 {id:'device-persistent',lang:'es',steps:[[10,[101],101],[20,[201,203],201],[21,[211],211],[50,[502,504],504]],end:93},
];
const make=lang=>new ExecKernelClient({baseUrl,flowId:'technical-support',apiKey:token,lang});
const allowed=s=>s.currentNode.edges.filter(e=>e.availability==='available').map(e=>e.id).sort((a,b)=>a-b);
const sorted=xs=>[...xs].sort((a,b)=>a-b);
function stable(s){return JSON.parse(JSON.stringify(s.state));}
async function main(){
 const inspect=await call(()=>make('en').inspect());
 assert.equal(inspect.nodes.length,12);assert.equal(inspect.edges.length,19);assert.equal(inspect.labels.length,38);
 const seen=new Set(),terminals=new Set();
 for(const scenario of cases){
  const fixture=fixtures.scenarios.find(s=>s.id===scenario.id);
  assert.ok(fixture);
  const client=make(scenario.lang);
  let session=await call(()=>client.startSession({...fixture.facts,scenario_id:fixture.id}));
  const id=session.sessionId;assert.ok(id);
  try{
   const initial=stable(session);
   const wrong=scenario.steps[0][2]===101?102:101;
   await assert.rejects(call(()=>session.selectEdge(wrong)),e=>e instanceof ExecKernelError&&e.ekCode==='EK-SEC-NAV-002');
   session=await call(()=>client.restoreSession(id));
   assert.deepEqual(stable(session),initial);
   const traversed=[];
   for(const [node,available,edge] of scenario.steps){
    assert.equal(session.currentNode.nodeId,node,scenario.id+' node');
    assert.deepEqual(allowed(session),sorted(available),scenario.id+' availability');
    if(scenario.cycle&&traversed.includes(scenario.cycle)&&session.currentNode.edges.some(e=>e.id===scenario.cycle)){
     const blocked=session.currentNode.edges.find(e=>e.id===scenario.cycle);
     assert.equal(blocked.availability,'blocked');assert.equal(blocked.disabledReason,'cycle_blocked');
     const before=stable(session);
     await assert.rejects(call(()=>session.selectEdge(scenario.cycle)),e=>e instanceof ExecKernelError&&e.ekCode==='EK-SEC-CYC-001');
     session=await call(()=>client.restoreSession(id));assert.deepEqual(stable(session),before);
     assert.equal(session.currentNode.nodeId,node);assert.equal(session.currentNode.edges.find(e=>e.id===scenario.cycle).disabledReason,'cycle_blocked');
     console.log('CYCLE_REUSE_REJECTED',scenario.id,scenario.cycle);
    }
    await call(()=>session.selectEdge(edge));
    seen.add(edge);traversed.push(edge);
    // A fresh SDK instance reads the persisted state, never an imported browser snapshot.
    session=await call(()=>make(scenario.lang).restoreSession(id));
    assert.deepEqual(session.history.edges,traversed);
   }
   assert.equal(session.currentPayload.type,'terminal');assert.equal(session.currentPayload.nodeId,scenario.end);
   assert.equal(session.currentPayload.outputs[0].lang,scenario.lang);
   terminals.add(scenario.end);
   const before=stable(session);
   const other=await call(()=>make(scenario.lang==='en'?'es':'en').restoreSession(id));
   assert.deepEqual(stable(other),before);
   assert.equal(other.currentPayload.outputs[0].lang,scenario.lang==='en'?'es':'en');
   console.log('SUPPORT_SCENARIO_PASS',scenario.id,scenario.lang,traversed.join(','),'->',scenario.end);
  }finally{assert.equal(await call(()=>client.destroy(id)),true);}
 }
 assert.equal(seen.size,19);assert.equal(terminals.size,3);
 console.log('SUPPORT_GRAPH_DESIGN_PASS',seen.size,terminals.size);
}
main().catch(e=>{console.error(e instanceof assert.AssertionError?e.message:e.name+': '+(e.ekCode??'probe failed'));process.exitCode=1;});
