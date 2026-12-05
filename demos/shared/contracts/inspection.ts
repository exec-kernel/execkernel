// Presentation contract, not an extension of ExecKernel's execution API.
// The backend must explicitly authorize/sanitize every displayed business field.
export type InspectionMode = 'local' | 'remote';
export type Availability = 'available' | 'blocked' | 'pending';
export type Scalar = string | number | boolean | null;
export type GraphNode = {id:number; isTerminal:boolean};
export type GraphEdge = {id:number; fromNode:number; toNode:number};
export type GraphLabel = {edgeId:number; lang:string; text:string};
export type GraphView = {nodes:GraphNode[];edges:GraphEdge[];labels:GraphLabel[]};
export type EdgeStatus = {id:number;availability?:Availability;enabled?:boolean;disabledReason?:string};
export type OutputView = {type:string;label?:string;content?:string;lang?:string;url?:string};
export type SessionView = {
  nodeId:number; isTerminal:boolean; title?:string; context?:Record<string,Scalar>;
  history?:{nodes?:number[];edges?:number[]}; edges?:EdgeStatus[]; outputs?:OutputView[];
  graphVersion?:string;
};
export type InspectorModel = {
  mode:InspectionMode; graphCode:string; graph:GraphView;
  provenance:'sdk-inspect'|'isolated-sample'|'active-session';
  session?:SessionView;
};

