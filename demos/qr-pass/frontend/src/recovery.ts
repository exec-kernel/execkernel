import {hex,integer,obj,parseContext,parseValues,parseOrigin,outputUrl,same,nodes,edgeIds,type Context,type Definition,type Workspace,type Run,type Values,type Draft} from './api';

type Before={workspaceId:string;runId:string;revision:string;nodes:number[];edges:number[];context:Context;outputUrl:string|null};
export type Intent={kind:'choose';before:Before;edgeId:101;values:Values}|{kind:'reset';before:Before};
export type Journal={w:Workspace;checksum:string;extensionChecksum:string;outputOrigin:string;intent:Intent};
export const journalKey='execkernel-showcase-qr-pass-journal-v1';
const fail=():never=>{throw new Error('Invalid QR Pass recovery journal');};
const ints=(v:unknown)=>Array.isArray(v)&&v.length<=2?v.map(integer):fail();
export function parseJournal(raw:unknown):Journal{
 const v=obj(raw),w=obj(v.w),i=obj(v.intent),b=obj(i.before);
 const workspaceId=hex(w.workspaceId,32),path=ints(b.nodes),edges=ints(b.edges),count=edges.length,runId=hex(b.runId,32),origin=parseOrigin(v.outputOrigin);
 if(b.workspaceId!==workspaceId||count>1||!same(path,nodes.slice(0,count+1))||!same(edges,edgeIds.slice(0,count)))return fail();
 const context=parseContext(b.context,count);
 const url=count===0?(b.outputUrl===null?null:fail()):outputUrl(b.outputUrl,origin,context.name!);
 const before:Before={workspaceId,runId,revision:hex(b.revision,64),nodes:path,edges,context,outputUrl:url};
 const intent:Intent=i.kind==='choose'&&count===0&&i.edgeId===101?{kind:'choose',before,edgeId:101,values:parseValues(i.values)}:i.kind==='reset'?{kind:'reset',before}:fail();
 return {w:{workspaceId,expiresAt:integer(w.expiresAt)},checksum:hex(v.checksum,64),extensionChecksum:hex(v.extensionChecksum,64),outputOrigin:origin,intent};
}
export function loadJournal(){const raw=sessionStorage.getItem(journalKey);return raw===null?null:parseJournal(JSON.parse(raw));}
export function saveJournal(j:Journal){sessionStorage.setItem(journalKey,JSON.stringify(j));}
export function clearJournal(){sessionStorage.removeItem(journalKey);}
export function matchesDefinition(j:Journal,d:Definition):boolean{return j.checksum===d.checksum&&j.extensionChecksum===d.extensionChecksum&&j.outputOrigin===d.outputOrigin;}
export function makeIntent(r:Run,kind:'choose'|'reset',values?:Values):Intent{
 const before:Before={workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,nodes:r.state.history.nodes,edges:r.state.history.edges,context:r.state.context,outputUrl:r.output?.url??null};
 if(kind==='reset')return {kind,before};
 if(r.edges[0]?.id!==101||r.state.isTerminal||!values)return fail();
 return {kind,before,edgeId:101,values:parseValues(values)};
}
export function outcome(i:Intent,r:Run,d:Definition):'unchanged'|'expected'|'diverged'|'inconsistent'{
 const b=i.before,h=r.state.history,c=r.state.context;
 if(r.workspaceId!==b.workspaceId||r.outputOrigin!==d.outputOrigin||r.extensionChecksum!==d.extensionChecksum)return 'inconsistent';
 if(r.runId===b.runId&&r.revision===b.revision){
  return same(h.nodes,b.nodes)&&same(h.edges,b.edges)&&same(c,b.context)&&(r.output?.url??null)===b.outputUrl?'unchanged':'inconsistent';
 }
 if(i.kind==='reset')return r.runId!==b.runId&&r.revision!==b.revision&&same(h.nodes,[d.rootNodeId])&&h.edges.length===0&&same(c,d.initialContext)&&r.output===null?'expected':'diverged';
 return r.runId===b.runId&&r.revision!==b.revision&&same(h.nodes,[10,90])&&same(h.edges,[101])&&same(c,i.values)&&r.output?.content===i.values.name?'expected':'diverged';
}
export const toDraft=(v:Values):Draft=>({name:v.name});
