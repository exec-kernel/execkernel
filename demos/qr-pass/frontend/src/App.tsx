import {lazy,Suspense,useEffect,useMemo,useRef,useState,useSyncExternalStore} from 'react';
import {useLocale} from '../shared/ui/locale';
import {Button,Notice,TextInput} from '../shared/ui/primitives';
import {DemoShell,DemoHero,DemoToolbar} from '../shared/ui/ShowcaseShell';
import {DidacticCards} from '../shared/ui/DidacticCards';
import * as api from './api';
import type {Definition,Workspace,Run,Draft,Values} from './api';
import {copy} from './copy';
import {liveGraph,presentation} from './graphPresentation';
import {PassCard} from './PassCard';
import {Instructions,Concepts,ActivityPanel,DefinitionTools} from './DidacticPanels';
import {teaching} from './didactic';
import {loadJournal,saveJournal,clearJournal,makeIntent,outcome,toDraft,matchesDefinition,type Journal} from './recovery';

const LiveCanvas=lazy(()=>import('../shared/inspector/GraphView').then(m=>({default:function Canvas({model,style}:{model:ReturnType<typeof liveGraph>;style:ReturnType<typeof presentation>}){
 return <><m.GraphCanvas model={model} presentation={style}/><m.DidacticGraphLegend edgeStates={['available','visited','unknown']}/></>;
}})));
const narrowQuery='(max-width: 640px)';
function watchNarrow(change:()=>void){const media=window.matchMedia(narrowQuery);media.addEventListener('change',change);return ()=>media.removeEventListener('change',change);}
function narrowSnapshot(){return window.matchMedia(narrowQuery).matches;}
// React Flow's initial fit is tied to its measured viewport. Re-mount only
// when the actual graph area changes size, not on data/locale changes.
function GraphArea({model,style,narrow}:{model:ReturnType<typeof liveGraph>;style:ReturnType<typeof presentation>;narrow:boolean}){
 const {lang}=useLocale();
 const host=useRef<HTMLDivElement>(null),[size,setSize]=useState('');
 useEffect(()=>{
  if(!host.current)return;
  const target=host.current;
  const measure=()=>{const r=target.getBoundingClientRect();setSize(Math.round(r.width)+'x'+Math.round(window.innerHeight));};
  measure();
  const observer=new ResizeObserver(measure);observer.observe(target);window.addEventListener('resize',measure);
  return()=>{observer.disconnect();window.removeEventListener('resize',measure);};
 },[]);
 return <div ref={host} className="qp-graph-preview" data-layout={narrow?'portrait':'landscape'}>
  <Suspense fallback={<p role="status">{copy[lang].loading}</p>}>
   <LiveCanvas key={(narrow?'portrait':'landscape')+':'+size} model={model} style={style}/>
  </Suspense>
 </div>;
}

