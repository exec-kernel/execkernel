'use strict';
const normalizePayload=require('./utils/normalizePayload');
const W=require('./utils/wire');
// The predicate describes the supplied object, not a repaired wire alias.
function visibleData(value,seen=new Set()){
  if(value===null||typeof value!=='object')return true;
  if(seen.has(value))return false;
  seen.add(value);
  const array=Array.isArray(value);
  for(const key of Object.getOwnPropertyNames(value)){
    if(array&&key==='length')continue;
    const descriptor=Object.getOwnPropertyDescriptor(value,key);
    if(!descriptor.enumerable||!W.own(descriptor,'value')||!visibleData(descriptor.value,seen))return false;
  }
  seen.delete(value);
  return true;
}
function matches(payload,type){
  try{
    const p=W.object(payload,'payload');
    if(!visibleData(payload))return false;
    if(!W.own(p,'type')||p.type!==type||!Number.isSafeInteger(p.nodeId))return false;
    if(p.extras!=null&&!W.record(p.extras))return false;
    const normalized=normalizePayload(p);
    if(normalized.type!==type)return false;
    if(type==='node'){
      for(const edge of p.edges){
        if(!Number.isSafeInteger(edge.id))return false;
        for(const label of edge.labels??[])if(label.extras!=null&&!W.record(label.extras))return false;
      }
    }
    return true;
  }catch(_){return false;}
}
module.exports={isNodePayload:p=>matches(p,'node'),isTerminalPayload:p=>matches(p,'terminal')};
