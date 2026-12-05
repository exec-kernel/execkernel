import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync} from 'node:fs';
import {join} from 'node:path';
const evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
function shot(name:string){if(evidence){mkdirSync(evidence,{recursive:true});return join(evidence,name);}return undefined;}
const path='/context-conditions/',prefix=path+'api/';
const rows=(p:Page)=>p.getByTestId('cc-activity-list').locator('li');
const choose=(p:Page,id:number)=>p.locator('button[data-edge-id="'+id+'"]');
const slider=(p:Page)=>p.getByRole('slider',{name:'score'});
const toggle=(p:Page)=>p.getByRole('switch',{name:'bonus'});
const feedback=(p:Page)=>p.getByTestId('cc-preview-feedback');
const server=async(p:Page,lang='en')=>(await (await p.request.get(prefix+'run?lang='+lang)).json()).run;
async function history(p:Page,expected:string[]){
 await expect.poll(()=>rows(p).evaluateAll(es=>es.map(e=>e.getAttribute('data-kind')+':'+e.getAttribute('data-element-id')))).toEqual(expected);
}
async function candidate(p:Page,score:number,bonus:boolean){
 await slider(p).fill(String(score));
 if(await toggle(p).isChecked()!==bonus)await toggle(p).click();
 await expect(p.getByTestId('cc-score-value')).toHaveText(String(score));
 await expect(toggle(p)).toBeChecked({checked:bonus});
 await expect(feedback(p)).toHaveAttribute('data-preview-state','ready');
}
async function axe(p:Page,name:string){
 const report=await new AxeBuilder({page:p}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence)writeFileSync(join(evidence,name+'-axe.json'),JSON.stringify(report.violations,null,2));
 expect(report.violations).toEqual([]);
}
async function labelsVisible(p:Page){
 for(const id of [101,102,103]){
  const label=p.locator('.react-flow__edge[data-id="'+id+'"] .react-flow__edge-textwrapper');
  await expect(label).toHaveAttribute('visibility','visible');await expect(label.locator('text')).toHaveText('#'+id);
 }
}
async function aboveFold(p:Page){
 await p.evaluate(()=>window.scrollTo(0,0));
 await labelsVisible(p);
 const m=await p.evaluate(()=>{
  const b=(el:Element)=>{const r=el.getBoundingClientRect();return {top:r.top,bottom:r.bottom};};
  const canvas=document.querySelector('[data-testid="graph-canvas"]')!,latest=document.querySelector('[data-testid="cc-activity-list"] li:first-child')!;
  return {width:innerWidth,height:innerHeight,scrollY,execution:b(document.querySelector('[data-testid="cc-card-execution"]')!),graph:b(canvas),latest:b(latest),choices:[...document.querySelectorAll('button[data-edge-id]')].map(b),controls:[...document.querySelectorAll('#cc-score,.cc-bonus input')].map(b)};
 });
 expect(m.scrollY).toBe(0);
 for(const bounds of [m.graph]){
  expect(bounds.top).toBeGreaterThanOrEqual(0);expect(bounds.bottom).toBeLessThanOrEqual(m.height);
 }
 for(const bounds of [...m.choices,...m.controls]){
  expect(bounds.bottom).toBeGreaterThan(bounds.top);
  expect(bounds.top).toBeGreaterThanOrEqual(m.execution.top);
  expect(bounds.bottom).toBeLessThanOrEqual(m.execution.bottom+1);
 }
 expect(m.latest.bottom).toBeGreaterThan(m.latest.top);
 return m;
}
test('C: confirmed activity stays unchanged across previews and all three committed paths, locale and reload',async({page})=>{
 await page.setViewportSize({width:1440,height:900});await page.goto(path);
 await expect(page.getByRole('heading',{name:'What you can try'})).toBeVisible();
 await expect(page.getByRole('heading',{name:'What the elements mean'})).toBeVisible();
 await expect(page.getByRole('heading',{name:'Short-circuit evaluation'})).toBeVisible();
 await expect(page.locator('.cc-concepts dt')).toHaveCount(5);
 await history(page,['root:10']);await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 const initial=await server(page),original=await rows(page).allTextContents();
 for(const [score,bonus] of [[9,true],[19,true],[20,false],[22,true]] as const){
  await candidate(page,score,bonus);await history(page,['root:10']);expect(await rows(page).allTextContents()).toEqual(original);expect(await server(page)).toEqual(initial);
 }
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 await expect(rows(page).first()).toContainText('contexto confirmado');
 await expect(page.getByTestId('cc-score-value')).toHaveText('22');
 await history(page,['root:10']);expect((await server(page,'es')).state).toEqual(initial.state);
 for(const [id,score,bonus] of [[90,3,true],[91,10,false],[92,22,true]] as const){
  await candidate(page,score,bonus);await choose(page,id+11).click();await history(page,['terminal:'+id,'edge:'+(id+11),'root:10']);
  await expect(rows(page).first()).toContainText('Contexto confirmado: score='+score+', bonus='+bonus);
  await expect(page.getByTestId('cc-terminal-explanation')).toContainText('no un candidato pendiente');
  const before=await server(page,'es');expect(before.state.context).toEqual({score,bonus});
  await page.reload();await history(page,['terminal:'+id,'edge:'+(id+11),'root:10']);expect(await server(page,'es')).toEqual(before);
  if(id===92){await page.screenshot({path:shot('b04-c-terminal-es.png'),fullPage:true});await axe(page,'b04-c-terminal-es');}
  await page.getByRole('button',{name:'Reiniciar',exact:true}).click();await history(page,['root:10']);await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
  expect((await server(page,'es')).state.context).toEqual({score:0,bonus:false});
 }
});
test('C: preview failure is not a history event; uncertain navigation hides activity until verified read',async({page})=>{
 await page.goto(path);await history(page,['root:10']);await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 const original=await rows(page).allTextContents();
 await page.route('**/context-conditions/api/run/preview',async route=>{const response=await route.fetch();const json=await response.json();json.preview.candidateContext.score=1;await route.fulfill({json});});
 await slider(page).fill('22');await expect(feedback(page)).toHaveAttribute('data-preview-state','error');
 await history(page,['root:10']);expect(await rows(page).allTextContents()).toEqual(original);await expect(choose(page,101)).toBeDisabled();
 await page.unroute('**/context-conditions/api/run/preview');await page.getByRole('button',{name:'Retry preview'}).click();await candidate(page,22,true);
 let writes=0;await page.route('**/context-conditions/api/run/choose',async route=>{writes++;await route.fetch();await route.abort();});
 await choose(page,103).click();await expect(page.getByTestId('cc-activity-unavailable')).toBeVisible();await expect(rows(page)).toHaveCount(0);
 await page.reload();await expect(page.getByTestId('cc-activity-unavailable')).toBeVisible();await page.getByRole('button',{name:'Read current execution'}).click();
 await history(page,['terminal:92','edge:103','root:10']);await expect(rows(page).first()).toContainText('score=22, bonus=true');expect(writes).toBe(1);
});
test('C: source viewers preserve exact JSON and FlowDSL and do not commit a candidate',async({page,context,baseURL})=>{
 await context.grantPermissions(['clipboard-read','clipboard-write'],{origin:new URL(baseURL!).origin});
 await page.setViewportSize({width:1440,height:900});await page.goto(path);await history(page,['root:10']);await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 await candidate(page,22,true);
 const before=await server(page),source=await (await page.request.get(prefix+'source')).json();
 for(const [label,key] of [['Graph JSON','json'],['FlowDSL','dsl']]){
  const trigger=page.getByRole('button',{name:label,exact:true});await trigger.click();
  const dialog=page.getByRole('dialog'),code=dialog.getByTestId('source-code');
  await expect(code).toBeVisible();expect(await code.textContent()).toBe(source[key]);
  await expect(code.locator('.ek-code-string').first()).toBeVisible();
  await dialog.getByRole('button',{name:'Copy code'}).click();await expect(dialog.getByRole('status')).toHaveText('Code copied.');
  expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(source[key]);
  await page.screenshot({path:shot('b04-c-'+key+'-viewer.png'),fullPage:true});await axe(page,'b04-c-'+key+'-viewer');
  await page.keyboard.press('Escape');await expect(dialog).not.toBeVisible();await expect(trigger).toBeFocused();
 }
 expect(await server(page)).toEqual(before);await history(page,['root:10']);await expect(slider(page)).toHaveValue('22');await expect(toggle(page)).toBeChecked();
});
test('C: changed condition source is rejected, retry and clipboard fallback preserve original in mobile ES',async({page,context,baseURL})=>{
 await context.grantPermissions(['clipboard-read','clipboard-write'],{origin:new URL(baseURL!).origin});
 await page.setViewportSize({width:320,height:844});await page.goto(path);await history(page,['root:10']);
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(rows(page).first()).toContainText('Nodo raíz');await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 await candidate(page,19,true);
 const before=await server(page,'es'),source=await (await page.request.get(prefix+'source')).json();
 const invalid=JSON.parse(source.json);invalid.conditions[2].params.value='true';
 await page.route('**/context-conditions/api/source',route=>route.fulfill({json:{...source,json:JSON.stringify(invalid)}}));
 await page.getByRole('button',{name:'Graph JSON',exact:true}).click();const dialog=page.getByRole('dialog');
 await expect(dialog.getByRole('alert')).toContainText('No se ha podido verificar');await expect(dialog.getByRole('button',{name:'Copiar código'})).toBeDisabled();
 await page.unroute('**/context-conditions/api/source');
 await dialog.getByRole('button',{name:'Reintentar',exact:true}).click();await expect(dialog.getByTestId('source-code')).toBeVisible();
 await page.evaluate(()=>Object.defineProperty(navigator,'clipboard',{configurable:true,value:undefined}));
 await dialog.getByRole('button',{name:'Copiar código'}).click();await expect(dialog.getByRole('status')).toHaveText('Código copiado.');
 await page.evaluate(()=>{delete (navigator as any).clipboard;});expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(source.json);
 await page.evaluate(()=>{Object.defineProperty(navigator,'clipboard',{configurable:true,value:undefined});document.execCommand=()=>false;});
 await dialog.getByRole('button',{name:'Copiar código'}).click();await expect(dialog.getByRole('status')).toContainText('No se ha podido copiar');
 expect(await dialog.getByTestId('source-code').textContent()).toBe(source.json);
 expect((await dialog.boundingBox())!.width).toBeLessThanOrEqual(320);expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 await page.keyboard.press('Escape');await expect(dialog).not.toBeVisible();expect(await server(page,'es')).toEqual(before);
 await expect(slider(page)).toHaveValue('19');await expect(toggle(page)).toBeChecked();
});
test('C: catalogue and compact first viewport keep every choice, controls, graph and latest activity visible',async({page})=>{
 await page.setViewportSize({width:1440,height:900});
 await page.addInitScript(()=>{document.addEventListener('DOMContentLoaded',()=>{const style=document.createElement('style');style.textContent='[class^="ad-"],[class*=" ad-"],[id^="ad-"]{display:none!important}';document.head.append(style);});});
 await page.goto('/');await expect(page.locator('[data-catalog]')).toHaveCount(3);
 for(const cat of ['basic','advanced','app'])await expect(page.locator('[data-catalog="'+cat+'"] .demo-card')).toHaveCount(4);
 await expect(page.locator('[data-catalog="basic"] a[data-demo]')).toHaveCount(4);await expect(page.locator('a[data-demo]')).toHaveCount(12);await expect(page.locator('[data-planned]')).toHaveCount(0);
 await expect(page.locator('[data-planned] a,[data-planned] button')).toHaveCount(0);
 await expect(page.locator('[data-slot=APP04]')).toHaveAttribute('href','/configurator/');
 await expect(page.locator('[data-demo="B04"] .ready-label')).toHaveText('Available');
 await page.screenshot({path:shot('b04-c-index-en.png'),fullPage:true});
 await page.locator('[data-demo="B04"]').click();await history(page,['root:10']);await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 expect(await page.locator('[class^="ad-"],[class*=" ad-"],[id^="ad-"]').count()).toBe(0);
 const metrics=[await aboveFold(page)];
 await candidate(page,19,true);metrics.push(await aboveFold(page));await page.screenshot({path:shot('b04-c-short-circuit-en.png')});
 await candidate(page,20,false);metrics.push(await aboveFold(page));await page.screenshot({path:shot('b04-c-bonus-blocked-en.png')});
 await candidate(page,22,true);metrics.push(await aboveFold(page));await page.screenshot({path:shot('b04-c-all-available-en.png')});
 await choose(page,103).click();await history(page,['terminal:92','edge:103','root:10']);metrics.push(await aboveFold(page));
 await page.getByRole('button',{name:'Reset',exact:true}).click();await history(page,['root:10']);await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 await page.setViewportSize({width:1280,height:768});await page.evaluate(()=>window.scrollTo(0,0));
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(rows(page).first()).toContainText('Nodo raíz');await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 await page.getByRole('button',{name:'Ajustar',exact:true}).click();metrics.push(await aboveFold(page));
 await candidate(page,19,true);metrics.push(await aboveFold(page));
 await candidate(page,20,false);metrics.push(await aboveFold(page));
 await page.screenshot({path:shot('b04-c-bonus-blocked-es-1280.png')});await axe(page,'b04-c-bonus-blocked-es-1280');
 await candidate(page,22,true);metrics.push(await aboveFold(page));await page.screenshot({path:shot('b04-c-all-available-es-1280.png')});
 await choose(page,103).click();await history(page,['terminal:92','edge:103','root:10']);metrics.push(await aboveFold(page));
 if(evidence)writeFileSync(join(evidence,'b04-c-layout-metrics.json'),JSON.stringify(metrics,null,2));
 await page.getByRole('link',{name:'Volver al Showcase'}).click();await expect(page.locator('[data-demo="B04"] .ready-label')).toHaveText('Disponible');
});
test('C: mobile graph and activity jumps, complete diagnostic and concepts, accessible controls',async({page})=>{
 await page.setViewportSize({width:390,height:844});await page.goto(path);await history(page,['root:10']);
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 await candidate(page,19,true);
 await expect(page.getByTestId('cc-route-103').getByTestId('cc-condition').nth(1)).toContainText('No evaluada');
 await page.getByRole('link',{name:/Ir al grafo/}).click();await expect(page.locator('#demo-graph-title')).toBeFocused();
 await expect(page.locator('.cc-graph-preview')).toHaveAttribute('data-layout','portrait');await page.getByRole('button',{name:'Ajustar',exact:true}).click();
 await page.getByRole('link',{name:/Volver a la ejecución/}).click();await page.getByRole('link',{name:/Ir a la actividad/}).click();await expect(page.locator('#demo-activity-title')).toBeFocused();
 await history(page,['root:10']);await labelsVisible(page);
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:shot('b04-c-mobile-es.png'),fullPage:true});await axe(page,'b04-c-mobile-es');
});