type Entry={d:Definition;w:Workspace;r:Run};
type Recovery={d:Definition;pending:Journal};
type Fault='uncertain'|'diverged'|'inconsistent'|'journal'|'readError'|null;
type Message='expected'|'unchanged'|null;
function ContextPanel({r}:{r?:Run}){
 const {lang}=useLocale(),c=copy[lang];
 return r?<dl className="qp-context" data-testid="qp-context">
  <div><dt>{c.name}</dt><dd data-testid="qp-context-name"><bdi>{r.state.context.name??c.empty}</bdi></dd></div>
 </dl>:<p className="qp-note">{c.structure}</p>;
}
export function App(){
 const {lang}=useLocale(),c=copy[lang],t=teaching[lang];
 const narrow=useSyncExternalStore(watchNarrow,narrowSnapshot);
 const [data,setData]=useState<Entry|null>(null),[recovery,setRecovery]=useState<Recovery|null>(null);
 const [busy,setBusy]=useState(true),[fault,setFault]=useState<Fault>(null),[initialFailure,setInitialFailure]=useState(false);
 const [message,setMessage]=useState<Message>(null),[draft,setDraft]=useState<Draft>({}),[confirmReset,setConfirmReset]=useState(false);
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
    if(!matchesDefinition(pending,d)){setFault('journal');return;}
    setRecovery({d,pending});setFault('uncertain');return;
   }
   const [d,w]=await Promise.all([api.definition(),api.workspace()]);
   const l=latestLang.current,previous=await api.read(d,w,l);
   const r=previous??await api.start(d,w,l);
   setData({d,w,r});setDraft({});setConfirmReset(false);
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
   const comparison=api.compareRun(data.r,r);
   if(comparison==='inconsistent'){setFault('inconsistent');return;}
   if(comparison==='diverged'&&!adopt){setFault('diverged');return;}
   if(comparison==='diverged'){setDraft({});setConfirmReset(false);}
   setData({...data,r});setFault(null);
  }catch{setFault('readError');}
  finally{operating.current=false;setBusy(false);}
 }
 useEffect(()=>{if(data&&data.r.lang!==lang&&!busy&&!fault&&!recovery)void refresh();},[data,lang,busy,fault,recovery]);
 async function mutate(kind:'choose'|'reset',values?:Values){
  if(!data||operating.current||fault||recovery||data.r.lang!==latestLang.current)return;
  operating.current=true;setBusy(true);setMessage(null);
  const {d,w,r:before}=data;
  try{
   const intent=makeIntent(before,kind,values),pending={w,checksum:d.checksum,extensionChecksum:d.extensionChecksum,outputOrigin:d.outputOrigin,intent};
   try{saveJournal(pending);}catch{setFault('journal');return;}
   setRecovery({d,pending});
   const l=latestLang.current;
   const r=intent.kind==='choose'?await api.choose(d,w,before,intent.edgeId,intent.values,l):await api.reset(d,w,before,l);
   if(outcome(intent,r,d)!=='expected')throw new Error('Unexpected mutation result');
   clearJournal();setRecovery(null);setData({d,w,r});setDraft({});setConfirmReset(false);focusNext.current=true;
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
   if(observed==='inconsistent'){setFault('inconsistent');return;}
   if(observed==='diverged'&&!adopt){setFault('diverged');return;}
   clearJournal();setRecovery(null);setData({d,w,r});setFault(null);
   setDraft(observed==='unchanged'&&pending.intent.kind==='choose'?toDraft(pending.intent.values):{});
   setConfirmReset(false);setMessage(observed==='diverged'?null:observed);focusNext.current=true;
  }catch{setFault('uncertain');}
  finally{operating.current=false;setBusy(false);}
 }
 function openCurrent(){
  if(operating.current)return;
  try{clearJournal();}catch{setFault('journal');return;}
  setData(null);setRecovery(null);setDraft({});setConfirmReset(false);void enter();
 }
 useEffect(()=>{if(!busy&&!fault&&data?.r.lang===lang&&focusNext.current){focusNext.current=false;nodeHeading.current?.focus({preventScroll:true});}},[busy,fault,data,lang]);
 useEffect(()=>{document.title=c.title+' · ExecKernel Showcase';},[c.title]);
 const d=data?.d??recovery?.d;
 const r=data&&!busy&&!fault&&!recovery&&data.r.lang===lang?data.r:undefined;
 const locked=busy||!!fault||!!recovery||!r;
 const model=useMemo(()=>d?liveGraph(d,r):undefined,[d,r]);
 const style=useMemo(()=>d?presentation(d,lang,narrow):undefined,[d,lang,narrow]);
 const inputs=r?.metadata.inputs??[],values=api.candidate(draft,inputs);

 return <DemoShell hero={<DemoHero category={c.category} title={c.title} description={c.description} concepts={c.concepts}/>}>
  <div data-app="qr-pass" className="qp-stage">
   <DidacticCards prefix="qp" interactionTitle={c.execution} graphTitle={c.graph} activityTitle={t.activity}
    tools={<DemoToolbar><Button disabled={locked} onClick={()=>setConfirmReset(true)} data-testid="qp-reset">{c.reset}</Button>{d?<DefinitionTools d={d}/>:null}</DemoToolbar>}
    instructions={<Instructions/>}
    didacticTitle={t.conceptsTitle}
    history={r&&!fault&&!recovery&&!busy?r.state.history:undefined} pathTestId="qp-path"
    mobileJumps={<div className="qp-mobile-jumps"><a className="qp-mobile-link" href="#demo-graph-title">{c.graphLink} ↓</a><a className="qp-mobile-link" href="#demo-activity-title">{t.activityJump} ↓</a></div>}
    didactic={<><Concepts/><p className="qp-note qp-source">{c.source}</p></>}
    interaction={<>
     {initialFailure?<div className="qp-error"><Notice error>{c.entryError}</Notice><Button disabled={busy} onClick={()=>void enter()}>{c.retry}</Button></div>:null}
     {fault?<div className="qp-error" data-testid="qp-recovery">
      <Notice error>{c[fault]}</Notice>
      {fault!=='journal'?<Button onClick={()=>void (recovery?reconcile():data?refresh():enter())} disabled={busy} data-testid="qp-read">{c.read}</Button>:null}
      {fault==='diverged'?<Button onClick={()=>void (recovery?reconcile(true):refresh(true))} disabled={busy} data-testid="qp-adopt">{c.adopt}</Button>:null}
      <p className="qp-note">{c.openNote}</p><Button onClick={openCurrent} disabled={busy} data-testid="qp-open">{c.open}</Button>
     </div>:null}
     {busy?<p role="status" className="qp-note">{data?c.working:c.loading}</p>:null}
     {message&&!fault?<Notice>{c[message]}</Notice>:null}
     {r?<div data-testid="qp-current" aria-busy={busy}>
      {confirmReset?<div className="qp-confirm" data-testid="qp-reset-confirm"><strong>{c.newRun}</strong><p>{c.resetWarning}</p><div><Button disabled={locked} onClick={()=>void mutate('reset')} data-testid="qp-confirm-reset">{c.newRun}</Button><Button disabled={locked} onClick={()=>setConfirmReset(false)}>{c.cancel}</Button></div></div>:null}
      <div className="qp-progress" aria-label={r.state.isTerminal?c.completed:c.step}>
       {[0,1].map(i=><span aria-hidden="true" key={i} className={i===0||r.state.isTerminal?'qp-progress-active':''}/>)}
       <strong>{r.state.isTerminal?c.completed:c.step}</strong>
      </div>
      <div className={'qp-node'+(r.state.isTerminal?' qp-terminal':'')}><span>#{r.state.nodeId}</span><div><small>{c.current}</small><h3 ref={nodeHeading} tabIndex={-1}>{r.metadata.title}</h3></div></div>
      {!r.state.isTerminal?<form className="qp-form" noValidate onSubmit={e=>{e.preventDefault();if(values&&!locked&&!confirmReset)void mutate('choose',values);}}>
       <fieldset disabled={locked||confirmReset}>
        {inputs.map(input=><div className="qp-field" key={input.key}>
         <label htmlFor="qp-name-input">{input.label}</label>
         <TextInput id="qp-name-input" type="text" autoComplete="off" autoCapitalize="none" spellCheck={false} dir="auto" required
          value={draft.name??''} onChange={e=>setDraft({name:e.target.value})} aria-describedby="qp-input-note qp-name-count"
          aria-invalid={Boolean(draft.name&&!values)} data-testid="qp-name-input"/>
         <div className="qp-input-info"><p className={'qp-note'+(draft.name&&!values?' qp-invalid':'')} id="qp-input-note">{draft.name&&!values?c.invalid:c.inputNote}</p>
          <span id="qp-name-count" className="qp-count">{[...(draft.name??'')].length}/{input.maxLength}</span></div>
        </div>)}
        <Button type="submit" className="qp-primary" disabled={locked||confirmReset||!values} data-testid="qp-choose">{r.edges[0]?.label} <span aria-hidden="true">→</span></Button>
       </fieldset>
      </form>:null}
     </div>:null}
     {r?.output&&!confirmReset&&!locked?<PassCard output={r.output}/>:<p className="qp-note qp-waiting" data-testid="qp-unavailable">{r&&!r.state.isTerminal?c.waiting:c.outputUnavailable}</p>}
     <p className="qp-note qp-privacy">{c.privacy}</p>


    </>}
    graph={<><p className="qp-graph-caption">{r?c.graphCaption:c.structure}</p>{model&&style?<GraphArea model={model} style={style} narrow={narrow}/>:<p className="qp-note">{busy?c.loading:c.unavailable}</p>}<a className="qp-mobile-link" href="#demo-interaction-title">{c.back} ↑</a></>}
    activity={<><ActivityPanel d={d} r={r}/>{r?<section className="qp-context-block" aria-labelledby="qp-context-title"><h3 id="qp-context-title">{c.context}</h3><ContextPanel r={r}/></section>:null}</>}/>
  </div>
 </DemoShell>;
}
