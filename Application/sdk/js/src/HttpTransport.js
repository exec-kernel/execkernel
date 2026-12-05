'use strict';
const ExecKernelError=require('./ExecKernelError');
const W=require('./utils/wire');
const D=require('./utils/diagnostic');
class HttpTransport {
  #apiKey;
  constructor({baseUrl,apiKey,fetchImpl,emitter,correlationId,sessionId}={}) {
    if(typeof baseUrl!=='string'||!baseUrl)throw new TypeError('baseUrl is required');
    const url=new URL(baseUrl);
    if(!['http:','https:'].includes(url.protocol)||url.username||url.password||url.search||url.hash||/[\x00-\x20\x7f]/.test(baseUrl))throw new TypeError('Invalid HTTP(S) base URL');
    this.baseUrl=baseUrl.replace(/\/+$/,'');this.#apiKey=apiKey;this.fetchImpl=fetchImpl||(typeof fetch!=='undefined'?fetch.bind(globalThis):null);
    this.emitter=emitter;this.correlationId=correlationId??null;this.sessionId=sessionId??null;
    if(typeof this.fetchImpl!=='function')throw new TypeError('No fetch implementation available');
  }
  post(path,body={},options={}){return this._request('POST',path,body,options);}
  get(path,options={}){return this._request('GET',path,undefined,options);}
  delete(path,options={}){return this._request('DELETE',path,undefined,options);}
  async _request(method,path,body,options) {
    const url=this.baseUrl+path;
    const headers={'Content-Type':'application/json'};
    const correlationId=W.own(options,'correlationId')?options.correlationId:this.correlationId;
    const sessionId=W.own(options,'sessionId')?options.sessionId:this.sessionId;
    if(this.#apiKey!=null)headers.Authorization='Bearer '+this.#apiKey;
    if(correlationId!=null)headers['X-Correlation-Id']=correlationId;
    if(sessionId!=null)headers['X-Session-Id']=W.sid(sessionId);
    for(const value of Object.values(headers))if(typeof value!=='string'||/[\x00-\x1f\x7f]/.test(value))W.invalid('http.header','EK-INPUT-400');
    const data=body===undefined?undefined:W.object(body,'request');
    const init=W.compact({method,headers,redirect:'manual',body:data===undefined?undefined:JSON.stringify(data)});
    D.emit(this.emitter,'http:request',D.http(method,url));
    let response;
    try {response=await this.fetchImpl(url,init);}
    catch(e){throw new ExecKernelError({ek_code:'EK-EXTERNAL-000',type:'NetworkError',message:'Unable to contact ExecKernel service',context:{}});}
    const status=response?.status;
    if(!Number.isInteger(status)||status<200||status>599)W.invalid('http.status','EK-SYS-003');
    const meta={http:status};
    const trace=response.headers?.get?.('X-Trace-Id');
    if(typeof trace==='string'&&trace.trim()&&!/[\x00-\x1f\x7f,]/.test(trace))meta.trace_id=trace;
    let result;
    try {
      // Native fetch exposes raw text; legacy injected mocks may only expose decoded JSON.
      result=typeof response.text==='function'?W.parse(await response.text()):W.object(await response.json(),'response');
    } catch(e) {
      throw new ExecKernelError({ek_code:status<300?'EK-SYS-003':'EK-EXTERNAL-000',type:'InvalidResponse',message:'Invalid JSON response',context:meta});
    }
    D.emit(this.emitter,'http:response',D.http(method,url,status,result));
    if(status>=300||(W.own(result,'error')&&result.error!==false&&result.error!==null)) {
      const err=ExecKernelError.fromUnknown(result);
      err.context={...err.context,...meta};
      throw err;
    }
    return result;
  }
  setCorrelationId(v){this.correlationId=v??null;}
  setSessionId(v){this.sessionId=v??null;}
}
module.exports=HttpTransport;
