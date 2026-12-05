import {useState,useEffect,useRef,useCallback} from 'react';
import type {Locale} from '../shared/ui/locale';
import {api,ApiError,type CaseResult,type CaseView,type Scenario,type GraphView} from './api';
import {fingerprint,loadPending,savePending,reconciled,type Pending} from './recovery';
type Snapshot={result:CaseResult;lang:Locale};
type Feedback={code:string;ekCode?:string;checked?:boolean};
function problem(e:unknown):Feedback{return e instanceof ApiError?{code:e.code,ekCode:e.ekCode}:{code:'request_failed'};}
export function useSupport(lang:Locale){
 const [snapshot,setSnapshot]=useState<Snapshot|null>(null);
 const [scenarios,setScenarios]=useState<Scenario[]|null>(null);
 const [graph,setGraph]=useState<GraphView|null>(null);
 const [busy,setBusy]=useState(false),[feedback,setFeedback]=useState<Feedback|null>(null);
 const [unverified,setUnverified]=useState(false),[ambiguity,setAmbiguity]=useState<Pending|null>(loadPending);
 const [restored,setRestored]=useState(false);
 const gate=useRef(false),live=useRef(true),latest=useRef(lang),attempted=useRef<Locale|null>(null);
 const pending=useRef<Pending|null>(ambiguity),workspaceId=useRef<string|null>(null);
 latest.current=lang;
 function remember(value:Pending|null,required=false){
   // Persist BEFORE sending any mutation. With blocked storage, fail closed.
   try{savePending(value);}catch(e){if(required)throw e;}
   pending.current=value;if(live.current)setAmbiguity(value);
 }
 function settle(r:CaseResult){
   const a=pending.current;
   if(a&&reconciled(a,r,workspaceId.current))remember(null);
 }
 const refresh=useCallback(async(renew:boolean,initial=false)=>{
   if(gate.current)return;
   gate.current=true;setBusy(true);setFeedback(null);
   const target=latest.current;
   try{
     if(renew)workspaceId.current=(await api.workspace()).workspaceId;
     const catalog=await api.scenarios();
     if(live.current)setScenarios(catalog);
     const result=await api.read(target);
     if(live.current){
       settle(result);
       setSnapshot({result,lang:target});setUnverified(false);
       setRestored(initial&&result.case!==null);
     }
     try{
       const model=await api.inspect(target);
       if(live.current)setGraph(model.graph);
     }catch{if(live.current)setGraph(null);}
   }catch(e){
     if(live.current){setFeedback(problem(e));setUnverified(true);}
   }finally{gate.current=false;if(live.current)setBusy(false);}
 },[]);
 useEffect(()=>{live.current=true;void refresh(true,true);return()=>{live.current=false;};},[refresh]);
 useEffect(()=>{
  if(snapshot?.lang===lang){attempted.current=null;return;}
  if(!snapshot||busy||unverified||attempted.current===lang)return;
  attempted.current=lang;void refresh(false);
 },[snapshot,lang,busy,unverified,refresh]);
 async function mutate(operation:Pending['operation'],action:(target:Locale)=>Promise<CaseResult>,explicitReset=false){
  if(gate.current||!scenarios||!workspaceId.current||(!explicitReset&&(!snapshot||snapshot.lang!==latest.current||unverified||snapshot.result.recovery!==null||pending.current)))return;
  gate.current=true;setBusy(true);setFeedback(null);setRestored(false);
  const target=latest.current,baseline=snapshot?fingerprint(snapshot.result):null,previous=pending.current;
  const intent:Pending={operation,baseline,workspaceId:workspaceId.current,unknownStart:operation==='start'||previous?.unknownStart===true||snapshot?.result.recovery==='start_uncertain'};
  try{remember(intent,true);}catch{
   setFeedback({code:'storage_unavailable'});gate.current=false;setBusy(false);return;
  }
  try{
   const result=await action(target);
   if(live.current){remember(null);setSnapshot({result,lang:target});setUnverified(false);}
  }catch(e){
   const info=problem(e);
   if(e instanceof ApiError&&e.status>=400&&e.status<500&&e.code!=='invalid_response'){
     // Explicit rejection: preserve any earlier uncertainty when a reset fails.
     remember(previous);
   }
   try{
     const result=await api.read(target);
     if(live.current){
       settle(result);setSnapshot({result,lang:target});
       setUnverified(info.code==='workspace_required');
       setFeedback({...info,checked:true});
     }
   }catch{
     if(live.current){setUnverified(true);setFeedback(info);}
   }
  }finally{gate.current=false;if(live.current)setBusy(false);}
 }
 const result=snapshot?.result??{case:null,recovery:null};
 return{scenarios,graph,current:result.case,recovery:result.recovery,ambiguity,busy,feedback,restored,unverified,
  disabled:busy||unverified||!snapshot||snapshot.lang!==lang||result.recovery!==null||ambiguity!==null,
  read:()=>refresh(false),renew:()=>refresh(true),
  start:(id:string)=>mutate('start',l=>api.start(id,l)),
  next:(edge:number)=>result.case?mutate('next',l=>api.next(result.case as CaseView,edge,l)):Promise.resolve(),
  reset:(ack:boolean)=>mutate('reset',async()=>{workspaceId.current=(await api.reset(ack)).workspaceId;return {case:null,recovery:null};},true)
 };
}
