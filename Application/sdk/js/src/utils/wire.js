'use strict';
const ExecKernelError = require('../ExecKernelError');
const own = (o,k) => Object.prototype.hasOwnProperty.call(o,k);
const record = v => v !== null && typeof v === 'object' && !Array.isArray(v)
  && [Object.prototype,null].includes(Object.getPrototypeOf(v));
const invalid = (field,code='EK-SESSION-002') => {
  throw new ExecKernelError({ek_code:code,type:'InvalidState',message:'Invalid SDK data',context:{field}});
};
function copy(v,field='data',seen=new Set(),depth=0) {
  if(v===null||typeof v==='string'||typeof v==='boolean') return v;
  if(typeof v==='number') {
    if(!Number.isFinite(v)||(Number.isInteger(v)&&!Number.isSafeInteger(v))) invalid(field);
    return v;
  }
  if(depth>=512||(!Array.isArray(v)&&!record(v))||seen.has(v)) invalid(field);
  if(Object.getOwnPropertySymbols(v).length) invalid(field);
  seen.add(v);
  let result;
  if(Array.isArray(v)) {
    result=[];
    if(Object.keys(v).length!==v.length) invalid(field);
    for(let i=0;i<v.length;i++) {
      const d=Object.getOwnPropertyDescriptor(v,String(i));
      if(!d||!own(d,'value')) invalid(field);
      result.push(copy(d.value,field,seen,depth+1));
    }
  } else {
    result={};
    for(const key of Object.keys(v)) {
      const d=Object.getOwnPropertyDescriptor(v,key);
      if(!own(d,'value')) invalid(field);
      Object.defineProperty(result,key,{value:copy(d.value,field,seen,depth+1),enumerable:true,writable:true,configurable:true});
    }
  }
  seen.delete(v);
  return result;
}
function object(v,field) { if(!record(v)) invalid(field);return copy(v,field); }
function equal(a,b) {
  if(a===b)return true;
  if(a===null||b===null||typeof a!=='object'||typeof b!=='object'||Array.isArray(a)!==Array.isArray(b))return false;
  const keys=Object.keys(a);
  return keys.length===Object.keys(b).length&&keys.every(k=>own(b,k)&&equal(a[k],b[k]));
}
function alias(o,keys,fallback) {
  let found=false,value=fallback;
  for(const k of keys) if(own(o,k)) {
    if(found&&!equal(value,o[k])) invalid(keys[0]);
    found=true;value=o[k];
  }
  return value;
}
function id(v,field) { if(!Number.isSafeInteger(v)) invalid(field);return v; }
function sid(v) { if(typeof v!=='string'||!v.trim()||v!==v.trim()) invalid('session_id','EK-INPUT-400');return v; }
function text(v,field) { if(v!==undefined&&v!==null&&typeof v!=='string') invalid(field);return v; }
function unicode(v) {
  // Portable JSON strings: reject isolated UTF-16 surrogate code units.
  return !/[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/.test(v);
}
function optionalToken(v,field) {
  if(v===undefined||v===null)return v;
  if(typeof v!=='string'||!v.trim()||!unicode(v)||/[\x00-\x1f\x7f]/.test(v))invalid(field);
  return v;
}
function list(v,field) { if(!Array.isArray(v)) invalid(field);return v; }
function context(v) { return object(v,'context'); }
function map(v,field) { return Array.isArray(v)&&v.length===0?{}:object(v,field); }
function freeze(v) { if(v!==null&&typeof v==='object') { for(const x of Object.values(v)) freeze(x);Object.freeze(v); }return v; }
function compact(o) { return Object.fromEntries(Object.entries(o).filter(([,v])=>v!==undefined)); }
// JSON.parse supplies syntax validation; scan the original object-key tokens before using decoded data.
// Ignore string values and arrays; compare decoded keys per object, including escape aliases.
function parse(textValue) {
  const parsed=JSON.parse(textValue);
  const stack=[];
  const tokens=/"(?:\\[\s\S]|[^"\\])*"|[{}\[\]]|:/g;
  let match;
  while((match=tokens.exec(textValue))) {
    const t=match[0];
    if(t==='{') stack.push(new Set());
    else if(t==='[') stack.push(null);
    else if(t==='}'||t===']') stack.pop();
    else if(t.startsWith('"')&&stack.at(-1) instanceof Set) {
      let i=tokens.lastIndex;while(/\s/.test(textValue[i]??'x'))i++;
      if(textValue[i]!==':')continue;
      const key=JSON.parse(t),keys=stack.at(-1);
      if(keys.has(key))invalid('duplicate_json_key','EK-SYS-003');
      keys.add(key);
    }
  }
  return object(parsed,'response');
}
module.exports={own,record,invalid,copy,object,equal,alias,id,sid,text,unicode,optionalToken,list,context,map,freeze,compact,parse};
