'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const {ExecKernelClient,Session,ExecKernelError,ContextBuilder,EdgeChoiceBuilder,isNodePayload,isTerminalPayload,HttpTransport}=require('../src');
const makeClient=(fetchImpl,opts={})=>new ExecKernelClient({baseUrl:'https://example.test',flowId:'demo',fetchImpl,...opts});
const wire=(id='a',node=0)=>({session_id:id,state:{graph_code:'demo',flow_id:0,current_node:node,context:{nested:{n:[1]}},history:{nodes:[node],edges:[]},created_at:0,updated_at:1,last_transition_at:0},payload:{type:'node',node_id:node,title:'Node',edges:[{id:0,label:'Next',availability:'available',enabled:true,disabled_reason:null}]}});
const reply=(data,status=200,trace=null)=>({status,ok:status>=200&&status<300,headers:{get:name=>name.toLowerCase()==='x-trace-id'?trace:null},json:async()=>data});
const typed=e=>e instanceof ExecKernelError;
const deferred=()=>{let resolve;const promise=new Promise(r=>{resolve=r;});return {promise,resolve};};

test('sessions isolate request-scoped IDs and correlations on shared client',async()=>{
 const calls=[];let n=0;
 const c=makeClient(async(url,o)=>{
  const body=o.body?JSON.parse(o.body):null;calls.push({url,body,headers:o.headers});
  return reply(wire(url.endsWith('/start')?String(++n):body?.session_id??'1'));
 },{correlationId:'base'});
 const a=await c.startSession();const b=await c.startSession();
 a.import({...a.export(),correlationId:'A'});b.import({...b.export(),correlationId:'B'});
 await a.selectEdge(0);await b.selectEdge(0);await c.status('1').catch(()=>{});
 assert.equal(calls[0].headers['X-Session-Id'],undefined);
 assert.equal(calls[1].headers['X-Session-Id'],undefined);
 assert.equal(calls[2].headers['X-Session-Id'],'1');
 assert.equal(calls[2].headers['X-Correlation-Id'],'A');
 assert.equal(calls[3].headers['X-Session-Id'],'2');
 assert.equal(calls[3].headers['X-Correlation-Id'],'B');
 assert.equal(calls[4].headers['X-Session-Id'],'1');
 assert.equal(calls[4].headers['X-Correlation-Id'],'base');
});
test('same session rejects overlapping requests and imports, other sessions progress',async()=>{
 const wait=deferred();let sent=0;
 const c=makeClient(async(url,o)=>{
  if(url.endsWith('/start')) return reply(wire(String(++sent)));
  const id=JSON.parse(o.body).session_id;++sent;
  if(id==='1') return wait.promise;
  return reply(wire(id,-2));
 });
 const a=await c.startSession();const b=await c.startSession();const before=a.export();
 const next=a.selectEdge(0);
 const overlap=a.selectEdge(0).then(()=>false,typed);
 let importRejected=false;
 try{a.import(before);}catch(e){importRejected=typed(e);}
 const other=await b.selectEdge(0);
 wait.resolve(reply(wire('1',-1)));
 const [result,rejected]=await Promise.all([next,overlap]);
 assert.equal(other.nodeId,-2);
 assert.equal(result.nodeId,-1);
 assert.equal(rejected,true);assert.equal(importRejected,true);
 assert.equal(sent,4);
});
test('same ID handles from one client cannot race a remote mutation',async()=>{
 const wait=deferred();let calls=0;
 const c=makeClient(async(url,o)=>{++calls;if(url.endsWith('/start'))return reply(wire());return wait.promise;});
 const a=await c.startSession();const b=await c.restoreSession(a.export());
 const next=a.selectEdge(0);
 const overlap=b.selectEdge(0).then(()=>false,typed);
 const deletion=c.destroy('a').then(()=>false,typed);
 wait.resolve(reply(wire('a',-1)));await next;
 assert.deepEqual(await Promise.all([overlap,deletion]),[true,true]);
 assert.equal(calls,2);
});
test('snapshots and source data are detached; invalid import is atomic',async()=>{
 const w=wire();const c=makeClient(async()=>reply(w));
 const s=await c.startSession();const exported=s.export();
 exported.state.context.nested.n[0]=99;exported.payload.edges[0].label='bad';
 w.state.context.nested.n[0]=99;
 assert.deepEqual(s.context.nested.n,[1]);assert.equal(s.currentPayload.edges[0].label,'Next');
 const before=s.export();
 assert.throws(()=>s.import({...before,session_id:'other'}),typed);
 assert.throws(()=>s.import({...before,state:{current_node:'bad'}}),typed);
 assert.deepEqual(s.export(),before);
});
for (const [name,change] of Object.entries({
 'wrong session':w=>w.session_id='other',
 'missing session':w=>delete w.session_id,
 'conflicting aliases':w=>w.sessionId='other',
 'node mismatch':w=>w.payload.node_id=1,
 'invalid node':w=>w.state.current_node='0',
 'unsafe id':w=>{w.state.current_node=9007199254740992;w.payload.node_id=9007199254740992;},
 'unknown payload':w=>w.payload.type='unknown',
 'invalid edge row':w=>w.payload.edges=[null],
 'contradictory availability':w=>w.payload.edges[0].enabled=false,
 'history invalid':w=>w.state.history.nodes=[1.2],
 'context invalid':w=>w.state.context='x',
 'invalid timestamp':w=>w.state.updated_at=0.5,
 'mismatched graph':w=>w.state.graph_code='other',
})) {
 test('malformed next preserves prior snapshot: '+name,async()=>{
  const w=wire('a',-1);change(w);
  let sent=0;const c=makeClient(async()=>reply(++sent===1?wire():w));
  const s=await c.startSession();const before=s.export();let errors=0;let success=0;
  c.on('session:error',()=>++errors);c.on('session:node',()=>++success);
  await assert.rejects(()=>s.selectEdge(0),typed);
  assert.deepEqual(s.export(),before);assert.equal(sent,2);assert.equal(errors,1);assert.equal(success,0);
 });
}
test('start malformed success cannot create a phantom session',async()=>{
 const c=makeClient(async()=>reply({state:{current_node:'bad'},payload:{type:'unknown'}}));
 await assert.rejects(()=>c.startSession(),typed);
});
test('HTTP status and trace authoritative, redirect manual, no retries',async()=>{
 let calls=0;const c=makeClient(async(url,o)=>{
  ++calls;assert.equal(o.redirect,'manual');
  return reply({error:{code:'EK-CYCLE-001',message:'blocked',context:{http:200,trace_id:'wrong'},details:{n:1}}},409,'actual');
 });
 await assert.rejects(()=>c.startSession(),e=>e.ekCode==='EK-CYCLE-001'&&e.context.http===409&&e.context.trace_id==='actual'&&e.context.n===1);
 assert.equal(calls,1);
});
test('raw response rejects duplicate keys and nonobjects, keeps HTTP status on malformed errors',async()=>{
 for(const body of ['{"a":1,"a":2}','null','[]','{"v":1e400}']){
  const t=new HttpTransport({baseUrl:'https://example.test',fetchImpl:async()=>({status:200,ok:true,text:async()=>body})});
  await assert.rejects(()=>t.get('/probe'),e=>typed(e)&&e.ekCode==='EK-SYS-003');
 }
 const t=new HttpTransport({baseUrl:'https://example.test',fetchImpl:async()=>({status:502,ok:false,headers:{get:()=> 'trace'},text:async()=>'<html>'})});
 await assert.rejects(()=>t.get('/probe'),e=>typed(e)&&e.context.http===502&&e.context.trace_id==='trace');
});
test('reject unsafe values, malformed local snapshot and malformed status/inspect',async()=>{
 const c=makeClient(async()=>assert.fail('HTTP must not run'));
 await assert.rejects(()=>c.startSession({n:Infinity}),typed);
 await assert.rejects(()=>c.startSession({n:9007199254740992}),typed);
 await assert.rejects(()=>c.restoreSession({sessionId:'a',state:{current_node:0},payload:{type:'node',nodeId:2,edges:[]}}),typed);
 const d=makeClient(async()=>reply({currentNode:'1.5',nodes:'bad',edges:[],labels:[]}));
 await assert.rejects(()=>d.status('a'),typed);await assert.rejects(()=>d.inspect(),typed);
});
test('best-effort listeners cannot convert confirmed success into failure or mutate state',async()=>{
 let seen=0;const c=makeClient(async()=>reply(wire()));
 c.on('http:response',()=>{throw new Error('observer');});
 c.on('session:node',p=>{p.nodeId=999;});c.on('session:node',()=>++seen);
 const s=await c.startSession();assert.equal(s.currentPayload.nodeId,0);assert.equal(seen,1);
});
test('builders detach arrays, reject invalid values and unsafe IDs; guards validate projection',()=>{
 const a=[1];const b=new ContextBuilder({a});a.push(2);b.toObject().a.push(3);
 assert.deepEqual(b.toObject(),{a:[1]});
 assert.throws(()=>new ContextBuilder({n:Infinity}));
 assert.throws(()=>new EdgeChoiceBuilder({edgeId:9007199254740992}).toObject());
 const ctx={a:[1]};const choice=new EdgeChoiceBuilder({edgeId:0,context:ctx});
 ctx.a.push(2);assert.deepEqual(choice.toObject(),{edge_id:0,context:{a:[1]}});
 assert.equal(isNodePayload({type:'node'}),false);assert.equal(isTerminalPayload({type:'terminal',nodeId:0,outputs:['bad']}),false);
 assert.equal(isNodePayload({type:'node',nodeId:0,edges:[]}),true);
});
test('normalization retains declared metadata and edge endpoints/labels',async()=>{
 const w=wire();w.payload.extras={n:1};w.payload.subtitle=null;w.payload.edges[0].from=0;w.payload.edges[0].to=-1;w.payload.edges[0].labels=[{text:'Next',description:null,extras:{v:1}}];
 const c=makeClient(async()=>reply(w));const s=await c.startSession();
 assert.deepEqual(s.currentPayload.extras,{n:1});assert.equal(s.currentPayload.subtitle,null);
 assert.equal(s.currentPayload.edges[0].from,0);assert.equal(s.currentPayload.edges[0].to,-1);
 assert.deepEqual(s.currentPayload.edges[0].labels,w.payload.edges[0].labels);
});

