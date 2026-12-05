import React from 'react';
import {createRoot} from 'react-dom/client';
import {LocaleProvider,LanguageSwitch,useLocale} from '../shared/ui/locale';
import {type AppId} from '../shared/ui/catalog';
import {ShowcaseLogo} from '../shared/ui/ShowcaseShell';
import {basic,advanced,confirmedApps,portalCopy,type CatalogEntry} from './catalogV2';
import './styles.css';
import '../shared/ui/primitives.css';

function Artwork({id}:{id:AppId}) {
  return <svg className="card-art" viewBox="0 0 300 128" role="presentation" aria-hidden="true">
    <defs><pattern id={'grid-'+id} width="20" height="20" patternUnits="userSpaceOnUse"><path d="M20 0H0v20" fill="none" stroke="currentColor" strokeOpacity=".07"/></pattern></defs>
    <rect width="300" height="128" fill={'url(#grid-'+id+')'}/>
    {id==='technical-support'&&<>
      <rect x="35" y="23" width="138" height="80" rx="9" fill="#fff" stroke="#bcd4ff"/>
      <circle cx="53" cy="41" r="5" fill="#2563eb"/><path d="M65 41h72M49 56h103" stroke="#b6c8e4" strokeWidth="5" strokeLinecap="round"/>
      <rect x="49" y="69" width="50" height="21" rx="4" fill="#2563eb"/><rect x="105" y="69" width="52" height="21" rx="4" fill="#dbeafe"/>
      <rect x="199" y="64" width="66" height="32" rx="5" fill="#193e79"/><path d="M204 64V44m56 20V44" stroke="#193e79" strokeWidth="3" strokeLinecap="round"/>
      <path d="M218 50q14-14 28 0m-24 6q10-9 20 0" stroke="#2563eb" strokeWidth="2" fill="none"/><circle cx="232" cy="60" r="2" fill="#2563eb"/>
      {[212,221,230].map(x=><circle key={x} cx={x} cy="83" r="2.5" fill="#86efac"/>)}
    </>}
    {id==='returns-center'&&<>
      <rect x="38" y="23" width="224" height="83" rx="10" fill="#fff" stroke="#c5dfd1"/>
      <rect x="49" y="34" width="63" height="61" rx="6" fill="#e0eee6"/>
      <path d="M62 52l19-9 19 9v24l-19 10-19-10zM62 52l19 9 19-9M81 61v25" fill="#b8d8c4" stroke="#458267" strokeWidth="1.4"/>
      <path d="M125 41h102m-102 11h65" stroke="#9caea3" strokeWidth="4" strokeLinecap="round"/>
      <rect x="124" y="62" width="100" height="14" rx="7" fill="#d5f2e1"/><circle cx="134" cy="69" r="4" fill="#16845c"/><path d="M143 69h72" stroke="#16845c" strokeWidth="2"/>
      <rect x="124" y="83" width="66" height="12" rx="4" fill="#16845c"/><rect x="195" y="83" width="55" height="12" rx="4" fill="#e7ede9"/>
    </>}
    {id==='product-configurator'&&<>
      <rect x="39" y="19" width="80" height="96" rx="7" fill="#292540" stroke="#b8a1ed"/><rect x="48" y="27" width="62" height="78" rx="5" fill="#1d1a2d"/>
      {[43,66,89].map(y=><g key={y}><circle cx="79" cy={y} r="9" fill="#453b65" stroke="#bca7ff" strokeWidth="2"/><circle cx="79" cy={y} r="3" fill="#af9cee"/></g>)}
      {['#8270c3','#9d88e2','#6550a7'].map((c,i)=><g key={c}><rect x="135" y={24+i*28} width="126" height="22" rx="5" fill="#302944" stroke="#6c5a9d"/><rect x="145" y={31+i*28} width="12" height="8" rx="2" fill={c}/><path d={`M166 ${35+i*28}h60`} stroke="#bbafd6" strokeWidth="3"/><circle cx="249" cy={35+i*28} r="3" fill="#bda7f5"/></g>)}
    </>}
    {id==='booking-assistant'&&<>
      <rect x="30" y="20" width="240" height="90" rx="9" fill="#fff" stroke="#b8dedc"/><path d="M44 34h77" stroke="#428b8a" strokeWidth="4" strokeLinecap="round"/>
      {Array.from({length:28},(_,i)=><rect key={i} x={43+i%7*15} y={46+Math.floor(i/7)*13} width="11" height="9" rx="3" fill={i===10?'#09858a':'#e2f0ef'}/>)}
      <path d="M158 30v67" stroke="#d7eae9"/>
      {[0,1,2].map(i=><g key={i}><rect x="172" y={36+i*20} width="81" height="15" rx="4" fill={i===1?'#09858a':'#e6f3f2'}/><path d={`M182 ${43+i*20}h37`} stroke={i===1?'white':'#69a5a4'} strokeWidth="3"/></g>)}
    </>}
  </svg>;
}
function App(){
 const {t,lang}=useLocale(),c=portalCopy[lang];
 const planCard=(d:CatalogEntry)=><a key={d.id} className="demo-card card-pilot" href={d.path} data-demo={d.id}><div className="card-body"><div className="card-meta"><span className="slot-id">{d.id}</span><span className="ready-label">{d.id==='B01'?c.pilot:c.available}</span></div><h3>{d.title[lang]}</h3><p>{d.description[lang]}</p><div className="card-link">{c.open}<span aria-hidden="true">↗</span></div></div></a>;
 return <main data-app="showcase" className="portal">
  <header className="masthead"><a className="brand" href="/"><ShowcaseLogo/><span>ExecKernel<small>SHOWCASE</small></span></a><div className="mast-actions"><a href="https://github.com/exec-kernel/execkernel" className="source-link">{t('source')} ↗</a><LanguageSwitch/></div></header>
  <section className="hero"><div className="hero-copy"><p className="eyebrow">{c.tag}</p><h1>{c.title}</h1><p className="intro">{c.description}</p><a className="hero-cta" href="#applications">{c.cta} <span aria-hidden="true">↓</span></a></div>
    <div className="hero-visual" aria-hidden="true"><svg viewBox="0 0 400 255"><defs><pattern id="hero-grid" width="25" height="25" patternUnits="userSpaceOnUse"><path d="M25 0H0v25" fill="none" stroke="#a6bfef" strokeOpacity=".28"/></pattern></defs><rect width="400" height="255" rx="14" fill="url(#hero-grid)"/><path d="M200 52v38m0 48v27H80v25m120-25v25m0-25h120v25" stroke="#7197e6" strokeWidth="2.5" fill="none" strokeLinecap="round"/><path d="M200 52v38" stroke="#1d4ed8" strokeWidth="3"/><circle cx="200" cy="38" r="15" fill="#dce8ff" stroke="#83a5ea"/><rect x="111" y="90" width="178" height="48" rx="10" fill="#2056d9"/><text x="200" y="110" fill="white" fontSize="12" fontWeight="700" textAnchor="middle">ExecKernel</text><text x="200" y="125" fill="#c7dcff" fontSize="10" textAnchor="middle">{t('graphStructure')}</text>{[80,200,320].map((x,i)=><g key={x}><rect x={x-43} y="190" width="86" height="40" rx="8" fill="white" stroke="#9fb9e9"/><circle cx={x} cy="204" r="4" fill={['#14835e','#1e4fd4','#a04ca8'][i]}/><path d={`M${x-23} 218h46`} stroke="#a6b9d7" strokeWidth="3" strokeLinecap="round"/></g>)}</svg></div>
  </section>
  <div id="applications" className="applications">
   <div className="catalog-intro">{c.phase}</div>
   <section className="catalog-section" aria-labelledby="basic-title" data-catalog="basic">
    <div className="section-heading"><h2 id="basic-title">{c.basic}</h2><p>{c.basicDesc}</p></div>
    <div className="app-grid">{basic.map(planCard)}</div>
   </section>
   <section className="catalog-section" aria-labelledby="advanced-title" data-catalog="advanced">
    <div className="section-heading"><h2 id="advanced-title">{c.advanced}</h2><p>{c.advancedDesc}</p></div>
    <div className="app-grid">{advanced.map(planCard)}</div>
   </section>
   <section className="catalog-section" aria-labelledby="app-title" data-catalog="app">
    <div className="section-heading"><h2 id="app-title">{c.app}</h2><p>{c.appDesc}</p></div>
    <div className="app-grid">{confirmedApps.map((d,i)=><a key={d.id} className={'demo-card card-'+d.id} href={d.path} data-demo={d.id} data-slot={'APP0'+(i+1)} style={{'--accent':d.accent} as React.CSSProperties}>
     <div className="card-cover"><span className="card-index">APP0{i+1}</span><Artwork id={d.id}/></div><div className="card-body"><div className="card-meta"><span className="mode"><i/>{t(d.mode)}</span><span className="ready-label">{t('ready')}</span></div><h3>{t(d.title)}</h3><p>{t(d.description)}</p><div className="card-focus">{t(d.focus)}</div><div className="card-link">{t('explore')} <span aria-hidden="true">↗</span></div></div>
    </a>)}</div>
   </section>
  </div><footer><span>{t('footer')}</span><span>v0.2.0</span></footer>
 </main>;
}
const root=document.getElementById('root');
if(!root)throw new Error('Missing application root');
createRoot(root).render(<React.StrictMode><LocaleProvider><App/></LocaleProvider></React.StrictMode>);
