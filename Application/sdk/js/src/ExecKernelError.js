'use strict';
const record=v=>v!==null&&typeof v==='object'&&!Array.isArray(v);
const nonempty=v=>typeof v==='string'&&v.length>0;
class ExecKernelError extends Error {
  constructor({ek_code,type,message,context,severity,hint}={}) {
    super(typeof message==='string'?message:'ExecKernel error');
    this.name=nonempty(type)?type:'ExecKernelError';
    this.type=this.name;
    this.ekCode=nonempty(ek_code)&&ek_code.startsWith('EK-')?ek_code:'EK-EXTERNAL-000';
    this.context=record(context)?{...context}:{};
    if(typeof severity==='string')this.severity=severity;
    if(typeof hint==='string'||hint===null)this.hint=hint;
  }
  isCode(prefix){return this.ekCode.startsWith(prefix);}
  static fromUnknown(error) {
    if(error instanceof ExecKernelError)return error;
    const root=record(error)?error:{};
    const data=record(root.error)?root.error:root;
    const codes=['ek_code','ekCode','code'].filter(k=>Object.prototype.hasOwnProperty.call(data,k)).map(k=>data[k]);
    const code=codes.length&&codes.every(c=>c===codes[0])?codes[0]:undefined;
    const details=record(data.details)?data.details:{};
    const context=record(data.context)?data.context:{};
    const meta={};
    const http=data.http??data.http_status??context.http??details.http;
    if(Number.isInteger(http)&&http>=100&&http<=599)meta.http=http;
    const trace=data.trace_id??root.trace_id??context.trace_id??details.trace_id;
    if(typeof trace==='string'&&trace.trim()&&!/[\x00-\x1f\x7f]/.test(trace))meta.trace_id=trace;
    return new ExecKernelError({ek_code:code,type:nonempty(data.type)?data.type:'ExternalError',
      message:typeof data.message==='string'?data.message:typeof root.message==='string'?root.message:typeof error==='string'?error:'Unknown remote error',
      context:{...details,...context,...meta},severity:data.severity,hint:data.hint});
  }
}
module.exports=ExecKernelError;
