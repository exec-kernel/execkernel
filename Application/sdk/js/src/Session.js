'use strict';
const ExecKernelError=require('./ExecKernelError');
const W=require('./utils/wire');
const D=require('./utils/diagnostic');
const S=require('./utils/sessionWire');
class Session {
  #data;
  #busy=false;
  #gate;
  constructor({sessionId,state={},payload=null,transport,emitter,flowId,lang,correlationId=null,gate}={}) {
    this.transport=transport;this.emitter=emitter;this.#gate=gate??new S.OperationGate();
    this.#data=this.#prepare(W.compact({sessionId,state,payload,flowId,lang,correlationId}));
  }
  #prepare(value) {
    const p=W.object(value,'snapshot');
    const sessionId=W.alias(p,['sessionId','session_id']);
    if(sessionId!==undefined)W.optionalToken(W.sid(sessionId),'session_id');
    const flowId=W.alias(p,['flowId','flow_id']);
    if(flowId!==undefined&&typeof flowId!=='string')W.invalid('flowId');
    const pair=S.validatePair(W.own(p,'state')?p.state:{},p.payload??null);
    const inner=W.alias(pair.state,['session_id','sessionId']);
    if(inner!==undefined&&inner!==sessionId)W.invalid('session_id');
    const correlationId=W.optionalToken(W.alias(p,['correlationId','correlation_id'],null),'correlation_id');
    return W.freeze(W.compact({sessionId,...pair,flowId,lang:W.optionalToken(p.lang,'lang'),correlationId}));
  }
  get sessionId(){return this.#data.sessionId;}
  get state(){return this.#data.state;}
  get currentPayload(){return this.#data.payload;}
  get flowId(){return this.#data.flowId;}
  get lang(){return this.#data.lang;}
  get correlationId(){return this.#data.correlationId;}
  get currentNode(){return this.currentPayload?.type==='node'?this.currentPayload:null;}
  get history(){return this.state.history??(this.state.edges||this.state.nodes?{edges:this.state.edges??[],nodes:this.state.nodes??[]}:null);}
  get context(){return this.state.context??null;}
  get timestamps(){
    const {created_at,updated_at,last_transition_at}=this.state;
    return created_at==null&&updated_at==null&&last_transition_at==null?null:W.compact({created_at,updated_at,last_transition_at});
  }
  async #operation(fn) {
    let acquired=false;
    try{
      if(this.#busy)W.invalid('session_operation_in_flight');
      this.#busy=true;acquired=true;
      return await this.#gate.run(this.sessionId,fn);
    }catch(e){const error=ExecKernelError.fromUnknown(e);D.emitError(this.emitter,error);throw error;}
    finally{if(acquired)this.#busy=false;}
  }
  async selectEdge(edgeId,context={}) {
    return this.#operation(async()=>{
      const sessionId=W.sid(this.sessionId);
      const body=W.compact({session_id:sessionId,edge_id:W.id(edgeId,'edge_id'),context:W.context(context),lang:this.lang});
      const reply=await this.transport.post('/execkernel/session/next',body,{sessionId,correlationId:this.correlationId});
      const result=S.remote(reply,sessionId,this.state.graph_code);
      this.#data=this.#prepare({...this.#data,...result});
      this.#emitPayload();
      return this.currentPayload;
    });
  }
  async start(context={}) {
    return this.#operation(async()=>{
      if(typeof this.flowId!=='string'||!this.flowId.trim())W.invalid('flowId','EK-INPUT-400');
      const reply=await this.transport.post('/execkernel/session/start',W.compact({flow:this.flowId,context:W.context(context),lang:this.lang}),{sessionId:null,correlationId:this.correlationId});
      const result=S.remote(reply);
      this.#data=this.#prepare({...this.#data,...result});
      this.emitter?.emit('session:start',this);this.#emitPayload();
      return this.currentPayload;
    });
  }
  export(){return W.copy(this.#data,'snapshot');}
  import(value){
    if(this.#busy||this.#gate.busy(this.sessionId))W.invalid('session_operation_in_flight');
    const p=W.object(value,'snapshot');
    const incoming=W.alias(p,['sessionId','session_id']);
    if(incoming!==undefined&&incoming!==this.sessionId&&(!W.own(p,'state')||!W.own(p,'payload')))W.invalid('snapshot.identity');
    const merged={...this.#data,...p};
    for(const [canonical,legacy] of [['sessionId','session_id'],['flowId','flow_id'],['correlationId','correlation_id']]){
      const v=W.alias(p,[canonical,legacy]);if(v!==undefined){merged[canonical]=v;delete merged[legacy];}
    }
    const next=this.#prepare(merged);
    this.#data=next;return this;
  }
  #emitPayload(){if(this.currentPayload)this.emitter?.emit(this.currentPayload.type==='terminal'?'session:terminal':'session:node',this.currentPayload);}
}
module.exports=Session;
