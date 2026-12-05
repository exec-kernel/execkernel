import type {Ref} from 'react';
import {Button} from '../shared/ui/primitives';
import {useLocale} from '../shared/ui/locale';
import type {Run,Output} from './api';
import {DESTINATION} from './api';
import {copy} from './copy';

function OutputResult({o,busy}:{o:Output;busy:boolean}){
 const {lang}=useLocale(),c=copy[lang];
 // No effect, timer, HTML interpolation, or automatic navigation. Only an
 // explicit click can consume a validated output, with the fixed destination.
 const target=o.url===DESTINATION?DESTINATION:null;
 const actionLabel=o.label??c.fallback;
 return <section className="to-result" aria-labelledby="to-result-title" data-testid="to-result" data-output-type={o.type}>
  <div className="to-result-heading"><h3 id="to-result-title">{c.result}</h3><code className="to-type">{o.type}</code></div>
  <div className="to-output-body" data-testid="to-consumption">
   <p className="to-result-description">{c[o.type]}</p>
   {o.content!==null?<div className="to-output-content" data-testid="to-content">{o.content}</div>:null}
   {o.type==='redirect'&&target?<Button disabled={busy} className="to-redirect" onClick={()=>{if(!busy)window.location.assign(target);}}>{actionLabel}<span aria-hidden="true"> →</span></Button>:null}
   {(o.type==='url'||o.type==='mixed')&&target?
    busy?<span className="to-output-link" aria-disabled="true">{actionLabel}</span>:
    <a className="to-output-link" href={target} target="_blank" rel="noopener noreferrer">{actionLabel} <span aria-hidden="true">↗</span><span className="to-sr-only"> ({c.newTab})</span></a>:null}
   {target?<div className="to-open-info"><code>{target}</code><span>{o.open_behavior==='same_tab'?c.sameTab:c.newTab}</span></div>:null}
   {o.type==='url'?<p className="to-note" data-testid="to-fallback">{c.fallbackNote}</p>:null}
   {o.lang===null?<p className="to-note">{c.neutral}</p>:null}
  </div>
  <div className="to-payload" aria-label={c.payload}>
   <h4>{c.payload}</h4>
   <pre tabIndex={0} data-testid="to-output-payload"><code>{JSON.stringify(o,null,2)}</code></pre>
  </div>
 </section>;
}
export function Presentation({r,rootNodeId,busy,choose,heading}:{r:Run;rootNodeId:number;busy:boolean;choose:(edge:number)=>void;heading:Ref<HTMLHeadingElement>}){
 const {lang}=useLocale(),c=copy[lang],m=r.metadata;
 const kind=r.state.isTerminal?c.terminal:r.state.nodeId===rootNodeId?c.root:c.node;
 return <div data-testid="to-current" className="to-state" aria-busy={busy} lang={r.lang}>
  <div className="to-node-reference"><span>{c.current} <strong>#{r.state.nodeId}</strong> · {kind}</span><span className="to-locale">{r.lang.toUpperCase()}</span></div>
  <div className="to-node" data-testid="to-metadata"><p className="to-meta-label">{c.metadata}</p><h3 ref={heading} tabIndex={-1}>{m.title}</h3></div>
  {r.state.isTerminal?<><p className="to-complete">{c.terminalReached}</p>{r.outputs[0]?<><OutputResult o={r.outputs[0]} busy={busy}/></>:null}</>:
   <div className="to-actions">
    <h3>{c.available}</h3>
    <ul>{r.edges.map(e=><li key={e.id}>
     <Button className="to-action" data-edge-id={e.id} disabled={busy} onClick={()=>choose(e.id)}>
      <span className="to-action-copy"><strong>{e.label.text}</strong><span>{e.label.description}</span></span>
      <span className="to-edge-id">#{e.id}</span><span aria-hidden="true">→</span>
     </Button>
    </li>)}</ul><p className="to-note">{c.noOutput}</p>
   </div>}
 </div>;
}
