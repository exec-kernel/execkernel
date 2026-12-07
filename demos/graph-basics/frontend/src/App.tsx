import releaseVersions from '../shared/ui/release-versions.json';
import {lazy,Suspense,useEffect,useMemo,useRef,useState} from 'react';
import {useLocale} from '../shared/ui/locale';
import {Button,Notice} from '../shared/ui/primitives';
import {DemoShell,DemoHero,DemoToolbar} from '../shared/ui/ShowcaseShell';
import {DidacticCards} from '../shared/ui/DidacticCards';
import * as api from './api';
import type {Definition,Workspace,Run} from './api';
import type {Locale} from '../shared/ui/locale';
import {basicsPresentation} from './graphPresentation';
import {liveGraph,edgeObservation} from './liveGraph';
import {Instructions,Concepts,ActivityPanel,TerminalExplanation,DefinitionTools} from './DidacticPanels';
import {teaching} from './didactic';
import {loadJournal,saveJournal,clearJournal,makeIntent,outcome,type Journal} from './recovery';

const LiveCanvas=lazy(()=>import('../shared/inspector/GraphView').then(m=>({default:function Canvas({model}:{model:ReturnType<typeof liveGraph>}){
 return <><m.GraphCanvas model={model} presentation={basicsPresentation}/><m.DidacticGraphLegend/></>;
}})));
const copy={
 en:{category:'Basic demo 01',title:'Graph basics',description:'Explore the building blocks of a directed graph: start at its root, follow edges and reach a terminal node.',concepts:['Graph','Root','Node','Edge','Terminal'],interaction:'Execution',graph:'Graph',activity:'Activity',current:'Current node',root:'Root node',node:'Ordinary node',terminal:'Terminal node',available:'Available transitions',live:'Live execution',structure:'Graph definition only',reset:'Reset',loading:'Loading the execution…',error:'The execution could not be confirmed. Read the current state before taking another action.',recover:'Read current execution',initialError:'The execution could not be opened.',retry:'Retry entry',graphUnavailable:'Graph definition unavailable.',skipGraph:'Go to graph',source:`Local PHP SDK · v${releaseVersions.core}`,nodes:'nodes',edges:'edges',traversed:'Traversed',unknown:'Not reported',route:'Path',terminalReached:'Execution complete',readExpected:'The expected state was observed. Another request has not been sent.',readUnchanged:'The previous state is unchanged. No action has been replayed.',diverged:'The observed execution differs from the pending action. You can explicitly adopt the current state.',adopt:'Adopt observed execution',open:'Open current workspace',openNote:'If the previous workspace is no longer accessible, explicitly open the current workspace. This does not confirm the earlier action.',journalError:'The pending action record is unavailable or invalid. No write was sent; explicitly open the current workspace to continue.',localReadError:'The current state could not be read. Try reading it again.',edgeAvailable:'Available',unreportedNote:'Not reported means the current payload does not report availability for that edge.',working:'Working…',edgeDetails:'Edge states',backExecution:'Back to execution',activityJump:'Go to activity'},
 es:{category:'Demo básica 01',title:'Conceptos básicos del grafo',description:'Explora los elementos de un grafo dirigido: empieza en la raíz, recorre aristas y llega a un nodo terminal.',concepts:['Grafo','Raíz','Nodo','Arista','Terminal'],interaction:'Ejecución',graph:'Grafo',activity:'Actividad',current:'Nodo actual',root:'Nodo raíz',node:'Nodo ordinario',terminal:'Nodo terminal',available:'Transiciones disponibles',live:'Ejecución en vivo',structure:'Solo definición del grafo',reset:'Reiniciar',loading:'Cargando la ejecución…',error:'No se ha podido confirmar la ejecución. Consulta el estado actual antes de realizar otra acción.',recover:'Consultar ejecución actual',initialError:'No se ha podido abrir la ejecución.',retry:'Reintentar entrada',graphUnavailable:'Definición del grafo no disponible.',skipGraph:'Ir al grafo',source:`SDK PHP local · v${releaseVersions.core}`,nodes:'nodos',edges:'aristas',traversed:'Recorrida',unknown:'No informada',route:'Recorrido',terminalReached:'Ejecución completada',readExpected:'Se ha observado el estado esperado. No se ha enviado otra acción.',readUnchanged:'El estado anterior no ha cambiado. No se ha reenviado ninguna acción.',diverged:'La ejecución observada no coincide con la acción pendiente. Puedes adoptar expresamente el estado actual.',adopt:'Adoptar ejecución observada',open:'Abrir workspace actual',openNote:'Si el workspace anterior ya no es accesible, abre expresamente el actual. Esto no confirma la acción anterior.',journalError:'El registro de la acción pendiente no está disponible o no es válido. No se ha enviado una escritura; abre expresamente el workspace actual para continuar.',localReadError:'No se ha podido consultar el estado actual. Vuelve a consultarlo.',edgeAvailable:'Disponible',unreportedNote:'No informada significa que el payload actual no informa de la disponibilidad de esa arista.',working:'Procesando…',edgeDetails:'Estado de las aristas',backExecution:'Volver a la ejecución',activityJump:'Ir a la actividad'}
} as const;
type Entry={d:Definition;w:Workspace;r:Run;lang:Locale};
type Recovery={d:Definition;pending:Journal};
type Message='readExpected'|'readUnchanged'|null;
type Fault='uncertain'|'diverged'|'read'|'journal'|null;

