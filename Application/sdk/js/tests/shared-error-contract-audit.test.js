'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const {ExecKernelClient,ExecKernelError,HttpTransport}=require('../src');
const reply=(body,status=200,trace=null)=>({status,ok:status>=200&&status<300,headers:{get:()=>trace},text:async()=>JSON.stringify(body)});

test('legacy middleware metadata and canonical Slim details survive error adaptation',async()=>{
 const cases=[
  {body:{error:{ek_code:'EK-CYCLE-001',message:'Blocked',severity:'BLOCKER',hint:'Other edge',context:{edge_id:0},http:409},trace_id:'legacy'},trace:null,expected:'legacy'},
  {body:{error:{code:'EK-CYCLE-001',message:'Blocked',severity:'BLOCKER',hint:'Other edge',details:{http:200,trace_id:'body'},context:{edge_id:0}}},trace:'header',expected:'header'}
 ];
 for(const c of cases){
  const t=new HttpTransport({baseUrl:'https://example.test',fetchImpl:async()=>reply(c.body,409,c.trace)});
  await assert.rejects(()=>t.post('/x',{}),e=>{
   assert.ok(e instanceof ExecKernelError);
   assert.equal(e.ekCode,'EK-CYCLE-001');assert.equal(e.message,'Blocked');assert.equal(e.severity,'BLOCKER');
   assert.equal(e.hint,'Other edge');assert.equal(e.context.http,409);assert.equal(e.context.trace_id,c.expected);
   assert.equal(e.context.edge_id,0);return true;
  });
 }
});

test('unconfirmed persistence is never committed to an SDK session',async()=>{
 const success={session_id:'s',state:{current_node:0},payload:{type:'node',node_id:0,edges:[]},persisted:true};
 const next={session_id:'s',state:{current_node:1},payload:{type:'terminal',node_id:1,outputs:[]},persisted:false,trace_id:'legacy'};
 let calls=0;
 const c=new ExecKernelClient({baseUrl:'https://example.test',flowId:'demo',fetchImpl:async()=>reply(++calls===1?success:next)});
 const s=await c.startSession();const before=s.export();
 await assert.rejects(()=>s.selectEdge(0),e=>e.ekCode==='EK-SYS-002'&&e.context.trace_id==='legacy');
 assert.deepEqual(s.export(),before);assert.equal(calls,2);
 const d=new ExecKernelClient({baseUrl:'https://example.test',flowId:'demo',fetchImpl:async()=>reply({...success,persisted:false})});
 await assert.rejects(()=>d.startSession(),e=>e.ekCode==='EK-SYS-002');
});

test('error code aliases conflict rather than silently choosing and reserved values remain data',()=>{
 const e=ExecKernelError.fromUnknown({error:{code:'EK-API-003',ek_code:'EK-CYCLE-001',context:{_message:'literal'}}});
 assert.equal(e.ekCode,'EK-EXTERNAL-000');assert.equal(e.context._message,'literal');
});
