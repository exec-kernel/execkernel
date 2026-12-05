import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync,readFileSync} from 'node:fs';
import {join,resolve} from 'node:path';
import {pathToFileURL} from 'node:url';
const path='/chart-lab/',prefix=path+'api/',evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
const q=(p:Page)=>p.locator('#cl-quantity');
const choose=(p:Page)=>p.getByTestId('cl-choose');
const dl=(p:Page)=>p.getByTestId('cl-download');
const rows=(p:Page)=>p.getByTestId('cl-activity-list').locator('li');
const current=(p:Page)=>p.getByTestId('cl-current');
const server=async(p:Page,lang='en')=>{const r=await p.request.get(prefix+'run?lang='+lang);expect(r.ok(),await r.text()).toBe(true);return (await r.json()).run;};
const rootHistory=['root:10'];
const historyAt=(n:number)=>Array.from({length:2*n+1},(_,i)=>i===0?'root:10':i%2?'edge:'+([101,201,301,401][(i-1)/2]):(i===8?'terminal:90':'node:'+([20,30,40][i/2-1]))).reverse();
async function history(p:Page,n:number){await expect.poll(()=>rows(p).evaluateAll(es=>es.map(e=>e.getAttribute('data-kind')+':'+e.getAttribute('data-element-id')))).toEqual(historyAt(n));}
async function open(p:Page){
 await p.addInitScript(()=>{if(!localStorage.getItem('execkernel-showcase-language'))localStorage.setItem('execkernel-showcase-language','en');});
 await p.goto(path);await expect(current(p)).toBeVisible();await history(p,0);
}
async function commit(p:Page,v:number,i:number){
 await q(p).fill(String(v));await expect(choose(p)).toBeEnabled();await choose(p).click();await history(p,i+1);
}
async function finish(p:Page,values=[120,280,190,260]){
 for(const [i,v] of values.entries())await commit(p,v,i);
}
async function mode(p:Page,m:'plugin'|'base'){
 await p.getByTestId('cl-mode-'+m).click();await p.getByTestId('cl-confirm-reset').click();
 await expect(p.getByTestId('cl-mode-'+m)).toHaveAttribute('aria-pressed','true');await history(p,0);
}
async function shot(p:Page,name:string,fullPage=true){if(evidence){mkdirSync(evidence,{recursive:true});await p.screenshot({path:join(evidence,'a02-c-'+name+'.png'),fullPage});}}
async function axe(p:Page,name:string){
 const report=await new AxeBuilder({page:p}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence){mkdirSync(evidence,{recursive:true});writeFileSync(join(evidence,'a02-c-'+name+'-axe.json'),JSON.stringify(report.violations,null,2));}
 expect(report.violations).toEqual([]);
}
async function download(p:Page,file:string){
 await expect(dl(p)).toBeEnabled();
 const pending=p.waitForEvent('download');await dl(p).click();const d=await pending;
 expect(d.suggestedFilename()).toBe('chart-lab.svg');await d.saveAs(file);
 return readFileSync(file,'utf8');
}
async function parseSvg(p:Page,svg:string){
 return p.evaluate(xml=>{
  const doc=new DOMParser().parseFromString(xml,'image/svg+xml'),root=doc.documentElement;
  const geometry=(node:Element|null)=>[...node?.querySelectorAll('line,path,text')??[]].map(e=>[e.localName,...['x','y','x1','y1','x2','y2','d','transform'].map(k=>e.getAttribute(k)),e.textContent]);
  return {name:root.localName,ns:root.namespaceURI,lang:root.getAttribute('xml:lang'),width:root.getAttribute('width'),height:root.getAttribute('height'),
   text:root.textContent,bar:geometry(doc.querySelector('[data-chart=bar]')),pie:geometry(doc.querySelector('[data-chart=pie]')),
   forbidden:doc.querySelectorAll('parsererror,script,foreignObject,image,use,a,iframe,style').length,
   external:[...doc.querySelectorAll('*')].flatMap(e=>[...e.attributes]).filter(a=>/^(?:href|xlink:href|on\w+)$/i.test(a.name)||/url\s*\(|https?:\/\//i.test(a.value)&&a.name!=='xmlns').map(a=>a.name),
   barPaint:[...doc.querySelectorAll('[data-chart=bar] line')].map(e=>e.getAttribute('stroke')),piePaint:[...doc.querySelectorAll('[data-chart=pie] path')].map(e=>e.getAttribute('stroke'))};
 },svg);
}
test('A02 C: terminal download preserves actual chart geometry and opens offline',async({page,context},info)=>{
 await open(page);await expect(dl(page)).toHaveCount(0);let downloads=0;
 page.on('download',()=>downloads++);
 await finish(page);await expect(dl(page)).toBeEnabled();expect(downloads).toBe(0);
 const before=await server(page);let writes=0,requests=0;
 page.on('request',req=>{if(req.url().includes(prefix)){requests++;if(req.method()==='POST')writes++;}});
 const geometry=await page.evaluate(()=>{
  const g=(kind:string)=>[...document.querySelectorAll('[data-testid=cl-'+kind+'] svg line,[data-testid=cl-'+kind+'] svg path,[data-testid=cl-'+kind+'] svg text')].map(e=>[e.localName,...['x','y','x1','y1','x2','y2','d','transform'].map(k=>e.getAttribute(k)),e.textContent]);
  return {bar:g('bar'),pie:g('pie')};
 });
 expect(geometry.bar.length).toBeGreaterThan(4);expect(geometry.pie.length).toBeGreaterThanOrEqual(4);
 const file=info.outputPath('chart-lab.svg'),svg=await download(page,file),parsed=await parseSvg(page,svg);
 expect(parsed.name).toBe('svg');expect(parsed.ns).toBe('http://www.w3.org/2000/svg');expect(parsed.lang).toBe('en');expect(parsed.forbidden).toBe(0);expect(parsed.external).toEqual([]);
 expect(parsed.bar).toEqual(geometry.bar);expect(parsed.pie).toEqual(geometry.pie);
 expect(parsed.barPaint).toContain('rgb(36, 88, 213)');expect(parsed.piePaint).toEqual(expect.arrayContaining(['rgb(36, 88, 213)','rgb(22, 118, 99)','rgb(164, 90, 24)','rgb(120, 86, 166)']));
 for(const text of ['Production report','850','212.5','280','14.12%','32.94%','22.35%','30.59%'])expect(parsed.text).toContain(text);
 expect(downloads).toBe(1);expect(requests).toBe(0);expect(writes).toBe(0);await history(page,4);expect(await server(page)).toEqual(before);
 await axe(page,'terminal');await shot(page,'terminal');
 if(evidence)writeFileSync(join(evidence,'a02-c-terminal.svg'),svg);
 const offline=await context.newPage();const network:string[]=[];offline.on('request',r=>{if(/^https?:/.test(r.url()))network.push(r.url());});
 await offline.route(/^https?:/,r=>r.abort());await offline.goto(pathToFileURL(file).href);
 await expect(offline.locator('svg').first()).toBeVisible();await expect(offline.locator('[data-chart=bar] text').first()).toBeVisible();
 expect(network).toEqual([]);await offline.setViewportSize({width:950,height:650});await shot(offline,'offline-svg',false);await offline.close();
});
test('A02 C: base terminal cannot export; zero-total terminal has bars and no invented distribution',async({page},info)=>{
 await open(page);await mode(page,'base');await finish(page,[120,280,190,260]);
 await expect(dl(page)).toHaveCount(0);await expect(page.getByTestId('cl-chart')).toHaveCount(0);
 await mode(page,'plugin');await finish(page,[0,0,0,0]);await expect(page.getByTestId('cl-zero')).toBeVisible();await expect(page.getByTestId('cl-pie')).toHaveCount(0);
 const svg=await download(page,info.outputPath('zeros.svg')),parsed=await parseSvg(page,svg);
 expect(parsed.pie).toEqual([]);expect(parsed.bar.length).toBeGreaterThan(0);expect(parsed.text).toContain('No proportional distribution is defined.');expect(parsed.text).not.toContain('NaN');
 expect(parsed.forbidden).toBe(0);expect(parsed.external).toEqual([]);
 if(evidence)writeFileSync(join(evidence,'a02-c-zero.svg'),svg);
 await axe(page,'zero');await shot(page,'zero');
});
test('A02 C: export localized after reload; disabled for pending reset and hidden on uncertain result',async({page},info)=>{
 await open(page);await finish(page);const before=await server(page);
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(dl(page)).toHaveText('Descargar gráfica (SVG)');
 await page.reload();await history(page,4);await expect(dl(page)).toBeEnabled();
 const es=await server(page,'es');expect(es.revision).toBe(before.revision);expect(es.state).toEqual(before.state);
 const parsed=await parseSvg(page,await download(page,info.outputPath('es.svg')));
 expect(parsed.lang).toBe('es');for(const text of ['Informe de producción','Media','Máximo','212,5','14,12%'])expect(parsed.text).toContain(text);
 await page.getByRole('button',{name:'Reiniciar',exact:true}).click();await expect(dl(page)).toBeDisabled();await page.getByRole('button',{name:'Cancelar',exact:true}).click();await expect(dl(page)).toBeEnabled();
 await page.route('**/chart-lab/api/run/reset',async route=>{expect((await route.fetch()).ok()).toBe(true);await route.abort();});
 await page.getByRole('button',{name:'Reiniciar',exact:true}).click();await page.getByTestId('cl-confirm-reset').click();
 await expect(page.getByRole('alert')).toContainText('No se ha podido confirmar');await expect(dl(page)).toHaveCount(0);await expect(rows(page)).toHaveCount(0);
 await page.getByRole('button',{name:'Consultar ejecución actual'}).click();await history(page,0);await expect(dl(page)).toHaveCount(0);
});
test('A02 C: activity alternates real visits and committed edges; no draft/locale/source events',async({page})=>{
 await open(page);expect(await rows(page).evaluateAll(es=>es.map(e=>e.getAttribute('data-kind')+':'+e.getAttribute('data-element-id')))).toEqual(rootHistory);
 const before=await server(page);await q(page).fill('120');await history(page,0);expect(await server(page)).toEqual(before);
 await commit(page,120,0);await expect(rows(page).nth(1)).toContainText('department_a = 120');await commit(page,0,1);await expect(rows(page).nth(1)).toContainText('department_b = 0');
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(rows(page).first()).toContainText('Nodo #30');await expect(rows(page).nth(1)).toContainText('Arista #201');await history(page,2);
 const confirmed=await server(page,'es');await page.getByRole('button',{name:'Graph JSON',exact:true}).click();await expect(page.getByTestId('source-code')).toBeVisible();await page.keyboard.press('Escape');
 await history(page,2);expect(await server(page,'es')).toEqual(confirmed);
 await page.route('**/chart-lab/api/run/choose',async route=>{await route.abort();});
 await q(page).fill('190');await choose(page).click();await expect(page.getByRole('alert')).toBeVisible();await expect(rows(page)).toHaveCount(0);await expect(page.getByTestId('cl-activity-unavailable')).toBeVisible();
 await page.getByRole('button',{name:'Consultar ejecución actual'}).click();await history(page,2);await expect(q(page)).toHaveValue('190');
});
test('A02 C: exact JSON, canonical DSL and all four extension files, mixed highlighting, copy and focus',async({page,context})=>{
 await context.grantPermissions(['clipboard-read','clipboard-write']);await open(page);
 const src=await (await page.request.get(prefix+'source')).json();const before=await server(page);
 expect(src.json).toBe(readFileSync(resolve('../../chart-lab/graphs/chart-lab.v1.json'),'utf8'));
 for(const [name,value] of Object.entries(src.files))expect(value).toBe(readFileSync(resolve('../../chart-lab/backend/src',name),'utf8'));
 for(const [label,value] of [['Graph JSON',src.json],['FlowDSL',src.dsl]]){
  const trigger=page.getByRole('button',{name:label,exact:true});await trigger.click();const dialog=page.getByRole('dialog'),code=dialog.getByTestId('source-code');
  await expect(code).toBeVisible();expect(await code.textContent()).toBe(value);await dialog.getByRole('button',{name:'Copy code'}).click();await expect(dialog.getByRole('status')).toHaveText('Code copied.');expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(value);
  await page.keyboard.press('Escape');await expect(trigger).toBeFocused();
 }
 const trigger=page.getByRole('button',{name:'Source code',exact:true});await trigger.click();const dialog=page.getByRole('dialog'),code=dialog.getByTestId('source-code');
 for(const name of ['chart-plugin.json','ChartPlugin.php','ChartPayloadHook.php','PluginRegistration.php']){
  const tab=dialog.getByRole('button',{name,exact:true});await tab.click();
  await expect(tab).toHaveAttribute('aria-pressed','true');await expect(code).toHaveText(src.files[name]);expect(await code.textContent()).toBe(src.files[name]);
  await expect(dialog.locator('.ek-code-viewer-toolbar')).toContainText(name.endsWith('.json')?'JSON · Read-only':'PHP · Read-only');
  await dialog.getByRole('button',{name:'Copy code'}).click();await expect(dialog.getByRole('status')).toHaveText('Code copied.');expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(src.files[name]);
  if(name==='ChartPayloadHook.php'){await axe(page,'source');await shot(page,'source');}
 }
 await page.keyboard.press('Escape');await expect(trigger).toBeFocused();await history(page,0);expect(await server(page)).toEqual(before);
});
test('A02 C: altered fixed source fails closed even with same envelope; explicit retry',async({page})=>{
 await open(page);const before=await server(page);
 const route='**/chart-lab/api/source';
 await page.route(route,async r=>{const response=await r.fetch(),body=await response.json();body.files['ChartPayloadHook.php']+='\n// altered';await r.fulfill({response,json:body});});
 await page.getByRole('button',{name:'Source code',exact:true}).click();const dialog=page.getByRole('dialog');
 await expect(dialog.getByRole('alert')).toContainText('could not be verified');await expect(dialog.getByTestId('source-code')).toHaveCount(0);await expect(dialog.getByRole('button',{name:'Copy code'})).toBeDisabled();
 await page.unroute(route);await dialog.getByRole('button',{name:'Retry'}).click();await expect(dialog.getByTestId('source-code')).toBeVisible();await page.keyboard.press('Escape');
 await page.route(route,async r=>{const response=await r.fetch(),body=await response.json();body.json+=' ';await r.fulfill({response,json:body});});
 await page.getByRole('button',{name:'Graph JSON',exact:true}).click();await expect(dialog.getByRole('alert')).toBeVisible();await expect(dialog.getByTestId('source-code')).toHaveCount(0);
 await page.unroute(route);await dialog.getByRole('button',{name:'Retry'}).click();await expect(dialog.getByTestId('source-code')).toBeVisible();await page.keyboard.press('Escape');
 expect(await server(page)).toEqual(before);await history(page,0);
});
test('A02 C: unavailable/unsafe rendered geometry is not downloaded; chart state stays intact',async({page})=>{
 await open(page);await finish(page);const before=await server(page);let downloads=0;page.on('download',()=>downloads++);
 await page.evaluate(()=>{const svg=document.querySelector('[data-testid=cl-bar] svg')!;svg.append(document.createElementNS('http://www.w3.org/2000/svg','foreignObject'));});
 await dl(page).click();await expect(page.getByRole('alert')).toContainText('Could not prepare the SVG');expect(downloads).toBe(0);
 await page.evaluate(()=>document.querySelector('[data-testid=cl-bar] svg foreignObject')?.remove());
 expect(await server(page)).toEqual(before);await history(page,4);
});
test('A02 C: catalog, localized concepts, graph controls and activity layout',async({page})=>{
 await page.setViewportSize({width:1280,height:768});await page.goto('/');
 await expect(page.locator('[data-catalog=advanced] a[data-demo]')).toHaveCount(4);await expect(page.locator('a[data-demo]')).toHaveCount(12);
 await expect(page.locator('[data-planned]')).toHaveCount(0);await expect(page.locator('[data-slot=APP04]')).toHaveAttribute('href','/configurator/');
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(page.locator('[data-demo=A02]')).toContainText('Plugins · Chart Lab');await page.locator('[data-demo=A02]').click();
 await history(page,0);await expect(page.getByText('Cómo funciona la extensión')).toBeVisible();
 await page.addStyleTag({content:'[class^="ad-"],[class*=" ad-"] {display:none!important}'});
 await expect(current(page)).toBeVisible();await expect(choose(page)).toBeVisible();
 await commit(page,120,0);await page.evaluate(()=>window.scrollTo(0,0));
 await page.getByRole('button',{name:'Ajustar',exact:true}).click();
 await expect.poll(()=>page.evaluate(()=>{
  const tools=document.querySelector('.ek-graph-tools')!.getBoundingClientRect();
  const nodes=[...document.querySelectorAll('.react-flow__node')].map(e=>e.getBoundingClientRect());
  const graph=document.querySelector('.cl-graph-preview .ek-graph-canvas')!.getBoundingClientRect();
  const latest=document.querySelector('[data-testid=cl-activity-list] li')!.getBoundingClientRect();
  const button=document.querySelector('[data-testid=cl-choose]')!.getBoundingClientRect();
  return scrollY===0&&tools.bottom<=Math.min(...nodes.map(n=>n.top))+1&&graph.bottom<=innerHeight&&latest.bottom>latest.top&&button.bottom>button.top;
 })).toBe(true);
 await shot(page,'desktop-es',false);
 await page.setViewportSize({width:390,height:844});await page.getByRole('link',{name:/Ir al grafo/}).click();const fit=page.getByRole('button',{name:'Ajustar',exact:true});await expect(fit).toBeVisible();await fit.click();
 const bounds=await page.evaluate(()=>{
  const root=document.querySelector('.react-flow__node[data-id="10"]')!.getBoundingClientRect();
  const tools=document.querySelector('.ek-graph-tools')!.getBoundingClientRect();
  const canvas=document.querySelector('.cl-graph-preview .ek-graph-canvas')!.getBoundingClientRect();
  return {rootTop:root.top,toolsBottom:tools.bottom,toolsTop:tools.top,canvasTop:canvas.top,overflow:document.documentElement.scrollWidth>innerWidth};
 });
 expect(bounds.overflow).toBe(false);expect(bounds.toolsBottom).toBeLessThanOrEqual(bounds.rootTop+1);expect(bounds.toolsTop).toBeGreaterThanOrEqual(bounds.canvasTop-1);
 await page.getByRole('link',{name:/Ir a la actividad/}).click();await expect(rows(page).first()).toContainText('Nodo #20');await axe(page,'mobile');await shot(page,'mobile');
});
