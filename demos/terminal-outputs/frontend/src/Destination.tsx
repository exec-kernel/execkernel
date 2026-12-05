import {useEffect} from 'react';
import {DemoShell,DemoHero} from '../shared/ui/ShowcaseShell';
import {useLocale} from '../shared/ui/locale';
import {copy} from './copy';

// Static local destination: no workspace/start API calls and no engine effect.
export function Destination(){
 const {lang}=useLocale(),c=copy[lang];
 useEffect(()=>{document.title=c.destinationTitle+' · ExecKernel Showcase';},[c.destinationTitle]);
 return <DemoShell hero={<DemoHero category={c.category} title={c.destinationTitle} description={c.destinationDescription}/>}>
  <section className="to-destination ek-demo-card" aria-label={c.destinationTitle} data-testid="to-destination">
   <span className="to-destination-mark" aria-hidden="true">✓</span>
   <p>{c.destinationNote}</p>
   <code>/terminal-outputs/destination/</code>
   <a className="to-return" href="/terminal-outputs/"><span aria-hidden="true">←</span> {c.returnDemo}</a>
  </section>
 </DemoShell>;
}