const fail=()=>{throw new Error('Invalid inspection response');};
function obj(x:unknown):Record<string,unknown>{
  if(typeof x!=='object'||x===null||Array.isArray(x))return fail();
  return x as Record<string,unknown>;
}
function list(x:unknown):unknown[]{
  if(!Array.isArray(x)||x.length>10000)return fail();
  return x;
}
function id(x:unknown):number{
  if(typeof x!=='number'||!Number.isSafeInteger(x))return fail();
  return x;
}
function bool(x:unknown):boolean {if(typeof x!=='boolean')return fail();return x;}
function str(x:unknown):string{
  if(typeof x!=='string'||x.length>16384)return fail();
  return x;
}
function optionalText(x:unknown):string|undefined {return x==null?undefined:str(x);}
function unique(ids:number[]){if(new Set(ids).size!==ids.length)fail();}
export function parseGraph(x:unknown):GraphView{
  const v=obj(x);
  const nodes=list(v.nodes).map(r=>{const n=obj(r);return {id:id(n.id),isTerminal:bool(n.isTerminal??n.is_terminal)};});
  const nodeIds=new Set(nodes.map(n=>n.id));unique(nodes.map(n=>n.id));
  const edges=list(v.edges).map(r=>{const e=obj(r);return {id:id(e.id),fromNode:id(e.fromNode??e.from),toNode:id(e.toNode??e.to)};});
  const edgeIds=new Set(edges.map(e=>e.id));unique(edges.map(e=>e.id));
  if(edges.some(e=>!nodeIds.has(e.fromNode)||!nodeIds.has(e.toNode)))fail();
  const labels=list(v.labels).map(r=>{const l=obj(r);return {edgeId:id(l.edgeId??l.edge_id),lang:str(l.lang),text:str(l.text)};});
  if(labels.some(l=>!edgeIds.has(l.edgeId)))fail();
  return {nodes,edges,labels};
}
function scalar(x:unknown):x is Scalar{
  return x===null||typeof x==='string'||typeof x==='boolean'||(typeof x==='number'&&Number.isFinite(x));
}
/** Only explicitly allowed scalar context keys are displayed. Do not use this as authorization. */
export function projectContext(x:unknown,keys:readonly string[]):Record<string,Scalar>|undefined{
  if(x===undefined||x===null)return undefined;
  // PHP encodes an empty context as [].
  if(Array.isArray(x)&&x.length===0)return {};
  const source=obj(x);
  return Object.fromEntries(keys.filter(k=>Object.hasOwn(source,k)&&scalar(source[k])).map(k=>[k,source[k] as Scalar]));
}
function history(x:unknown):SessionView['history']{
  if(x==null||Array.isArray(x))return undefined; // ambiguous legacy lists are not guessed
  const h=obj(x);const out:NonNullable<SessionView['history']>={};
  if(h.nodes!==undefined)out.nodes=list(h.nodes).map(id);
  if(h.edges!==undefined)out.edges=list(h.edges).map(id);
  return Object.keys(out).length?out:undefined;
}
function edgeStatus(x:unknown):EdgeStatus{
  const e=obj(x);const a=e.availability;
  if(a!==undefined&&a!=='available'&&a!=='blocked'&&a!=='pending')fail();
  return {id:id(e.id),availability:a as Availability|undefined,
    enabled:e.enabled===undefined?undefined:bool(e.enabled),disabledReason:optionalText(e.disabledReason??e.disabled_reason)};
}
function output(x:unknown):OutputView{
  const o=obj(x);return {type:str(o.type),label:optionalText(o.label),content:optionalText(o.content),lang:optionalText(o.lang),url:optionalText(o.url)};
}
/** PHP SDK DTO and JS SDK state/payload projections. Missing metadata stays missing. */
export function projectSession(state:unknown,payload:unknown,allowedContext:readonly string[]):SessionView{
  const s=obj(state),p=payload==null?undefined:obj(payload);
  const nodeId=id(s.nodeId??s.current_node??s.currentNode??s.node_id??p?.nodeId);
  const isTerminal=bool(s.isTerminal??s.is_terminal??(p?.type==='terminal'?true:p?.type==='node'?false:undefined));
  if(p&&p.nodeId!==undefined&&id(p.nodeId)!==nodeId)fail();
  if(p?.type!==undefined&&p.type!==(isTerminal?'terminal':'node'))fail();
  if((isTerminal&&p?.edges!==undefined)||(!isTerminal&&p?.outputs!==undefined))fail();
  const edges=p?.edges===undefined?undefined:list(p.edges).map(edgeStatus);
  if(edges)unique(edges.map(e=>e.id));
  return {nodeId,isTerminal,title:optionalText(p?.title),context:projectContext(s.context,allowedContext),
    history:history(s.history),edges,outputs:p?.outputs===undefined?undefined:list(p.outputs).map(output),
    graphVersion:optionalText(s.graph_version??s.graphVersion)};
}
/** Decode the application's explicitly allowlisted presentation envelope. */
export function parseInspection(value:unknown,allowedContext:readonly string[]):InspectorModel{
  const v=obj(value);
  if(v.mode!=='local'&&v.mode!=='remote')return fail();
  if(v.provenance!=='sdk-inspect'&&v.provenance!=='isolated-sample'&&v.provenance!=='active-session')return fail();
  const graph=parseGraph(v.graph);
  const session=v.state==null?undefined:projectSession(v.state,v.payload,allowedContext);
  if(v.payload!=null&&!session)fail();
  if(session){
    const n=graph.nodes.find(n=>n.id===session.nodeId);
    if(!n||n.isTerminal!==session.isTerminal)fail();
    if(session.edges?.some(e=>!graph.edges.some(g=>g.id===e.id&&g.fromNode===session.nodeId)))fail();
    if(session.history?.nodes?.some(n=>!graph.nodes.some(g=>g.id===n)))fail();
    if(session.history?.edges?.some(e=>!graph.edges.some(g=>g.id===e)))fail();
  }
  return {mode:v.mode,graphCode:str(v.graphCode),graph,provenance:v.provenance,session};
}
export function edgeLabel(graph:GraphView,edge:number,lang:string):string|undefined{
  return graph.labels.find(l=>l.edgeId===edge&&l.lang===lang)?.text
    ??graph.labels.find(l=>l.edgeId===edge&&l.lang==='en')?.text;
}
