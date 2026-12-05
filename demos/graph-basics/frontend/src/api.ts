import {parseGraph,type GraphView} from '../shared/contracts/inspection';
import type {Locale} from '../shared/ui/locale';

export type Definition={graph:GraphView;graphCode:string;graphRevision:string;checksum:string;rootNodeId:number};
export type Workspace={workspaceId:string;expiresAt:number};
export type Run={workspaceId:string;runId:string;revision:string;state:{nodeId:number;isTerminal:boolean;history:{nodes:number[];edges:number[]}};title:string;edges:{id:number;from:number;to:number;label:string;availability:'available';enabled:true}[]};
const invalid=():never=>{throw new Error('Invalid B01 response');};
const object=(x:unknown):Record<string,unknown>=>x!==null&&typeof x==='object'&&!Array.isArray(x)?x as Record<string,unknown>:invalid();
const list=(x:unknown):unknown[]=>Array.isArray(x)?x:invalid();
const integer=(x:unknown):number=>typeof x==='number'&&Number.isSafeInteger(x)?x:invalid();
const string=(x:unknown):string=>typeof x==='string'&&x.length<=4096?x:invalid();
const hex=(x:unknown,n:number)=>typeof x==='string'&&x.length===n&&/^[a-f0-9]+$/.test(x)?x:invalid();
export function parseDefinition(value:unknown):Definition{
 const v=object(value),graph=parseGraph(v),rootNodeId=integer(v.rootNodeId);
 if(v.graphCode!=='graph-basics'||v.graphRevision!=='1.0.0'||!graph.nodes.some(n=>n.id===rootNodeId&&!n.isTerminal))return invalid();
 return {graph,graphCode:v.graphCode,graphRevision:v.graphRevision,checksum:hex(v.checksum,64),rootNodeId};
}
export function parseWorkspace(value:unknown):Workspace{
 const v=object(value);if(v.app!=='graph-basics')return invalid();
 return {workspaceId:hex(v.workspaceId,32),expiresAt:integer(v.expiresAt)};
}
export function parseRun(value:unknown,d:Definition,w:Workspace):Run{
 const v=object(object(value).run),s=object(v.state),p=object(v.payload),h=object(s.history);
 const nodeId=integer(s.nodeId),n=d.graph.nodes.find(n=>n.id===nodeId);
 const nodes=list(h.nodes).map(integer),edges=list(h.edges).map(integer);
 if(v.workspaceId!==w.workspaceId||v.graphCode!==d.graphCode||v.graphRevision!==d.graphRevision||v.definitionChecksum!==d.checksum||
    !n||s.isTerminal!==n.isTerminal||p.nodeId!==nodeId||p.type!==(n.isTerminal?'terminal':'node')||nodes.length!==edges.length+1||
    nodes[0]!==d.rootNodeId||new Set(nodes).size!==nodes.length||new Set(edges).size!==edges.length||nodes.at(-1)!==nodeId||list(p.outputs).length!==0||
    edges.some((id,i)=>!d.graph.edges.some(e=>e.id===id&&e.fromNode===nodes[i]&&e.toNode===nodes[i+1])))return invalid();
 const outgoing=list(p.edges).map(x=>{
  const e=object(x),id=integer(e.id),from=integer(e.from),to=integer(e.to);
  if(e.availability!=='available'||e.enabled!==true||from!==nodeId||!d.graph.edges.some(g=>g.id===id&&g.fromNode===from&&g.toNode===to))return invalid();
  const label=object(list(e.labels)[0]);
  return {id,from,to,label:string(label.text),availability:'available' as const,enabled:true as const};
 });
 if(new Set(outgoing.map(e=>e.id)).size!==outgoing.length||(n.isTerminal&&outgoing.length))return invalid();
 return {workspaceId:w.workspaceId,runId:hex(v.runId,32),revision:hex(v.revision,64),state:{nodeId,isTerminal:n.isTerminal,history:{nodes,edges}},title:string(p.title),edges:outgoing};
}
async function request(path:string,data?:object):Promise<unknown>{
 const r=await fetch('/graph-basics/api/'+path,{credentials:'same-origin',cache:'no-store',...(data?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data)}:{})});
 if(!r.ok)throw new Error('B01 request failed: '+r.status);
 return r.json();
}
export const definition=async()=>parseDefinition(await request('definition'));
export const workspace=async()=>parseWorkspace(await request('workspace'));
export const start=async(d:Definition,w:Workspace,lang:Locale)=>parseRun(await request('run/start',{workspaceId:w.workspaceId,lang}),d,w);
export const read=async(d:Definition,w:Workspace,lang:Locale)=>parseRun(await request('run?lang='+lang),d,w);
export const reset=async(d:Definition,w:Workspace,r:Run,lang:Locale)=>{
 const next=parseRun(await request('run/reset',{workspaceId:w.workspaceId,runId:r.runId,revision:r.revision,lang}),d,w);
 if(next.runId===r.runId||next.revision===r.revision||next.state.nodeId!==d.rootNodeId||next.state.history.edges.length!==0)return invalid();
 return next;
};

export const choose=async(d:Definition,w:Workspace,r:Run,edgeId:number,lang:Locale)=>{
 if(!r.edges.some(e=>e.id===edgeId))return invalid();
 return parseRun(await request('run/choose',{workspaceId:w.workspaceId,runId:r.runId,revision:r.revision,edgeId,lang}),d,w);
};

export type GraphSource={json:string;dsl:string};
export function parseSource(value:unknown,d:Definition):GraphSource{
 const v=object(value);
 if(v.graphCode!==d.graphCode||v.graphRevision!==d.graphRevision||v.checksum!==d.checksum)return invalid();
 // Bounded display-only strings. Do not regenerate or execute either language.
 const code=(x:unknown)=>typeof x==='string'&&x.length>0&&x.length<=131072?x:invalid();
 const json=code(v.json),dsl=code(v.dsl);
 const fixture=object(JSON.parse(json));
 if(fixture.graph_code!==d.graphCode||fixture.graph_version!==d.graphRevision||fixture.root_node_id!==d.rootNodeId)return invalid();
 return {json,dsl};
}
export const source=async(d:Definition)=>parseSource(await request('source'),d);
