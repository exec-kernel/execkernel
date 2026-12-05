import type {CaseView,Edge,Result} from './api';
export type Intent={workspaceId:string;kind:'start';serviceId:string}|{workspaceId:string;kind:'reset'}|
 {workspaceId:string;kind:'next';caseId:string;revision:string;createdAt:number;serviceId:string;nodes:number[];edges:number[];edgeId:number;target:number;slotId:string};
const key='execkernel-showcase-booking-intent-v1';
const hex=(v:unknown,n:number)=>typeof v==='string'&&v.length===n&&/^[a-f0-9]+$/.test(v);
const ints=(v:unknown)=>Array.isArray(v)&&v.length<=1000&&v.every(Number.isSafeInteger);
export function decodeIntent(v:unknown):Intent|null{
 if(!v||typeof v!=='object'||Array.isArray(v))return null;
 const i=v as Intent;if(!hex(i.workspaceId,32))return null;
 if(i.kind==='reset')return {workspaceId:i.workspaceId,kind:'reset'};
 if(i.kind==='start'&&typeof i.serviceId==='string'&&/^[a-z-]{1,40}$/.test(i.serviceId))return {workspaceId:i.workspaceId,kind:'start',serviceId:i.serviceId};
 if(i.kind==='next'&&hex(i.caseId,32)&&hex(i.revision,64)&&Number.isSafeInteger(i.createdAt)&&typeof i.serviceId==='string'&&
  ints(i.nodes)&&ints(i.edges)&&i.nodes.length===i.edges.length+1&&Number.isSafeInteger(i.edgeId)&&Number.isSafeInteger(i.target)&&typeof i.slotId==='string'){
  return {workspaceId:i.workspaceId,kind:'next',caseId:i.caseId,revision:i.revision,createdAt:i.createdAt,serviceId:i.serviceId,nodes:i.nodes,edges:i.edges,edgeId:i.edgeId,target:i.target,slotId:i.slotId};
 }return null;
}
export function loadIntent():Intent|null{try{return decodeIntent(JSON.parse(sessionStorage.getItem(key)??'null'));}catch{return null;}}
export function saveIntent(i:Intent|null){if(i)sessionStorage.setItem(key,JSON.stringify(i));else sessionStorage.removeItem(key);}
export function nextIntent(workspaceId:string,c:CaseView,e:Edge,slotId?:string):Intent{
 return {workspaceId,kind:'next',caseId:c.caseId,revision:c.revision,createdAt:c.createdAt,serviceId:c.service.id,
  nodes:[...c.state.history.nodes],edges:[...c.state.history.edges],edgeId:e.id,target:e.to,slotId:slotId??c.state.context.slot_id};
}
const equal=(a:number[],b:number[])=>a.length===b.length&&a.every((n,j)=>n===b[j]);
export function confirmed(i:Intent,r:Result):boolean{
 if(i.kind==='reset'||r.recovery!==null||!r.case)return false;
 const c=r.case;if(i.kind==='start')return c.service.id===i.serviceId&&c.state.nodeId===10&&c.state.history.edges.length===0;
 return c.caseId===i.caseId&&c.revision!==i.revision&&c.createdAt===i.createdAt&&c.service.id===i.serviceId&&
  c.state.nodeId===i.target&&c.state.context.slot_id===i.slotId&&equal(c.state.history.nodes,[...i.nodes,i.target])&&equal(c.state.history.edges,[...i.edges,i.edgeId]);
}
export const needsAck=(i:Intent|null,r:Result|null)=>i?.kind==='start'||r?.recovery==='start_uncertain';
