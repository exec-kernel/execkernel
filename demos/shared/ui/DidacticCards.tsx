import type {ReactNode} from 'react';
import {useLocale} from './locale';
import './didactic-cards.css';

type History={readonly nodes:readonly number[];readonly edges:readonly number[]};
type Props={
 prefix:string;
 interactionTitle:string;graphTitle:string;activityTitle:string;didacticTitle:string;
 instructions:ReactNode;interaction:ReactNode;didactic:ReactNode;
 history?:History;pathTestId?:string;pathExtra?:ReactNode;
 graph:ReactNode;activity:ReactNode;tools?:ReactNode;mobileJumps:ReactNode;
};
function InfoIcon({book=false}:{book?:boolean}){
 return <span className="ek-didactic-card-icon"><svg viewBox="0 0 24 24" width="21" height="21" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
  {book?<><path d="M12 5C9 3 6 3 3 4v15c3-1 6-1 9 1 3-2 6-2 9-1V4c-3-1-6-1-9 1Z"/><path d="M12 5v15"/></>:<><circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><path d="M12 8h.01"/></>}
 </svg></span>;
}
/** Opt-in version of the approved B02 layout. This is presentation only:
 * callers supply already verified state/history and their own real controls.
 * It never infers paths from available edges, previews or activity. */
export function DidacticCards(p:Props){
 const {lang}=useLocale(),es=lang==='es',pathTitle=es?'Recorrido':'Path';
 const history=p.history;
 return <div className="ek-demo-split ek-didactic-cards">
  <section className="ek-demo-card ek-didactic-try" aria-labelledby="demo-try-title" data-testid={p.prefix+'-card-try'}>
   <div className="ek-didactic-card-title"><InfoIcon/><h2 id="demo-try-title">{es?'Qué puedes probar':'What you can try'}</h2></div>
   {p.instructions}
  </section>
  <section className="ek-demo-card ek-demo-interaction ek-didactic-execution" aria-labelledby="demo-interaction-title" data-testid={p.prefix+'-card-execution'}>
   <div className="ek-demo-card-heading"><h2 id="demo-interaction-title" tabIndex={-1}>{p.interactionTitle}</h2></div>
   <div className="ek-demo-card-body">{p.interaction}</div>
  </section>
  <section className="ek-demo-card ek-didactic-path" aria-labelledby="demo-path-title" data-testid={p.prefix+'-card-path'}>
   <h2 id="demo-path-title">{pathTitle}</h2>
   {history?<div className="ek-didactic-path-flow" data-testid={p.pathTestId??p.prefix+'-path'} aria-label={pathTitle}>
    {history.nodes.map((node,i)=><span className="ek-didactic-path-part" key={i}>{i>0?<span className="ek-didactic-path-edge">─ #{history.edges[i-1]} →</span>:null}<span className="ek-didactic-path-node">#{node}</span></span>)}
   </div>:<p className="ek-didactic-card-note" data-testid={p.prefix+'-path-unavailable'}>{es?'El recorrido aparece cuando se ha verificado la ejecución.':'The path appears once the execution has been verified.'}</p>}
   {history?p.pathExtra:null}
  </section>
  <div className="ek-didactic-mobile-jumps">{p.mobileJumps}</div>
  <div className="ek-demo-visual">
   <section className="ek-demo-card ek-demo-graph" aria-labelledby="demo-graph-title">
    <div className="ek-demo-card-heading"><h2 id="demo-graph-title" tabIndex={-1}>{p.graphTitle}</h2>{p.tools}</div>
    <div className="ek-demo-card-body">{p.graph}</div>
   </section>
   <section className="ek-demo-card ek-demo-activity" aria-labelledby="demo-activity-title">
    <div className="ek-demo-card-heading"><h2 id="demo-activity-title" tabIndex={-1}>{p.activityTitle}</h2></div>
    <div className="ek-demo-card-body">{p.activity}</div>
   </section>
  </div>
  <section className="ek-demo-card ek-didactic-info" aria-labelledby="demo-didactic-title" data-testid={p.prefix+'-card-didactic'}>
   <div className="ek-didactic-card-title"><InfoIcon book/><h2 id="demo-didactic-title">{p.didacticTitle}</h2></div>
   {p.didactic}
  </section>
 </div>;
}
