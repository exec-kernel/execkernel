import {useEffect,useState,lazy,Suspense} from 'react';
import {Panel,Button,Notice} from '../shared/ui/primitives';
import {useLocale} from '../shared/ui/locale';
import type {InspectorModel} from '../shared/contracts/inspection';
import {api} from './api';
import {copy} from './copy';
const InspectorBody=lazy(()=>import('../shared/inspector/Inspector').then(m=>({default:m.InspectorBody})));
export function SupportInspector({revision,disabled}:{revision?:string;disabled:boolean}){
 const {lang,t}=useLocale(),c=copy(lang);
 const [open,setOpen]=useState(false),[model,setModel]=useState<InspectorModel|null>(null),[failed,setFailed]=useState(false),[attempt,setAttempt]=useState(0);
 useEffect(()=>{
   if(!open)return;
   const controller=new AbortController();setModel(null);setFailed(false);
   api.inspect(lang,AbortSignal.any([controller.signal,AbortSignal.timeout(15000)])).then(m=>{if(!controller.signal.aborted)setModel(m);}).catch(()=>{if(!controller.signal.aborted)setFailed(true);});
   return()=>controller.abort();
 },[open,lang,revision,attempt]);
 return <Panel open={open} onOpenChange={setOpen} title={c.review} description={c.reviewDesc}
   trigger={<Button className="nl-inspector" disabled={disabled}><svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" strokeWidth="1.7" aria-hidden="true"><path d="M7 5v7h10v6M7 12v6"/><circle cx="7" cy="5" r="2"/><circle cx="7" cy="19" r="2"/><circle cx="17" cy="19" r="2"/></svg>{c.inspect}</Button>}>
   {failed?<><Notice error>{t('failed')}</Notice><Button onClick={()=>setAttempt(x=>x+1)}>{c.retry}</Button></>:
    model?<Suspense fallback={<Notice>{t('loading')}</Notice>}><InspectorBody model={model}/></Suspense>:<Notice>{t('loading')}</Notice>}
 </Panel>;
}
