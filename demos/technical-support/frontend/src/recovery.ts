import type {CaseResult} from './api';

// This is a browser-side safety interlock, NOT an ownership credential or remote transaction.
export type Pending={operation:'start'|'next'|'reset';baseline:string|null;workspaceId:string;unknownStart:boolean};
const storageKey='execkernel-showcase-support-pending-v1';
const hex=(v:unknown,n:number):v is string=>typeof v==='string'&&v.length===n&&/^[a-f0-9]+$/.test(v);
export function fingerprint(r:CaseResult):string|null{return r.case?r.case.caseId+':'+r.case.revision:null;}
export function decodePending(value:unknown):Pending|null{
 if(!value||typeof value!=='object'||Array.isArray(value))return null;
 const p=value as Record<string,unknown>;
 if(p.operation!=='start'&&p.operation!=='next'&&p.operation!=='reset')return null;
 if(!hex(p.workspaceId,32)||typeof p.unknownStart!=='boolean')return null;
 if(p.baseline!==null&&(typeof p.baseline!=='string'||!/^[a-f0-9]{32}:[a-f0-9]{64}$/.test(p.baseline)))return null;
 return {operation:p.operation,baseline:p.baseline,workspaceId:p.workspaceId,unknownStart:p.unknownStart};
}
export function loadPending():Pending|null{
 try{return decodePending(JSON.parse(sessionStorage.getItem(storageKey)??'null'));}catch{return null;}
}
export function savePending(p:Pending|null):void{
 if(p===null)sessionStorage.removeItem(storageKey);
 else sessionStorage.setItem(storageKey,JSON.stringify(p));
}
export function reconciled(p:Pending,r:CaseResult,workspaceId:string|null):boolean{
 // A newly issued workspace makes the previous cookie's authority unusable.
 if(workspaceId!==null&&workspaceId!==p.workspaceId)return true;
 // The BFF's durable recovery state supersedes the tab interlock for start/next.
 // For a reset with an uncertain response, do not infer success from an empty case.
 if(p.operation==='reset')return r.recovery==='delete_uncertain';
 if(r.recovery!==null)return true;
 const actual=fingerprint(r);
 return actual!==null&&actual!==p.baseline;
}
