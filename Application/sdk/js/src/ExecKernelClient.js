'use strict';
const EventEmitter=require('./EventEmitter');
const ExecKernelError=require('./ExecKernelError');
const HttpTransport=require('./HttpTransport');
const Session=require('./Session');
const W=require('./utils/wire');
const D=require('./utils/diagnostic');
const S=require('./utils/sessionWire');
class ExecKernelClient extends EventEmitter {
  #gate=new S.OperationGate();
  constructor({baseUrl,flowId,apiKey,fetchImpl,lang,correlationId}) {
    super();
    this.baseUrl=baseUrl;this.flowId=flowId;this.lang=lang;this.correlationId=correlationId??null;
    this.transport=new HttpTransport({baseUrl,apiKey,fetchImpl,emitter:this,correlationId});
  }
  #session(fields={}){return new Session({...fields,transport:this.transport,emitter:this,gate:this.#gate});}
  async #operation(fn){
    try{return await fn();}catch(e){const error=ExecKernelError.fromUnknown(e);D.emitError(this,error);throw error;}
  }
  async startSession(context={}){
    // Session.start owns validation, commit and error event.
    const session=this.#session({flowId:this.flowId,lang:this.lang,correlationId:this.correlationId});
    await session.start(context);return session;
  }
  async inspect(flowId){
    return this.#operation(async()=>{
      const flow=flowId??this.flowId;if(typeof flow!=='string'||!flow.trim())W.invalid('flowId','EK-INPUT-400');
      return S.inspect(await this.transport.post('/execkernel/graph/inspect',{flow},{sessionId:null,correlationId:this.correlationId}));
    });
  }
  async status(sessionId){
    return this.#operation(async()=>{
      const id=W.sid(sessionId);
      return S.status(await this.transport.get('/execkernel/sessions/'+encodeURIComponent(id)+'/status',{sessionId:id,correlationId:this.correlationId}),id);
    });
  }
  async destroy(sessionId){
    return this.#operation(async()=>{
      const id=W.sid(sessionId);
      return this.#gate.run(id,async()=>{
        const r=W.object(await this.transport.delete('/execkernel/session/'+encodeURIComponent(id),{sessionId:id,correlationId:this.correlationId}),'delete');
        const echo=W.alias(r,['session_id','sessionId']);if(echo!==undefined&&echo!==id)W.invalid('session_id');
        return r.deleted===true;
      });
    });
  }
  async restoreSession(reference){
    return this.#operation(async()=>{
      const r=typeof reference==='string'?{sessionId:reference}:W.object(reference,'snapshot');
      const id=W.sid(W.alias(r,['sessionId','session_id']));
      if(W.own(r,'state')||W.own(r,'payload')){
        const session=this.#session({flowId:this.flowId,lang:this.lang,correlationId:this.correlationId});
        session.import(r);this.#emitPayload(session.currentPayload);return session;
      }
      return this.#gate.run(id,async()=>{
        const reply=await this.transport.post('/execkernel/session/resume',W.compact({session_id:id,lang:this.lang}),{sessionId:id,correlationId:this.correlationId});
        const result=S.remote(reply,id);
        const session=this.#session({sessionId:id,state:result.state,payload:result.payload,flowId:this.flowId,lang:this.lang,correlationId:this.correlationId});
        this.#emitPayload(session.currentPayload);return session;
      });
    });
  }
  #emitPayload(payload){if(payload)this.emit(payload.type==='terminal'?'session:terminal':'session:node',payload);}
}
module.exports=ExecKernelClient;
