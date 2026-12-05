import {useState,useEffect,useRef,useCallback} from 'react';
import {api,ApiError,type Catalog,type CaseView,type Reason} from './api';
import type {Locale} from '../shared/ui/locale';

type Snapshot={catalog:Catalog;current:CaseView|null;lang:Locale};
type NoticeState={code:string;ekCode?:string;refreshed?:boolean};
const issue=(err:unknown):NoticeState=>err instanceof ApiError?{code:err.code,ekCode:err.ekCode}:{code:'request_failed'};

export function useReturns(lang:Locale){
 const [snapshot,setSnapshot]=useState<Snapshot|null>(null);
 const [busy,setBusy]=useState(false);
 const [notice,setNotice]=useState<NoticeState|null>(null);
 const [needsSync,setNeedsSync]=useState(false);
 const [restored,setRestored]=useState(false);
 const lock=useRef(false), latestLang=useRef(lang), live=useRef(true);
 latestLang.current=lang;
 const lastLocaleAttempt=useRef<Locale|null>(null);

 const refresh=useCallback(async(openWorkspace:boolean)=>{
   if(lock.current)return;
   lock.current=true;setBusy(true);setNotice(null);
   const target=latestLang.current;
   try{
     if(openWorkspace)await api.workspace();
     const catalog=await api.orders();
     if(live.current)setSnapshot(s=>s??{catalog,current:null,lang:target});
     const current=await api.read(target);
     if(live.current){setSnapshot({catalog,current,lang:target});setRestored(current!==null);setNeedsSync(false);}
   }catch(err){if(live.current){setNotice(issue(err));setNeedsSync(true);}}
   finally{lock.current=false;if(live.current)setBusy(false);}
 },[]);
 useEffect(()=>{
   live.current=true;
   void refresh(true);
   return()=>{live.current=false;};
 },[refresh]);
 // One read per language change; never overlap a write or automatically retry a failed read.
 useEffect(()=>{
   if(!snapshot||busy||needsSync||snapshot.lang===lang){if(snapshot?.lang===lang)lastLocaleAttempt.current=null;return;}
   if(lastLocaleAttempt.current===lang)return;
   lastLocaleAttempt.current=lang;void refresh(false);
 },[snapshot,busy,lang,needsSync,refresh]);

 async function mutate(action:(target:Locale)=>Promise<CaseView|null>,explicitReset=false){
   if(lock.current||!snapshot||(!explicitReset&&(needsSync||snapshot.lang!==latestLang.current)))return;
   lock.current=true;setBusy(true);setNotice(null);setRestored(false);
   const target=latestLang.current;
   try{
     const current=await action(target);
     if(live.current){setSnapshot(s=>s?{...s,current,lang:target}:s);setNeedsSync(false);}
   }catch(err){
     // No mutation retries. The only follow-up is an authoritative read.
     const info=issue(err);
     try{
       const current=await api.read(target);
       if(live.current){
         setSnapshot(s=>s?{...s,current,lang:target}:s);
         setNeedsSync(info.code==='workspace_required');
         setNotice({...info,refreshed:true});
       }
     }catch{if(live.current){setNeedsSync(true);setNotice(info);}}
   }finally{lock.current=false;if(live.current)setBusy(false);}
 }
 const current=snapshot?.current??null;
 return{catalog:snapshot?.catalog??null,current,busy,notice,needsSync,restored,
   disabled:busy||needsSync||!snapshot||snapshot.lang!==lang,
   refresh:()=>refresh(true),
   recover:(code:string)=>{
     if(code==='workspace_required'){setNeedsSync(true);setNotice({code});return;}
     void refresh(false);
   },
   start:(orderId:string,itemId:string)=>mutate(l=>api.start(orderId,itemId,l)),
   next:(edgeId:number,reason?:Reason)=>current?mutate(l=>api.next(current,edgeId,l,reason)):Promise.resolve(),
   reset:()=>mutate(async()=>{await api.reset();return null;},true),
 };
}
