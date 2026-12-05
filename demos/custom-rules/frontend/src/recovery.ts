import {parseContext,sameContext,type Context,type Definition,type Run,type Workspace} from './api';

export type Before={workspaceId:string;runId:string;revision:string;nodes:number[];edges:number[];context:Context};
export type Intent={kind:'choose';edgeId:number;target:number;candidate:Context;before:Before}|{kind:'reset';before:Before};
export type Journal={w:Workspace;checksum:string;extensionChecksum:string;intent:Intent};
const key='execkernel-showcase-custom-rules-journal-v1';
const fail=():never=>{throw new Error('Invalid recovery journal');};
const obj=(x:unknown):Record<string,unknown>=>x!==null&&typeof x==='object'&&!Array.isArray(x)?x as Record<string,unknown>:fail();
const hex=(x:unknown,n:number):string=>typeof x==='string'&&x.length===n&&/^[a-f0-9]+$/.test(x)?x:fail();
const int=(x:unknown):number=>typeof x==='number'&&Number.isSafeInteger(x)?x:fail();
const ints=(x:unknown):number[]=>Array.isArray(x)&&x.length<=2?x.map(int):fail();
const equal=(a:number[],b:number[])=>a.length===b.length&&a.every((v,i)=>v===b[i]);
export function parseJournal(value:unknown):Journal{
 const v=obj(value),w=obj(v.w),i=obj(v.intent),b=obj(i.before);
 const workspaceId=hex(w.workspaceId,32),before:Before={workspaceId:hex(b.workspaceId,32),runId:hex(b.runId,32),revision:hex(b.revision,64),nodes:ints(b.nodes),edges:ints(b.edges),context:parseContext(b.context)};
 if(before.workspaceId!==workspaceId||before.nodes.length!==before.edges.length+1||before.nodes[0]!==10||
 before.edges.some((e,j)=>![101,102,103].includes(e)||before.nodes[j+1]!==e-11))return fail();
 const intent:Intent=i.kind==='choose'?{kind:'choose',edgeId:int(i.edgeId),target:int(i.target),candidate:parseContext(i.candidate),before}:i.kind==='reset'?{kind:'reset',before}:fail();
 if(intent.kind==='choose'&&(before.edges.length!==0||![101,102,103].includes(intent.edgeId)||intent.target!==intent.edgeId-11))return fail();
 return {w:{workspaceId,expiresAt:int(w.expiresAt)},checksum:hex(v.checksum,64),extensionChecksum:hex(v.extensionChecksum,64),intent};
}
export function loadJournal():Journal|null{const raw=sessionStorage.getItem(key);return raw===null?null:parseJournal(JSON.parse(raw));}
export function saveJournal(j:Journal){sessionStorage.setItem(key,JSON.stringify(j));}
export function clearJournal(){sessionStorage.removeItem(key);}
export function makeIntent(r:Run,kind:'reset'|'choose',edgeId?:number,candidate?:Context):Intent{
 const before={workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,nodes:[...r.state.history.nodes],edges:[...r.state.history.edges],context:{...r.state.context}};
 if(kind==='reset')return {kind,before};
 const e=r.edges.find(e=>e.id===edgeId);
 if(!e||!candidate)return fail();
 return {kind,edgeId:e.id,target:e.to,candidate:parseContext(candidate),before};
}
/** A matching state is an observation, not proof of which tab committed it. */
export function outcome(i:Intent,r:Run,d:Definition):'unchanged'|'expected'|'diverged'{
 const b=i.before,h=r.state.history;
 if(r.workspaceId!==b.workspaceId||r.checksum!==d.checksum||r.extensionChecksum!==d.extensionChecksum)return 'diverged';
 if(r.runId===b.runId&&r.revision===b.revision&&equal(h.nodes,b.nodes)&&equal(h.edges,b.edges)&&sameContext(r.state.context,b.context))return 'unchanged';
 if(i.kind==='reset')return r.runId!==b.runId&&r.revision!==b.revision&&r.state.nodeId===d.rootNodeId&&equal(h.nodes,[d.rootNodeId])&&h.edges.length===0&&sameContext(r.state.context,d.initialContext)?'expected':'diverged';
 return r.runId===b.runId&&r.revision!==b.revision&&r.state.nodeId===i.target&&equal(h.nodes,[...b.nodes,i.target])&&equal(h.edges,[...b.edges,i.edgeId])&&sameContext(r.state.context,i.candidate)?'expected':'diverged';
}
