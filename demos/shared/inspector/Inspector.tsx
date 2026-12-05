import type {GraphPresentation} from './GraphView';
import {useState,useEffect,lazy,Suspense} from 'react';
import {type InspectorModel,parseInspection} from '../contracts/inspection';
import {useLocale,type MessageKey} from '../ui/locale';
import {Button,Panel,Notice,Status} from '../ui/primitives';
const GraphView=lazy(()=>import('./GraphView').then(m=>({default:m.GraphView})));
import './inspector.css';

type Tab='graph'|'state'|'context'|'history'|'results'|'diagnostics';
const tabs:Tab[]=['graph','state','context','history','results','diagnostics'];
function InfoRow({label,value}:{label:string;value:string|number}){return <div className="ek-info-row"><dt>{label}</dt><dd>{value}</dd></div>;}
function DataView({model,tab,presentation}:{model:InspectorModel;tab:Tab;presentation?:GraphPresentation}){
  const {t}=useLocale();const s=model.session;
  if(tab==='graph')return <Suspense fallback={<Notice>{t('loading')}</Notice>}><GraphView model={model} presentation={presentation}/></Suspense>;
  if(tab==='diagnostics')return <><dl className="ek-info"><InfoRow label={t('engine')} value={t(model.mode==='local'?'modeLocal':'modeRemote')}/><InfoRow label={t('provenance')} value={t(model.provenance==='isolated-sample'?'rootSample':model.provenance==='sdk-inspect'?'graphOnly':'state')}/></dl><Notice>{t('noRules')}</Notice></>;
  if(!s)return <Notice>{t('noData')} {t('noSession')}</Notice>;
  if(tab==='state')return <><dl className="ek-info"><InfoRow label={t('graphCode')} value={model.graphCode}/><InfoRow label={t('current')} value={s.nodeId}/><InfoRow label={t('status')} value={t(s.isTerminal?'terminal':'current')}/><InfoRow label={t('version')} value={s.graphVersion??t('unknown')}/>{s.title&&<InfoRow label={t('node')} value={s.title}/>}</dl>{s.edges&&<div className="ek-edge-list">{s.edges.map(e=><div key={e.id}><strong>#{e.id}</strong><Status kind={e.availability==='available'?'success':e.availability==='blocked'?'error':e.availability==='pending'?'warning':'neutral'}>{t(e.availability??'unknown')}</Status>{e.disabledReason&&<small>{e.disabledReason}</small>}</div>)}</div>}</>;
  if(tab==='context')return s.context&&Object.keys(s.context).length?<dl className="ek-info">{Object.entries(s.context).map(([k,v])=><InfoRow key={k} label={k} value={JSON.stringify(v)}/>)}</dl>:<Notice>{t('noContext')}</Notice>;
  if(tab==='history')return s.history?<dl className="ek-info">{s.history.nodes&&<InfoRow label={t('node')} value={s.history.nodes.map(n=>'#'+n).join(' → ')||'[]'}/>} {s.history.edges&&<InfoRow label={t('edge')} value={s.history.edges.map(n=>'#'+n).join(' → ')||'[]'}/>}</dl>:<Notice>{t('noHistory')}</Notice>;
  if(tab==='results')return s.outputs?.length?<div className="ek-output-list">{s.outputs.map((o,i)=><article key={i}><Status kind="success">{o.type}</Status>{o.label&&<h3>{o.label}</h3>}{o.content&&<p>{o.content}</p>}{o.url&&<code>{o.url}</code>}{o.lang&&<small>{o.lang}</small>}</article>)}</div>:<Notice>{t('noOutputs')}</Notice>;
  return null;
}
/** Reusable renderer. It receives a sanitized, contract-derived model; no engine operations. */
export function InspectorBody({model,presentation}:{model:InspectorModel;presentation?:GraphPresentation}){
  const {t}=useLocale();const [tab,setTab]=useState<Tab>('graph');
  const visibleTabs= model.session?tabs:tabs.filter(k=>k==='graph'||k==='diagnostics');
  const selected=visibleTabs.includes(tab)?tab:'graph';
  return <div className="ek-inspector" data-testid="inspector-body">
    <div className="ek-inspector-meta"><Status>{t(model.mode==='local'?'modeLocal':'modeRemote')}</Status><code>{model.graphCode}</code></div>
    <div className="ek-provenance" data-provenance={model.provenance}>{model.provenance==='isolated-sample'?t('sample'):model.provenance==='sdk-inspect'?t('graphOnly'):t('state')}</div>
    <div className="ek-tabs" role="group" aria-label={t('inspector')}>{visibleTabs.map(k=><button key={k} type="button" aria-pressed={selected===k} data-tab={k} onClick={()=>setTab(k)}>{t(k as MessageKey)}</button>)}</div>
    {!model.session&&<Notice>{t('noSession')}</Notice>}
    <DataView model={model} tab={selected} presentation={presentation}/>
  </div>;
}
/** Temporary preparation connection. Replaced by each business app's own session projection. */
export function PreparationInspector({base,mode}:{base:string;mode:'local'|'remote'}){
  const {t,lang}=useLocale();const [open,setOpen]=useState(false);
  const [sample,setSample]=useState<'root'|'terminal'>('root');
  const [model,setModel]=useState<InspectorModel|null>(null);
  const [error,setError]=useState(false);const [attempt,retry]=useState(0);
  useEffect(()=>{
    if(!open)return;
    const controller=new AbortController();setModel(null);setError(false);
    const query=new URLSearchParams({lang,sample});
    fetch(base+'api/inspection?'+query.toString(),{signal:controller.signal,credentials:'same-origin',cache:'no-store'})
      .then(r=>{if(!r.ok)throw new Error('Inspection failed');return r.json();})
      .then((value:unknown)=>{if(!controller.signal.aborted)setModel(parseInspection(value,['score']));})
      .catch(()=>{if(!controller.signal.aborted)setError(true);});
    return ()=>controller.abort();
  },[open,base,lang,sample,attempt]);
  return <Panel open={open} onOpenChange={setOpen} trigger={<Button className="ek-open-inspector">{t('previewButton')} <span aria-hidden="true">↗</span></Button>} title={t('inspector')} description={t('preview')}>
    {mode==='local'&&<div className="ek-sample-switch" role="group" aria-label={t('sample')}><Button aria-pressed={sample==='root'} onClick={()=>setSample('root')}>{t('sampleBefore')}</Button><Button aria-pressed={sample==='terminal'} onClick={()=>setSample('terminal')}>{t('sampleAfter')}</Button></div>}
    {error?<><Notice error>{t('failed')}</Notice><Button onClick={()=>retry(x=>x+1)}>{t('retry')}</Button></>:model?<InspectorBody model={model}/>:<Notice>{t('loading')}</Notice>}
  </Panel>;
}
