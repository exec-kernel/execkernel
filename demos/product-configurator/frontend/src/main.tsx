import {useEffect,useState,useRef} from 'react';
import {createRoot} from 'react-dom/client';
import * as Dialog from '@radix-ui/react-dialog';
import {LocaleProvider,LanguageSwitch,useLocale,type Locale} from '../shared/ui/locale';
import {Button,Notice} from '../shared/ui/primitives';
import {api,ApiError,categories,selectable,type CaseView,type Catalog,type Category,type Option,type Part,type Preview,type Edge} from './api';
import {copy,money,blockedExplanation,type ConfigCopy} from './copy';
import {useConfigurator} from './useConfigurator';
import {HardwareArt} from './HardwareArt';
import {ConfiguratorInspector} from './ConfiguratorInspector';
import './styles.css';
import '../shared/ui/primitives.css';

function Icon({name='arrow',size=20}:{name?:string;size?:number}){
 return <svg aria-hidden="true" width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
 {name==='check'?<path d="m5 12 4 4L19 6"/>:name==='reset'?<path d="M4 10a8 8 0 1 1 2 8M4 4v6h6"/>:name==='lock'?<><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></>:name==='vector'?<path d="M3 4h5l4 11 4-11h5l-8 16h-2Z" fill="currentColor" stroke="none"/>:name==='warning'?<><circle cx="12" cy="12" r="9"/><path d="M12 7v6m0 4h.01"/></>:name==='cpu'?<><rect x="5" y="5" width="14" height="14" rx="2"/><rect x="9" y="9" width="6" height="6"/><path d="M8 2v3m8-3v3M8 19v3m8-3v3M2 8h3m-3 8h3m14-8h3m-3 8h3"/></>:<path d="M4 12h15m-6-6 6 6-6 6"/>}
 </svg>;
}
function Primary({children,disabled,onClick,testId}:{children:React.ReactNode;disabled?:boolean;onClick:()=>void;testId?:string}){
 return <button type="button" className="vw-primary" disabled={disabled} onClick={onClick} data-testid={testId}>{children}<Icon/></button>;
}
function Setup({catalog,lang,disabled,onStart}:{catalog:Catalog;lang:Locale;disabled:boolean;onStart:(profile:string,budget:number)=>void}){
 const c=copy(lang),[profile,setProfile]=useState<string|null>(null),[budget,setBudget]=useState<number|null>(null);
 return <div className="setup-layout">
  <section className="setup-main"><p className="vw-kicker">01 / {c.profile}</p><h2 id="stage-title" tabIndex={-1}>{c.title}</h2><p className="lede">{c.intro}</p>
   <fieldset disabled={disabled} className="vw-fieldset"><legend>{c.profile}</legend>
    <div className="profile-grid">{catalog.profiles.map(p=><label className={'profile-tile'+(profile===p.id?' chosen':'')} key={p.id} data-testid={'profile-'+p.id}>
      <input name="profile" type="radio" checked={profile===p.id} onChange={()=>setProfile(p.id)}/><span className="profile-code">{p.id.toUpperCase()}</span><strong>{p.name[lang]}</strong><small>{p.description[lang]}</small>
    </label>)}</div>
   </fieldset>
   <fieldset disabled={disabled} className="vw-fieldset"><legend>{c.budget}</legend>
    <div className="budget-grid">{catalog.budgets_minor.map(b=><label key={b} className={'budget-choice'+(budget===b?' chosen':'')} data-testid={'budget-'+b}><input type="radio" name="budget" checked={budget===b} onChange={()=>setBudget(b)}/><strong>{money(b,lang)}</strong></label>)}</div>
   </fieldset>
   <Primary testId="start-build" disabled={disabled||!profile||budget===null} onClick={()=>{if(profile&&budget!==null)onStart(profile,budget);}}>{c.start}</Primary>
  </section>
  <aside className="setup-hero"><div className="hero-grid"/><p className="vw-kicker">VECTOR / SERIES 01</p><HardwareArt kind="bundle"/><h3>VECTOR<br/>WORKSTATIONS</h3><p>{c.note}</p><div className="hero-metrics"><div><strong>{String(categories.length).padStart(2,'0')}</strong><span>{c.partCount}</span></div><div><strong>{Object.values(catalog.components).flat().length}</strong><span>{c.all}</span></div></div></aside>
 </div>;
}
function stageCategory(current:CaseView):Category|null{
 if(current.category)return current.category;
 const node=current.state.nodeId;
 if(node>=1101&&node<=1102)return 'cpu';
 if(node>=1201&&node<=1202)return 'board';
 if(node>=1301&&node<=1304)return 'ram';
 if(node>=1401&&node<=1403||node>=1701&&node<=1704)return 'gpu';
 if(node>=1501&&node<=1502)return 'psu';
 return null;
}
function Rail({current,lang}:{current:CaseView;lang:Locale}){
 const c=copy(lang),active=stageCategory(current);
 return <nav className="vw-rail" aria-label={c.configuration}><p className="vw-kicker">{c.configuration}</p><ol>{categories.map((k,i)=><li key={k} className={active===k?'active':current.configuration.selected[k]?'done':''} aria-current={active===k?'step':undefined}><span>{current.configuration.selected[k]&&active!==k?<Icon name="check" size={16}/>:String(i+1).padStart(2,'0')}</span><b>{c[k]}</b></li>)}<li className={active===null?'active':''} aria-current={active===null?'step':undefined}><span>06</span><b>{c.review}</b></li></ol></nav>;
}
function Summary({current,lang,option,part}:{current:CaseView;lang:Locale;option:Option|null;part:Part|null}){
 const c=copy(lang),cfg=current.configuration,over=cfg.remainingMinor<0,[expanded,setExpanded]=useState(current.state.isTerminal);
 return <aside className="vw-summary" aria-label={c.configuration}><div className="summary-top"><span className="vw-kicker">{c.configuration}</span><span className="summary-ref">#{current.caseId.slice(0,8).toUpperCase()}</span></div>
  <div className="summary-total"><span>{c.committed}</span><strong data-testid="committed-total">{money(cfg.totalMinor,lang)}</strong><div className="target-row"><span>{c.target}</span><b>{money(current.budgetMinor,lang)}</b></div>
  <div className="budget-track" role="meter" aria-label={c.budgetMeter} aria-valuemin={0} aria-valuemax={current.budgetMinor} aria-valuenow={Math.min(current.budgetMinor,cfg.totalMinor)} aria-valuetext={money(cfg.totalMinor,lang)}><span className={over?'over':''} style={{width:Math.min(100,100*cfg.totalMinor/current.budgetMinor)+'%'}}/></div>
  <div className={'balance '+(over?'over':'')} data-testid="committed-balance"><span>{over?c.over:c.remaining}</span><b>{money(Math.abs(cfg.remainingMinor),lang)}</b></div></div>
  {option&&part&&<div className="preview-summary" data-testid="preview-summary"><span className="vw-kicker">{c.preview}</span><strong>{part.name[lang]}</strong><div><span>{c.projected}</span><b data-testid="projected-total">{money(option.projectedTotalMinor,lang)}</b></div><div><span>{c.delta}</span><b data-testid="projected-delta">{option.deltaMinor>0?'+':''}{money(option.deltaMinor,lang)}</b></div><div><span>{option.projectedRemainingMinor<0?c.over:c.remaining}</span><b>{money(Math.abs(option.projectedRemainingMinor),lang)}</b></div><p>{c.previewNote}</p></div>}
  <button type="button" className="parts-toggle" aria-controls="saved-parts" aria-expanded={expanded} onClick={()=>setExpanded(v=>!v)}>{expanded?c.hideParts:c.showParts}<span>{Object.keys(cfg.selected).length}/{categories.length}</span></button>
  <div className={"parts-list"+(expanded?" expanded":"")} id="saved-parts">{categories.map(k=>{const p=cfg.selected[k];return <div key={k} className="summary-part" data-testid={'committed-'+k}><div className="summary-icon">{p?<HardwareArt kind={k} variant={p.id}/>:<Icon name="cpu" size={20}/>}</div><div><span>{c[k]}</span><strong>{p?.name[lang]??c.empty}</strong></div><b>{p?money(p.price_minor,lang):'—'}</b></div>;})}<div className="summary-part"><div className="summary-icon"><HardwareArt kind="bundle"/></div><div><span>{c.base}</span><strong>{cfg.baseBundle.name[lang]}</strong></div><b>{money(cfg.baseBundle.price_minor,lang)}</b></div></div>
 </aside>;
}
function PartTile({part,kind,option,selected,lang,disabled,onSelect,nodeId,graphVersion}:{part:Part;kind:Category;option?:Option;selected:boolean;lang:Locale;disabled:boolean;onSelect:()=>void;nodeId:number;graphVersion?:string}){
 const c=copy(lang),ok=!!option&&selectable(option.edge),blocked=option?.edge.availability==='blocked';
 const explanation=option?blockedExplanation(option.edge,nodeId,graphVersion,lang):undefined;
 return <label className={'part-tile'+(selected?' chosen':'')+(!ok?' part-unavailable':'')} data-testid={'part-'+part.id} data-availability={option?.edge.availability??'unknown'}>
  <div className="tile-status"><span className={'part-badge '+(ok?'ok':blocked?'blocked':'pending')}><Icon name={ok?'check':blocked?'lock':'warning'} size={13}/>{ok?c.available:blocked?c.notAvailable:c.pending}</span><input type="radio" name="component" disabled={disabled||!ok} checked={selected} onChange={onSelect}/></div>
  <div className="tile-art"><HardwareArt kind={kind} variant={part.id}/></div><div className="tile-title"><div><span className="part-sku">{part.id.toUpperCase()}</span><strong>{part.name[lang]}</strong></div><b>{money(part.price_minor,lang)}</b></div>
  <dl className="spec-list">{Object.entries(part.spec).map(([k,v])=><div key={k}><dt>{c[k as keyof ConfigCopy]??k}</dt><dd>{v}</dd></div>)}</dl>
  {explanation&&<p className="block-copy" data-reason={option?.edge.disabledReason}>{explanation}</p>}
 </label>;
}
function Actions({edges,disabled,onNext}:{edges:Edge[];disabled:boolean;onNext:(e:number)=>void}){
 const {lang}=useLocale(),c=copy(lang);
 return <div className="action-list">{edges.map(e=><button type="button" className={'vw-action'+(selectable(e)?'':' unavailable')} key={e.id} data-testid={'edge-'+e.id} disabled={disabled||!selectable(e)} onClick={()=>onNext(e.id)}><span>{e.label}</span><span>{selectable(e)?<Icon/>:c.notAvailable}</span></button>)}</div>;
}
function Build({current,catalog,lang,disabled,onNext,onConflict}:{current:CaseView;catalog:Catalog;lang:Locale;disabled:boolean;onNext:(id:number,sku?:string)=>void;onConflict:(code:string)=>void}){
 const c=copy(lang),[preview,setPreview]=useState<{data:Preview;lang:Locale}|null>(null),[choice,setChoice]=useState<string|null>(null),[only,setOnly]=useState(false),[failed,setFailed]=useState(false),[attempt,retry]=useState(0);
 const category=current.category;
 useEffect(()=>{
  if(!category||disabled)return;
  const controller=new AbortController();
  setPreview(null);setFailed(false);
  api.preview(current,catalog,lang,AbortSignal.any([controller.signal,AbortSignal.timeout(15000)])).then(data=>{if(!controller.signal.aborted)setPreview({data,lang});}).catch(e=>{
   if(controller.signal.aborted)return;setFailed(true);
   if(e instanceof ApiError&&['stale_revision','workspace_required','case_not_found','preview_not_available'].includes(e.code))onConflict(e.code);
  });
  return()=>controller.abort();
 },[current.caseId,current.revision,category,lang,disabled,attempt]);
 const matched=preview?.data.caseId===current.caseId&&preview.data.revision===current.revision&&preview.lang===lang?preview.data:null;
 const option=matched?.options.find(o=>o.sku===choice&&selectable(o.edge))??null;
 const part=category?catalog.components[category].find(p=>p.id===choice)??null:null;
 const stage=stageCategory(current),profile=catalog.profiles.find(p=>p.id===current.profileId);
 const reconsider=current.state.nodeId===70;
 const ack=current.state.nodeId>=1101&&current.state.nodeId<=1704&&stage!==null&&!category;
 const terminal=current.state.isTerminal;
 const ackPart=stage?current.configuration.selected[stage]:undefined;
 return <>
 <div className="build-meta"><span>{c.profile}: <b>{profile?.name[lang]??current.profileId}</b></span><span>{c.budget}: <b>{money(current.budgetMinor,lang)}</b></span><span>{Object.keys(current.configuration.selected).length}/5 {c.complete}</span></div>
 <div className="build-layout"><Rail current={current} lang={lang}/><Summary current={current} lang={lang} option={category?option:null} part={category?part:null}/><section className="build-main">
  <p className="vw-kicker">{terminal?c.result:ack?c.ack:reconsider?c.revise:category?c.step:c.review}</p>
  <h2 id="stage-title" tabIndex={-1} data-testid="current-node">{current.payload.title}</h2>
  {category?<><p className="lede">{reconsider?c.reviseText:c.previewNote}</p>
   <div className="candidate-toolbar"><span>{matched?matched.options.filter(o=>selectable(o.edge)).length+' / '+matched.options.length+' '+c.options:c.checking}</span><div><button type="button" aria-pressed={!only} onClick={()=>setOnly(false)}>{c.all}</button><button type="button" aria-pressed={only} onClick={()=>setOnly(true)}>{c.compatible}</button></div></div>
   {failed?<div role="alert" className="vw-alert"><p>{c.candidateError}</p><Button disabled={disabled} onClick={()=>retry(n=>n+1)}>{c.retry}</Button></div>:!matched?<div className="vw-loading" role="status">{c.checking}</div>:null}
   <fieldset className="part-grid" disabled={disabled||!matched}><legend className="sr-only">{c.choose}</legend>
    {catalog.components[category].filter(p=>!only||!matched||matched.options.some(o=>o.sku===p.id&&selectable(o.edge))).map(p=><PartTile key={p.id} part={p} kind={category} nodeId={current.state.nodeId} graphVersion={current.state.graphVersion} option={matched?.options.find(o=>o.sku===p.id)} selected={choice===p.id&&!!option} lang={lang} disabled={disabled||!matched} onSelect={()=>setChoice(p.id)}/>)}
   </fieldset>
   {only&&matched&&!matched.options.some(o=>selectable(o.edge))&&<p className="lede">{c.noOptions}</p>}
   <div className="confirm-area"><div aria-live="polite"><span className="vw-kicker">{c.preview}</span><p>{option&&part?part.name[lang]+' · '+money(option.projectedTotalMinor,lang):c.select}</p>{option&&<p className="mobile-delta">{c.delta}: {option.deltaMinor>0?'+':''}{money(option.deltaMinor,lang)} · {option.projectedRemainingMinor<0?c.over:c.remaining}: {money(Math.abs(option.projectedRemainingMinor),lang)}</p>}</div><Primary testId="confirm-part" disabled={disabled||!option} onClick={()=>{if(option)onNext(option.edge.id,option.sku);}}>{c.confirm}</Primary></div>
   {reconsider&&<Actions edges={current.payload.edges.filter(e=>e.id===704)} disabled={disabled} onNext={e=>onNext(e)}/>}
  </>:terminal?<div className={'result-panel '+(current.state.nodeId===91?'over':'')} data-testid="build-result"><div className="result-mark"><Icon name={current.state.nodeId===91?'warning':'check'} size={34}/></div><HardwareArt kind="bundle"/><div className="result-output">{current.payload.outputs.map((o,i)=><p key={i}>{o.content??o.label??o.type}</p>)}</div><span className="vw-kicker">{c.reference} · {current.caseId.slice(0,12).toUpperCase()}</span><p>{c.noPurchase}</p></div>:ack&&ackPart&&stage?<div className="ack-panel" data-testid="component-ack"><HardwareArt kind={stage} variant={ackPart.id}/><div><span className="part-badge ok"><Icon name="check" size={14}/>{c.confirmed}</span><h3>{ackPart.name[lang]}</h3><strong className="ack-price">{money(ackPart.price_minor,lang)}</strong><p>{c.ackText}</p></div><Actions edges={current.payload.edges} disabled={disabled} onNext={e=>onNext(e)}/></div>:<div className="review-panel"><p className="lede">{c.reviewText}</p><div className="review-parts">{categories.map(k=>{const p=current.configuration.selected[k];return p?<div key={k}><HardwareArt kind={k} variant={p.id}/><span>{c[k]}</span><strong>{p.name[lang]}</strong></div>:null;})}</div><Actions edges={current.payload.edges} disabled={disabled} onNext={e=>onNext(e)}/></div>}
 </section></div></>;
}
function Reset({lang,busy,onReset}:{lang:Locale;busy:boolean;onReset:()=>void}){
 const c=copy(lang),[open,setOpen]=useState(false);
 return <Dialog.Root open={open} onOpenChange={setOpen}><Dialog.Trigger asChild><button type="button" className="vw-secondary" disabled={busy} data-testid="reset-build"><Icon name="reset" size={16}/>{c.reset}</button></Dialog.Trigger><Dialog.Portal><Dialog.Overlay className="ek-overlay"/><Dialog.Content className="vw-reset-dialog"><Dialog.Title>{c.resetTitle}</Dialog.Title><Dialog.Description>{c.resetText}</Dialog.Description><div><Dialog.Close asChild><Button>{c.cancel}</Button></Dialog.Close><button type="button" className="vw-primary" data-testid="confirm-reset" onClick={()=>{setOpen(false);onReset();}}>{c.resetConfirm}</button></div></Dialog.Content></Dialog.Portal></Dialog.Root>;
}
function App(){
 const {lang}=useLocale(),c=copy(lang),flow=useConfigurator(lang),{current,catalog,busy,disabled,feedback,ambiguity,unverified,restored}=flow;
 const identity=current?current.caseId+':'+current.state.nodeId:'setup',previous=useRef(identity);
 useEffect(()=>{if(previous.current!==identity){previous.current=identity;document.getElementById('stage-title')?.focus();}},[identity]);
 const errorText=feedback?.code==='workspace_required'?c.expired:feedback?.code==='stale_revision'?c.stale:feedback?.code==='transition_rejected'?c.rejected:feedback?.code==='storage_unavailable'?c.storage:c.error;
 return <main className="vector" data-app="product-configurator"><a className="vw-skip" href="#vector-content">{c.skip}</a>
  <header className="vw-header"><div className="vw-header-inner"><a className="vw-brand" href="/configurator/"><span className="vw-logo"><Icon name="vector" size={26}/></span><div><strong>VECTOR<span> WORKSTATIONS</span></strong><small>{c.sub}</small></div></a><div className="header-nav"><a href="/">← {c.back}</a><LanguageSwitch/></div></div></header>
  <div id="vector-content" className="vw-shell" tabIndex={-1}><div className="vw-titlebar"><div><p className="vw-kicker">EXECKERNEL / D03</p><h1>{lang==='es'?'Configurador de hardware':'Workstation configurator'}</h1></div><div className="vw-tools"><span className="demo-label">{c.demo}</span><ConfiguratorInspector revision={current?.revision} disabled={busy}/>{(current||ambiguity||unverified)&&<Reset lang={lang} busy={busy||!catalog||flow.requiresRenewal} onReset={()=>void flow.reset()}/>}</div></div>
   {restored&&current&&!ambiguity&&!unverified&&<p className="vw-restored" role="status"><Icon name="check" size={16}/>{c.restored}</p>}
   {(feedback||ambiguity||unverified)&&<div className="vw-alert recovery" data-testid="recovery-panel"><div role="alert"><Icon name="warning"/><div><strong>{feedback?.code==='workspace_required'?c.expired:ambiguity||unverified?c.uncertain:errorText}</strong>{feedback?.ekCode&&<code>{feedback.ekCode}</code>}{feedback?.checked&&<p>{c.refreshed}</p>}</div></div><div className="recovery-actions"><Button disabled={busy} onClick={flow.read}>{c.read}</Button><Button disabled={busy} onClick={flow.renew}>{c.refresh}</Button></div></div>}
   {busy&&<div className="busy-strip" role="status">{catalog?c.saving:c.loading}</div>}
   {catalog?(current?<Build key={current.caseId+':'+current.revision} current={current} catalog={catalog} lang={lang} disabled={disabled} onNext={(id,sku)=>void flow.next(id,sku)} onConflict={flow.recover}/>:<Setup catalog={catalog} lang={lang} disabled={disabled} onStart={(p,b)=>void flow.start(p,b)}/>):<div className="vw-loading"><Notice error={!!feedback}>{feedback?c.error:c.loading}</Notice>{feedback&&<Button disabled={busy} onClick={flow.renew}>{c.retry}</Button>}</div>}
   <footer className="vw-footer"><span>{c.footer}</span><span>{c.note}</span></footer>
  </div>
 </main>;
}
const root=document.getElementById('root');
if(!root)throw new Error('Missing application root');
createRoot(root).render(<LocaleProvider><App/></LocaleProvider>);
