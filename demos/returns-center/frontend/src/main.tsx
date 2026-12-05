import {useEffect,useState,useRef} from 'react';
import {createRoot} from 'react-dom/client';
import * as Dialog from '@radix-ui/react-dialog';
import {LocaleProvider,LanguageSwitch,useLocale,type Locale} from '../shared/ui/locale';
import {Button,Notice} from '../shared/ui/primitives';
import {api,ApiError,selectable,singleAvailable,type CaseView,type Catalog,type Candidate,type Item,type Order,type Edge,type Reason} from './api';
import {copy,formatDate,formatClock,money,blockedExplanation} from './copy';
import {useReturns} from './useReturns';
import {ProductArt} from './ProductArt';
import {ReturnsInspector} from './ReturnsInspector';
import './styles.css';
import '../shared/ui/primitives.css';

function Leaf(){return <svg width="31" height="31" viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="8" fill="#204f3a"/><path d="M8 23C7 12 17 7 25 7c0 12-8 17-15 16M8 26 21 12" stroke="#f1f2df" fill="none" strokeWidth="1.7" strokeLinecap="round"/></svg>;}
function Mark({kind='box'}:{kind?:'box'|'check'|'review'|'reject'|'arrow'|'reason'|'return'}){
 return <svg aria-hidden="true" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round">
 {kind==='box'?<><path d="m3 7 9-4 9 4v10l-9 4-9-4zM3 7l9 4 9-4m-9 4v10M7 5l9 4"/></>:kind==='check'?<path d="m5 12 4.5 4.5L19 7"/>:kind==='review'?<><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></>:kind==='reject'?<><circle cx="12" cy="12" r="9"/><path d="m9 9 6 6m0-6-6 6"/></>:kind==='arrow'?<path d="M4 12h15m-6-6 6 6-6 6"/>:kind==='return'?<path d="M8 5 3 10l5 5M3 10h11a6 6 0 0 1 0 12" transform="translate(0 -2)"/>:<><circle cx="12" cy="12" r="9"/><path d="M12 7v6m0 4h.01"/></>}
 </svg>;
}
function Primary({children,disabled,onClick,testId}:{children:React.ReactNode;disabled?:boolean;onClick:()=>void;testId?:string}){
 return <button type="button" className="rc-primary" disabled={disabled} onClick={onClick} data-testid={testId}>{children}<Mark kind="arrow"/></button>;
}
function Summary({item,order,currency,lang}:{item:Item;order:Omit<Order,'items'>;currency:string;lang:Locale}){
 const c=copy(lang);
 return <section className="rc-summary" aria-label={c.summary}>
   <div className="summary-head"><span>{c.summary}</span><strong>{order.id}</strong></div>
   <div className="summary-product"><div className="summary-art"><ProductArt kind={item.artwork}/></div><div><h3>{item.name[lang]}</h3><span className="muted">{item.sku} · {c.quantity} {item.quantity}</span></div></div>
   <dl className="summary-details"><div><dt>{c.delivered}</dt><dd>{formatDate(order.deliveredAt,lang)}</dd></div><div><dt>{c.total}</dt><dd className="summary-price">{money(item.price_minor,currency,lang)}</dd></div></dl>
   <p className="smallprint">{c.nonReal}</p>
 </section>;
}
function Policy({lang}:{lang:Locale}){const c=copy(lang);return <section className="rc-policy"><Mark kind="return"/><div><h3>{c.policy}</h3><p>{c.policyText}</p></div></section>;}
function CatalogView({catalog,lang,busy,onStart}:{catalog:Catalog;lang:Locale;busy:boolean;onStart:(o:string,i:string)=>void}){
 const c=copy(lang);const [choice,setChoice]=useState<{orderId:string;itemId:string}|null>(null);
 const selectedOrder=catalog.orders.find(o=>o.id===choice?.orderId);
 const selectedItem=selectedOrder?.items.find(i=>i.id===choice?.itemId);
 return <div className="rc-layout catalog-layout">
  <section className="rc-content"><div className="section-intro"><h2 id="stage-title" tabIndex={-1}>{c.orderTitle}</h2><p>{c.orderIntro}</p></div>
   <fieldset disabled={busy} className="order-list"><legend className="sr-only">{c.allItems}</legend>
    {catalog.orders.map(o=><div key={o.id} className="order-card">
      <header><strong>{o.id}</strong><span><Mark kind="check"/>{c.delivered} {formatDate(o.deliveredAt,lang)}</span></header>
      {o.items.map(i=>{const checked=choice?.itemId===i.id;return <label key={i.id} className={'order-line'+(checked?' is-selected':'')} data-testid={'item-'+i.id}>
        <input type="radio" name="order-item" value={i.id} checked={checked} onChange={()=>setChoice({orderId:o.id,itemId:i.id})}/>
        <div className="item-art"><ProductArt kind={i.artwork}/></div>
        <div className="item-name"><strong>{i.name[lang]}</strong><small>{i.sku}</small></div>
        <strong className="line-price">{money(i.price_minor,catalog.currency,lang)}</strong>
      </label>;})}
    </div>)}
   </fieldset>
  </section>
  <aside className="rc-aside">
   {selectedOrder&&selectedItem?<Summary order={selectedOrder} item={selectedItem} currency={catalog.currency} lang={lang}/>:<div className="rc-summary empty-summary"><div className="empty-icon"><Mark/></div><h3>{c.summary}</h3><p>{c.selectItem}</p></div>}
   {selectedItem&&<div className="mobile-selected" aria-live="polite"><strong>{selectedItem.name[lang]}</strong><span>{money(selectedItem.price_minor,catalog.currency,lang)}</span></div>}
   <Primary testId="start-request" disabled={busy||!selectedOrder||!selectedItem} onClick={()=>{if(selectedOrder&&selectedItem)onStart(selectedOrder.id,selectedItem.id);}}>{c.start}</Primary>
   <Policy lang={lang}/>
  </aside>
 </div>;
}
function ReasonStep({current,lang,disabled,onNext,onStale}:{current:CaseView;lang:Locale;disabled:boolean;onNext:(edge:number,reason:Reason)=>void;onStale:(code:string)=>void}){
 const c=copy(lang);const [reason,setReason]=useState<Reason|null>(null);
 const [candidate,setCandidate]=useState<{data:Candidate;lang:Locale}|null>(null);
 const [loading,setLoading]=useState(false),[failed,setFailed]=useState(false),[attempt,retry]=useState(0);
 useEffect(()=>{
   if(!reason||disabled)return;
   const controller=new AbortController();
   setLoading(true);setFailed(false);setCandidate(null);
   const signal=AbortSignal.any([controller.signal,AbortSignal.timeout(15000)]);
   api.preview(current,reason,lang,signal).then(data=>{
     if(!controller.signal.aborted){setCandidate({data,lang});setLoading(false);}
   }).catch(err=>{
     if(!controller.signal.aborted){
       setLoading(false);setFailed(true);
       if(err instanceof ApiError&&(err.code==='stale_revision'||err.code==='workspace_required'||err.code==='preview_not_available'||err.code==='case_not_found'))onStale(err.code);
     }
   });
   return()=>controller.abort();
 },[current.revision,current.caseId,reason,lang,disabled,attempt]); // preview bound to the exact committed identity
 const matched=candidate?.data.reason===reason&&candidate?.data.caseId===current.caseId&&candidate?.data.revision===current.revision&&candidate?.lang===lang?candidate.data:null;
 const edge=matched?singleAvailable(matched.payload):undefined;
 const options=[{value:'changed_mind',title:c.ordinary,text:c.ordinaryText,icon:'return'},{value:'defective',title:c.defective,text:c.defectiveText,icon:'reason'}] as const;
 return <>
  <div className="section-intro"><h2 id="stage-title" tabIndex={-1}>{c.reasonTitle}</h2><p>{c.reasonIntro}</p></div>
  <fieldset className="choice-list" disabled={disabled}><legend className="sr-only">{c.reasonTitle}</legend>
   {options.map(o=><label key={o.value} className={'choice-card'+(reason===o.value?' is-selected':'')} data-testid={'reason-'+o.value}>
      <input type="radio" name="reason" checked={reason===o.value} onChange={()=>{setCandidate(null);setFailed(false);setReason(o.value);}}/>
      <div className="choice-icon"><Mark kind={o.icon}/></div><div className="choice-copy"><strong>{o.title}</strong><small>{o.text}</small></div>
    </label>)}
  </fieldset>
  <div className="candidate-box" aria-live="polite" data-testid="candidate-preview">
   <span className="candidate-label"><span className="signal"/>{matched?c.previewReady:c.previewStatus}</span>
   {failed?<div><p>{c.previewError}</p><Button disabled={disabled} onClick={()=>retry(n=>n+1)}>{c.retry}</Button></div>:loading?<p>{c.preview}</p>:matched?<p>{edge?edge.label:c.noCandidate}</p>:<p>{c.previewPrompt}</p>}
  </div>
  <div className="rc-actions"><Primary testId="confirm-reason" disabled={disabled||loading||failed||!reason||!edge} onClick={()=>{if(edge&&reason)onNext(edge.id,reason);}}>{c.reasonConfirm}</Primary></div>
 </>;
}
function EdgeChoice({edge,selected,disabled,onSelect,lang,graphVersion}:{edge:Edge;selected:boolean;disabled:boolean;onSelect:()=>void;lang:Locale;graphVersion?:string}){
 const c=copy(lang),allowed=selectable(edge),explanation=blockedExplanation(edge,lang,graphVersion);
 return <label data-testid={'edge-'+edge.id} data-availability={edge.availability??'unknown'} className={'choice-card edge-card'+(selected?' is-selected':'')+(!allowed?' is-blocked':'')}>
  <input type="radio" name="edge-choice" checked={selected} disabled={disabled||!allowed} onChange={onSelect}/>
  <div className="choice-copy"><strong>{edge.label}</strong>{explanation&&<small className="blocked-detail">{explanation}</small>}</div>
  <span className={'edge-status '+(allowed?'allowed':'denied')}>{allowed?c.available:edge.availability==='pending'?c.pending:c.blocked}</span>
 </label>;
}
function ResolutionStep({current,lang,disabled,onNext}:{current:CaseView;lang:Locale;disabled:boolean;onNext:(edge:number)=>void}){
 const c=copy(lang);const [choice,setChoice]=useState<number|null>(null);
 const one=singleAvailable(current.payload);
 const chosen=current.payload.edges.find(e=>e.id===choice&&selectable(e))??one;
 // Node IDs only select the presentation stage; eligibility is exclusively the returned payload.
 const assessment=current.state.nodeId===20||current.state.nodeId===30;
 return <>
  <div className="section-intro"><p className="stage-overline"><Mark kind="check"/>{assessment?c.eligibility:c.resolutionTitle}</p><h2 id="stage-title" tabIndex={-1}>{current.payload.title}</h2><p>{assessment?c.eligibleIntro:c.resolutionIntro}</p></div>
  <fieldset className="choice-list" disabled={disabled}><legend className="sr-only">{c.resolutionTitle}</legend>
   {[...current.payload.edges].sort((a,b)=>Number(selectable(b))-Number(selectable(a))).map(e=><EdgeChoice key={e.id} edge={e} selected={chosen?.id===e.id} disabled={disabled} onSelect={()=>setChoice(e.id)} lang={lang} graphVersion={current.state.graphVersion}/>)}
  </fieldset>
  <div className="engine-note"><Mark kind="check"/>{c.checked}</div>
  <div className="rc-actions"><Primary testId="confirm-edge" disabled={disabled||!chosen} onClick={()=>{if(chosen)onNext(chosen.id);}}>{assessment?c.next:c.submit}</Primary></div>
 </>;
}
function ResetButton({lang,busy,onReset,primary=false,recovery=false}:{lang:Locale;busy:boolean;onReset:()=>void;primary?:boolean;recovery?:boolean}){
 const c=copy(lang),[open,setOpen]=useState(false);
 return <Dialog.Root open={open} onOpenChange={setOpen}>
  <Dialog.Trigger asChild><button type="button" data-testid={recovery?"recovery-reset":"reset-request"} disabled={busy} className={primary?'rc-primary':'rc-secondary'}>{c.reset}{primary&&<Mark kind="arrow"/>}</button></Dialog.Trigger>
  <Dialog.Portal><Dialog.Overlay className="ek-overlay"/><Dialog.Content className="reset-dialog">
    <Dialog.Title>{c.resetTitle}</Dialog.Title><Dialog.Description>{c.resetBody}</Dialog.Description>
    <div className="reset-actions"><Dialog.Close asChild><Button>{c.cancel}</Button></Dialog.Close><button type="button" className="rc-primary" data-testid="confirm-reset" onClick={()=>{setOpen(false);onReset();}}>{c.resetConfirm}</button></div>
  </Dialog.Content></Dialog.Portal>
 </Dialog.Root>;
}
function Receipt({current,lang,busy,onReset}:{current:CaseView;lang:Locale;busy:boolean;onReset:()=>void}){
 const c=copy(lang),kind=current.state.nodeId===95?'reject':current.state.nodeId===93?'review':'check';
 return <div className={'receipt receipt-'+kind} data-testid="receipt">
  <div className="receipt-mark"><Mark kind={kind}/></div><p className="stage-overline">{c.receipt}</p>
  <h2 id="stage-title" tabIndex={-1}>{current.payload.title}</h2>
  <div className="receipt-outputs">{current.payload.outputs.map((o,i)=><p key={i}>{o.content??o.label??o.type}</p>)}</div>
  <dl><div><dt>{c.reference}</dt><dd className="reference">{current.caseId.slice(0,12).toUpperCase()}</dd></div><div><dt>{c.order}</dt><dd>{current.order.id}</dd></div><div><dt>{c.item}</dt><dd>{current.item.name[lang]}</dd></div></dl>
  <div className="receipt-foot"><span>{c.resultNote}</span><ResetButton primary lang={lang} busy={busy} onReset={onReset}/></div>
 </div>;
}
function App(){
 const {lang}=useLocale();const c=copy(lang);const flow=useReturns(lang);const {catalog,current,busy,disabled,notice,needsSync,restored}=flow;
 const stage=current?current.state.isTerminal?3:current.state.nodeId===10?1:2:0;
 const identity=current?current.caseId+':'+current.state.nodeId:'catalog';
 const previous=useRef(identity);
 useEffect(()=>{
   if(previous.current!==identity){previous.current=identity;document.getElementById('stage-title')?.focus();}
 },[identity]);
 const errorText=notice?.code==='workspace_required'?c.expired:notice?.code==='stale_revision'?c.stale:notice?.code==='transition_rejected'?c.rejected:notice?.code==='case_exists'?c.caseExists:c.error;
 return <main data-app="returns-center" className="returns">
  <a href="#returns-content" className="rc-skip">{lang==='es'?'Ir al contenido':'Skip to content'}</a>
  <header className="rc-header"><div className="rc-header-inner"><a className="rc-brand" href="/returns/"><Leaf/><div><b>Evergreen</b><span>{lang==='es'?'Atención al cliente':'Customer care'}</span></div></a><div className="header-actions"><a className="back-link" href="/">← {c.back}</a><LanguageSwitch/></div></div></header>
  <div className="rc-shell" id="returns-content">
   <div className="rc-hero"><div><p className="rc-kicker">{c.shop}</p><h1>{c.title}</h1><p className="rc-subtitle">{c.subtitle}</p></div><div className="rc-hero-meta"><span className="simulation-tag"><i/>{c.simulated}</span>{catalog&&<p>{c.simulation}<br/><strong>{formatClock(current?.simulationClock??catalog.simulationClock,lang)}</strong></p>}</div></div>
   <ol className="rc-steps" aria-label={c.steps.join(' / ')}>{c.steps.map((step,i)=><li key={step} aria-current={stage===i?'step':undefined} className={i<stage?'done':i===stage?'active':''}><span>{i<stage?<Mark kind="check"/>:String(i+1).padStart(2,'0')}</span><b>{step}</b></li>)}</ol>
   <div className="rc-toolbar"><div className="rc-workspace">{restored&&current?<span className="restored" role="status"><Mark kind="check"/>{c.saved}</span>:current?<span>{c.reference} · <b>{current.caseId.slice(0,12).toUpperCase()}</b></span>:<span>{c.allItems}</span>}</div><div className="toolbar-actions">{current&&!current.state.isTerminal&&!needsSync&&<ResetButton lang={lang} busy={disabled} onReset={()=>void flow.reset()}/>}<ReturnsInspector revision={current?.revision} disabled={busy}/></div></div>
   {notice&&<div className="rc-message"><Mark kind="reason"/><div role="alert"><strong>{errorText}</strong>{notice.ekCode&&<code>{notice.ekCode}</code>}<p>{notice.refreshed?c.refreshed:needsSync?c.uncertain:''}</p></div><Button disabled={busy} onClick={flow.refresh}>{c.reload}</Button>{needsSync&&notice.code!=='workspace_required'&&<ResetButton recovery lang={lang} busy={busy} onReset={()=>void flow.reset()}/>}</div>}
   {busy&&<div className="rc-progress" role="status">{catalog?c.busy:c.loading}</div>}
   {!catalog? <div className="rc-loading"><Notice error={!!notice}>{notice?c.error:c.loading}</Notice>{notice&&<Button disabled={busy} onClick={flow.refresh}>{c.retry}</Button>}</div>:
    !current?<CatalogView catalog={catalog} lang={lang} busy={disabled} onStart={(o,i)=>void flow.start(o,i)}/>:
    <div className="rc-layout request-layout">
     <section className="rc-content request-main" key={current.caseId+':'+current.revision}>
      {current.state.isTerminal?<Receipt current={current} lang={lang} busy={disabled} onReset={()=>void flow.reset()}/>:
       current.state.nodeId===10?<ReasonStep current={current} lang={lang} disabled={disabled} onNext={(e,r)=>void flow.next(e,r)} onStale={flow.recover}/>:
       <ResolutionStep current={current} lang={lang} disabled={disabled} onNext={e=>void flow.next(e)}/>}
     </section>
     <aside className="rc-aside"><Summary item={current.item} order={current.order} currency={current.currency} lang={lang}/><Policy lang={lang}/></aside>
    </div>}
   <footer className="rc-footer"><span>{c.footer}</span><span>{c.nonReal}</span></footer>
  </div>
 </main>;
}
const root=document.getElementById('root');
if(!root)throw new Error('Missing application root');
createRoot(root).render(<LocaleProvider><App/></LocaleProvider>);
