import {useState,useEffect,useRef,useCallback} from 'react';
import type {Locale} from '../shared/ui/locale';
import {api,ApiError,type CaseView,type Edge,type Catalog,type Result,type GraphView,selectable,candidateEdge,expired} from './api';
import {loadIntent,saveIntent,confirmed,nextIntent,needsAck,type Intent} from './recovery';
type Feedback={code:string;ekCode?:string;checked?:boolean};
type Snapshot={result:Result;lang:Locale;observedAt:number};
const problem=(e:unknown):Feedback=>e instanceof ApiError?{code:e.code,ekCode:e.ekCode}:{code:'request_failed'};
// Only explicit contractual rejections may release an unconfirmed local write.
const rejected=(e:unknown)=>e instanceof ApiError&&e.status>=400&&e.status<500&&[
 'invalid_body','invalid_fields','invalid_language','invalid_identifier','invalid_edge','invalid_slot','slot_not_found',
 'service_not_found','origin_required','json_required','case_exists','case_not_found','case_terminal','stale_revision','workspace_required','transition_rejected'
].includes(e.code);
export function useBooking(lang:Locale){
 const [catalog,setCatalog]=useState<Catalog|null>(null),[snapshot,setSnapshot]=useState<Snapshot|null>(null),[graph,setGraph]=useState<GraphView|null>(null);
 const [busy,setBusy]=useState(false),[unverified,setUnverified]=useState(false),[feedback,setFeedback]=useState<Feedback|null>(null);
 const [intent,setIntent]=useState<Intent|null>(loadIntent),[tick,setTick]=useState(0);
 const gate=useRef(false),live=useRef(true),latest=useRef(lang),workspace=useRef<string|null>(null),intentRef=useRef(intent);
 const current=useRef<Snapshot|null>(null),localeAttempt=useRef<Locale|null>(null),expiryAttempt=useRef<{key:string;count:number;at:number}|null>(null);
 const lastRead=useRef(-Infinity);
 latest.current=lang;
 function remember(i:Intent|null,required=false){
  try{saveIntent(i);}catch(e){if(required)throw e;}
  intentRef.current=i;if(live.current)setIntent(i);
 }
 function adoptWorkspace(id:string){
  const old=workspace.current;workspace.current=id;
  if(intentRef.current&&intentRef.current.workspaceId!==id)remember(null);
  if(old&&old!==id){current.current=null;if(live.current)setSnapshot(null);}
 }
 function apply(result:Result,target:Locale,allowEmpty=false){
  const previous=current.current?.result.case;
  // A missing cookie or expired workspace is not confirmation of deletion.
  if(!allowEmpty&&previous&&!result.case&&result.recovery===null){
   if(live.current){setUnverified(true);setFeedback({code:'workspace_required'});}return false;
  }
  const i=intentRef.current;if(i&&confirmed(i,result))remember(null);
  const s={result,lang:target,observedAt:performance.now()};
  current.current=s;if(live.current){setSnapshot(s);setUnverified(false);setTick(x=>x+1);}
  return true;
 }
 const refresh=useCallback(async(verify:boolean,initial=false,quiet=false)=>{
  if(gate.current)return;gate.current=true;if(live.current){setBusy(true);if(!quiet)setFeedback(null);}
  const target=latest.current;lastRead.current=performance.now();
  try{
   let newWorkspace=false;
   if(verify||!workspace.current){
    const old=workspace.current;const w=await api.workspace();adoptWorkspace(w.workspaceId);newWorkspace=old!==w.workspaceId;
   }
   if(verify||initial){const c=await api.catalog();if(live.current)setCatalog(c);}
   apply(await api.read(target),target,newWorkspace);
   if(verify||initial){try{const i=await api.inspect(target);if(live.current)setGraph(i.model.graph);}catch{if(live.current)setGraph(null);}}
  }catch(e){if(live.current){setUnverified(true);setFeedback(problem(e));}}
  finally{gate.current=false;if(live.current)setBusy(false);}
 },[]);
 useEffect(()=>{live.current=true;void refresh(true,true);return()=>{live.current=false;};},[refresh]);
 useEffect(()=>{
  if(snapshot?.lang===lang){localeAttempt.current=null;return;}
  if(!snapshot||busy||unverified||localeAttempt.current===lang)return;
  localeAttempt.current=lang;void refresh(false);
 },[snapshot,lang,busy,unverified,refresh]);
 useEffect(()=>{
  const timer=window.setInterval(()=>setTick(x=>x+1),250);
  return()=>window.clearInterval(timer);
 },[]);
 const cs=snapshot?.result.case??null;
 const observation=snapshot?snapshot.result.serverNow+Math.max(0,(performance.now()-snapshot.observedAt)/1000):null;
 const secondsLeft=cs&&catalog&&observation!==null&&!cs.state.isTerminal?Math.max(0,Math.ceil(cs.createdAt+catalog.policy.windowSeconds+1-observation)):null;
 // Clock is informational. At the observed boundary, read the engine.
 // Up to three spaced reads handle clock quantization/skew without deciding eligibility.
 // Further refreshes are explicit or on focus; never send a mutation from the timer.
 useEffect(()=>{
  if(!cs||cs.state.isTerminal||expired(cs)||secondsLeft!==0||busy||unverified)return;
  const key=cs.caseId+':'+cs.createdAt;
  const previous=expiryAttempt.current?.key===key?expiryAttempt.current:null;
  const now=performance.now();
  if(previous&&(previous.count>=3||now-previous.at<2000))return;
  expiryAttempt.current={key,count:(previous?.count??0)+1,at:now};void refresh(false,false,true);
 },[cs,secondsLeft,busy,unverified,refresh,tick]);
 useEffect(()=>{
  const onFocus=()=>{
   if(document.visibilityState==='hidden'||!workspace.current||performance.now()-lastRead.current<1500)return;
   void refresh(false,false,true);
  };
  window.addEventListener('focus',onFocus);document.addEventListener('visibilitychange',onFocus);
  return()=>{window.removeEventListener('focus',onFocus);document.removeEventListener('visibilitychange',onFocus);};
 },[refresh]);
 const result=snapshot?.result??null;
 const locked=busy||unverified||!catalog||!snapshot||snapshot.lang!==lang||!!intent||!!result?.recovery;
 async function mutate(i:Intent,send:(l:Locale)=>Promise<Result>){
  if(gate.current||locked||!workspace.current)return;
  gate.current=true;setBusy(true);setFeedback(null);
  const target=latest.current;
  try{remember(i,true);}catch{setFeedback({code:'storage_unavailable'});gate.current=false;setBusy(false);return;}
  try{
   const r=await send(target);
   if(!confirmed(i,r))throw new Error('invalid_response');
   remember(null);apply(r,target);
  }catch(e){
   const info=problem(e);
   if(rejected(e))remember(null);
   try{
    const r=await api.read(target);const ok=apply(r,target);
    if(live.current&&ok){setFeedback({...info,checked:true});if(info.code==='workspace_required')setUnverified(true);}
   }catch{if(live.current){setUnverified(true);setFeedback(info);}}
  }finally{lastRead.current=performance.now();gate.current=false;if(live.current)setBusy(false);}
 }
 async function reset(ack:boolean){
  if(gate.current||!workspace.current)return;
  gate.current=true;setBusy(true);setFeedback(null);
  const target=latest.current,old=workspace.current,previous=intentRef.current;
  try{remember({kind:'reset',workspaceId:old},true);}catch{setFeedback({code:'storage_unavailable'});gate.current=false;setBusy(false);return;}
  try{
   const w=await api.reset(ack);if(w.workspaceId===old)throw new Error('invalid_response');
   adoptWorkspace(w.workspaceId);remember(null);apply(await api.read(target),target,true);
  }catch(e){
   const info=problem(e);
   if(rejected(e))remember(previous);
   try{
    // Read workspace explicitly to verify reset; empty case on unchanged identity is not acknowledgement.
    const w=await api.workspace();adoptWorkspace(w.workspaceId);
    if(w.workspaceId!==old)remember(null);
    const r=await api.read(target);apply(r,target,w.workspaceId!==old||intentRef.current?.kind==='reset');
    if(live.current)setFeedback({...info,checked:true});
   }catch{if(live.current){setUnverified(true);setFeedback(info);}}
  }finally{lastRead.current=performance.now();gate.current=false;if(live.current)setBusy(false);}
 }
 return {catalog,result,case:cs,graph,busy,unverified,feedback,intent,locked,secondsLeft,observationKey:snapshot?.observedAt,
  ack:needsAck(intent,result),refresh:()=>refresh(true),readAgain:()=>refresh(false),reset,
  start:(serviceId:string)=>{if(workspace.current&&!result?.case)return mutate({kind:'start',workspaceId:workspace.current,serviceId},l=>api.start(serviceId,l));},
  next:(e:Edge,slotId?:string)=>{
   const c=current.current?.result.case;
   if(!c||!workspace.current||c.state.isTerminal)return;
   const actual=c.payload.edges.find(x=>x.id===e.id);
   if(!actual||actual.to!==e.to)return;
   if(candidateEdge(actual)){if(!slotId||!c.agenda.slots.some(s=>s.id===slotId)||expired(c))return;}
   else if(slotId!==undefined||!selectable(actual))return;
   return mutate(nextIntent(workspace.current,c,actual,slotId),l=>api.next(c,actual,l,slotId));
  }};
}
