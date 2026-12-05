import {lazy,Suspense,useEffect,useMemo,useRef,useState,useSyncExternalStore} from 'react';
import {useLocale,type Locale} from '../shared/ui/locale';
import {Button,Notice,TextInput} from '../shared/ui/primitives';
import {DemoShell,DemoHero,DemoToolbar} from '../shared/ui/ShowcaseShell';
import {DidacticCards} from '../shared/ui/DidacticCards';
import * as api from './api';
import type {Definition,Workspace,Run,Mode} from './api';
import {copy} from './copy';
import {Instructions,Concepts,ActivityPanel,DefinitionTools} from './DidacticPanels';
import {teaching} from './didactic';
import {liveGraph,presentation} from './graphPresentation';
import {loadJournal,saveJournal,clearJournal,makeIntent,outcome,type Journal} from './recovery';

const ChartPanel=lazy(()=>import('./ChartPanel'));
const LiveCanvas=lazy(()=>import('../shared/inspector/GraphView').then(m=>({default:function Canvas({model,style}:{model:ReturnType<typeof liveGraph>;style:ReturnType<typeof presentation>}){
 return <><m.GraphCanvas model={model} presentation={style}/><m.DidacticGraphLegend edgeStates={['available','visited','unknown']}/></>;
}})));
const narrowQuery='(max-width: 640px)';
function watchNarrow(change:()=>void){const media=window.matchMedia(narrowQuery);media.addEventListener('change',change);return ()=>media.removeEventListener('change',change);}
function narrowSnapshot(){return window.matchMedia(narrowQuery).matches;}
type Entry={d:Definition;w:Workspace;r:Run};
type Recovery={d:Definition;pending:Journal};
type Fault='uncertain'|'diverged'|'journal'|'readError'|null;
type Message='expected'|'unchanged'|null;
function sameRun(a:Run,b:Run){return a.runId===b.runId&&a.revision===b.revision&&a.mode===b.mode&&api.same(a.state,b.state)&&api.same(a.chart,b.chart);}

