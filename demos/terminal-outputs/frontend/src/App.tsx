import {lazy,Suspense,useEffect,useMemo,useRef,useState,useSyncExternalStore} from 'react';
import {useLocale,type Locale} from '../shared/ui/locale';
import {Button,Notice} from '../shared/ui/primitives';
import {DemoShell,DemoHero,DemoToolbar} from '../shared/ui/ShowcaseShell';
import {DidacticCards} from '../shared/ui/DidacticCards';
import * as api from './api';
import type {Definition,Workspace,Run} from './api';
import {presentation,liveGraph,edgeObservation} from './graphPresentation';
import {loadJournal,saveJournal,clearJournal,makeIntent,outcome,type Journal} from './recovery';
import {Presentation} from './Presentation';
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
 useEffect(()=>{
  if(!data||fault||recovery)return;
  const recheck=()=>{if(document.visibilityState==='visible'&&!operating.current)void refresh();};
  const pageShow=(event:PageTransitionEvent)=>{if(event.persisted)recheck();};
  window.addEventListener('pageshow',pageShow);
  document.addEventListener('visibilitychange',recheck);
  return()=>{window.removeEventListener('pageshow',pageShow);document.removeEventListener('visibilitychange',recheck);};
 },[data,fault,recovery]);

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
  <div data-app="terminal-outputs" className="to-stage">
   <DidacticCards prefix="to" interactionTitle={c.interaction} graphTitle={c.graph} activityTitle={c.activity}
    tools={<DemoToolbar><Button onClick={()=>void mutate('reset')} disabled={!r||busy||!!fault||!!recovery}><span aria-hidden="true">↺</span>{c.reset}</Button>{d?<DefinitionTools d={d}/>:null}</DemoToolbar>}
    instructions={<Instructions/>}
    didacticTitle={teaching[lang].conceptTitle}
    history={r&&!fault&&!recovery&&!busy?r.state.history:undefined} pathTestId="to-route" pathExtra={<div className="ek-didactic-path-feedback">{feedback?<div className="to-localization" role="status" data-testid="to-locale-change"><strong>{localeChange.from.toUpperCase()} → {localeChange.to.toUpperCase()} · {c.updated}</strong><span>{c.unchanged}</span></div>:null}</div>}
    mobileJumps={<div className="to-mobile-jumps"><a className="to-graph-link" href="#demo-graph-title">{c.skipGraph} <span aria-hidden="true">↓</span></a><a className="to-graph-link" href="#demo-activity-title">{teaching[lang].activityJump} <span aria-hidden="true">↓</span></a></div>}
    didactic={<><Concepts/>{r?.state.isTerminal&&r.outputs[0]?<div className="ek-didactic-terminal-note"><TerminalExplanation o={r.outputs[0]}/></div>:null}<p className="to-source">{c.source}</p></>}
    interaction={<>

     {initialFailure?<div className="to-error"><Notice error>{c.initialError}</Notice><Button onClick={()=>void enter()} disabled={busy}>{c.retry}</Button></div>:null}
     {fault?<div className="to-error">
       <Notice error>{fault==='localeDiverged'?c.localeDiverged:fault==='diverged'?c.diverged:fault==='journal'?c.journalError:fault==='read'?c.localReadError:c.error}</Notice>
       {fault!=='journal'?<Button onClick={()=>void (recovery?reconcile():data?refresh():enter())} disabled={busy}>{c.recover}</Button>:null}
       {fault==='diverged'||fault==='localeDiverged'?<Button onClick={()=>void (recovery?reconcile(true):refresh(true))} disabled={busy}>{c.adopt}</Button>:null}
       <p className="to-note">{c.openNote}</p><Button onClick={()=>void openCurrent()} disabled={busy}>{c.open}</Button>
     </div>:null}
     {busy?<p role="status" className="to-loading">{data?data.r.lang!==lang?c.localizing:c.working:c.loading}</p>:null}
     {message&&!fault?<Notice>{c[message]}</Notice>:null}

     {r?<Presentation r={r} rootNodeId={d!.rootNodeId} busy={busy||!!recovery||!!fault} choose={id=>void mutate('choose',id)} heading={nodeHeading}/>:null}


    </>}
    graph={<><div className="to-graph-caption"><strong>{r?c.live:c.structure}</strong><span>{d?d.graph.nodes.length+' '+c.nodes+' · '+d.graph.edges.length+' '+c.edges:''}</span></div>
     {model&&style?<div className="to-graph-preview" data-layout={narrow?'portrait':'landscape'}><Suspense fallback={<p role="status">{c.loading}</p>}><LiveCanvas key={narrow?'portrait':'landscape'} model={model} style={style}/></Suspense></div>:<div className="to-graph-empty">{busy?c.loading:c.graphUnavailable}</div>}
     {narrow&&d?<p className="to-note">{c.mobileGraph}</p>:null}
     {d?<details className="to-edge-details"><summary>{c.edgeDetails}</summary><ul className="to-graph-structure">{d.graph.edges.map(e=>{
      const observation=edgeObservation(r,e.id),l=d.labels.find(l=>l.edgeId===e.id&&l.lang===lang);
      return <li key={e.id} data-testid={'to-edge-'+e.id}><div><code>#{e.id}</code> <span>{l?.text}</span><small>{e.fromNode} → {e.toNode}</small></div><strong className={'to-status-'+(observation.traversed?'traversed':observation.availability)}>{observation.traversed?c.traversed:observation.availability==='available'?c.edgeAvailable:c.unknown}</strong></li>;
     })}</ul><p className="to-note">{c.unreportedNote}</p></details>:null}
     <a className="to-graph-link" href="#demo-interaction-title">{c.backExecution} <span aria-hidden="true">↑</span></a></>}
    activity={<ActivityPanel d={d} r={r}/>}/>
  </div>
 </DemoShell>;
}
