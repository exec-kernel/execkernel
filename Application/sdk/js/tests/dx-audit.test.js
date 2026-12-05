'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const {ContextBuilder,EdgeChoiceBuilder,Session,ExecKernelError,isNodePayload,isTerminalPayload}=require('../src');
const typed=field=>e=>e instanceof ExecKernelError&&e.ekCode==='EK-SESSION-002'&&e.context.field===field;
test('flat builder validation has typed errors and no key coercion',()=>{
 for(const v of [{v:{n:1}},{v:[[1]]},{v:[,1]},{v:Infinity},{v:undefined}])assert.throws(()=>new ContextBuilder(v),typed('context'));
 let invoked=false;
 const key={toString(){invoked=true;return 'v';}};
 assert.throws(()=>new ContextBuilder().with(key,1),typed('context'));
 assert.throws(()=>new ContextBuilder().remove(key),typed('context'));
 assert.equal(invoked,false);
});
test('edge choice validates explicit language and missing IDs consistently',()=>{
 assert.throws(()=>new EdgeChoiceBuilder().toObject(),typed('edge_id'));
 for(const edgeId of ['0',1.1,9007199254740992])assert.throws(()=>new EdgeChoiceBuilder({edgeId}),typed('edge_id'));
 for(const lang of ['',4,'es\n'])assert.throws(()=>new EdgeChoiceBuilder({edgeId:0,lang}),typed('lang'));
 assert.deepEqual(new EdgeChoiceBuilder().withEdgeId(-3).withContext(new ContextBuilder({v:[0,false,null]})).withLang('es').toObject(),{edge_id:-3,context:{v:[0,false,null]},lang:'es'});
});
test('guards narrow actual canonical data, not a normalization-only projection',()=>{
 const node={type:'node',nodeId:0,edges:[{id:-1,labels:[{text:'Next',extras:{}}]}],extras:{}};
 assert.equal(isNodePayload(node),true);
 assert.equal(isNodePayload({...node,extras:[]}),false);
 assert.equal(isNodePayload({...node,edges:[{id:-1,labels:[{text:'Next',extras:[]}]}]}),false);
 assert.equal(isNodePayload({type:'node',node_id:0,edges:[]}),false);
 assert.equal(isNodePayload({...node,edges:[{edge_id:-1}]}),false);
 assert.equal(isTerminalPayload({type:'terminal',nodeId:0,extras:[],outputs:[]}),false);
 assert.equal(isTerminalPayload({type:'terminal',nodeId:0,outputs:[{type:'content',content:'Done'}]}),true);
});
test('guards reject getters without executing them',()=>{
 let calls=0;
 const p={nodeId:0,edges:[]};
 Object.defineProperty(p,'type',{enumerable:true,get(){++calls;return 'node';}});
 assert.equal(isNodePayload(p),false);
 assert.equal(calls,0);
});
test('snapshot preserves opaque graph revision and typed state, rejects bad correlation before transport',()=>{
 const s=new Session({sessionId:'s',flowId:'demo',correlationId:'corr-1',state:{session_id:'s',graph_code:'demo',graph_version:'1.2.0',dsl_version:'1.0',current_node:0,context:{v:[0,false,null]}},payload:{type:'node',nodeId:0,edges:[{id:-3}]}});
 const before=s.export();
 assert.throws(()=>s.import({correlationId:'bad\nheader'}),typed('correlation_id'));
 assert.deepEqual(s.export(),before);
 assert.throws(()=>s.import({lang:''}),typed('lang'));
 assert.deepEqual(s.export(),before);
 const other=new Session().import(before);
 assert.deepEqual(other.export(),before);
});

test('canonical guards and choice options reject hidden accessors without invoking them',()=>{
 let called=0;
 const p={type:'node',nodeId:0,edges:[]};
 Object.defineProperty(p,'extras',{get(){++called;return [];}});
 assert.equal(isNodePayload(p),false);
 const edge={id:0};
 Object.defineProperty(edge,'from',{get(){++called;return 'invalid';}});
 assert.equal(isNodePayload({type:'node',nodeId:0,edges:[edge]}),false);
 const args={};
 Object.defineProperty(args,'edgeId',{enumerable:true,get(){++called;return 0;}});
 assert.throws(()=>new EdgeChoiceBuilder(args),typed('edge_choice'));
 assert.equal(called,0);
});
test('builder and snapshot reject invalid Unicode and header identities early',()=>{
 assert.throws(()=>new ContextBuilder({v:'\uD800'}),typed('context'));
 assert.throws(()=>new ContextBuilder({'\uDC00':1}),typed('context'));
 assert.throws(()=>new Session({sessionId:'invalid\u0000id'}),typed('session_id'));
 assert.throws(()=>new EdgeChoiceBuilder({edgeId:0,lang:'\uD800'}),typed('lang'));
});
test('consumer uses builders, restored snapshot and typed errors with actual request scope',async()=>{
 const {ExecKernelClient}=require('../src');
 const initial={sessionId:'fixture-s',flowId:'demo',lang:'es',correlationId:'fixture-corr',
   state:{session_id:'fixture-s',graph_code:'demo',graph_version:'1.0.0',dsl_version:'1.0',current_node:0,context:{v:1},history:{nodes:[0],edges:[]}},
   payload:{type:'node',nodeId:0,edges:[{id:-7,availability:'available',enabled:true}]}};
 const calls=[];const events=[];
 const client=new ExecKernelClient({baseUrl:'https://example.test',flowId:'demo',fetchImpl:async(url,init)=>{
   calls.push({url,headers:init.headers,body:JSON.parse(init.body)});
   if(calls.length===1)return {status:409,headers:{get:()=> 'trace-fixture'},json:async()=>({error:{ek_code:'EK-STATE-007',message:'synthetic conflict',context:{private:'fixture-private'}}})};
   return {status:200,json:async()=>({session_id:'fixture-s',persisted:true,state:{...initial.state,current_node:9,is_terminal:true,history:{nodes:[0,9],edges:[-7]}},payload:{type:'terminal',node_id:9,outputs:[{type:'content',content:'Done'}]}})};
 }});
 client.on('session:error',e=>events.push(e));
 const s=await client.restoreSession(initial);
 assert.equal(calls.length,0);assert.equal(isNodePayload(s.currentPayload),true);
 const before=s.export();
 const choice=new EdgeChoiceBuilder({edgeId:-7,context:new ContextBuilder({v:1}),lang:'es'}).toObject();
 await assert.rejects(()=>s.selectEdge(choice.edge_id,choice.context),e=>e instanceof ExecKernelError&&e.isCode('EK-STATE')&&e.context.trace_id==='trace-fixture'&&e.context.private==='fixture-private');
 assert.deepEqual(s.export(),before);
 assert.equal(events.length,1);assert.equal(events[0].context.private,undefined);
 assert.equal(events[0].context.trace_id,'trace-fixture');
 const end=await s.selectEdge(choice.edge_id,choice.context);
 assert.equal(isTerminalPayload(end),true);assert.equal(s.state.graph_version,'1.0.0');assert.deepEqual(s.history.edges,[-7]);
 for(const request of calls){
   assert.equal(request.headers['X-Correlation-Id'],'fixture-corr');
   assert.equal(request.headers['X-Session-Id'],'fixture-s');
   assert.deepEqual(request.body,{session_id:'fixture-s',edge_id:-7,context:{v:1},lang:'es'});
 }
});
