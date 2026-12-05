import {useCallback,useMemo} from 'react';
import {useLocale} from '../shared/ui/locale';
import {CodeViewer} from '../shared/ui/CodeViewer';
import {activity,teaching} from './didactic';
import {source,sourceFiles,implementationSource,type Definition,type Run} from './api';

export function Instructions(){
 const {lang}=useLocale(),t=teaching[lang];
 return <p className="ek-didactic-instruction">{t.tryText}</p>;
}
export function Concepts(){
 const {lang}=useLocale(),t=teaching[lang];
 return <div className="qp-concepts ek-didactic-concepts"><dl>{t.concepts.map(([title,detail])=><div key={title}><dt>{title}</dt><dd>{detail}</dd></div>)}</dl></div>;
}
export function ActivityPanel({d,r}:{d?:Definition;r?:Run}){
 const {lang}=useLocale(),t=teaching[lang];
 if(!d||!r)return <p className="qp-note" data-testid="qp-activity-unavailable">{t.unavailable}</p>;
 const entries=activity(d,r,lang);
 return <section className="qp-activity" aria-label={t.activity}>
  <p className="qp-note qp-history-count">{t.latest} · {entries.length}</p>
  <ol className="qp-activity-list" data-testid="qp-activity-list" reversed start={entries.length} tabIndex={0} aria-label={t.activity}>
   {entries.map(e=><li key={e.ordinal} value={e.ordinal} data-kind={e.kind} data-element-id={e.id}>
    <span className={'qp-activity-icon qp-activity-'+e.kind} aria-hidden="true">{e.kind==='edge'?'→':e.kind==='terminal'?'✓':'◎'}</span>
    <div><strong>{e.title}</strong><p><bdi>{e.detail}</bdi></p></div>
   </li>)}
  </ol><p className="qp-note">{t.origin}</p>
 </section>;
}
export function DefinitionTools({d}:{d:Definition}){
 const {lang}=useLocale(),t=teaching[lang];
 const json=useCallback(async()=>(await source(d)).json,[d]);
 const dsl=useCallback(async()=>(await source(d)).dsl,[d]);
 const files=useMemo(()=>sourceFiles.map(name=>({label:name,load:()=>implementationSource(d,name),language:name.endsWith('.json')?'json' as const:'php' as const})),[d]);
 return <>
  <CodeViewer label="Graph JSON" title={lang==='es'?'Definición JSON del grafo':'Graph JSON'} language="json" description={lang==='es'?'Fixture bilingüe exacto cargado por el SDK; no contiene output terminal declarado.':'Exact bilingual fixture loaded by the SDK; no declared terminal output.'} load={json}/>
  <CodeViewer label="FlowDSL" title="FlowDSL" language="flowdsl" description={lang==='es'?'La misma definición bilingüe, generada por el exportador canónico RC2. El output dinámico procede del hook.':'The same bilingual definition from the canonical RC2 exporter. The dynamic output comes from the hook.'} load={dsl}/>
  <CodeViewer label="Source code" title={t.sourceTitle} language="json" description={t.sourceDescription} load={files[0]!.load} files={files}/>
 </>;
}
