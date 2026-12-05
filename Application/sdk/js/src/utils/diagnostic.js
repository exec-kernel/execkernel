'use strict';
const ExecKernelError=require('../ExecKernelError');
function code(v){return typeof v==='string'&&v.length<=96&&/^EK-[A-Z0-9]+(?:-[A-Z0-9]+)*$(?![\s\S])/.test(v)?v:'EK-EXTERNAL-000';}
function trace(v){return typeof v==='string'&&/^[A-Za-z0-9_.:-]{1,128}$(?![\s\S])/.test(v)&&v!=='0'.repeat(32)?v:null;}
function endpoint(url){
 let path;
 try{path=new URL(url).pathname;}catch(_){return 'unknown';}
 for(const route of ['session/start','session/next','session/resume','session/destroy','graph/inspect']){
  if(path.endsWith('/execkernel/'+route))return '/execkernel/'+route;
 }
 if(/\/execkernel\/sessions\/[^/]+\/status$/.test(path))return '/execkernel/sessions/{session_id}/status';
 if(/\/execkernel\/session\/[^/]+$/.test(path))return '/execkernel/session/{session_id}';
 return 'unknown';
}
function http(method,url,status,body){
 const out={method:['GET','POST','DELETE','PUT','PATCH','HEAD','OPTIONS'].includes(method)?method:'unknown',endpoint:endpoint(url)};
 if(status!==undefined){
  out.status=Number.isInteger(status)&&status>=100&&status<=599?status:null;
  if(body?.error&&typeof body.error==='object')out.ek_code=code(body.error.ek_code??body.error.code);
  else if(typeof body?.error==='string')out.ek_code=code(body.error);
 }
 return Object.freeze(out);
}
function error(e){
 const context={};
 if(Number.isInteger(e.context?.http)&&e.context.http>=100&&e.context.http<=599)context.http=e.context.http;
 const id=trace(e.context?.trace_id);if(id!==null)context.trace_id=id;
 const severity=typeof e.severity==='string'&&['FATAL','BLOCKER','RULE_FAILURE','WARNING','INFO','ERROR'].includes(e.severity.toUpperCase())?e.severity:undefined;
 const projected=new ExecKernelError({ek_code:code(e.ekCode),type:'ExecKernelError',message:'ExecKernel error',context,severity});
 delete projected.stack;
 Object.freeze(projected.context);
 return Object.freeze(projected);
}
function emit(emitter,event,payload){try{emitter?.emit(event,payload);}catch(_){}}
function emitError(emitter,e){try{emit(emitter,'session:error',error(e));}catch(_){}}
module.exports={http,error,emit,emitError};