export function App(){
 const {lang}=useLocale(),c=copy[lang];
 const [data,setData]=useState<Entry|null>(null);
 const [recovery,setRecovery]=useState<Recovery|null>(null);
 const [busy,setBusy]=useState(true);
 const [fault,setFault]=useState<Fault>(null);
 const [initialFailure,setInitialFailure]=useState(false);
 const [message,setMessage]=useState<Message>(null);
 const latestLang=useRef(lang);latestLang.current=lang;
 const operating=useRef(false);
 const focusNext=useRef(false),nodeHeading=useRef<HTMLHeadingElement>(null);
 async function enter(){
  if(operating.current)return;
  operating.current=true;setBusy(true);setFault(null);setInitialFailure(false);setMessage(null);
  try{
   let pending:Journal|null;
   try{pending=loadJournal();}catch{setFault('journal');return;}
   if(pending){
    // On reload, a pending mutation is never replaced by an automatic start.
    const d=await api.definition();
    if(d.checksum!==pending.checksum){setFault('journal');return;}
    setRecovery({d,pending});setFault('uncertain');return;
   }
   const [d,w]=await Promise.all([api.definition(),api.workspace()]);
   const l=latestLang.current,r=await api.start(d,w,l);
   setData({d,w,r,lang:l});
  }catch{setInitialFailure(true);}
  finally{operating.current=false;setBusy(false);}
 }
 useEffect(()=>{void enter();},[]);
 async function refresh(){
  if(!data||operating.current||recovery)return;
  operating.current=true;setBusy(true);setFault(null);
  try{
   const l=latestLang.current,r=await api.read(data.d,data.w,l);
   setData({...data,r,lang:l});
  }catch{setFault('read');}
  finally{operating.current=false;setBusy(false);}
 }
 useEffect(()=>{if(data&&data.lang!==lang&&!busy&&!fault&&!recovery)void refresh();},[data,lang,busy,fault,recovery]);
 async function mutate(kind:'choose'|'reset',edgeId?:number){
  if(!data||operating.current||fault||recovery||data.lang!==latestLang.current)return;
  operating.current=true;setBusy(true);setMessage(null);
  const d=data.d,w=data.w;
  try{
   const pending={w,checksum:d.checksum,intent:makeIntent(data.r,kind,edgeId)};
   // Persist intent before making any network write.
   try{saveJournal(pending);}catch{setFault('journal');return;}
   setRecovery({d,pending});
   const l=latestLang.current;
   const r=kind==='choose'?await api.choose(d,w,data.r,edgeId!,l):await api.reset(d,w,data.r,l);
   if(outcome(pending.intent,r,d)!=='expected')throw new Error('Unexpected mutation result');
   clearJournal();setRecovery(null);setData({d,w,r,lang:l});focusNext.current=true;
  }catch{setFault('uncertain');}
  finally{operating.current=false;setBusy(false);}
 }
 async function reconcile(adopt=false){
  if(!recovery||operating.current)return;
  operating.current=true;setBusy(true);setMessage(null);
  try{
   const {d,pending}=recovery,w=pending.w,l=latestLang.current;
   const r=await api.read(d,w,l);
   const observed=outcome(pending.intent,r,d);
   if(observed==='diverged'&&!adopt){setFault('diverged');return;}
   clearJournal();setRecovery(null);setData({d,w,r,lang:l});setFault(null);
   setMessage(observed==='expected'?'readExpected':observed==='unchanged'?'readUnchanged':null);
   focusNext.current=true;
  }catch{setFault('uncertain');}
  finally{operating.current=false;setBusy(false);}
 }
 async function openCurrent(){
  if(operating.current)return;
  // Explicitly abandon unresolved intent. This is not a claim that it succeeded.
  try{clearJournal();}catch{setFault('journal');return;}
  setData(null);setRecovery(null);void enter();
 }
 useEffect(()=>{
  if(!busy&&!fault&&data?.lang===lang&&focusNext.current){focusNext.current=false;nodeHeading.current?.focus({preventScroll:true});}
 },[busy,fault,data,lang]);
 useEffect(()=>{document.title=c.title+' · ExecKernel Showcase';},[c.title]);
 const d=data?.d??recovery?.d;
 const r=data&&!fault&&data.lang===lang?data.r:undefined;
 // Last verified state remains visible during a request, then clears if the result is uncertain.
 const model=useMemo(()=>d?liveGraph(d,r):undefined,[d,r]);
 const kind=r?.state.isTerminal?c.terminal:r?.state.nodeId===d?.rootNodeId?c.root:c.node;
 return <DemoShell hero={<DemoHero category={c.category} title={c.title} description={c.description} concepts={c.concepts}/>}>
  <div data-app="graph-basics" className="gb-stage">
   <DidacticCards prefix="gb" interactionTitle={c.interaction} graphTitle={c.graph} activityTitle={c.activity}
    tools={<DemoToolbar><Button onClick={()=>void mutate('reset')} disabled={!r||busy||!!fault||!!recovery}><span aria-hidden="true">↺</span>{c.reset}</Button>{d?<DefinitionTools d={d}/>:null}</DemoToolbar>}
    instructions={<Instructions/>}
    didacticTitle={teaching[lang].conceptTitle}
    history={r&&!fault&&!recovery&&!busy?r.state.history:undefined} pathTestId="gb-route"
    mobileJumps={<div className="gb-mobile-jumps"><a className="gb-graph-link" href="#demo-graph-title">{c.skipGraph} <span aria-hidden="true">↓</span></a><a className="gb-graph-link" href="#demo-activity-title">{c.activityJump} <span aria-hidden="true">↓</span></a></div>}
    didactic={<><Concepts/>{r?.state.isTerminal?<div className="ek-didactic-terminal-note"><TerminalExplanation r={r}/></div>:<p className="gb-note">{teaching[lang].noConditions}</p>}<div className="gb-preview-line"><span>{c.source}</span></div></>}
    interaction={<>

     {initialFailure?<div className="gb-error"><Notice error>{c.initialError}</Notice><Button onClick={()=>void enter()}>{c.retry}</Button></div>:null}
     {fault?<div className="gb-error">
       <Notice error>{fault==='diverged'?c.diverged:fault==='journal'?c.journalError:fault==='read'?c.localReadError:c.error}</Notice>
       {fault!=='journal'?<Button onClick={()=>void (recovery?reconcile():data?refresh():enter())} disabled={busy}>{c.recover}</Button>:null}
       {fault==='diverged'?<Button onClick={()=>void reconcile(true)} disabled={busy}>{c.adopt}</Button>:null}
       <p className="gb-note">{c.openNote}</p><Button onClick={()=>void openCurrent()} disabled={busy}>{c.open}</Button>
     </div>:null}
     {busy?<p role="status" className="gb-loading">{data?c.working:c.loading}</p>:null}
     {message&&!fault?<Notice>{c[message]}</Notice>:null}
     {r?<div className="gb-state" data-testid="gb-current" aria-busy={busy}>
      <p className="gb-label">{c.current}</p><div className={'gb-node'+(r.state.isTerminal?' gb-node-terminal':'')}><span className="gb-node-id">#{r.state.nodeId}</span><div><h3 ref={nodeHeading} tabIndex={-1}>{r.title}</h3>{r.title!==kind?<p>{kind}</p>:null}</div></div>
      {r.state.isTerminal?<div className="gb-terminal-message"><strong>{c.terminalReached}</strong></div>:<div className="gb-transitions"><h3>{c.available}</h3><ul>{r.edges.map(e=><li key={e.id}><Button className="gb-edge-button" disabled={busy||!!recovery} onClick={()=>void mutate('choose',e.id)} data-edge-id={e.id}><span className="gb-edge-id">#{e.id}</span><span>{e.label}</span><span aria-hidden="true" className="gb-edge-arrow">→</span></Button></li>)}</ul></div>}
     </div>:null}


    </>}
    graph={<><div className="gb-graph-caption"><strong>{r?c.live:c.structure}</strong><span>{d?d.graph.nodes.length+' '+c.nodes+' · '+d.graph.edges.length+' '+c.edges:''}</span></div>
     {model?<div className="gb-graph-preview"><Suspense fallback={<p role="status">{c.loading}</p>}><LiveCanvas model={model}/></Suspense></div>:<div className="gb-graph-empty">{busy?c.loading:c.graphUnavailable}</div>}
     {d?<details className="gb-edge-details"><summary>{c.edgeDetails}</summary><ul className="gb-graph-structure" aria-label={c.structure}>{d.graph.edges.map(e=>{
      const observation=edgeObservation(r,e.id);
      return <li key={e.id} data-testid={'gb-edge-'+e.id}><span className="gb-structure-id">#{e.id}</span><span>{e.fromNode} → {e.toNode}</span><span className={'gb-structure-status gb-status-'+(observation.traversed?'traversed':observation.availability)}>{observation.traversed?c.traversed:observation.availability==='available'?c.edgeAvailable:c.unknown}</span></li>;
     })}</ul><p className="gb-note">{c.unreportedNote}</p></details>:null}
     <a className="gb-graph-link" href="#demo-interaction-title">{c.backExecution} <span aria-hidden="true">↑</span></a></>}
    activity={<ActivityPanel d={d} r={r}/>}/>
  </div>
 </DemoShell>;
}