test('declarative snapshots reject getters, cycles, sparse arrays and non-finite values without executing getters',async()=>{
 let invoked=false;
 const accessor={};Object.defineProperty(accessor,'n',{enumerable:true,get(){invoked=true;return 1;}});
 const circular={};circular.self=circular;
 const c=makeClient(async()=>assert.fail('HTTP must not run'));
 for(const context of [accessor,circular,{a:Array(2)},{a:undefined},{a:BigInt(1)}, {a:new Date()}]) {
  await assert.rejects(()=>c.startSession(context),typed);
 }
 assert.equal(invoked,false);
 const s=new Session({sessionId:'a',state:{current_node:0},payload:{type:'node',nodeId:0,edges:[]}});
 const before=s.export();
 assert.throws(()=>s.import({...before,state:null}),typed);
 assert.deepEqual(s.export(),before);
});

test('legacy empty PHP maps and terminal metadata survive normalization',async()=>{
 const r=wire('a',-2);r.state.context=[];
 r.payload={type:'terminal',node_id:-2,title:'End',subtitle:null,description:null,extras:[],
  outputs:[{type:'plugin_result',url:null,content:'ok',open_behavior:null}]};
 const c=makeClient(async()=>reply(r));
 const s=await c.startSession();
 assert.deepEqual(s.context,{});
 assert.deepEqual(s.currentPayload,{type:'terminal',nodeId:-2,title:'End',subtitle:null,description:null,extras:{},
  outputs:[{type:'plugin_result',url:null,content:'ok',openBehavior:null}]});
 assert.deepEqual((await c.restoreSession(s.export())).currentPayload,s.currentPayload);
});

