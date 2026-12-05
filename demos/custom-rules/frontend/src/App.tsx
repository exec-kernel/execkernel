import {lazy,Suspense,useEffect,useMemo,useRef,useState,useSyncExternalStore} from 'react';
import {useLocale,type Locale} from '../shared/ui/locale';
import {Button,Notice} from '../shared/ui/primitives';
import {DemoShell,DemoHero,DemoToolbar} from '../shared/ui/ShowcaseShell';
import {DidacticCards} from '../shared/ui/DidacticCards';
import * as api from './api';
import type {Definition,Workspace,Run,Context,Preview,Trial} from './api';
import {presentation,liveGraph,edgeObservation} from './graphPresentation';
import {loadJournal,saveJournal,clearJournal,makeIntent,outcome,type Journal} from './recovery';
import {Presentation,Boxes} from './Presentation';
import {ActivityPanel,Concepts,DefinitionTools,Instructions,TerminalExplanation} from './DidacticPanels';
import {teaching} from './didactic';
import {copy} from './copy';

const LiveCanvas=lazy(()=>import('../shared/inspector/GraphView').then(m=>({default:function Canvas({model,style}:{model:ReturnType<typeof liveGraph>;style:ReturnType<typeof presentation>}){
 return <><m.GraphCanvas model={model} presentation={style}/><m.DidacticGraphLegend edgeStates={['available','blocked','pending','visited','unknown']}/></>;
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
const stackedQuery='(max-width: 900px)';
function watchStacked(change:()=>void){const media=window.matchMedia(stackedQuery);media.addEventListener('change',change);return ()=>media.removeEventListener('change',change);}
function stackedSnapshot(){return window.matchMedia(stackedQuery).matches;}

export function App(){
 const {lang}=useLocale(),c=copy[lang];
 const narrow=useSyncExternalStore(watchNarrow,narrowSnapshot);
 const stacked=useSyncExternalStore(watchStacked,stackedSnapshot);
 const [data,setData]=useState<Entry|null>(null);
 const [recovery,setRecovery]=useState<Recovery|null>(null);
 const [busy,setBusy]=useState(true);
 const [fault,setFault]=useState<Fault>(null);
 const [initialFailure,setInitialFailure]=useState(false);
 const [message,setMessage]=useState<Message>(null);
 const [localeChange,setLocaleChange]=useState<LocaleChange|null>(null);
 const [candidate,setCandidate]=useState<Context>({quantity:1});
 const candidateRef=useRef(candidate);
 const [preview,setPreview]=useState<Preview|null>(null);
 const [previewError,setPreviewError]=useState(false);
 const [previewRetry,setPreviewRetry]=useState(0);
 const previewGeneration=useRef(0);
 const acceptedGeneration=useRef(-1);
 const [trialObservation,setTrialObservation]=useState<Trial|null>(null);
 const [trialPending,setTrialPending]=useState(false);
 const [trialError,setTrialError]=useState<string|null>(null);
 const trialController=useRef<AbortController|null>(null);
 function invalidateTrial(){
  trialController.current?.abort();trialController.current=null;setTrialObservation(null);setTrialPending(false);setTrialError(null);
 }
 useEffect(()=>()=>{trialController.current?.abort();},[]);

 function invalidatePreview(){
  ++previewGeneration.current;acceptedGeneration.current=-1;setPreview(null);setPreviewError(false);invalidateTrial();
 }
 function updateCandidate(value:Context){
  candidateRef.current=api.parseContext(value);invalidatePreview();setCandidate(candidateRef.current);
 }
 const latestLang=useRef(lang);latestLang.current=lang;
 const operating=useRef(false);
 const focusNext=useRef(false),nodeHeading=useRef<HTMLHeadingElement>(null);

 async function enter(){
  if(operating.current)return;
  operating.current=true;invalidatePreview();setBusy(true);setFault(null);setInitialFailure(false);setMessage(null);setLocaleChange(null);
  try{
   let pending:Journal|null;
   try{pending=loadJournal();}catch{setFault('journal');return;}
   if(pending){
    const d=await api.definition();
    if(d.checksum!==pending.checksum||d.extensionChecksum!==pending.extensionChecksum){setFault('journal');return;}
    setRecovery({d,pending});setFault('uncertain');return;
   }
   const [d,w]=await Promise.all([api.definition(),api.workspace()]);
   const r=await api.start(d,w,latestLang.current);
   setData({d,w,r});updateCandidate(r.state.context);
  }catch{setInitialFailure(true);}
  finally{operating.current=false;setBusy(false);}
 }
 useEffect(()=>{void enter();},[]);
 async function refresh(adopt=false){
  if(!data||operating.current||recovery)return;
  operating.current=true;invalidatePreview();setBusy(true);setMessage(null);setLocaleChange(null);
  try{
   const next=await api.read(data.d,data.w,latestLang.current);
   const observation=api.compareExecution(data.r,next);
   if(observation==='inconsistent')throw new Error('Inconsistent execution observation');
   if(observation==='changed'&&!adopt){setFault('localeDiverged');return;}
   setData({...data,r:next});setFault(null);
   if(adopt){updateCandidate(next.state.context);setMessage('adopted');focusNext.current=true;}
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

 async function runTrial(){
  if(!data||operating.current||fault||recovery||trialController.current||data.r.lang!==latestLang.current)return;
  const {d,r}=data,selected={...candidateRef.current},l=latestLang.current;
  const verified=preview;
  if(acceptedGeneration.current!==previewGeneration.current||!api.matchesPreview(verified,r,selected,l))return;
  const generation=previewGeneration.current,controller=new AbortController();
  trialController.current=controller;setTrialObservation(null);setTrialError(null);setTrialPending(true);
  const current=()=>trialController.current===controller&&!controller.signal.aborted&&generation===previewGeneration.current&&!operating.current&&latestLang.current===l&&api.sameContext(candidateRef.current,selected);
  try{
   const next=await api.trial(d,r,verified,selected,l,controller.signal);
   if(current())setTrialObservation(next);
  }catch(e){
   if(current()){
    if(e instanceof api.RequestError&&(e.status===404||e.status===409)){invalidatePreview();setFault('read');}
    else setTrialError(e instanceof api.RequestError?e.ekCode??'':'');
   }
  }finally{if(trialController.current===controller){trialController.current=null;setTrialPending(false);}}
 }
 async function mutate(kind:'choose'|'reset',edgeId?:number){
  if(!data||operating.current||fault||recovery||data.r.lang!==latestLang.current)return;
  const selected={...candidateRef.current};
  const verified=preview;
  const verifiedTrial=api.matchesTrial(trialObservation,data.r,selected,latestLang.current)?trialObservation:undefined;
  if(kind==='choose'&&(trialController.current!==null||acceptedGeneration.current!==previewGeneration.current||!api.canChoose(verified,verifiedTrial,data.r,edgeId!,selected,latestLang.current)))return;
  operating.current=true;invalidatePreview();setBusy(true);setMessage(null);setLocaleChange(null);
  const {d,w}=data;
  try{
   const pending={w,checksum:d.checksum,extensionChecksum:d.extensionChecksum,intent:makeIntent(data.r,kind,edgeId,selected)};
   try{saveJournal(pending);}catch{setFault('journal');return;}
   setRecovery({d,pending});
   const l=latestLang.current;
   const r=kind==='choose'?await api.choose(d,w,data.r,verified!,verifiedTrial,edgeId!,selected,l):await api.reset(d,w,data.r,l);
   if(outcome(pending.intent,r,d)!=='expected')throw new Error('Unexpected mutation result');
   clearJournal();setRecovery(null);setData({d,w,r});updateCandidate(r.state.context);focusNext.current=true;
  }catch{setFault('uncertain');}
  finally{operating.current=false;setBusy(false);}
 }
 async function reconcile(adopt=false){
  if(!recovery||operating.current)return;
  operating.current=true;invalidatePreview();setBusy(true);setMessage(null);setLocaleChange(null);
  try{
   const {d,pending}=recovery,w=pending.w;
   const r=await api.read(d,w,latestLang.current);
   const observed=outcome(pending.intent,r,d);
   if(observed==='diverged'&&!adopt){setFault('diverged');return;}
   clearJournal();setRecovery(null);setData({d,w,r});setFault(null);
   updateCandidate(observed==='unchanged'&&pending.intent.kind==='choose'?pending.intent.candidate:r.state.context);
   setMessage(observed==='expected'?'readExpected':observed==='unchanged'?'readUnchanged':'adopted');
   focusNext.current=true;
  }catch{setFault('uncertain');}
  finally{operating.current=false;setBusy(false);}
 }
 async function openCurrent(){
  if(operating.current)return;
  try{clearJournal();}catch{setFault('journal');return;}
  invalidatePreview();setData(null);setRecovery(null);void enter();
 }
 useEffect(()=>{
  if(!busy&&!fault&&data?.r.lang===lang&&focusNext.current){focusNext.current=false;nodeHeading.current?.focus({preventScroll:true});}
 },[busy,fault,data,lang]);
 useEffect(()=>{document.title=c.title+' · ExecKernel Showcase';},[c.title]);
 const d=data?.d??recovery?.d;
 const r=data&&!fault&&!recovery&&data.r.lang===lang?data.r:undefined;
 // Invalidate immediately on edits, and again for every read scope. Abort is a
 // transport optimisation only; the generation and identity checks are the guard.
 useEffect(()=>{
  if(!d||!r||r.state.isTerminal||busy)return;
  const generation=++previewGeneration.current;
  const controller=new AbortController();
  acceptedGeneration.current=-1;setPreview(null);setPreviewError(false);invalidateTrial();
  const selected={...candidate};
  const timer=window.setTimeout(()=>{
   void api.preview(d,r,selected,lang,controller.signal).then(result=>{
    if(controller.signal.aborted||generation!==previewGeneration.current||operating.current||latestLang.current!==lang||!api.sameContext(candidateRef.current,selected))return;
    acceptedGeneration.current=generation;setPreview(result);
   }).catch((error:unknown)=>{
    if(controller.signal.aborted||generation!==previewGeneration.current||operating.current||latestLang.current!==lang||!api.sameContext(candidateRef.current,selected))return;
    if(error instanceof api.RequestError&&(error.status===404||error.status===409))setFault('read');
    else setPreviewError(true);
   });
  },120);
  return()=>{clearTimeout(timer);controller.abort();};
 },[d,r,candidate,lang,busy,previewRetry]);
 const p=!busy&&acceptedGeneration.current===previewGeneration.current&&api.matchesPreview(preview,r,candidate,lang)?preview:undefined;
 const t=p&&api.matchesTrial(trialObservation,r,candidate,lang)?trialObservation:undefined;
 const model=useMemo(()=>d?liveGraph(d,r,p):undefined,[d,r,p]);
 const style=useMemo(()=>d?presentation(d,lang,narrow):undefined,[d,lang,narrow]);
 const feedback=localeChange&&localeChange.to===lang&&r&&!busy&&!fault;
 return <DemoShell hero={<DemoHero category={c.category} title={c.title} description={c.description} concepts={c.concepts}/>}>
  <div data-app="custom-rules" className="cr-stage">
   <DidacticCards prefix="cr" interactionTitle={c.interaction} graphTitle={c.graph} activityTitle={c.activity}
    tools={<DemoToolbar><Button onClick={()=>void mutate('reset')} disabled={!r||busy||!!fault||!!recovery}><span aria-hidden="true">↺</span>{c.reset}</Button>{d?<DefinitionTools d={d}/>:null}</DemoToolbar>}
    instructions={<Instructions/>}
    didacticTitle={teaching[lang].conceptTitle}
    history={r&&!fault&&!recovery&&!busy?r.state.history:undefined} pathTestId="cr-path" pathExtra={<div className="ek-didactic-path-feedback">{feedback?<div className="cr-localization" role="status" data-testid="cr-locale-change"><strong>{localeChange.from.toUpperCase()} → {localeChange.to.toUpperCase()} · {c.updated}</strong><span>{c.unchanged}</span></div>:null}</div>}
    mobileJumps={<div className="cr-mobile-jumps"><a className="cr-graph-link" href="#demo-graph-title">{c.skipGraph} <span aria-hidden="true">↓</span></a><a className="cr-graph-link" href="#demo-activity-title">{teaching[lang].activityJump} <span aria-hidden="true">↓</span></a></div>}
    didactic={<><Concepts/>{r?.state.isTerminal?<div className="ek-didactic-terminal-note"><TerminalExplanation custom={r.state.nodeId===92}/></div>:null}<p className="cr-source">{c.source}</p></>}
    interaction={<>

     {initialFailure?<div className="cr-error"><Notice error>{c.initialError}</Notice><Button onClick={()=>void enter()} disabled={busy}>{c.retry}</Button></div>:null}
     {fault?<div className="cr-error">
       <Notice error>{fault==='localeDiverged'?c.localeDiverged:fault==='diverged'?c.diverged:fault==='journal'?c.journalError:fault==='read'?c.localReadError:c.error}</Notice>
       {fault!=='journal'?<Button onClick={()=>void (recovery?reconcile():data?refresh():enter())} disabled={busy}>{c.recover}</Button>:null}
       {fault==='diverged'||fault==='localeDiverged'?<Button onClick={()=>void (recovery?reconcile(true):refresh(true))} disabled={busy}>{c.adopt}</Button>:null}
       <p className="cr-note">{c.openNote}</p><Button onClick={()=>void openCurrent()} disabled={busy}>{c.open}</Button>
     </div>:null}
     {busy?<p role="status" className="cr-loading">{data?data.r.lang!==lang?c.localizing:c.working:c.loading}</p>:null}
     {message&&!fault?<Notice>{c[message]}</Notice>:null}
     {r&&d?<Presentation d={d} r={r} candidate={candidate} inlineBoxes={stacked} p={p} t={t} trialPending={trialPending} trialError={trialError} runTrial={()=>void runTrial()} busy={busy||!!recovery||!!fault} previewError={previewError} onCandidate={v=>{if(!operating.current)updateCandidate(v);}} retryPreview={()=>{invalidatePreview();setPreviewRetry(v=>v+1);}} readCurrent={()=>void refresh()} choose={id=>void mutate('choose',id)} heading={nodeHeading}/>:null}



    </>}
    graph={<><div className="cr-graph-caption"><strong data-testid="cr-graph-provenance">{r?r.state.isTerminal?c.graphConfirmed:p?c.graphCandidate:c.graphPending:c.structure}</strong><span>{d?d.graph.nodes.length+' '+c.nodes+' · '+d.graph.edges.length+' '+c.edges:''}</span></div>
     {model&&style?<div className="cr-graph-preview" data-layout={narrow?'portrait':'landscape'}><Suspense fallback={<p role="status">{c.loading}</p>}><LiveCanvas key={narrow?'portrait':'landscape'} model={model} style={style}/></Suspense></div>:<div className="cr-graph-empty">{busy?c.loading:c.graphUnavailable}</div>}
     {!stacked&&r&&d?<Boxes quantity={r.state.isTerminal?r.state.context.quantity:candidate.quantity} size={d.extension.args.box_size} c={c}/>:null}
     {r&&!r.state.isTerminal?<p className="cr-note">{p?c.graphNote:c.graphPending}. {teaching[lang].previewNote}</p>:null}{narrow&&d?<p className="cr-note">{c.mobileGraph}</p>:null}
     {d?<details className="cr-edge-details"><summary>{c.edgeDetails}</summary><ul className="cr-graph-structure">{d.graph.edges.map(e=>{
      const observation=edgeObservation(r,p,e.id),l=d.labels.find(l=>l.edgeId===e.id&&l.lang===lang);
      return <li key={e.id} data-testid={'cr-edge-'+e.id}><div><code>#{e.id}</code> <span>{l?.text}</span><small>{e.fromNode} → {e.toNode}</small></div><strong className={'cr-status-'+(observation.traversed?'traversed':observation.availability)}>{observation.traversed?c.traversed:c[observation.availability]}</strong></li>;
     })}</ul><p className="cr-note">{c.unreportedNote}</p></details>:null}
     <a className="cr-graph-link" href="#demo-interaction-title">{c.backExecution} <span aria-hidden="true">↑</span></a></>}
    activity={<ActivityPanel d={d} r={r}/>}/>
  </div>
 </DemoShell>;
}
