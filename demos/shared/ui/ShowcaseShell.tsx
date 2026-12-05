import type {ReactNode} from 'react';
import {LanguageSwitch,useLocale} from './locale';

export function ShowcaseLogo({size=32}:{size?:number}) {
  return <svg width={size} height={size} viewBox="0 0 32 32" fill="none" aria-hidden="true"><rect x="2" y="2" width="28" height="28" rx="8" fill="#1e4fd4"/><path d="M8 16h7m0 0 6-7m-6 7 6 7" stroke="white" strokeWidth="2" strokeLinecap="round"/><circle cx="8" cy="16" r="2.5" fill="white"/><circle cx="21" cy="9" r="2.5" fill="white"/><circle cx="21" cy="23" r="2.5" fill="white"/></svg>;
}
export function ShowcaseHeader(){
  const {t,lang}=useLocale();
  return <header className="ek-showcase-header">
    <a className="ek-showcase-skip" href="#demo-main">{lang==='es'?'Saltar al contenido':'Skip to content'}</a>
    <a className="ek-showcase-brand" href="/"><ShowcaseLogo/><span>ExecKernel<small>SHOWCASE</small></span></a>
    <div className="ek-showcase-actions"><a className="ek-showcase-back" href="/"><span aria-hidden="true">←</span> {t('back')}</a><LanguageSwitch/></div>
  </header>;
}
export function DemoHero({category,title,description,concepts}:{category:string;title:string;description:string;concepts?:readonly string[]}){
  const {lang}=useLocale();
  return <section className="ek-demo-hero" aria-labelledby="demo-title">
    <p className="ek-demo-category">{category}</p>
    <h1 id="demo-title">{title}</h1>
    <p className="ek-demo-description">{description}</p>
    {concepts?.length?<ul className="ek-demo-concepts" aria-label={lang==='es'?'Conceptos':'Concepts'}>{concepts.map(concept=><li key={concept}>{concept}</li>)}</ul>:null}
  </section>;
}
/** App demos can reuse the header/hero without using the split layout. */
export function DemoShell({hero,children}:{hero:ReactNode;children:ReactNode}){
  return <div className="ek-showcase-shell"><ShowcaseHeader/><main id="demo-main" tabIndex={-1}>{hero}{children}</main></div>;
}
export function DemoSplit({interaction,tools,graph,activity,interactionTitle,graphTitle,activityTitle}:{interaction:ReactNode;tools?:ReactNode;graph:ReactNode;activity:ReactNode;interactionTitle:string;graphTitle:string;activityTitle:string}){
  return <div className="ek-demo-split">
    <section className="ek-demo-card ek-demo-interaction" aria-labelledby="demo-interaction-title">
      <div className="ek-demo-card-heading"><h2 id="demo-interaction-title" tabIndex={-1}>{interactionTitle}</h2></div>
      <div className="ek-demo-card-body">{interaction}</div>
    </section>
    <div className="ek-demo-visual">
      <section className="ek-demo-card ek-demo-graph" aria-labelledby="demo-graph-title">
        <div className="ek-demo-card-heading"><h2 id="demo-graph-title" tabIndex={-1}>{graphTitle}</h2>{tools}</div>
        <div className="ek-demo-card-body">{graph}</div>
      </section>
      <section className="ek-demo-card ek-demo-activity" aria-labelledby="demo-activity-title">
        <div className="ek-demo-card-heading"><h2 id="demo-activity-title" tabIndex={-1}>{activityTitle}</h2></div>
        <div className="ek-demo-card-body">{activity}</div>
      </section>
    </div>
  </div>;
}
/** Render only real tools. The slots are filled by each demo as capabilities arrive. */
export function DemoToolbar({children}:{children:ReactNode}){
  const {lang}=useLocale();
  return <div className="ek-demo-toolbar" role="group" aria-label={lang==='es'?'Herramientas de la demo':'Demo tools'}>{children}</div>;
}
