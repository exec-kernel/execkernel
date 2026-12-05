import {lazy,Suspense,useEffect,useMemo,useRef,useState,useSyncExternalStore} from 'react';
import {useLocale,type Locale} from '../shared/ui/locale';
import {Button,Notice} from '../shared/ui/primitives';
import {DemoShell,DemoHero,DemoToolbar} from '../shared/ui/ShowcaseShell';
import * as api from './api';
import type {Definition,Workspace,Run} from './api';
import {presentation,liveGraph,edgeObservation} from './graphPresentation';
import {loadJournal,saveJournal,clearJournal,makeIntent,outcome,type Journal} from './recovery';
import {Presentation,PathPanel,Provenance} from './Presentation';
import {copy} from './copy';
import {ActivityPanel,Concepts,DefinitionTools,Instructions,TerminalExplanation} from './DidacticPanels';
import {teaching} from './didactic';

const LiveCanvas=lazy(()=>import('../shared/inspector/GraphView').then(m=>({default:function Canvas({model,style}:{model:ReturnType<typeof liveGraph>;style:ReturnType<typeof presentation>}){
 return <><m.GraphCanvas model={model} presentation={style}/><m.DidacticGraphLegend/></>;
}})));
type Entry={d:Definition;w:Workspace;r:Run};
type Recovery={d:Definition;pending:Journal};
type Message='readExpected'|'readUnchanged'|'adopted'|null;
type Fault='uncertain'|'diverged'|'read'|'journal'|'localeDiverged'|null;
type LocaleChange={from:Locale;to:Locale};
// Only a layout breakpoint remounts the canvas; state and language do not.
const narrowQuery='(max-width: 540px)';
function watchNarrow(change:()=>void){const media=window.matchMedia(narrowQuery);media.addEventListener('change',change);return ()=>media.removeEventListener('change',change);}
function narrowSnapshot(){return window.matchMedia(narrowQuery).matches;}

function InfoIcon({book=false}:{book?:boolean}){
 return <span className="lm-info-icon"><svg viewBox="0 0 24 24" width="21" height="21" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
  {book?<><path d="M12 5C9 3 6 3 3 4v15c3-1 6-1 9 1 3-2 6-2 9-1V4c-3-1-6-1-9 1Z"/><path d="M12 5v15"/></>:<><circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><path d="M12 8h.01"/></>}
 </svg></span>;
}

