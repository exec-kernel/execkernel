'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const {ExecKernelClient,HttpTransport,ExecKernelError}=require('../src');
const marker='synthetic-private-exposure-fixture';
test('transport diagnostic events are metadata-only, functional wire unchanged',async()=>{
 const seen=[];let call;
 const t=new HttpTransport({baseUrl:'https://example.test',apiKey:marker,
  emitter:{emit:(event,p)=>seen.push([event,p])},fetchImpl:async(url,init)=>{
   call={url,init};return {status:200,json:async()=>({secret:marker,deleted:true})};
 }});
 const r=await t.post('/execkernel/session/'+encodeURIComponent(marker),{secret:marker});
 assert.equal(r.secret,marker);
 assert.equal(call.init.headers.Authorization,'Bearer '+marker);
 assert.equal(JSON.parse(call.init.body).secret,marker);
 assert.ok(!JSON.stringify(seen).includes(marker));
 assert.equal(seen[0][1].endpoint,'/execkernel/session/{session_id}');
 assert.equal(seen[1][1].status,200);
 assert.ok(!JSON.stringify(t).includes(marker));
});
test('error listener sees safe detached typed error, cannot change thrown error',async()=>{
 const c=new ExecKernelClient({baseUrl:'https://example.test',flowId:'demo',fetchImpl:async()=>({
  status:409,headers:{get:()=> 'trace-fixture'},json:async()=>({error:{ek_code:'EK-STATE-007',message:marker,context:{secret:marker}}})
 })});
 let seen;
 c.on('session:error',e=>{seen=e;try{e.context.http=200;}catch(_){}});
 await assert.rejects(()=>c.startSession({v:marker}),e=>{
  assert.ok(e instanceof ExecKernelError);
  assert.equal(e.message,marker);assert.equal(e.context.secret,marker);
  assert.equal(e.context.http,409);assert.notEqual(e,seen);return true;
 });
 assert.ok(seen instanceof ExecKernelError);
 assert.equal(seen.ekCode,'EK-STATE-007');assert.equal(seen.context.http,409);
 assert.equal(seen.context.trace_id,'trace-fixture');
 assert.ok(!JSON.stringify(seen).includes(marker));assert.ok(!seen.message.includes(marker));
});
