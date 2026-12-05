import {hex,integer,obj,parseContext,parseValues,parseDelivery,receiptCompatible,same,nodes,edgeIds,type Context,type Definition,type Workspace,type Run,type Delivery,type Values,type Draft} from './api';

type Before={workspaceId:string;runId:string;revision:string;nodes:number[];edges:number[];context:Context;delivery:Delivery};
export type Intent={kind:'choose';before:Before;edgeId:number;values:Values}|{kind:'reset';before:Before};
export type Journal={w:Workspace;checksum:string;intent:Intent};
export const journalKey='execkernel-showcase-webhook-lab-journal-v1';
const fail=():never=>{throw new Error('Invalid recovery journal');};
const ints=(v:unknown)=>Array.isArray(v)&&v.length<=3?v.map(integer):fail();
export function parseJournal(raw:unknown):Journal{
 const v=obj(raw),w=obj(v.w),i=obj(v.intent),b=obj(i.before);
 const workspaceId=hex(w.workspaceId,32),path=ints(b.nodes),edges=ints(b.edges),count=edges.length,runId=hex(b.runId,32);
 if(b.workspaceId!==workspaceId||count>2||!same(path,nodes.slice(0,count+1))||!same(edges,edgeIds.slice(0,count)))return fail();
 const context=parseContext(b.context,count);
 const before:Before={workspaceId,runId,revision:hex(b.revision,64),nodes:path,edges,context,delivery:parseDelivery(b.delivery,context,runId,count===2)};
 const intent:Intent=i.kind==='choose'&&count<2&&i.edgeId===edgeIds[count]?{kind:'choose',before,edgeId:integer(i.edgeId),values:parseValues(i.values,count)}:i.kind==='reset'?{kind:'reset',before}:fail();
 return {w:{workspaceId,expiresAt:integer(w.expiresAt)},checksum:hex(v.checksum,64),intent};
}
export function loadJournal(){const raw=sessionStorage.getItem(journalKey);return raw===null?null:parseJournal(JSON.parse(raw));}
export function saveJournal(j:Journal){sessionStorage.setItem(journalKey,JSON.stringify(j));}
export function clearJournal(){sessionStorage.removeItem(journalKey);}
export function makeIntent(r:Run,kind:'choose'|'reset',values?:Values):Intent{
 const before:Before={workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,nodes:r.state.history.nodes,edges:r.state.history.edges,context:r.state.context,delivery:r.delivery};
 if(kind==='reset')return {kind,before};
 const edge=r.edges[0];if(!edge||!values)return fail();
 return {kind,before,edgeId:edge.id,values:parseValues(values,before.edges.length)};
}
export function outcome(i:Intent,r:Run,d:Definition):'unchanged'|'expected'|'diverged'|'inconsistent'{
 const b=i.before,h=r.state.history,c=r.state.context;
 if(r.workspaceId!==b.workspaceId)return 'inconsistent';
 if(r.runId===b.runId&&r.revision===b.revision){
  return same(h.nodes,b.nodes)&&same(h.edges,b.edges)&&same(c,b.context)&&receiptCompatible(b.delivery,r.delivery)?'unchanged':'inconsistent';
 }
 if(i.kind==='reset')return r.runId!==b.runId&&r.revision!==b.revision&&same(h.nodes,[d.rootNodeId])&&h.edges.length===0&&same(c,d.initialContext)&&r.delivery.status==='not_triggered'?'expected':'diverged';
 const index=b.edges.length;
 return r.runId===b.runId&&r.revision!==b.revision&&same(h.nodes,[...b.nodes,nodes[index+1]])&&same(h.edges,[...b.edges,i.edgeId])&&same(c,{...b.context,...i.values})?'expected':'diverged';
}
export const toDraft=(v:Values):Draft=>Object.fromEntries(Object.entries(v).map(([k,x])=>[k,String(x)]));
