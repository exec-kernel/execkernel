import {useEffect,useMemo,useRef,useState} from 'react';
import {useLocale} from '../shared/ui/locale';
import {Button,Status} from '../shared/ui/primitives';
import {codeTokens} from '../shared/ui/code-tokens';
import {copy} from './copy';
import type {Delivery,Definition} from './api';

/** Copy the actual body, never the pretty projection; support private HTTP. */
async function copyRaw(text:string,host:HTMLElement):Promise<boolean>{
 if(navigator.clipboard?.writeText){
  try{await navigator.clipboard.writeText(text);return true;}catch{}
 }
 const previous=document.activeElement instanceof HTMLElement?document.activeElement:null;
 const field=document.createElement('textarea');
 field.value=text;field.readOnly=true;field.className='ek-code-copy-buffer';
 field.setAttribute('aria-label','Copy buffer');host.append(field);
 try{field.focus({preventScroll:true});field.select();return document.execCommand('copy')===true;}
 catch{return false;}
 finally{field.remove();previous?.focus({preventScroll:true});}
}

function RawBody({raw,received}:{raw:string;received:boolean}){
 const {lang}=useLocale(),c=copy[lang];
 const [mode,setMode]=useState<'formatted'|'raw'>('formatted');
 const [copied,setCopied]=useState<'ok'|'failed'|null>(null);
 const host=useRef<HTMLDivElement>(null),generation=useRef(0);
 useEffect(()=>{setCopied(null);return()=>{++generation.current;};},[raw,received,lang]);
 const displayed=useMemo(()=>mode==='raw'?raw:JSON.stringify(JSON.parse(raw),null,2),[mode,raw]);
 const tokens=useMemo(()=>codeTokens(displayed,'json'),[displayed]);
 async function onCopy(){
  if(!host.current)return;
  const g=++generation.current;
  const result=await copyRaw(raw,host.current);
  if(g===generation.current)setCopied(result?'ok':'failed');
 }
 return <div ref={host} className="wl-body" data-testid="wl-body" data-evidence={received?'receipt':'request'}>
  <div className="wl-body-head"><h4>{received?c.bodyReceived:c.bodyRequest}</h4><span className="wl-bytes">{new TextEncoder().encode(raw).length} {c.bytes}</span></div>
  <div className="wl-body-toolbar">
   <div role="group" aria-label={lang==='es'?'Formato del JSON':'JSON format'} className="wl-segments">
    {(['formatted','raw'] as const).map(m=><Button key={m} aria-pressed={mode===m} onClick={()=>setMode(m)} data-testid={'wl-view-'+m}>{c[m]}</Button>)}
   </div>
   <Button onClick={()=>void onCopy()} data-testid="wl-copy">{c.copy}</Button>
  </div>
  <p className="wl-note">{received?c.bodyNote:c.bodyRequestNote}</p>
  {copied?<p role="status" className="wl-note" data-testid="wl-copy-feedback">{copied==='ok'?c.copied:c.copyFailed}</p>:null}
  <pre className={'ek-code-pre wl-json '+(mode==='raw'?'wl-json-raw':'')} tabIndex={0} aria-label={received?c.bodyReceived:c.bodyRequest}>
   <code data-testid="wl-json">{tokens.map((t,i)=><span key={i} className={'ek-code-'+t.kind}>{t.text}</span>)}</code>
  </pre>
 </div>;
}

export function Receipt({definition,delivery,locked,onRead}:{definition?:Definition;delivery?:Delivery;locked:boolean;onRead:()=>void}){
 const {lang}=useLocale(),c=copy[lang];
 const status=delivery?.status;
 const state=status==='not_triggered'?c.waiting:status==='received'?c.received:status==='rejected'?c.rejected:status==='unconfirmed'?c.unconfirmed:c.receiptUnavailable;
 const kind=status==='received'?'success':status==='rejected'?'error':status==='unconfirmed'?'warning':'neutral';
 const note=status==='not_triggered'?c.waitingNote:status==='received'?c.receivedNote:status==='rejected'?c.rejectedNote:status==='unconfirmed'?c.unconfirmedNote:c.receiptUnavailable;
 const raw=delivery?.status==='received'?delivery.receivedBody:delivery?.request?.body;
 return <section className="wl-receiver" aria-labelledby="wl-receiver-title" data-testid="wl-receiver" data-status={status??'unknown'}>
  <div className="wl-receiver-heading">
   <div className="wl-receiver-icon" aria-hidden="true"><svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round"><rect x="3" y="3" width="18" height="7" rx="2"/><rect x="3" y="14" width="18" height="7" rx="2"/><path d="M7 6.5h.01M7 17.5h.01M11 6.5h6M11 17.5h6"/></svg></div>
   <div><h3 id="wl-receiver-title">{c.receiver}</h3><span className="wl-note">{c.private}</span></div>
   <Status kind={kind}>{state}</Status>
  </div>
  {definition?<div className="wl-endpoint">
   <div><strong>POST</strong><code>{definition.webhook.url}</code></div>
   <p>{c.event}: <code>{definition.webhook.event}</code></p>
  </div>:null}
  <div className="wl-delivery-status" aria-live="polite">
   <p className="wl-note">{note}</p>
   {delivery?<dl className="wl-transport">
    <div><dt>{c.response}</dt><dd data-testid="wl-http-status">{delivery.httpStatus===200?'200 OK':delivery.httpStatus===null?c.noResponse:'HTTP '+delivery.httpStatus}</dd></div>
    <div><dt>{c.attempts}</dt><dd data-testid="wl-attempts">{delivery.attemptsObserved===null?c.unknown:delivery.attemptsObserved}</dd></div>
    {delivery.request?<div><dt>Content-Type</dt><dd className="wl-content-type" data-testid="wl-content-type"><code>{delivery.request.contentType}</code></dd></div>:null}
   </dl>:null}
  </div>
  {status==='unconfirmed'?<Button data-testid="wl-check-receipt" disabled={locked} onClick={onRead}>{c.readDelivery}</Button>:null}
  {raw!==undefined?<RawBody key={raw+':'+status} raw={raw} received={status==='received'}/>:null}
 </section>;
}
