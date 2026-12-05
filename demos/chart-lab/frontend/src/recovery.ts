import {hex,integer,obj,mode,quantity,parseContext,same,nodes,edgeIds,keys,type Mode,type Context,type Definition,type Workspace,type Run} from './api';
type Before={workspaceId:string;runId:string;revision:string;mode:Mode;nodes:number[];edges:number[];context:Context};
export type Intent={kind:'choose';before:Before;edgeId:number;quantity:number}|{kind:'reset';before:Before;mode:Mode};
export type Journal={w:Workspace;checksum:string;extensionChecksum:string;intent:Intent};
const key='execkernel-showcase-chart-lab-journal-v1';
const fail=():never=>{throw new Error('Invalid recovery journal');};
const ints=(v:unknown)=>Array.isArray(v)&&v.length<=5?v.map(integer):fail();
export function parseJournal(raw:unknown):Journal{
 const v=obj(raw),w=obj(v.w),i=obj(v.intent),b=obj(i.before);
 const workspaceId=hex(w.workspaceId,32),path=ints(b.nodes),edges=ints(b.edges),count=edges.length;
 if(b.workspaceId!==workspaceId||count>4||!same(path,nodes.slice(0,count+1))||!same(edges,edgeIds.slice(0,count)))return fail();
 const before:Before={workspaceId,runId:hex(b.runId,32),revision:hex(b.revision,64),mode:mode(b.mode),nodes:path,edges,context:parseContext(b.context,count)};
 const intent:Intent=i.kind==='choose'&&count<4&&i.edgeId===edgeIds[count]?{kind:'choose',before,edgeId:integer(i.edgeId),quantity:quantity(i.quantity)}:i.kind==='reset'?{kind:'reset',before,mode:mode(i.mode)}:fail();
 return {w:{workspaceId,expiresAt:integer(w.expiresAt)},checksum:hex(v.checksum,64),extensionChecksum:hex(v.extensionChecksum,64),intent};
}
export function loadJournal(){const raw=sessionStorage.getItem(key);return raw===null?null:parseJournal(JSON.parse(raw));}
export function saveJournal(j:Journal){sessionStorage.setItem(key,JSON.stringify(j));}
export function clearJournal(){sessionStorage.removeItem(key);}
export function makeIntent(r:Run,kind:'choose'|'reset',value:number|Mode):Intent{
 const before:Before={workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,mode:r.mode,nodes:r.state.history.nodes,edges:r.state.history.edges,context:r.state.context};
 if(kind==='reset')return {kind,before,mode:mode(value)};
 const edge=r.edges[0];if(!edge||!r.metadata.input)return fail();
 return {kind,before,edgeId:edge.id,quantity:quantity(value,r.metadata.input.min,r.metadata.input.max)};
}
export function outcome(i:Intent,r:Run,d:Definition):'unchanged'|'expected'|'diverged'{
 const b=i.before,h=r.state.history,c=r.state.context;
 if(r.workspaceId!==b.workspaceId)return 'diverged';
 if(r.mode===b.mode&&r.runId===b.runId&&r.revision===b.revision&&same(h.nodes,b.nodes)&&same(h.edges,b.edges)&&same(c,b.context))return 'unchanged';
 if(i.kind==='reset')return r.mode===i.mode&&r.runId!==b.runId&&r.revision!==b.revision&&same(h.nodes,[d.rootNodeId])&&h.edges.length===0&&same(c,d.initialContext)?'expected':'diverged';
 const index=b.edges.length,k=keys[index];
 return k&&r.mode===b.mode&&r.runId===b.runId&&r.revision!==b.revision&&same(h.nodes,[...b.nodes,nodes[index+1]])&&same(h.edges,[...b.edges,i.edgeId])&&same(c,{...b.context,[k]:i.quantity})?'expected':'diverged';
}
