'use strict';
const W=require('./wire');
const normalizePayload=require('./normalizePayload');
const ExecKernelError=require('../ExecKernelError');
function stateData(value,payload,requireNode=false) {
  const s=W.object(value,'state');
  const node=W.alias(s,['current_node','currentNode','node_id','nodeId']);
  if(node!==undefined||requireNode||payload!==null)W.id(node,'state.node_id');
  if(payload!==null&&payload.nodeId!==node)W.invalid('payload.identity');
  const terminal=W.alias(s,['is_terminal','isTerminal']);
  if(terminal!==undefined&&(typeof terminal!=='boolean'||(payload!==null&&terminal!==(payload.type==='terminal')))) W.invalid('state.is_terminal');
  if(W.own(s,'context')) {
    // PHP emits [] for an empty associative array.
    if(Array.isArray(s.context)&&s.context.length===0)s.context={};
    else s.context=W.context(s.context);
  }
  const ids=(v,k)=>W.list(v,k).forEach(x=>W.id(x,k));
  if(W.own(s,'history')) {
    if(Array.isArray(s.history))ids(s.history,'history');
    else {
      const h=W.object(s.history,'history');
      for(const k of ['nodes','edges']) if(W.own(h,k))ids(h[k],'history.'+k);
      if(W.own(h,'overflow_policy')&&typeof h.overflow_policy!=='string') W.invalid('history.overflow_policy');
    }
  }
  for(const k of ['nodes','edges'])if(W.own(s,k))ids(s[k],k);
  for(const k of ['created_at','updated_at','last_transition_at'])if(W.own(s,k)) W.id(s[k],k);
  if(s.created_at!==undefined&&s.updated_at!==undefined&&s.created_at>s.updated_at)W.invalid('state.timestamps');
  if(s.last_transition_at!==undefined&&((s.created_at!==undefined&&s.last_transition_at<s.created_at)||(s.updated_at!==undefined&&s.last_transition_at>s.updated_at)))W.invalid('state.timestamps');
  if(W.own(s,'graph_code')&&(typeof s.graph_code!=='string'||!s.graph_code.trim()))W.invalid('graph_code');
  if(W.own(s,'flow_id')&&s.flow_id!==null) {
    if(typeof s.flow_id!=='string')W.id(s.flow_id,'flow_id');
  }
  for(const k of ['graph_version','dsl_version'])if(W.own(s,k))W.text(s[k],k);
  return s;
}
function validatePair(state,payload,requireNode=false) {
  const p=payload===undefined||payload===null?null:normalizePayload(payload);
  return {state:stateData(state,p,requireNode),payload:p};
}
function remote(value,expectedId,expectedGraph) {
  const r=W.object(value,'response');
  if(W.own(r,'persisted')){
    if(typeof r.persisted!=='boolean')W.invalid('persisted');
    if(!r.persisted)throw new ExecKernelError({ek_code:'EK-SYS-002',type:'PersistenceError',
      message:'Session persistence not confirmed',context:typeof r.trace_id==='string'?{trace_id:r.trace_id}:{}});
  }
  if(!W.own(r,'state')||!W.own(r,'payload')||r.payload===null)W.invalid('response');
  const sessionId=W.sid(W.alias(r,['session_id','sessionId']));
  if(expectedId!==undefined&&sessionId!==expectedId)W.invalid('session_id');
  const {state,payload}=validatePair(r.state,r.payload,true);
  for(const keys of [['current_node','currentNode','node_id','nodeId'],['is_terminal','isTerminal']]) {
    const outer=W.alias(r,keys),innerValue=W.alias(state,keys);
    if(outer!==undefined&&outer!==innerValue) W.invalid(keys[0]);
  }
  const inner=W.alias(state,['session_id','sessionId']);
  if(inner!==undefined&&inner!==sessionId)W.invalid('session_id');
  if(expectedGraph!==undefined&&state.graph_code!==undefined&&state.graph_code!==expectedGraph)W.invalid('graph_code');
  return {sessionId,state,payload};
}
function inspect(value) {
  const root=W.object(value,'inspection');
  const p=W.object(W.alias(root,['graph','data'],root),'graph');
  const nodes=W.list(p.nodes,'nodes').map(x=>{
    const n=W.object(x,'node'),terminal=W.alias(n,['isTerminal','is_terminal']);
    if(typeof terminal!=='boolean')W.invalid('node.isTerminal');
    return {id:W.id(n.id,'node.id'),isTerminal:terminal};
  });
  const edges=W.list(p.edges,'edges').map(x=>{
    const e=W.object(x,'edge');
    return {id:W.id(e.id,'edge.id'),fromNode:W.id(W.alias(e,['fromNode','from']),'edge.from'),toNode:W.id(W.alias(e,['toNode','to']),'edge.to')};
  });
  const labels=W.list(p.labels,'labels').map(x=>{
    const l=W.object(x,'label');if(typeof l.lang!=='string'||typeof l.text!=='string')W.invalid('label');
    return W.compact({edgeId:W.id(W.alias(l,['edgeId','edge_id']),'label.edgeId'),lang:l.lang,text:l.text,
      description:W.text(l.description,'label.description'),extras:l.extras==null?l.extras:W.map(l.extras,'label.extras')});
  });
  return {nodes,edges,labels};
}
function status(value,expected) {
  const r=W.object(value,'status');
  const p=W.object(W.own(r,'status')?r.status:r,'status');
  for(const o of [r,p])if(W.alias(o,['session_id','sessionId'])!==undefined&&W.alias(o,['session_id','sessionId'])!==expected)W.invalid('session_id');
  return {currentNode:W.id(W.alias(p,['currentNode','current_node','node_id','nodeId']),'current_node'),
    nodeStatus:W.text(W.alias(p,['nodeStatus','node_status'],null),'nodeStatus'),
    logsTail:W.alias(p,['logsTail','logs_tail'],null)===null?null:W.list(W.alias(p,['logsTail','logs_tail']),'logsTail')};
}
class OperationGate {
  #active=new Set();
  busy(id){return id!==undefined&&this.#active.has(id);}
  async run(id,fn){
    if(this.busy(id))W.invalid('session_operation_in_flight');
    if(id!==undefined)this.#active.add(id);
    try{return await fn();}finally{if(id!==undefined)this.#active.delete(id);}
  }
}
module.exports={validatePair,remote,inspect,status,OperationGate};
