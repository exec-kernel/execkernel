import type {Ref} from 'react';
import {Button} from '../shared/ui/primitives';
import {useLocale} from '../shared/ui/locale';
import type {Run} from './api';
import {copy} from './copy';

/** Explicit application mapping. Never render arbitrary SVG, HTML, URLs or CSS from extras. */
export function iconKey(value:string):'compass'|'book-open'|'check-circle'|'skip-forward'|'neutral'{
 switch(value){case 'compass':case 'book-open':case 'check-circle':case 'skip-forward':return value;default:return 'neutral';}
}
export function toneKey(value:string):'blue'|'green'|'neutral'{
 return value==='blue'||value==='green'?value:'neutral';
}
function ExtraIcon({value}:{value:string}){
 const key=iconKey(value);
 return <svg aria-hidden="true" data-icon={key} width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
  {key==='compass'?<><circle cx="12" cy="12" r="9"/><path d="m15.5 8.5-2.1 4.9-4.9 2.1 2.1-4.9Z"/></>:
   key==='book-open'?<><path d="M12 6C9 3 5 3 3 4v15c3-1 6-1 9 1 3-2 6-2 9-1V4c-2-1-6-1-9 2Z"/><path d="M12 6v14"/></>:
   key==='check-circle'?<><circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/></>:
   key==='skip-forward'?<><path d="m5 5 11 7-11 7Z"/><path d="M19 5v14"/></>:<circle cx="12" cy="12" r="7"/>}
 </svg>;
}
function Fields({values}:{values:readonly (readonly [string,string])[]}){
 return <dl className="lm-fields">{values.map(([name,value])=><div key={name}><dt><code>{name}</code></dt><dd>{value}</dd></div>)}</dl>;
}
export function Provenance({r,open,onOpen}:{r:Run;open:boolean;onOpen:(v:boolean)=>void}){
 const {lang}=useLocale(),c=copy[lang];
 const m=r.metadata;
 return <details className="lm-provenance" data-testid="lm-provenance" open={open} onToggle={e=>onOpen(e.currentTarget.open)}>
  <summary>{c.fields}</summary>
  <p className="lm-note">{c.fieldSource} · {r.lang.toUpperCase()}</p>
  <section aria-label={c.metadata+' #'+r.state.nodeId} data-testid="lm-node-fields">
   <h4>{c.metadata} #{r.state.nodeId}</h4>
   <Fields values={ [['title',m.title],['subtitle',m.subtitle],['description',m.description],['extras.icon',m.extras.icon],['extras.tone',m.extras.tone]] }/>
  </section>
  {r.edges.map(e=><section key={e.id} aria-label={c.label+' #'+e.id} data-testid={'lm-label-fields-'+e.id}>
   <h4>{c.label} #{e.id}</h4>
   <Fields values={ [['text',e.label.text],['description',e.label.description],['extras.icon',e.label.extras.icon]] }/>
  </section>)}
  <p className="lm-note">{c.extrasNote}</p>
 </details>;
}
export function Presentation({r,rootNodeId,busy,choose,heading}:{r:Run;rootNodeId:number;busy:boolean;choose:(edge:number)=>void;heading:Ref<HTMLHeadingElement>}){
 const {lang}=useLocale(),c=copy[lang],m=r.metadata;
 const kind=r.state.isTerminal?c.terminal:r.state.nodeId===rootNodeId?c.root:c.node;
 return <div data-testid="lm-current" className="lm-state" aria-busy={busy} lang={r.lang}>
  <div className="lm-node-reference"><span>{c.current} <strong>#{r.state.nodeId}</strong> · {kind}</span><span className="lm-locale">{r.lang.toUpperCase()}</span></div>
  <div className={'lm-node lm-tone-'+toneKey(m.extras.tone)} data-testid="lm-metadata" data-tone={toneKey(m.extras.tone)}>
   <div className="lm-node-top"><span className="lm-icon"><ExtraIcon value={m.extras.icon}/></span><div>
    <h3 ref={heading} tabIndex={-1}>{m.title}</h3><p data-testid="lm-subtitle" className="lm-subtitle">{m.subtitle}</p>
   </div></div><p data-testid="lm-description" className="lm-description">{m.description}</p>
  </div>
  {r.state.isTerminal?<p className="lm-complete" data-testid="lm-terminal">{c.terminalReached}</p>:<div className="lm-actions">
    <h3>{c.available}</h3>
    <ul>{r.edges.map(e=><li key={e.id}>
     <Button className="lm-action" data-edge-id={e.id} disabled={busy} onClick={()=>choose(e.id)}>
      <span className="lm-action-icon"><ExtraIcon value={e.label.extras.icon}/></span>
      <span className="lm-action-copy"><strong>{e.label.text}</strong><span>{e.label.description}</span></span>
      <span className="lm-edge-id">#{e.id}</span><span aria-hidden="true">→</span>
     </Button>
    </li>)}</ul>
  </div>}
 </div>;
}

export function PathPanel({r}:{r?:Run}){
 const {lang}=useLocale(),c=copy[lang];
 if(!r)return <p className="lm-loading" data-testid="lm-path-unavailable">{c.pathUnavailable}</p>;
 return <div className="lm-route"><div className="lm-route-flow" data-testid="lm-route" aria-label={c.route}>{r.state.history.nodes.map((node,i)=><span className="lm-route-part" key={i}>{i>0?<span className="lm-route-edge">─ #{r.state.history.edges[i-1]} →</span>:null}<span className="lm-route-node">#{node}</span></span>)}</div></div>;
}