export function App(){
 const {lang}=useLocale(),c=copy[lang];
 const narrow=useSyncExternalStore(watchNarrow,narrowSnapshot);
 const [data,setData]=useState<Entry|null>(null);
 const [recovery,setRecovery]=useState<Recovery|null>(null);
 const [busy,setBusy]=useState(true);
 const [fault,setFault]=useState<Fault>(null);
 const [initialFailure,setInitialFailure]=useState(false);
 const [message,setMessage]=useState<Message>(null);
 const [localeChange,setLocaleChange]=useState<LocaleChange|null>(null);
 const [fields,setFields]=useState(false);
 const latestLang=useRef(lang);latestLang.current=lang;
 const operating=useRef(false);
 const focusNext=useRef(false),nodeHeading=useRef<HTMLHeadingElement>(null);

 async function enter(){
  if(operating.current)return;
  operating.current=true;setBusy(true);setFault(null);setInitialFailure(false);setMessage(null);setLocaleChange(null);
  try{
   let pending:Journal|null;
   try{pending=loadJournal();}catch{setFault('journal');return;}
   if(pending){
    const d=await api.definition();
    if(d.checksum!==pending.checksum){setFault('journal');return;}
    setRecovery({d,pending});setFault('uncertain');return;
   }
   const [d,w]=await Promise.all([api.definition(),api.workspace()]);
   const r=await api.start(d,w,latestLang.current);
   setData({d,w,r});
  }catch{setInitialFailure(true);}
  finally{operating.current=false;setBusy(false);}
 }
 useEffect(()=>{void enter();},[]);
 async function refresh(adopt=false){
  if(!data||operating.current||recovery)return;
  operating.current=true;setBusy(true);setMessage(null);setLocaleChange(null);
  try{
   const next=await api.read(data.d,data.w,latestLang.current);
   const observation=api.compareExecution(data.r,next);
   if(observation==='inconsistent')throw new Error('Inconsistent execution observation');
   if(observation==='changed'&&!adopt){setFault('localeDiverged');return;}
   setData({...data,r:next});setFault(null);
   if(adopt){setMessage('adopted');focusNext.current=true;}
   else if(data.r.lang!==next.lang&&next.lang===latestLang.current)setLocaleChange({from:data.r.lang,to:next.lang});
  }catch{setFault('read');}
  finally{operating.current=false;setBusy(false);}
 }
 useEffect(()=>{if(data&&data.r.lang!==lang&&!busy&&!fault&&!recovery)void refresh();},[data,lang,busy,fault,recovery]);

 async function mutate(kind:'choose'|'reset',edgeId?:number){
  if(!data||operating.current||fault||recovery||data.r.lang!==latestLang.current)return;
  operating.current=true;setBusy(true);setMessage(null);setLocaleChange(null);
  const {d,w}=data;
  try{
   const pending={w,checksum:d.checksum,intent:makeIntent(data.r,kind,edgeId)};
   try{saveJournal(pending);}catch{setFault('journal');return;}
   setRecovery({d,pending});
   const l=latestLang.current;
   const r=kind==='choose'?await api.choose(d,w,data.r,edgeId!,l):await api.reset(d,w,data.r,l);
   if(outcome(pending.intent,r,d)!=='expected')throw new Error('Unexpected mutation result');
   clearJournal();setRecovery(null);setData({d,w,r});focusNext.current=true;
  }catch{setFault('uncertain');}
  finally{operating.current=false;setBusy(false);}
 }
 async function reconcile(adopt=false){
  if(!recovery||operating.current)return;
  operating.current=true;setBusy(true);setMessage(null);setLocaleChange(null);
  try{
   const {d,pending}=recovery,w=pending.w;
   const r=await api.read(d,w,latestLang.current);
   const observed=outcome(pending.intent,r,d);
   if(observed==='diverged'&&!adopt){setFault('diverged');return;}
   clearJournal();setRecovery(null);setData({d,w,r});setFault(null);
   setMessage(observed==='expected'?'readExpected':observed==='unchanged'?'readUnchanged':'adopted');
   focusNext.current=true;
  }catch{setFault('uncertain');}
  finally{operating.current=false;setBusy(false);}
 }
 async function openCurrent(){
  if(operating.current)return;
  try{clearJournal();}catch{setFault('journal');return;}
  setData(null);setRecovery(null);void enter();
 }
 useEffect(()=>{
  if(!busy&&!fault&&data?.r.lang===lang&&focusNext.current){focusNext.current=false;nodeHeading.current?.focus({preventScroll:true});}
 },[busy,fault,data,lang]);
 useEffect(()=>{document.title=c.title+' · ExecKernel Showcase';},[c.title]);
 const d=data?.d??recovery?.d;
 const r=data&&!fault&&data.r.lang===lang?data.r:undefined;
 const model=useMemo(()=>d?liveGraph(d,r):undefined,[d,r]);
 const style=useMemo(()=>d?presentation(d,lang,narrow):undefined,[d,lang,narrow]);
 const feedback=localeChange&&localeChange.to===lang&&r&&!busy&&!fault;
 return <DemoShell hero={<DemoHero category={c.category} title={c.title} description={c.description} concepts={c.concepts}/>}>
  <div data-app="labels-metadata" className="lm-stage">
   <div className="ek-demo-split lm-card-layout">
    <section className="ek-demo-card lm-try-card" aria-labelledby="lm-try-title" data-testid="lm-card-try">
     <div className="lm-info-heading"><InfoIcon/><h2 id="lm-try-title">{teaching[lang].tryTitle}</h2></div>
     <Instructions/>
    </section>
    <section className="ek-demo-card ek-demo-interaction lm-execution-card" aria-labelledby="demo-interaction-title" data-testid="lm-card-execution">
     <div className="ek-demo-card-heading"><h2 id="demo-interaction-title" tabIndex={-1}>{c.interaction}</h2></div>
     <div className="ek-demo-card-body">
     {initialFailure?<div className="lm-error"><Notice error>{c.initialError}</Notice><Button onClick={()=>void enter()} disabled={busy}>{c.retry}</Button></div>:null}
     {fault?<div className="lm-error">
       <Notice error>{fault==='localeDiverged'?c.localeDiverged:fault==='diverged'?c.diverged:fault==='journal'?c.journalError:fault==='read'?c.localReadError:c.error}</Notice>
       {fault!=='journal'?<Button onClick={()=>void (recovery?reconcile():data?refresh():enter())} disabled={busy}>{c.recover}</Button>:null}
       {fault==='diverged'||fault==='localeDiverged'?<Button onClick={()=>void (recovery?reconcile(true):refresh(true))} disabled={busy}>{c.adopt}</Button>:null}
       <p className="lm-note">{c.openNote}</p><Button onClick={()=>void openCurrent()} disabled={busy}>{c.open}</Button>
     </div>:null}
     {busy?<p role="status" className="lm-loading">{data?data.r.lang!==lang?c.localizing:c.working:c.loading}</p>:null}
     {message&&!fault?<Notice>{c[message]}</Notice>:null}
     {r?<Presentation r={r} rootNodeId={d!.rootNodeId} busy={busy||!!recovery} choose={id=>void mutate('choose',id)} heading={nodeHeading}/>:null}
     </div>
    </section>
    <section className="ek-demo-card lm-path-card" aria-labelledby="lm-path-title" data-testid="lm-card-path">
     <h2 id="lm-path-title">{c.route}</h2>
     <PathPanel r={r}/>
     {feedback?<div className="lm-localization" role="status" data-testid="lm-locale-change"><strong>{localeChange.from.toUpperCase()} → {localeChange.to.toUpperCase()} · {c.updated}</strong><span>{c.unchanged}</span></div>:null}
    </section>
    <div className="lm-mobile-jumps"><a className="lm-graph-link" href="#demo-graph-title">{c.skipGraph} <span aria-hidden="true">↓</span></a><a className="lm-graph-link" href="#demo-activity-title">{teaching[lang].activityJump} <span aria-hidden="true">↓</span></a></div>
    <div className="ek-demo-visual">
     <section className="ek-demo-card ek-demo-graph" aria-labelledby="demo-graph-title">
      <div className="ek-demo-card-heading"><h2 id="demo-graph-title" tabIndex={-1}>{c.graph}</h2><DemoToolbar><Button onClick={()=>void mutate('reset')} disabled={!r||busy||!!fault||!!recovery}><span aria-hidden="true">↺</span>{c.reset}</Button>{d?<DefinitionTools d={d}/>:null}</DemoToolbar></div>
      <div className="ek-demo-card-body"><div className="lm-graph-caption"><strong>{r?c.live:c.structure}</strong><span>{d?d.graph.nodes.length+' '+c.nodes+' · '+d.graph.edges.length+' '+c.edges:''}</span></div>
     {model&&style?<div className="lm-graph-preview" data-layout={narrow?'portrait':'landscape'}><Suspense fallback={<p role="status">{c.loading}</p>}><LiveCanvas key={narrow?'portrait':'landscape'} model={model} style={style}/></Suspense></div>:<div className="lm-graph-empty">{busy?c.loading:c.graphUnavailable}</div>}
     {narrow&&d?<p className="lm-note">{teaching[lang].mobileGraph}</p>:null}
     {d?<details className="lm-edge-details"><summary>{c.edgeDetails}</summary><ul className="lm-graph-structure">{d.graph.edges.map(e=>{
      const observation=edgeObservation(r,e.id),l=d.labels.find(l=>l.edgeId===e.id&&l.lang===lang);
      return <li key={e.id} data-testid={'lm-edge-'+e.id}><div><code>#{e.id}</code> <span>{l?.text}</span><small>{e.fromNode} → {e.toNode}</small></div><strong className={'lm-status-'+(observation.traversed?'traversed':observation.availability)}>{observation.traversed?c.traversed:observation.availability==='available'?c.edgeAvailable:c.unknown}</strong></li>;
     })}</ul><p className="lm-note">{c.unreportedNote}</p></details>:null}
     <a className="lm-graph-link" href="#demo-interaction-title">{c.backExecution} <span aria-hidden="true">↑</span></a></div>
     </section>
     <section className="ek-demo-card ek-demo-activity" aria-labelledby="demo-activity-title">
      <div className="ek-demo-card-heading"><h2 id="demo-activity-title" tabIndex={-1}>{c.activity}</h2></div>
      <div className="ek-demo-card-body"><ActivityPanel d={d} r={r}/></div>
     </section>
    </div>
    <section className="ek-demo-card lm-didactic-card" aria-labelledby="lm-concepts-title" data-testid="lm-card-didactic">
     <div className="lm-info-heading"><InfoIcon book/><h2 id="lm-concepts-title">{teaching[lang].conceptTitle}</h2></div>
     <Concepts/>
     {r?.state.isTerminal?<TerminalExplanation/>:null}
     {r?<Provenance r={r} open={fields} onOpen={setFields}/>:null}
     <p className="lm-source">{c.source}</p>
    </section>
   </div>
  </div>
 </DemoShell>;
}
