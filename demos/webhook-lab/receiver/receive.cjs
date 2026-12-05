'use strict';
// The private receiver is deliberately stateless. Return the exact received
// bytes as an acknowledgement; never reconstruct JSON or claim a receipt on error.
module.exports.register=async function(app){
  app.removeContentTypeParser('application/json');
  app.addContentTypeParser('application/json',{parseAs:'buffer',bodyLimit:8192},(_request,body,done)=>done(null,body));
  const hex=(v,n)=>typeof v==='string'&&v.length===n&&/^[a-f0-9]+$/.test(v);
  app.post('/__webhook-lab/receive',{bodyLimit:8192},async(request,reply)=>{
    if(request.raw.url!=='/__webhook-lab/receive'||request.headers['content-type']!=='application/json'||!Buffer.isBuffer(request.body))return reply.code(415).send({error:'json_required'});
    const bytes=request.body;
    let v;
    try{v=JSON.parse(new TextDecoder('utf-8',{fatal:true}).decode(bytes));}catch{return reply.code(400).send({error:'invalid_json'});}
    if(!v||typeof v!=='object'||Array.isArray(v)||v.event!=='execkernel.node.terminal'||v.graph!=='webhook-lab'||v.graph_version!=='1.0.0'||v.context_scope!=='result'||v.node_id!==90||!hex(v.session_id,32)||!hex(v.delivery_id,64)||!hex(v.event_id,64)||!Array.isArray(v.outputs)||v.outputs.length!==0)return reply.code(422).send({error:'unexpected_event'});
    const c=v.context;
    if(!c||Object.keys(c).sort().join(',')!=='priority,product,quantity,warehouse'||!['monitor-27','keyboard','mouse'].includes(c.product)||!Number.isInteger(c.quantity)||c.quantity<1||c.quantity>100||!['valencia','madrid','barcelona'].includes(c.warehouse)||!['standard','urgent'].includes(c.priority))return reply.code(422).send({error:'unexpected_context'});
    return reply.code(200).header('Cache-Control','no-store').type('application/json').send(bytes);
  });
};
