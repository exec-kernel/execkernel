import {parseGraph,type GraphView} from '../shared/contracts/inspection';
import type {Locale} from '../shared/ui/locale';

export type NodeExtras={icon:string;tone:string};
export type EdgeExtras={icon:string};
export type Metadata={title:string;subtitle:string;description:string;extras:NodeExtras};
export type Label={text:string;description:string;extras:EdgeExtras};
export type NodeMetadata=Metadata&{nodeId:number;lang:Locale};
export type EdgeLabel=Label&{edgeId:number;lang:Locale};
export type Definition={graph:GraphView;graphCode:string;graphRevision:string;checksum:string;rootNodeId:number;metadata:NodeMetadata[];labels:EdgeLabel[]};
export type Workspace={workspaceId:string;expiresAt:number};
export type Run={workspaceId:string;runId:string;revision:string;graphCode:string;graphRevision:string;checksum:string;lang:Locale;
 state:{nodeId:number;isTerminal:boolean;history:{nodes:number[];edges:number[];overflow_policy:'preserve'};context:[]};
 metadata:Metadata;edges:{id:number;from:number;to:number;label:Label;availability:'available';enabled:true}[]};

const invalid=():never=>{throw new Error('Invalid B02 response');};
const object=(x:unknown):Record<string,unknown>=>x!==null&&typeof x==='object'&&!Array.isArray(x)?x as Record<string,unknown>:invalid();
const list=(x:unknown):unknown[]=>Array.isArray(x)&&x.length<=1000?x:invalid();
const integer=(x:unknown):number=>typeof x==='number'&&Number.isSafeInteger(x)?x:invalid();
const string=(x:unknown):string=>typeof x==='string'&&x.length>0&&x.length<=4096?x:invalid();
const hex=(x:unknown,n:number)=>typeof x==='string'&&x.length===n&&/^[a-f0-9]+$/.test(x)?x:invalid();
const locale=(x:unknown):Locale=>x==='en'||x==='es'?x:invalid();
const same=(a:unknown,b:unknown)=>JSON.stringify(a)===JSON.stringify(b);
function metadata(v:Record<string,unknown>):Metadata{
 const e=object(v.extras);
 if(Object.keys(e).sort().join(',')!=='icon,tone')return invalid();
 return {title:string(v.title),subtitle:string(v.subtitle),description:string(v.description),extras:{icon:string(e.icon),tone:string(e.tone)}};
}
function label(v:Record<string,unknown>):Label{
 const e=object(v.extras);
 if(Object.keys(e).join(',')!=='icon')return invalid();
 return {text:string(v.text),description:string(v.description),extras:{icon:string(e.icon)}};
}
export function parseDefinition(value:unknown):Definition{
 const v=object(value),graph=parseGraph(v),rootNodeId=integer(v.rootNodeId);
 if(v.graphCode!=='labels-metadata'||v.graphRevision!=='1.0.0'||rootNodeId!==10||
 !same(graph.nodes,[{id:10,isTerminal:false},{id:20,isTerminal:false},{id:90,isTerminal:true}])||
 !same(graph.edges,[{id:101,fromNode:10,toNode:20},{id:102,fromNode:10,toNode:90},{id:201,fromNode:20,toNode:90}]))return invalid();
 const ms=list(v.metadata).map(row=>{const m=object(row);return {nodeId:integer(m.nodeId),lang:locale(m.lang),...metadata(m)};});
 const ls=list(v.labels).map(row=>{const l=object(row);return {edgeId:integer(l.edgeId),lang:locale(l.lang),...label(l)};});
 if(ms.length!==6||ls.length!==6||!graph.nodes.every(n=>['en','es'].every(lang=>ms.filter(m=>m.nodeId===n.id&&m.lang===lang).length===1))||
 !graph.edges.every(e=>['en','es'].every(lang=>ls.filter(l=>l.edgeId===e.id&&l.lang===lang).length===1)))return invalid();
 return {graph,graphCode:v.graphCode,graphRevision:v.graphRevision,checksum:hex(v.checksum,64),rootNodeId,metadata:ms,labels:ls};
}
export function parseWorkspace(value:unknown):Workspace{
 const v=object(value);if(v.app!=='labels-metadata')return invalid();
 return {workspaceId:hex(v.workspaceId,32),expiresAt:integer(v.expiresAt)};
}
export function parseRun(value:unknown,d:Definition,w:Workspace,expectedLang:Locale):Run{
 const v=object(object(value).run),s=object(v.state),p=object(v.payload),h=object(s.history),lang=locale(v.lang);
 const nodeId=integer(s.nodeId),n=d.graph.nodes.find(n=>n.id===nodeId);
 const nodes=list(h.nodes).map(integer),edges=list(h.edges).map(integer);
 if(lang!==expectedLang||v.workspaceId!==w.workspaceId||v.graphCode!==d.graphCode||v.graphRevision!==d.graphRevision||v.definitionChecksum!==d.checksum||
 !n||s.isTerminal!==n.isTerminal||p.nodeId!==nodeId||p.type!==(n.isTerminal?'terminal':'node')||nodes.length!==edges.length+1||
 nodes[0]!==d.rootNodeId||new Set(nodes).size!==nodes.length||new Set(edges).size!==edges.length||nodes.at(-1)!==nodeId||
 h.overflow_policy!=='preserve'||list(s.context).length!==0||list(p.outputs).length!==0||
 edges.some((id,i)=>!d.graph.edges.some(e=>e.id===id&&e.fromNode===nodes[i]&&e.toNode===nodes[i+1])))return invalid();
 const m=metadata(p),expected=d.metadata.find(m=>m.nodeId===nodeId&&m.lang===lang);
 if(!expected||!same(m,metadata(expected)))return invalid();
 const outgoing=list(p.edges).map(x=>{
  const e=object(x),id=integer(e.id),from=integer(e.from),to=integer(e.to);
  if(e.availability!=='available'||e.enabled!==true||from!==nodeId||!d.graph.edges.some(g=>g.id===id&&g.fromNode===from&&g.toNode===to))return invalid();
  const labels=list(e.labels);if(labels.length!==1)return invalid();
  const observed=label(object(labels[0])),expected=d.labels.find(l=>l.edgeId===id&&l.lang===lang);
  if(!expected||!same(observed,label(expected)))return invalid();
  return {id,from,to,label:observed,availability:'available' as const,enabled:true as const};
 });
 if(new Set(outgoing.map(e=>e.id)).size!==outgoing.length||(n.isTerminal&&outgoing.length))return invalid();
 return {workspaceId:w.workspaceId,runId:hex(v.runId,32),revision:hex(v.revision,64),graphCode:d.graphCode,graphRevision:d.graphRevision,checksum:d.checksum,lang,
 state:{nodeId,isTerminal:n.isTerminal,history:{nodes,edges,overflow_policy:'preserve'},context:[]},metadata:m,edges:outgoing};
}
/** Locale changes must preserve all observed execution facts, not just the revision. */
export function compareExecution(before:Run,after:Run):'same'|'changed'|'inconsistent'{
 if(before.workspaceId!==after.workspaceId||before.graphCode!==after.graphCode||before.graphRevision!==after.graphRevision||before.checksum!==after.checksum)return 'inconsistent';
 if(before.runId!==after.runId||before.revision!==after.revision)return 'changed';
 return same(before.state,after.state)&&same(before.edges.map(({label,...e})=>e).sort((a,b)=>a.id-b.id),after.edges.map(({label,...e})=>e).sort((a,b)=>a.id-b.id))?'same':'inconsistent';
}
async function request(path:string,data?:object):Promise<unknown>{
 const r=await fetch('/labels-metadata/api/'+path,{credentials:'same-origin',cache:'no-store',...(data?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data)}:{})});
 if(!r.ok)throw new Error('B02 request failed: '+r.status);
 return r.json();
}
export const definition=async()=>parseDefinition(await request('definition'));
export const workspace=async()=>parseWorkspace(await request('workspace'));
export const start=async(d:Definition,w:Workspace,lang:Locale)=>parseRun(await request('run/start',{workspaceId:w.workspaceId,lang}),d,w,lang);
export const read=async(d:Definition,w:Workspace,lang:Locale)=>parseRun(await request('run?lang='+lang),d,w,lang);
export const reset=async(d:Definition,w:Workspace,r:Run,lang:Locale)=>{
 const next=parseRun(await request('run/reset',{workspaceId:w.workspaceId,runId:r.runId,revision:r.revision,lang}),d,w,lang);
 if(next.runId===r.runId||next.revision===r.revision||next.state.nodeId!==d.rootNodeId||next.state.history.edges.length!==0)return invalid();
 return next;
};
export const choose=async(d:Definition,w:Workspace,r:Run,edgeId:number,lang:Locale)=>{
 if(!r.edges.some(e=>e.id===edgeId))return invalid();
 return parseRun(await request('run/choose',{workspaceId:w.workspaceId,runId:r.runId,revision:r.revision,edgeId,lang}),d,w,lang);
};

export type GraphSource={json:string;dsl:string};
export function parseSource(value:unknown,d:Definition):GraphSource{
 const v=object(value);
 if(v.graphCode!==d.graphCode||v.graphRevision!==d.graphRevision||v.checksum!==d.checksum)return invalid();
 const code=(x:unknown)=>typeof x==='string'&&x.length>0&&x.length<=131072?x:invalid();
 const json=code(v.json),dsl=code(v.dsl),fixture=object(JSON.parse(json));
 if(fixture.graph_code!==d.graphCode||fixture.graph_version!==d.graphRevision||fixture.graph_id!==62102||fixture.root_node_id!==d.rootNodeId)return invalid();
 const observed=parseDefinition({graphCode:fixture.graph_code,graphRevision:fixture.graph_version,checksum:v.checksum,rootNodeId:fixture.root_node_id,
  nodes:fixture.nodes,edges:fixture.edges,
  metadata:list(fixture.metadata).map(x=>{const m=object(x);return {...m,nodeId:m.node_id};}),
  labels:list(fixture.labels).map(x=>{const l=object(x);return {...l,edgeId:l.edge_id};})});
 if(!same(observed,d))return invalid();
 return {json,dsl};
}
export const source=async(d:Definition)=>parseSource(await request('source'),d);