test('raw JSON escaped duplicate keys rejected, quoted braces and distinct object keys accepted',async()=>{
 const good='{"message":"quoted { \\"x\\": 1 }","a":{"id":1},"b":{"id":2}}';
 let raw=good;
 const t=new HttpTransport({baseUrl:'https://example.test',fetchImpl:async()=>({status:200,ok:true,text:async()=>raw})});
 assert.deepEqual((await t.get('/x')).a,{id:1});
 raw='{"state":{"node_id":0,"node\\u005fid":1}}';
 await assert.rejects(()=>t.get('/x'),e=>typed(e)&&e.ekCode==='EK-SYS-003');
});

test('failed and uncertain requests release local gate without automatic retry',async()=>{
 let calls=0;
 const c=makeClient(async()=>{
  ++calls;
  if(calls===2)throw new Error('lost acknowledgement');
  return reply(wire('a',calls===1?0:-2));
 });
 const s=await c.startSession(),before=s.export();
 await assert.rejects(()=>s.selectEdge(0),typed);
 assert.equal(calls,2);assert.deepEqual(s.export(),before);
 // Explicit resume is the caller's reconciliation choice; no automatic repeat.
 const r=await c.restoreSession('a');
 assert.equal(r.currentPayload.nodeId,-2);assert.equal(calls,3);
});

test('session id whitespace aliases are rejected before transport',async()=>{
 const c=makeClient(async()=>assert.fail('HTTP must not run'));
 for(const id of [' a','a ','\n','']) {
  await assert.rejects(()=>c.destroy(id),typed);
  await assert.rejects(()=>c.status(id),typed);
 }
});
