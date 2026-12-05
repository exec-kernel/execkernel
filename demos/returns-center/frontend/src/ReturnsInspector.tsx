import {useState,useEffect,lazy,Suspense} from 'react';
import {Panel,Button,Notice} from '../shared/ui/primitives';
import {useLocale} from '../shared/ui/locale';
import {parseInspection,type InspectorModel} from '../shared/contracts/inspection';
import {api,contextKeys} from './api';
import {copy} from './copy';

const InspectorBody=lazy(()=>import('../shared/inspector/Inspector').then(m=>({default:m.InspectorBody})));
export function ReturnsInspector({revision,disabled=false}:{revision?:string;disabled?:boolean}){
 const {lang,t}=useLocale(),c=copy(lang);
 const [open,setOpen]=useState(false),[model,setModel]=useState<InspectorModel|null>(null);
 const [failed,setFailed]=useState(false),[attempt,retry]=useState(0);
 useEffect(()=>{
   if(!open)return;
   const controller=new AbortController();
   setModel(null);setFailed(false);
   api.inspection(lang,AbortSignal.any([controller.signal,AbortSignal.timeout(15000)])).then(v=>{
     const parsed=parseInspection(v,contextKeys);
     if(parsed.graphCode!=='returns-center'||parsed.mode!=='local'||parsed.provenance==='isolated-sample')throw new Error('invalid_response');
     if(!controller.signal.aborted)setModel(parsed);
   }).catch(()=>{if(!controller.signal.aborted)setFailed(true);});
   return()=>controller.abort();
 },[open,lang,revision,attempt]);
 return <Panel open={open} onOpenChange={setOpen} title={c.inspector} description={c.inspectorDesc}
   trigger={<Button className="rc-inspect" disabled={disabled}><svg viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true"><path d="M7 5v7h10v6M7 12v6" stroke="currentColor" strokeWidth="1.7"/><circle cx="7" cy="5" r="2" stroke="currentColor"/><circle cx="7" cy="19" r="2" stroke="currentColor"/><circle cx="17" cy="19" r="2" stroke="currentColor"/></svg>{c.inspector}</Button>}>
   {failed?<><Notice error>{c.inspectionError}</Notice><Button onClick={()=>retry(n=>n+1)}>{c.retry}</Button></>:
    model?<Suspense fallback={<Notice>{t('loading')}</Notice>}><InspectorBody model={model}/></Suspense>:<Notice>{t('loading')}</Notice>}
 </Panel>;
}
