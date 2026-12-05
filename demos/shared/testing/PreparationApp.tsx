import type {CSSProperties} from 'react';
import {LocaleProvider,LanguageSwitch,useLocale} from '../ui/locale';
import {getDemo} from '../ui/catalog';
import {PreparationInspector} from '../inspector/Inspector';
import {Status} from '../ui/primitives';
import '../ui/primitives.css';
import './preparation.css';

function Preview({id}:{id:string}){
 const {t}=useLocale();const demo=getDemo(id);
 return <main data-app={id} className="prep-app" style={{'--ek-accent':demo.accent} as CSSProperties}>
  <header className="prep-header"><a href="/">{t('back')}</a><LanguageSwitch/></header>
  <section className="prep-main"><p className="prep-index">EXECKERNEL / D{demo.code}</p><h1>{t(demo.title)}</h1>
    <p className="prep-description">{t(demo.description)}</p><Status>{t('inDevelopment')}</Status>
    <div className="prep-preview"><h2>{t('unfinished')}</h2><p>{t('unfinishedBody')}</p>
    <PreparationInspector base={demo.path} mode={demo.mode}/></div>
  </section>
 </main>;
}
export function PreparationApp({id}:{id:string}){return <LocaleProvider><Preview id={id}/></LocaleProvider>;}