export function App(){
 const {lang}=useLocale(),c=copy[lang],t=teaching[lang];
 const narrow=useSyncExternalStore(watchNarrow,narrowSnapshot);
 const [data,setData]=useState<Entry|null>(null),[recovery,setRecovery]=useState<Recovery|null>(null);
 const [busy,setBusy]=useState(true),[fault,setFault]=useState<Fault>(null),[initialFailure,setInitialFailure]=useState(false);
 const [message,setMessage]=useState<Message>(null),[draft,setDraft]=useState(''),[nextMode,setNextMode]=useState<Mode|null>(null);
 const latestLang=useRef(lang);latestLang.current=lang;
 const operating=useRef(false),focusNext=useRef(false),nodeHeading=useRef<HTMLHeadingElement>(null);
 async function enter(){
  if(operating.current)return;
  operating.current=true;setBusy(true);setFault(null);setInitialFailure(false);setMessage(null);
  try{
   let pending:Journal|null;
   try{pending=loadJournal();}catch{setFault('journal');return;}
   if(pending){
    const d=await api.definition();
    if(d.checksum!==pending.checksum||d.extensionChecksum!==pending.extensionChecksum){setFault('journal');return;}
    setRecovery({d,pending});setFault('uncertain');return;
   }
   const [d,w]=await Promise.all([api.definition(),api.workspace()]);
   const l=latestLang.current,previous=await api.read(d,w,l);
   // Read first: an existing base run is never silently replaced or switched.
   const r=previous??await api.start(d,w,l,'plugin');
   setData({d,w,r});setDraft('');setNextMode(null);
  }catch{setInitialFailure(true);}
  finally{operating.current=false;setBusy(false);}
 }
 useEffect(()=>{void enter();},[]);
 async function refresh(adopt=false){
  if(!data||operating.current||recovery)return;
  operating.current=true;setBusy(true);
  try{
   const r=await api.read(data.d,data.w,latestLang.current);
   if(!r)throw new Error('Missing execution');
   if(!sameRun(r,data.r)&&!adopt){setFault('diverged');return;}
   if(!sameRun(r,data.r)){setDraft('');setNextMode(null);}
   setData({...data,r});setFault(null);
  }catch{setFault('readError');}
  finally{operating.current=false;setBusy(false);}
 }
 useEffect(()=>{if(data&&data.r.lang!==lang&&!busy&&!fault&&!recovery)void refresh();},[data,lang,busy,fault,recovery]);
 async function mutate(kind:'choose'|'reset',value:number|Mode){
  if(!data||operating.current||fault||recovery||data.r.lang!==latestLang.current)return;
  operating.current=true;setBusy(true);setMessage(null);
  const {d,w,r:before}=data;
  try{
   const intent=makeIntent(before,kind,value),pending={w,checksum:d.checksum,extensionChecksum:d.extensionChecksum,intent};
   try{saveJournal(pending);}catch{setFault('journal');return;}
   setRecovery({d,pending});
   const l=latestLang.current;
   const r=intent.kind==='choose'?await api.choose(d,w,before,intent.edgeId,intent.quantity,l):await api.reset(d,w,before,intent.mode,l);
   if(outcome(intent,r,d)!=='expected')throw new Error('Unexpected mutation result');
   clearJournal();setRecovery(null);setData({d,w,r});setDraft('');setNextMode(null);focusNext.current=true;
  }catch{setFault('uncertain');}
  finally{operating.current=false;setBusy(false);}
 }
 async function reconcile(adopt=false){
  if(!recovery||operating.current)return;
  operating.current=true;setBusy(true);setMessage(null);
  try{
   const {d,pending}=recovery,w=pending.w,r=await api.read(d,w,latestLang.current);
   if(!r)throw new Error('Missing execution');
   const observed=outcome(pending.intent,r,d);
   if(observed==='diverged'&&!adopt){setFault('diverged');return;}
   clearJournal();setRecovery(null);setData({d,w,r});setFault(null);
   setDraft(observed==='unchanged'&&pending.intent.kind==='choose'?String(pending.intent.quantity):'');
   setNextMode(null);setMessage(observed==='diverged'?null:observed);focusNext.current=true;
  }catch{setFault('uncertain');}
  finally{operating.current=false;setBusy(false);}
 }
 function openCurrent(){
  if(operating.current)return;
  try{clearJournal();}catch{setFault('journal');return;}
  setData(null);setRecovery(null);setDraft('');setNextMode(null);void enter();
 }
 useEffect(()=>{if(!busy&&!fault&&data?.r.lang===lang&&focusNext.current){focusNext.current=false;nodeHeading.current?.focus({preventScroll:true});}},[busy,fault,data,lang]);
 useEffect(()=>{document.title=c.title+' · ExecKernel Showcase';},[c.title]);
 const d=data?.d??recovery?.d;
 const r=data&&!fault&&data.r.lang===lang?data.r:undefined;
 const locked=busy||!!fault||!!recovery||!r;
 const model=useMemo(()=>d?liveGraph(d,r):undefined,[d,r]);
 const style=useMemo(()=>d?presentation(d,lang,narrow):undefined,[d,lang,narrow]);
 const input=r?.metadata.input,q=input?api.candidate(draft,input):undefined;
 const formatted=(v:number)=>new Intl.NumberFormat(lang).format(v);
 return <DemoShell hero={<DemoHero category={c.category} title={c.title} description={c.description} concepts={c.concepts}/>}>
  <div data-app="chart-lab" className="cl-stage">
   <DidacticCards prefix="cl" interactionTitle={c.execution} graphTitle={c.graph} activityTitle={t.activity+' · '+c.context}
    tools={<DemoToolbar><Button disabled={locked} onClick={()=>r&&setNextMode(r.mode)}>{c.reset}</Button>{d?<DefinitionTools d={d}/>:null}</DemoToolbar>}
    instructions={<Instructions/>}
    didacticTitle={t.conceptsTitle}
    history={r&&!fault&&!recovery&&!busy?r.state.history:undefined} pathTestId="cl-path"
    mobileJumps={<div className="cl-mobile-jumps"><a className="cl-mobile-link" href="#demo-graph-title">{c.graphLink} ↓</a><a className="cl-mobile-link" href="#demo-activity-title">{t.activityJump} ↓</a></div>}
    didactic={<><Concepts/><p className="cl-note cl-source">{c.source}</p></>}
    interaction={<>
     {initialFailure?<div className="cl-error"><Notice error>{c.entryError}</Notice><Button disabled={busy} onClick={()=>void enter()}>{c.retry}</Button></div>:null}
     {fault?<div className="cl-error">
      <Notice error>{c[fault]}</Notice>
      {fault!=='journal'?<Button onClick={()=>void (recovery?reconcile():data?refresh():enter())} disabled={busy}>{c.read}</Button>:null}
      {fault==='diverged'?<Button onClick={()=>void (recovery?reconcile(true):refresh(true))} disabled={busy}>{c.adopt}</Button>:null}
      <p className="cl-note">{c.openNote}</p><Button onClick={openCurrent} disabled={busy}>{c.open}</Button>
     </div>:null}
     {busy?<p role="status" className="cl-note">{data?c.working:c.loading}</p>:null}
     {message&&!fault?<Notice>{c[message]}</Notice>:null}
     {r?<div data-testid="cl-current" aria-busy={busy}>
      <fieldset className="cl-mode" disabled={locked}><legend>{c.mode}</legend>
       <div className="cl-mode-options">{(['base','plugin'] as const).map(m=><Button key={m} aria-pressed={r.mode===m} data-testid={'cl-mode-'+m} className="cl-mode-button" onClick={()=>setNextMode(m===r.mode?null:m)}>{c[m]}{r.mode===m?<span className="cl-active">{c.active}</span>:null}</Button>)}</div>
       <p className="cl-note">{c.modeNote}</p>
      </fieldset>
      {nextMode!==null?<div className="cl-confirm" data-testid="cl-mode-confirm"><strong>{c.newRun} · {c[nextMode]}</strong><p>{c.resetWarning}</p><div><Button disabled={locked} data-testid="cl-confirm-reset" onClick={()=>void mutate('reset',nextMode)}>{c.newRun}</Button><Button disabled={locked} onClick={()=>setNextMode(null)}>{c.discard}</Button></div></div>:null}
      <div className={'cl-node'+(r.state.isTerminal?' cl-terminal':'')}><span>#{r.state.nodeId}</span><div><small>{c.current}</small><h3 ref={nodeHeading} tabIndex={-1}>{r.metadata.title}</h3></div></div>
      {input?<form className="cl-input-form" onSubmit={e=>{e.preventDefault();if(q!==undefined&&!locked&&nextMode===null)void mutate('choose',q);}}>
       <label htmlFor="cl-quantity">{input.label}</label>
       <div className="cl-input-row"><TextInput id="cl-quantity" type="number" inputMode="numeric" min={input.min} max={input.max} step={input.step} required value={draft} aria-invalid={draft!==''&&q===undefined} aria-describedby="cl-input-help" onChange={e=>setDraft(e.target.value)} disabled={locked||nextMode!==null}/><Button type="submit" className="cl-primary" disabled={locked||q===undefined||nextMode!==null} data-testid="cl-choose">{r.edges[0]?.label} <span aria-hidden="true">→</span></Button></div>
       <p className="cl-note" id="cl-input-help">{draft!==''&&q===undefined?c.invalid:c.inputNote}</p>
      </form>:<div className="cl-done"><strong>{c.done}</strong><p>{c.doneNote}</p></div>}
      {r.mode==='plugin'&&r.chart?<Suspense fallback={<p role="status">{c.loading}</p>}><ChartPanel chart={r.chart} terminal={r.state.isTerminal} disabled={locked||nextMode!==null}/></Suspense>:<div className="cl-empty" data-testid="cl-base">{c.noChart}</div>}
     </div>:null}

    </>}
    graph={<><p className="cl-graph-caption">{r?c.graph:c.structure}{d?' · '+d.graphCode:''}</p>{model&&style?<div className="cl-graph-preview" data-layout={narrow?'portrait':'landscape'}><Suspense fallback={<p role="status">{c.loading}</p>}><LiveCanvas key={narrow?'portrait':'landscape'} model={model} style={style}/></Suspense></div>:<p>{busy?c.loading:c.unavailable}</p>}<a className="cl-mobile-link" href="#demo-interaction-title">{c.back} ↑</a></>}
    activity={<><ActivityPanel d={d} r={r}/>{r?<div className="cl-context-block"><h3>{c.context}</h3><dl className="cl-context" data-testid="cl-context">{api.keys.map((k,i)=><div key={k}><dt>{c.department} {'ABCD'[i]}</dt><dd data-testid={'cl-context-'+k}>{Object.hasOwn(r.state.context,k)?formatted(r.state.context[k]!):c.empty}</dd></div>)}</dl><p className="cl-note cl-code">dataset = {r.state.context.dataset}</p></div>:null}</>}/>
  </div>
 </DemoShell>;
}
