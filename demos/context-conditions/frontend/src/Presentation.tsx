import type {Ref} from 'react';
import {Button} from '../shared/ui/primitives';
import {useLocale} from '../shared/ui/locale';
import {type Context,type Definition,type Run,type Preview,type Condition,type Trace,sameContext} from './api';
import {copy} from './copy';

type Copy=(typeof copy)[keyof typeof copy];
function Values({v,testId}:{v:Context;testId:string}){
 return <dl className="cc-values" data-testid={testId}><div><dt>score</dt><dd><code>{v.score}</code></dd></div><div><dt>bonus</dt><dd><code>{String(v.bonus)}</code></dd></div></dl>;
}
function ContextPanel({r,candidate,busy,onCandidate}:{r:Run;candidate:Context;busy:boolean;onCandidate:(v:Context)=>void}){
 const {lang}=useLocale(),c=copy[lang];
 return <div className="cc-context-grid" data-terminal={r.state.isTerminal?'true':'false'}>
  <section className="cc-context cc-confirmed" aria-labelledby="cc-confirmed-title">
   <h3 id="cc-confirmed-title">{c.confirmed}</h3><p className="cc-small">{c.persisted}</p>
   <Values v={r.state.context} testId="cc-confirmed-context"/>
   {r.state.isTerminal?<p className="cc-note">{c.committed}</p>:null}
  </section>
  {!r.state.isTerminal?<section className="cc-context cc-candidate" aria-labelledby="cc-candidate-title">
   <h3 id="cc-candidate-title">{c.candidate}</h3><p className="cc-small">{c.notSaved}</p>
   <div className="cc-slider-line"><label htmlFor="cc-score">{c.score}</label><output htmlFor="cc-score" data-testid="cc-score-value">{candidate.score}</output></div>
   <input id="cc-score" type="range" min={0} max={30} step={1} value={candidate.score} disabled={busy} onChange={e=>onCandidate({...candidate,score:e.currentTarget.valueAsNumber})}/>
   <div className="cc-slider-ticks" aria-hidden="true"><span>0</span><span>10</span><span>20</span><span>30</span></div>
   <div className="cc-candidate-footer"><label className="cc-bonus"><span>{c.bonus}</span><input type="checkbox" role="switch" aria-label="bonus" checked={candidate.bonus} disabled={busy} onChange={e=>onCandidate({...candidate,bonus:e.currentTarget.checked})}/><code aria-hidden="true">{String(candidate.bonus)}</code></label>
   <Button className="cc-discard" disabled={busy||sameContext(r.state.context,candidate)} onClick={()=>onCandidate({...r.state.context})}>{c.discard}</Button></div>
  </section>:null}
 </div>;
}
function ConditionRow({condition,trace,candidate,observed,c}:{condition:Condition;trace?:Trace;candidate:Context;observed:boolean;c:Copy}){
 const p=condition.params,status=trace?.result??(observed?'not-evaluated':'unknown');
 const value=trace?.result==='fail'?trace.context.actual:candidate[p.key];
 return <li className={'cc-condition cc-condition-'+status} data-testid="cc-condition" data-condition-status={status}>
  <span className="cc-condition-icon" aria-hidden="true">{status==='pass'?'✓':status==='fail'?'×':'—'}</span>
  <div className="cc-condition-main"><code>{p.key} {p.operator} {String(p.value)}</code>
   {trace?<small>{c.evaluated}: <code>{String(value)}</code></small>:<small>{observed?c.shortCircuit:c.notObserved}</small>}
   {trace?.result==='fail'?<small className="cc-diagnostic" data-testid="cc-blocked-reason"><code>{trace.ek_code}</code></small>:null}
  </div>
  <strong className="cc-condition-status">{status==='pass'?c.passed:status==='fail'?c.failed:status==='not-evaluated'?c.notEvaluated:c.unknown}</strong>
 </li>;
}
function RouteCards({d,r,candidate,p,busy,choose}:{d:Definition;r:Run;candidate:Context;p?:Preview;busy:boolean;choose:(edge:number)=>void}){
 const {lang}=useLocale(),c=copy[lang];
 return <section className="cc-routes" aria-labelledby="cc-routes-title">
  <div className="cc-routes-heading"><h3 id="cc-routes-title">{c.routes}</h3><span>{c.rule}: <code>context_value</code></span></div>
  {r.edges.map(e=>{
   const observation=p?.observations.find(o=>o.edgeId===e.id);
   const conditions=d.conditions.filter(v=>v.edgeId===e.id);
   const availability=observation?.availability??'unknown';
   return <article className="cc-route-card" key={e.id} data-testid={'cc-route-'+e.id} data-availability={availability}>
    <div className="cc-route-header"><div className="cc-route-heading-copy"><h4>{e.label.text} <code>#{e.id}</code></h4>
    <div className="cc-route-statuses">
     <span>{c.confirmedAvailability}: <strong className={'cc-status-'+e.availability}>{c[e.availability]}</strong></span>
     <span>{c.candidateAvailability}: <strong className={'cc-status-'+availability} data-testid="cc-candidate-status">{c[availability]}</strong></span>
    </div></div><Button className="cc-choose" data-edge-id={e.id} aria-label={c.choose+' · '+e.label.text} disabled={busy||!observation?.allowed} onClick={()=>choose(e.id)}>{c.choose}<span aria-hidden="true"> →</span></Button></div>
    {conditions.length?<ul className="cc-conditions">{conditions.map((v,i)=><ConditionRow key={i} condition={v} trace={observation?.conditions[i]} candidate={candidate} observed={!!observation} c={c}/>)}</ul>:<p className="cc-note">{c.noConditions}</p>}
   </article>;
  })}
 </section>;
}
export function Presentation({d,r,candidate,p,busy,previewError,onCandidate,retryPreview,readCurrent,choose,heading}:{d:Definition;r:Run;candidate:Context;p?:Preview;busy:boolean;previewError:boolean;onCandidate:(v:Context)=>void;retryPreview:()=>void;readCurrent:()=>void;choose:(edge:number)=>void;heading:Ref<HTMLHeadingElement>}){
 const {lang}=useLocale(),c=copy[lang];
 return <div className="cc-state" lang={r.lang} data-testid="cc-current">
  <div className="cc-node-heading"><div className="cc-node-reference"><span>{c.current} <strong>#{r.state.nodeId}</strong> · {r.state.isTerminal?c.terminal:c.root}</span><span className="cc-locale">{r.lang.toUpperCase()}</span></div>
  <h3 ref={heading} tabIndex={-1} className="cc-node-title" data-testid="cc-node-title">{r.metadata.title}</h3></div>
  <ContextPanel r={r} candidate={candidate} busy={busy} onCandidate={onCandidate}/>
  {r.state.isTerminal?<div className="cc-complete" data-testid="cc-terminal"><strong>{c.completed}</strong><p>{c.noOutput}</p></div>:<>
   <div className="cc-preview-feedback" data-testid="cc-preview-feedback" data-preview-state={p?'ready':previewError?'error':'pending'} role={previewError?'alert':'status'}>
    <strong>{p?c.previewReady:previewError?c.previewError:c.previewPending}</strong>
    <span>{sameContext(r.state.context,candidate)?c.same:c.different}</span>
    {previewError?<div className="cc-retry-row"><Button disabled={busy} onClick={retryPreview}>{c.previewRetry}</Button><Button disabled={busy} onClick={readCurrent}>{c.recover}</Button></div>:null}
   </div>
   <RouteCards d={d} r={r} candidate={candidate} p={p} busy={busy} choose={choose}/>
  </>}
 </div>;
}
