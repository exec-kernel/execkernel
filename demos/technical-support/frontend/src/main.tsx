import {useState,useEffect,useRef} from 'react';
import {createRoot} from 'react-dom/client';
import * as Dialog from '@radix-ui/react-dialog';
import {LocaleProvider,LanguageSwitch,useLocale,type Locale} from '../shared/ui/locale';
import {Button,Notice} from '../shared/ui/primitives';
import {copy} from './copy';
import {selectable,type CaseView,type Scenario,type GraphView} from './api';
import {diagnosticRows,transcript} from './presentation';
import {useSupport} from './useSupport';
import {SupportInspector} from './SupportInspector';
import './styles.css';
import '../shared/ui/primitives.css';

function Icon({name='signal',size=22}:{name?:string;size?:number}){
 return <svg width={size} height={size} viewBox="0 0 24 24" stroke="currentColor" fill="none" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
 {name==='signal'?<><path d="M3 18v2m5-7v7m5-12v12m5-17v17"/><path d="M3 3h3m-3 0v3" opacity=".6"/></>:name==='wifi'?<><path d="M2 8a16 16 0 0 1 20 0M5 12a11 11 0 0 1 14 0M8 16a6 6 0 0 1 8 0"/><circle cx="12" cy="20" r=".8" fill="currentColor"/></>:name==='device'?<><rect x="4" y="3" width="16" height="13" rx="2"/><path d="M2 20h20M9 16v4m6-4v4"/></>:name==='router'?<><rect x="3" y="12" width="18" height="8" rx="2"/><path d="M6 12V4m12 8V4M7 16h.1m3 0h.1m3 0h.1"/></>:name==='dns'?<><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a16 16 0 0 1 0 18M12 3a16 16 0 0 0 0 18"/></>:name==='repeat'?<><path d="M4 9a8 8 0 0 1 14-3l2 3m0-5v5h-5M20 15a8 8 0 0 1-14 3l-2-3m0 5v-5h5"/></>:name==='headset'?<><path d="M4 13V9a8 8 0 0 1 16 0v5M20 17c0 4-4 4-7 4"/><rect x="3" y="11" width="5" height="7" rx="2"/><rect x="16" y="11" width="5" height="7" rx="2"/></>:name==='check'?<path d="m5 12 4 4L19 6"/>:name==='warning'?<><circle cx="12" cy="12" r="9"/><path d="M12 7v6m0 4h.01"/></>:name==='arrow'?<path d="M4 12h15m-6-6 6 6-6 6"/>:<circle cx="12" cy="12" r="8"/>}
 </svg>;
}
const art:Record<string,string>={'wifi-reconnect':'wifi','dns-refresh':'dns','router-restart':'router','operator-incident':'signal','device-persistent':'device','network-persistent':'repeat','dns-ok':'dns'};
function Catalog({scenarios,lang,disabled,onStart}:{scenarios:Scenario[];lang:Locale;disabled:boolean;onStart:(id:string)=>void}){
 const c=copy(lang);
 return <section className="nl-catalog" aria-labelledby="stage-title">
  <div className="nl-welcome"><div className="welcome-icon"><Icon name="headset" size={36}/></div><p className="nl-overline">{c.tag}</p><h2 id="stage-title" tabIndex={-1}>{c.welcome}</h2><p>{c.intro}</p></div>
  <div className="catalog-heading"><h3>{c.scenarios}</h3><span>{scenarios.length.toString().padStart(2,'0')}</span></div>
  <div className="scenario-grid">{scenarios.map(s=><button type="button" key={s.id} data-testid={'scenario-'+s.id} className="scenario-card" disabled={disabled} onClick={()=>onStart(s.id)}>
   <span className="scenario-icon"><Icon name={art[s.id]??'signal'}/></span><span className="scenario-text"><strong>{s.name[lang]}</strong><small>{s.description[lang]}</small></span><span className="scenario-arrow"><Icon name="arrow" size={19}/></span>
  </button>)}</div>
 </section>;
}
function Signals({current,lang}:{current:CaseView|null;lang:Locale}){
 const c=copy(lang),[expanded,setExpanded]=useState(false);
 return <section className="signal-panel" aria-label={c.diagnostic}>
  <div className="panel-heading"><Icon name="signal" size={18}/><h3>{c.diagnostic}</h3><button className="signal-toggle" type="button" aria-expanded={expanded} aria-controls="diagnostic-checks" onClick={()=>setExpanded(v=>!v)}>{expanded?c.hideSignals:c.showSignals}</button></div>
  <div id="diagnostic-checks" className={expanded?"signal-details expanded":"signal-details"}>
  <p className="signal-caption">{c.lastCheck}</p><dl className="signal-list">{diagnosticRows(current,lang).map(row=><div key={row.key} data-testid={'signal-'+row.key} data-status={row.status}>
    <dt><span className={'signal-state '+row.status}><Icon name={row.status==='unknown'?'circle':row.status==='issue'?'warning':'check'} size={16}/></span>{row.label}</dt>
    <dd>{row.value}</dd>
  </div>)}</dl></div>
 </section>;
}
function Reset({lang,disabled,unknown,onReset}:{lang:Locale;disabled:boolean;unknown:boolean;onReset:(ack:boolean)=>void}){
 const c=copy(lang),[open,setOpen]=useState(false),[ack,setAck]=useState(false);
 return <Dialog.Root open={open} onOpenChange={v=>{setOpen(v);setAck(false);}}>
  <Dialog.Trigger asChild><button type="button" className="nl-secondary" data-testid="reset-case" disabled={disabled}><Icon name="repeat" size={17}/>{c.reset}</button></Dialog.Trigger>
  <Dialog.Portal><Dialog.Overlay className="ek-overlay"/><Dialog.Content className="nl-reset-dialog">
   <Dialog.Title>{c.resetTitle}</Dialog.Title><Dialog.Description>{unknown?c.unknownReset:c.resetBody}</Dialog.Description>
   {unknown&&<label className="nl-ack"><input type="checkbox" checked={ack} onChange={e=>setAck(e.target.checked)} data-testid="ack-unknown"/>{c.unknownAck}</label>}
   <div className="reset-buttons"><Dialog.Close asChild><Button>{c.cancel}</Button></Dialog.Close><button className="nl-primary" type="button" data-testid="confirm-reset" disabled={unknown&&!ack} onClick={()=>{setOpen(false);onReset(unknown&&ack);}}>{c.confirm}</button></div>
  </Dialog.Content></Dialog.Portal>
 </Dialog.Root>;
}
function Conversation({current,graph,lang,disabled,onNext}:{current:CaseView;graph:GraphView|null;lang:Locale;disabled:boolean;onNext:(id:number)=>void}){
 const c=copy(lang),steps=transcript(current,graph,lang);
 const cycle=current.payload.edges.some(e=>e.availability==='blocked'&&e.disabledReason==='cycle_blocked');
 const terminal=current.state.isTerminal;
 const resultStyle=current.state.nodeId===90?'success':current.state.nodeId===92?'warning':'info';
 return <section className="conversation" aria-label={c.transcript}>
  <div className="conversation-head"><div className="assistant-avatar"><Icon name="headset"/></div><div><h2>{c.transcript}</h2><p><span className="simulation-dot"/>{c.support} · {c.sim}</p></div><span className="action-count">{steps.length} {c.confirmed}</span></div>
  <div className="conversation-body">
   <div className="conversation-date"><span>{current.scenario.name[lang]}</span></div>
   <div className="message-row assistant"><div className="message-avatar"><Icon name="headset" size={18}/></div><div className="message-content"><span>{c.support}</span><div className="bubble">{current.scenario.description[lang]}</div></div></div>
   {!graph&&steps.length>0&&<p className="history-note">{c.historyUnavailable}</p>}
   <ol className="history" aria-label={c.confirmed}>{steps.map((step,i)=><li key={i} data-testid={'history-edge-'+step.id}>
    <div className="message-row visitor"><div className="message-content"><span>{c.you} · {c.step} {i+1}</span><div className="bubble">{step.label}</div><small className="history-id">#{step.id} · {step.from} → {step.to} <Icon name="check" size={12}/></small></div></div>
   </li>)}</ol>
   <div className="message-row assistant current-message"><div className="message-avatar"><Icon name="headset" size={18}/></div><div className="message-content"><span>{c.support} · {terminal?c.result:c.step+' '+(steps.length+1)}</span><div className={'bubble current-bubble'+(terminal?' terminal-'+resultStyle:'')}>
    {terminal&&<div className="terminal-icon"><Icon name={resultStyle==='success'?'check':resultStyle==='warning'?'warning':'headset'} size={26}/></div>}
    <h3 id="stage-title" tabIndex={-1} data-testid="current-node">{current.payload.title}</h3>
    {terminal&&current.payload.outputs.map((o,i)=><p key={i}>{o.content??o.label??o.type}</p>)}
   </div></div></div>
   {cycle&&<div className="cycle-notice" data-testid="cycle-notice" role="status"><Icon name="repeat" size={21}/><div><strong>{c.cycleTitle}</strong><p>{c.cycle}</p></div></div>}
   {terminal?<div className="terminal-summary" data-testid="terminal-result"><div><span className="nl-overline">{c.done}</span><p>{c.noEffect}</p></div><span className="terminal-tag"><Icon name="check" size={16}/>{c.end}</span></div>:<div className="response-area"><h4>{c.choose}</h4>
    {current.payload.edges.map(edge=>{const ok=selectable(edge);return <button key={edge.id} type="button" data-testid={'edge-'+edge.id} data-availability={edge.availability??'unknown'} className={'response-option'+(!ok?' unavailable':'')} disabled={disabled||!ok} onClick={()=>onNext(edge.id)}>
     <span className="response-copy"><strong>{edge.label}</strong>{!ok&&<small>{edge.disabledReason==='cycle_blocked'?c.cycleReason:edge.availability==='pending'?c.pending:c.unavailable}</small>}</span><span className="response-status">{ok?<Icon name="arrow" size={19}/>:<span className="blocked-label">{edge.availability==='pending'?c.pending:c.blocked}</span>}</span>
    </button>;})}
   </div>}
  </div>
 </section>;
}
function App(){
 const {lang}=useLocale(),c=copy(lang),flow=useSupport(lang);
 const {current,graph,scenarios,disabled,busy,recovery,ambiguity,feedback,unverified,restored}=flow;
 const identity=current?.caseId+':'+current?.state.nodeId+':'+current?.revision;
 const previous=useRef(identity);
 useEffect(()=>{if(previous.current!==identity){previous.current=identity;document.getElementById('stage-title')?.focus({preventScroll:false});}},[identity]);
 const recoveryText=recovery==='start_uncertain'?c.unknownStart:recovery==='transition_uncertain'?c.uncertainNext:recovery==='delete_uncertain'?c.uncertainDelete:ambiguity?c.browserUncertain:unverified?c.stateError:null;
 const errorText=feedback?.code==='workspace_required'?c.expired:feedback?.code==='stale_revision'?c.stale:feedback?.code==='transition_rejected'?c.rejected:feedback?.code==='start_capacity_reached'?c.cap:feedback?.code==='storage_unavailable'?c.storageUnavailable:c.failure;
 const resetVisible=!!current||!!recovery||!!ambiguity||unverified;
 return <main data-app="technical-support" className="northline">
  <a className="nl-skip" href="#support-content">{c.skip}</a>
  <header className="nl-header"><div className="nl-header-inner"><a className="nl-brand" href="/support/"><span className="nl-logo"><Icon name="signal" size={27}/></span><div><strong>northline<span>connect</span></strong><small>{c.brandLine}</small></div></a><div className="nl-nav"><a href="/" className="back-link">← {c.back}</a><LanguageSwitch/></div></div></header>
  <div className="nl-shell" id="support-content" tabIndex={-1}>
   <div className="nl-titlebar"><div><p className="nl-overline">{c.tag}</p><h1>{c.title}</h1></div><div className="nl-title-tags"><span className="sim-label"><i/>{c.sim}</span><span className="sdk-label">{c.remote}</span></div></div>
   <div className="nl-layout">
    <aside className="nl-sidebar">
     <div className="incident-panel"><p className="nl-overline">{c.incident}</p><h2>{current?current.scenario.name[lang]:c.scenarios}</h2>{current?<><p>{current.scenario.description[lang]}</p><span className="case-ref">{c.reference} · {current.caseId.slice(0,10).toUpperCase()}</span></>:<p>{c.intro}</p>}</div>
     <Signals current={current} lang={lang}/>
     <div className="technical-tools"><SupportInspector revision={current?.revision} disabled={busy}/>{resetVisible&&<Reset lang={lang} disabled={busy||!scenarios} unknown={recovery==='start_uncertain'||ambiguity?.unknownStart===true} onReset={ack=>void flow.reset(ack)}/>}</div>
    </aside>
    <div className="nl-main">
     {restored&&current&&!recovery&&!ambiguity&&!unverified&&<div className="saved-notice" role="status"><Icon name="check" size={16}/>{c.restored}</div>}
     {(recoveryText||feedback)&&<section className="recovery-panel" data-testid="recovery-panel"><div className="recovery-title"><Icon name="warning"/><div role="alert"><strong>{recoveryText??errorText}</strong>{feedback?.ekCode&&<code>{feedback.ekCode}</code>}{feedback?.checked&&<p>{c.recovered}</p>}</div></div>
      <div className="recovery-buttons"><Button disabled={busy} onClick={flow.read}>{c.refresh}</Button><Button disabled={busy} onClick={flow.renew}>{c.renew}</Button></div></section>}
     {!graph&&current&&!busy&&!recoveryText&&!feedback&&<div className="graph-note"><p>{c.graphUnavailable}</p><Button onClick={flow.read}>{c.refresh}</Button></div>}
     {busy&&<div className="busy-strip" role="status"><span className="busy-dot"/>{scenarios?c.checking:c.loading}</div>}
     {scenarios?(current?<Conversation current={current} graph={graph} lang={lang} disabled={disabled} onNext={id=>void flow.next(id)}/>:<Catalog scenarios={scenarios} lang={lang} disabled={disabled} onStart={id=>void flow.start(id)}/>):
       <div className="nl-loading"><Notice error={!!feedback}>{feedback?c.stateError:c.loading}</Notice>{feedback&&<Button disabled={busy} onClick={flow.renew}>{c.retry}</Button>}</div>}
    </div>
   </div>
   <div className="simulation-note"><Icon name="warning" size={19}/><p>{c.simulation}</p></div>
   <footer className="nl-footer"><span>{c.footer}</span><span>Northline Connect · {c.sim}</span></footer>
  </div>
 </main>;
}
const root=document.getElementById('root');if(!root)throw new Error('Missing application root');
createRoot(root).render(<LocaleProvider><App/></LocaleProvider>);
