'use strict';
const W=require('./wire');
function normalizeLabel(value) {
  const row=W.object(value,'edge.label');
  if(typeof row.text!=='string') W.invalid('edge.label.text');
  return W.compact({text:row.text,description:W.text(row.description,'label.description'),
    extras:row.extras==null?row.extras:W.map(row.extras,'label.extras')});
}
function normalizeEdge(value) {
  const e=W.object(value,'edge');
  const labels=W.own(e,'labels')?W.list(e.labels,'edge.labels').map(normalizeLabel):undefined;
  const label=W.text(W.own(e,'label')?e.label:labels?.[0]?.text,'edge.label');
  const from=W.alias(e,['from','fromNode']),to=W.alias(e,['to','toNode']);
  const result=W.compact({id:W.id(W.alias(e,['id','edge_id','edgeId']),'edge.id'),label,
    from:from===undefined?undefined:W.id(from,'edge.from'),to:to===undefined?undefined:W.id(to,'edge.to'),labels});
  if(W.own(e,'enabled')) {
    if(typeof e.enabled!=='boolean')W.invalid('edge.enabled');
    result.enabled=e.enabled;
  }
  if(W.own(e,'availability')) {
    if(!['available','blocked','pending'].includes(e.availability))W.invalid('edge.availability');
    if(W.own(e,'enabled')&&e.enabled!==(e.availability!=='blocked'))W.invalid('edge.enabled');
    result.availability=e.availability;
  }
  const reason=W.text(W.alias(e,['disabledReason','disabled_reason']),'edge.disabled_reason');
  if(reason!==undefined) {
    if(e.availability&&e.availability!=='blocked'&&reason!==null) W.invalid('edge.disabled_reason');
    result.disabledReason=reason;
  }
  return result;
}
function normalizeOutput(value) {
  const o=W.object(value,'output');
  if(typeof o.type!=='string'||!o.type)W.invalid('output.type');
  return W.compact({type:o.type,url:W.text(o.url,'output.url'),label:W.text(o.label,'output.label'),
    lang:W.text(o.lang,'output.lang'),content:W.text(o.content,'output.content'),
    openBehavior:W.text(W.alias(o,['openBehavior','open_behavior']),'output.open_behavior')});
}
function normalizePayload(payload) {
  if(payload===null)return null;
  const p=W.object(payload,'payload');
  const hasEdges=W.own(p,'edges'),hasOutputs=W.own(p,'outputs');
  if(hasEdges===hasOutputs)W.invalid('payload.type');
  const type=W.own(p,'type')?p.type:hasEdges?'node':'terminal';
  if(type!==(hasEdges?'node':'terminal'))W.invalid('payload.type');
  const result=W.compact({type,nodeId:W.id(W.alias(p,['nodeId','node_id']),'payload.node_id'),
    title:W.text(p.title,'payload.title'),subtitle:W.text(p.subtitle,'payload.subtitle'),
    description:W.text(p.description,'payload.description'),
    extras:p.extras==null?p.extras:W.map(p.extras,'payload.extras')});
  if(type==='node') {
    result.edges=W.list(p.edges,'edges').map(normalizeEdge);
    if(new Set(result.edges.map(e=>e.id)).size!==result.edges.length)W.invalid('edge.id');
  } else result.outputs=W.list(p.outputs,'outputs').map(normalizeOutput);
  return result;
}
module.exports=normalizePayload;
