import type {Ref} from 'react';
import {Button} from '../shared/ui/primitives';
import {useLocale} from '../shared/ui/locale';
import {type Context,type Definition,type Run,type Preview,type Trial,type Condition,type Trace,sameContext,canChoose} from './api';
import {copy} from './copy';

type Copy=(typeof copy)[keyof typeof copy];
export function Boxes({quantity,size,c}:{quantity:number;size:number;c:Copy}){
 // Only an illustration of the grouping, never an evaluator or a source of
 // availability, trial results, or permission to navigate.
 const counts=Array.from({length:24/size},(_,i)=>Math.max(0,Math.min(size,quantity-i*size)));
 return <section className="cr-box-illustration" aria-labelledby="cr-box-title">
  <div className="cr-box-heading"><h3 id="cr-box-title">{c.boxes}</h3><span><code>box_size</code> = {size}</span></div>
  <div className="cr-boxes" aria-hidden="true">{counts.map((n,i)=><div className="cr-box-group" key={i}>
   <div className="cr-box" data-full={n===size?'true':'false'}>{Array.from({length:size},(_,j)=><i key={j} className={j<n?'cr-unit-filled':''}/>)}</div>
   <span>{n}/{size}</span>
  </div>)}</div>
  <div className="cr-box-summary" data-testid="cr-box-summary"><span>{c.full}: <strong>{Math.floor(quantity/size)}</strong></span><span>{c.remainder}: <strong>{quantity%size}</strong></span></div>
  <p className="cr-note">{c.boxesNote}</p>
 </section>;
}
function ContextPanel({r,candidate,busy,onCandidate}:{r:Run;candidate:Context;busy:boolean;onCandidate:(v:Context)=>void}){
 const {lang}=useLocale(),c=copy[lang];
 return <div className="cr-context-grid" data-terminal={r.state.isTerminal?'true':'false'}>
  <section className="cr-context cr-confirmed" aria-labelledby="cr-confirmed-title">
   <h3 id="cr-confirmed-title">{c.confirmed}</h3><p className="cr-small">{c.persisted}</p>
   <dl className="cr-values" data-testid="cr-confirmed-context"><div><dt>quantity</dt><dd><code>{r.state.context.quantity}</code></dd></div></dl>
   {r.state.isTerminal?<p className="cr-note">{c.committed}</p>:<Button className="cr-discard" disabled={busy||sameContext(r.state.context,candidate)} onClick={()=>onCandidate({...r.state.context})}>{c.discard}</Button>}
  </section>
  {!r.state.isTerminal?<section className="cr-context cr-candidate" aria-labelledby="cr-candidate-title">
   <h3 id="cr-candidate-title">{c.candidate}</h3><p className="cr-small">{c.notSaved}</p>
   <div className="cr-slider-line"><label htmlFor="cr-quantity">quantity</label><output htmlFor="cr-quantity" data-testid="cr-quantity-value">{candidate.quantity}</output></div>
   <input id="cr-quantity" type="range" min={1} max={24} step={1} value={candidate.quantity} disabled={busy} onChange={e=>onCandidate({quantity:e.currentTarget.valueAsNumber})}/>
   <div className="cr-slider-ticks" aria-hidden="true"><span>1</span><span>6</span><span>12</span><span>18</span><span>24</span></div>
  </section>:null}
 </div>;
}
function ConditionRow({condition,trace,candidate,observed,c}:{condition:Condition;trace?:Trace;candidate:Context;observed:boolean;c:Copy}){
 const status=trace?.result??(observed?'not-evaluated':'unknown');
 const desc=condition.rule==='context_value'?'quantity >= '+condition.params.value:condition.params.handler+'(box_size='+condition.params.args.box_size+')';
 const detail=trace?.rule==='context_value'?c.evaluated+': '+(trace.result==='fail'?trace.context.actual:candidate.quantity):
 trace?.result==='pending'?'custom_rule · '+c.deferred:observed?c.shortCircuit:c.notObserved;
 return <li className={'cr-condition cr-condition-'+status} data-testid="cr-condition" data-condition-status={status}>
  <span className="cr-condition-icon" aria-hidden="true">{status==='pass'?'✓':status==='fail'?'×':status==='pending'?'…':'—'}</span>
  <div className="cr-condition-main"><code>{desc}</code><small>{detail}</small>
   {trace?.result==='fail'?<small className="cr-diagnostic" data-testid="cr-blocked-reason"><code>{trace.ek_code}</code></small>:null}
  </div>
  <strong className="cr-condition-status">{status==='pass'?c.passed:status==='fail'?c.failed:status==='pending'?c.pending:status==='not-evaluated'?c.notEvaluated:c.unknown}</strong>
 </li>;
}
function TrialPanel({p,t,trialPending,trialError,busy,runTrial,c}:{p?:Preview;t?:Trial;trialPending:boolean;trialError:string|null;busy:boolean;runTrial:()=>void;c:Copy}){
 const state=trialPending?'running':t?t.outcome:trialError!==null?'error':'idle';
 return <section className="cr-trial" aria-labelledby="cr-trial-title" data-testid="cr-trial" data-trial-state={state}>
  <div className="cr-trial-header"><h4 id="cr-trial-title">{c.trialTitle}</h4><Button className="cr-test-button" disabled={busy||trialPending||!p} onClick={runTrial}>{c.trialButton}</Button></div>
  <div className="cr-trial-feedback" role={state==='error'?'alert':'status'} data-testid="cr-trial-feedback">
   {state==='running'?<p>{c.trialRunning}</p>:state==='error'?<p>{c.trialError} {trialError?<code>{trialError}</code>:null}</p>:t?.outcome==='accepted'?<>
    <strong className="cr-status-available">{c.trialAccepted}</strong>
    <p>{c.trialAcceptNote}</p><code data-testid="cr-trial-observed">#92 · quantity={t.observed.context.quantity}</code>
   </>:t?.outcome==='rejected'?<>
    <strong className="cr-status-blocked">{c.trialRejected}</strong>
    <p>{t.rejection.rule==='custom_rule'?c.trialRejectCustom:c.trialRejectBuiltin}</p>
    <code data-testid="cr-trial-rejection">{t.rejection.reason} · {t.rejection.blockedEkCode} · {t.rejection.ekCode}</code>
   </>:<p>{c.trialIdle}</p>}
   {t&&p?.observations.find(o=>o.edgeId===103)?.availability==='pending'?<p>{c.trialKeepPending}</p>:null}
  </div>
  <p className="cr-note">{c.trialNote}</p>
 </section>;
}
function RouteCards({d,r,candidate,p,t,busy,trialPending,trialError,runTrial,choose}:{d:Definition;r:Run;candidate:Context;p?:Preview;t?:Trial;busy:boolean;trialPending:boolean;trialError:string|null;runTrial:()=>void;choose:(edge:number)=>void}){
 const {lang}=useLocale(),c=copy[lang];
 return <section className="cr-routes" aria-labelledby="cr-routes-title">
  <h3 id="cr-routes-title">{c.routes}</h3>
  {r.edges.map(e=>{
   const observation=p?.observations.find(o=>o.edgeId===e.id);
   const conditions=d.conditions.filter(v=>v.edgeId===e.id),availability=observation?.availability??'unknown';
   return <article className="cr-route-card" key={e.id} data-testid={'cr-route-'+e.id} data-availability={availability}>
    <div className="cr-route-header"><div className="cr-route-heading-copy"><h4>{e.label.text} <code>#{e.id}</code>{e.id===102?<span className="cr-rule-tag">Built-in</span>:e.id===103?<span className="cr-rule-tag">Custom</span>:null}</h4>
    <div className="cr-route-statuses">
     <span>{c.confirmedAvailability}: <strong className={'cr-status-'+e.availability}>{c[e.availability]}</strong></span>
     <span>{c.candidateAvailability}: <strong className={'cr-status-'+availability} data-testid="cr-candidate-status">{c[availability]}</strong></span>
    </div></div><Button className="cr-choose" data-edge-id={e.id} aria-label={c.choose+' · '+e.label.text} disabled={busy||trialPending||!canChoose(p,t,r,e.id,candidate,lang)} onClick={()=>choose(e.id)}>{c.choose}<span aria-hidden="true"> →</span></Button></div>
    {conditions.length?<ul className="cr-conditions">{conditions.map((v,i)=><ConditionRow key={i} condition={v} trace={observation?.conditions[i]} candidate={candidate} observed={!!observation} c={c}/>)}</ul>:<p className="cr-note">{c.noConditions}</p>}
    {e.id===103?<TrialPanel p={p} t={t} busy={busy} trialPending={trialPending} trialError={trialError} runTrial={runTrial} c={c}/>:null}
   </article>;
  })}
 </section>;
}
export function Presentation({d,r,candidate,inlineBoxes,p,t,busy,previewError,trialPending,trialError,onCandidate,retryPreview,readCurrent,runTrial,choose,heading}:{d:Definition;r:Run;candidate:Context;inlineBoxes:boolean;p?:Preview;t?:Trial;busy:boolean;previewError:boolean;trialPending:boolean;trialError:string|null;onCandidate:(v:Context)=>void;retryPreview:()=>void;readCurrent:()=>void;runTrial:()=>void;choose:(edge:number)=>void;heading:Ref<HTMLHeadingElement>}){
 const {lang}=useLocale(),c=copy[lang];
 return <div className="cr-state" lang={r.lang} data-testid="cr-current">
  <div className="cr-node-heading"><div className="cr-node-reference"><span>{c.current} <strong>#{r.state.nodeId}</strong> · {r.state.isTerminal?c.terminal:c.root}</span><span className="cr-locale">{r.lang.toUpperCase()}</span></div>
  <h3 ref={heading} tabIndex={-1} className="cr-node-title" data-testid="cr-node-title">{r.metadata.title}</h3></div>
  <ContextPanel r={r} candidate={candidate} busy={busy} onCandidate={onCandidate}/>
  {inlineBoxes?<Boxes quantity={r.state.isTerminal?r.state.context.quantity:candidate.quantity} size={d.extension.args.box_size} c={c}/>:null}
  {r.state.isTerminal?<div className="cr-complete" data-testid="cr-terminal"><strong>{c.completed}</strong><p>{c.noOutput}</p></div>:<>
   <div className="cr-preview-feedback" data-testid="cr-preview-feedback" data-preview-state={p?'ready':previewError?'error':'pending'} role={previewError?'alert':'status'}>
    <strong>{p?c.previewReady:previewError?c.previewError:c.previewPending}</strong>
    <span>{sameContext(r.state.context,candidate)?c.same:c.different}</span>
    {previewError?<div className="cr-retry-row"><Button disabled={busy} onClick={retryPreview}>{c.previewRetry}</Button><Button disabled={busy} onClick={readCurrent}>{c.recover}</Button></div>:null}
   </div>
   <RouteCards d={d} r={r} candidate={candidate} p={p} t={t} busy={busy} trialPending={trialPending} trialError={trialError} runTrial={runTrial} choose={choose}/>
  </>}
 </div>;
}
