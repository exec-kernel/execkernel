import {useState,useEffect,lazy,Suspense} from 'react';
import {Button,Notice,Panel} from '../shared/ui/primitives';
import {useLocale} from '../shared/ui/locale';
import {api,type Inspection} from './api';
import {copy,recoveryText} from './copy';
const InspectorBody=lazy(()=>import('../shared/inspector/Inspector').then(m=>({default:m.InspectorBody})));
export function BookingInspector({observation,disabled}:{observation?:number;disabled:boolean}){
 const {lang,t}=useLocale(),c=copy(lang);
 const [open,setOpen]=useState(false),[model,setModel]=useState<Inspection|null>(null),[failed,setFailed]=useState(false),[attempt,setAttempt]=useState(0);
 useEffect(()=>{
  if(!open)return;
  const controller=new AbortController();setModel(null);setFailed(false);
  api.inspect(lang,AbortSignal.any([controller.signal,AbortSignal.timeout(15000)])).then(m=>{if(!controller.signal.aborted)setModel(m);}).catch(()=>{if(!controller.signal.aborted)setFailed(true);});
  return()=>controller.abort();
 },[open,lang,observation,attempt]);
 return <Panel open={open} onOpenChange={setOpen} title={c.inspectTitle} description={c.inspectDescription}
  trigger={<Button data-testid="inspect-booking" className="mp-inspect" disabled={disabled}>{c.inspect} <span aria-hidden="true">↗</span></Button>}>
  {failed?<><Notice error>{t('failed')}</Notice><Button onClick={()=>setAttempt(x=>x+1)}>{t('retry')}</Button></>:
   model?<>{model.recovery&&<Notice error>{recoveryText(c,model.recovery)}</Notice>}
   <Suspense fallback={<Notice>{t('loading')}</Notice>}><InspectorBody model={model.model}/></Suspense></>:<Notice>{t('loading')}</Notice>}
 </Panel>;
}
