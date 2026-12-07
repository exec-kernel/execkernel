import {useEffect,useState} from 'react';
import {useLocale} from './locale';
import './showcase-header.css';

type Theme = 'auto' | 'light' | 'dark';
const themeKey = 'starlight-theme';
function initialTheme(): Theme {
  try {
    const saved=localStorage.getItem(themeKey);
    if(saved==='light'||saved==='dark')return saved;
  } catch {}
  return 'auto';
}
export function ShowcaseHeader({skipTarget,portal=false}:{skipTarget:string;portal?:boolean}){
  const {t,lang,setLanguage}=useLocale(),es=lang==='es';
  const [theme,setTheme]=useState<Theme>(initialTheme);
  const [systemDark,setSystemDark]=useState(()=>matchMedia('(prefers-color-scheme: dark)').matches);
  const effective=theme==='auto'?(systemDark?'dark':'light'):theme;
  useEffect(()=>{
    const media=matchMedia('(prefers-color-scheme: dark)');
    const update=()=>setSystemDark(media.matches);
    media.addEventListener('change',update);
    update();
    return ()=>media.removeEventListener('change',update);
  },[]);
  useEffect(()=>{
    document.documentElement.dataset.showcaseTheme=effective;
    try{localStorage.setItem(themeKey,theme==='auto'?'':theme);}catch{}
  },[theme,effective]);
  return <div className="ek-global" data-theme={effective}>
    <a className="ek-global-skip" href={'#'+skipTarget}>{es?'Saltar al contenido':'Skip to content'}</a>
    <div className="ek-global-frame"><header className="ek-global-header">
      <a className="ek-global-brand" href={'https://execkernel.org/'+(es?'es/':'')}><img src="/favicon.svg" width="36" height="36" alt=""/><span>ExecKernel</span></a>
      <nav className="ek-global-nav" aria-label={es?'Navegación principal':'Main navigation'}>
        <a href={'https://docs.execkernel.org/'+(es?'es/':'')}>{es?'Documentación':'Documentation'}</a>
        <a href={'/?lang='+lang} aria-current={portal?'page':'location'} aria-label={portal?undefined:t('back')}>Showcase</a>
        <a className="ek-global-github" href="https://github.com/exec-kernel" aria-label="GitHub" title="GitHub"><svg width="19" height="19" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 .75a11.25 11.25 0 0 0-3.56 21.92c.56.1.77-.24.77-.54v-2.1c-3.13.68-3.79-1.33-3.79-1.33-.51-1.3-1.25-1.65-1.25-1.65-1.03-.7.08-.69.08-.69 1.14.08 1.74 1.16 1.74 1.16 1 1.73 2.64 1.23 3.28.94.1-.73.39-1.23.71-1.51-2.5-.29-5.12-1.25-5.12-5.57 0-1.23.44-2.24 1.16-3.03-.12-.28-.5-1.43.11-2.98 0 0 .95-.3 3.1 1.16a10.7 10.7 0 0 1 5.64 0c2.15-1.46 3.09-1.16 3.09-1.16.61 1.55.23 2.7.11 2.98.72.79 1.16 1.8 1.16 3.03 0 4.33-2.63 5.28-5.14 5.56.41.35.77 1.04.77 2.1v3.09c0 .3.2.65.78.54A11.25 11.25 0 0 0 12 .75Z"/></svg></a>
      </nav>
      <div className="ek-global-preferences">
        <label className="ek-global-theme">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3M5 5l2 2m10 10 2 2M5 19l2-2M17 7l2-2"/></svg>
          <select aria-label={es?'Apariencia':'Appearance'} value={theme} onChange={e=>setTheme(e.target.value as Theme)}>
            <option value="auto">Auto</option><option value="light">{es?'Claro':'Light'}</option><option value="dark">{es?'Oscuro':'Dark'}</option>
          </select>
          <svg className="ek-global-chevron" width="12" height="12" viewBox="0 0 16 16" fill="none" stroke="currentColor" strokeWidth="1.5" aria-hidden="true"><path d="m4 6 4 4 4-4"/></svg>
        </label>
        <div className="ek-global-language" role="group" aria-label={t('language')}>
          {(['en','es'] as const).map(l=><button key={l} type="button" lang={l} aria-pressed={lang===l} onClick={()=>setLanguage(l)}>{l.toUpperCase()}</button>)}
        </div>
      </div>
    </header></div>
  </div>;
}
