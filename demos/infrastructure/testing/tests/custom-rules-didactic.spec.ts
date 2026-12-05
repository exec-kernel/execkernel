import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync} from 'node:fs';
import {join} from 'node:path';
const evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
function shot(name:string){if(evidence){mkdirSync(evidence,{recursive:true});return join(evidence,name);}return undefined;}
const path='/custom-rules/',prefix=path+'api/';
const rows=(p:Page)=>p.getByTestId('cr-activity-list').locator('li');
const choose=(p:Page,id:number)=>p.locator('button[data-edge-id="'+id+'"]');
const slider=(p:Page)=>p.getByRole('slider',{name:'quantity'});
const trial=(p:Page)=>p.getByTestId('cr-trial');
const tryButton=(p:Page)=>trial(p).getByRole('button');
const feedback=(p:Page)=>p.getByTestId('cr-preview-feedback');
const server=async(p:Page,lang='en')=>(await (await p.request.get(prefix+'run?lang='+lang)).json()).run;
async function history(p:Page,expected:string[]){
 await expect.poll(()=>rows(p).evaluateAll(es=>es.map(e=>e.getAttribute('data-kind')+':'+e.getAttribute('data-element-id')))).toEqual(expected);
}
async function candidate(p:Page,q:number){
 await slider(p).fill(String(q));await expect(p.getByTestId('cr-quantity-value')).toHaveText(String(q));
 await expect(feedback(p)).toHaveAttribute('data-preview-state','ready');
}
async function tryRoute(p:Page,outcome:'accepted'|'rejected'){
 await tryButton(p).click();await expect(trial(p)).toHaveAttribute('data-trial-state',outcome);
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
  const canvas=document.querySelector('[data-testid="graph-canvas"]')!,latest=document.querySelector('[data-testid="cr-activity-list"] li:first-child')!;
  return {width:innerWidth,height:innerHeight,scrollY,execution:b(document.querySelector('[data-testid="cr-card-execution"]')!),graph:b(canvas),latest:b(latest),boxes:b(document.querySelector('.cr-box-illustration')!),choices:[...document.querySelectorAll('button[data-edge-id]')].map(b),controls:[...document.querySelectorAll('#cr-quantity,.cr-test-button')].map(b)};
 });
 expect(m.scrollY,JSON.stringify(m)).toBe(0);
 for(const bounds of [m.graph]){
  expect(bounds.top,JSON.stringify(m)).toBeGreaterThanOrEqual(0);expect(bounds.bottom,JSON.stringify(m)).toBeLessThanOrEqual(m.height);
 }
 for(const bounds of [...m.choices,...m.controls]){
  expect(bounds.bottom).toBeGreaterThan(bounds.top);
  expect(bounds.top).toBeGreaterThanOrEqual(m.execution.top);
  expect(bounds.bottom).toBeLessThanOrEqual(m.execution.bottom+1);
 }
 expect(m.latest.bottom).toBeGreaterThan(m.latest.top);
 expect(m.boxes.bottom).toBeGreaterThan(m.boxes.top);
 return m;
}
test('C: activity is confirmed history only across previews, trials, all three routes and locale',async({page})=>{
 await page.setViewportSize({width:1440,height:900});await page.goto(path);
 await expect(page.getByRole('heading',{name:'What you can try'})).toBeVisible();
 await expect(page.getByRole('heading',{name:'What the elements mean'})).toBeVisible();
 await expect(page.getByRole('heading',{name:'Short-circuit and independent navigation'})).toBeVisible();
 await expect(page.locator('.cr-concepts dt')).toHaveCount(6);
 await history(page,['root:10']);await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 const initial=await server(page),original=await rows(page).allTextContents();
 for(const [q,accepted] of [[5,false],[6,true],[10,false],[12,true]] as const){
  await candidate(page,q);await tryRoute(page,accepted?'accepted':'rejected');
  await history(page,['root:10']);expect(await rows(page).allTextContents()).toEqual(original);expect(await server(page)).toEqual(initial);
 }
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');await history(page,['root:10']);
 await expect(rows(page).first()).toContainText('contexto confirmado');await expect(slider(page)).toHaveValue('12');
 await expect(trial(page)).toHaveAttribute('data-trial-state','idle');
 for(const [id,q] of [[90,3],[91,10],[92,12]] as const){
  await candidate(page,q);if(id===92)await tryRoute(page,'accepted');
  await choose(page,id+11).click();await history(page,['terminal:'+id,'edge:'+(id+11),'root:10']);
  await expect(rows(page).first()).toContainText('Contexto confirmado: quantity='+q);
  await expect(page.getByTestId('cr-terminal-explanation')).toContainText('no mediante una prueba aislada');
  if(id===92)await expect(page.getByTestId('cr-terminal-explanation')).toContainText('ha vuelto a evaluar el handler');
  const before=await server(page,'es');expect(before.state.context).toEqual({quantity:q});
  await page.reload();await history(page,['terminal:'+id,'edge:'+(id+11),'root:10']);expect(await server(page,'es')).toEqual(before);
  if(id===92){await page.screenshot({path:shot('a01-c-terminal-es.png'),fullPage:true});await axe(page,'a01-c-terminal-es');}
  await page.getByRole('button',{name:'Reiniciar',exact:true}).click();await history(page,['root:10']);await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 }
});
test('C: trial errors are not history events; uncertain real navigation hides activity until verified read',async({page})=>{
 await page.goto(path);await history(page,['root:10']);await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 const original=await rows(page).allTextContents();await candidate(page,12);
 await page.route('**/custom-rules/api/run/trial',route=>route.fulfill({status:503,json:{error:'trial_unverified',ekCode:'EK-PERF-002'}}));
 await tryButton(page).click();await expect(trial(page)).toHaveAttribute('data-trial-state','error');
 await history(page,['root:10']);expect(await rows(page).allTextContents()).toEqual(original);await expect(choose(page,103)).toBeDisabled();
 await page.unroute('**/custom-rules/api/run/trial');await tryRoute(page,'accepted');
 let writes=0;await page.route('**/custom-rules/api/run/choose',async route=>{writes++;await route.fetch();await route.abort();});
 await choose(page,103).click();await expect(page.getByTestId('cr-activity-unavailable')).toBeVisible();await expect(rows(page)).toHaveCount(0);
 await page.reload();await expect(page.getByTestId('cr-activity-unavailable')).toBeVisible();await page.getByRole('button',{name:'Read current execution'}).click();
 await history(page,['terminal:92','edge:103','root:10']);await expect(rows(page).first()).toContainText('quantity=12');expect(writes).toBe(1);
});
test('C: exact JSON, FlowDSL and two PHP source files, clipboard, focus and no mutation',async({page,context,baseURL})=>{
 await context.grantPermissions(['clipboard-read','clipboard-write'],{origin:new URL(baseURL!).origin});
 await page.setViewportSize({width:1440,height:900});await page.goto(path);await history(page,['root:10']);await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 await candidate(page,12);await tryRoute(page,'accepted');
 const before=await server(page),source=await (await page.request.get(prefix+'source')).json();
 for(const [label,key] of [['Graph JSON','json'],['FlowDSL','dsl'],['Source code','handler']]){
  const trigger=page.getByRole('button',{name:label,exact:true});await trigger.click();
  const dialog=page.getByRole('dialog'),code=dialog.getByTestId('source-code');
  await expect(code).toBeVisible();expect(await code.textContent()).toBe(source[key]);
  await expect(code.locator('.ek-code-string').first()).toBeVisible();
  await dialog.getByRole('button',{name:'Copy code'}).click();await expect(dialog.getByRole('status')).toHaveText('Code copied.');
  expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(source[key]);
  await page.screenshot({path:shot('a01-c-'+key+'-viewer.png'),fullPage:true});await axe(page,'a01-c-'+key+'-viewer');
  if(key==='handler'){
   await dialog.getByRole('button',{name:'RuleRegistration.php',exact:true}).click();
   await expect(code).toHaveText(source.registration);expect(await code.textContent()).toBe(source.registration);
   await expect(dialog.getByRole('button',{name:'RuleRegistration.php',exact:true})).toHaveAttribute('aria-pressed','true');
   await dialog.getByRole('button',{name:'Copy code'}).click();await expect(dialog.getByRole('status')).toHaveText('Code copied.');
   expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(source.registration);
   await page.screenshot({path:shot('a01-c-registration-viewer.png'),fullPage:true});await axe(page,'a01-c-registration-viewer');
   await dialog.getByRole('button',{name:'full_boxes.rule',exact:true}).click();
   await expect(code).toHaveText(source.handler);expect(await code.textContent()).toBe(source.handler);
  }
  await page.keyboard.press('Escape');await expect(dialog).not.toBeVisible();await expect(trigger).toBeFocused();
 }
 expect(await server(page)).toEqual(before);await history(page,['root:10']);await expect(slider(page)).toHaveValue('12');
 await expect(trial(page)).toHaveAttribute('data-trial-state','accepted');
});
test('C: altered source rejected despite matching envelope; exact fallback copy and failure in mobile ES',async({page,context,baseURL})=>{
 await context.grantPermissions(['clipboard-read','clipboard-write'],{origin:new URL(baseURL!).origin});
 await page.setViewportSize({width:320,height:844});await page.goto(path);await history(page,['root:10']);
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(rows(page).first()).toContainText('Nodo raíz');await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 await candidate(page,10);const before=await server(page,'es'),source=await (await page.request.get(prefix+'source')).json();
 await page.route('**/custom-rules/api/source',route=>route.fulfill({json:{...source,handler:'return true;'}}));
 await page.getByRole('button',{name:'Source code',exact:true}).click();const dialog=page.getByRole('dialog');
 await expect(dialog.getByRole('alert')).toContainText('No se ha podido verificar');await expect(dialog.getByRole('button',{name:'Copiar código'})).toBeDisabled();
 await page.unroute('**/custom-rules/api/source');
 await dialog.getByRole('button',{name:'Reintentar',exact:true}).click();await expect(dialog.getByTestId('source-code')).toBeVisible();
 await dialog.getByRole('button',{name:'RuleRegistration.php',exact:true}).click();await expect(dialog.getByTestId('source-code')).toHaveText(source.registration);
 await page.evaluate(()=>Object.defineProperty(navigator,'clipboard',{configurable:true,value:undefined}));
 await dialog.getByRole('button',{name:'Copiar código'}).click();await expect(dialog.getByRole('status')).toHaveText('Código copiado.');
 await page.evaluate(()=>{delete (navigator as any).clipboard;});expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(source.registration);
 await page.evaluate(()=>{Object.defineProperty(navigator,'clipboard',{configurable:true,value:undefined});document.execCommand=()=>false;});
 await dialog.getByRole('button',{name:'Copiar código'}).click();await expect(dialog.getByRole('status')).toContainText('No se ha podido copiar');
 expect(await dialog.getByTestId('source-code').textContent()).toBe(source.registration);
 expect((await dialog.boundingBox())!.width).toBeLessThanOrEqual(320);expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 await page.keyboard.press('Escape');await expect(dialog).not.toBeVisible();expect(await server(page,'es')).toEqual(before);
 await expect(slider(page)).toHaveValue('10');
});
test('C: catalogue, compact desktop and blocker-selector simulation keep graph, boxes, controls and latest history visible',async({page})=>{
 await page.setViewportSize({width:1440,height:900});
 await page.addInitScript(()=>{document.addEventListener('DOMContentLoaded',()=>{const style=document.createElement('style');style.textContent='[class^="ad-"],[class*=" ad-"],[id^="ad-"]{display:none!important}';document.head.append(style);});});
 await page.goto('/');await expect(page.locator('[data-catalog]')).toHaveCount(3);
 for(const cat of ['basic','advanced','app'])await expect(page.locator('[data-catalog="'+cat+'"] .demo-card')).toHaveCount(4);
 await expect(page.locator('[data-catalog="advanced"] a[data-demo]')).toHaveCount(4);await expect(page.locator('a[data-demo]')).toHaveCount(12);await expect(page.locator('[data-planned]')).toHaveCount(0);
 await expect(page.locator('[data-planned] a,[data-planned] button')).toHaveCount(0);
 await expect(page.locator('[data-slot=APP04]')).toHaveAttribute('href','/configurator/');
 await expect(page.locator('[data-demo="A01"] .ready-label')).toHaveText('Available');
 await page.screenshot({path:shot('a01-c-index-en.png'),fullPage:true});
 await page.locator('[data-demo="A01"]').click();await history(page,['root:10']);await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 expect(await page.locator('[class^="ad-"],[class*=" ad-"],[id^="ad-"]').count()).toBe(0);
 const metrics=[await aboveFold(page)];
 await candidate(page,10);await tryRoute(page,'rejected');metrics.push(await aboveFold(page));await page.screenshot({path:shot('a01-c-rejected-en.png')});
 await candidate(page,12);await tryRoute(page,'accepted');metrics.push(await aboveFold(page));await page.screenshot({path:shot('a01-c-accepted-en.png')});
 await choose(page,103).click();await history(page,['terminal:92','edge:103','root:10']);metrics.push(await aboveFold(page));
 await page.getByRole('button',{name:'Reset',exact:true}).click();await history(page,['root:10']);await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 await page.setViewportSize({width:1280,height:768});await page.evaluate(()=>window.scrollTo(0,0));
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(rows(page).first()).toContainText('Nodo raíz');await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 await page.getByRole('button',{name:'Ajustar',exact:true}).click();metrics.push(await aboveFold(page));
 await candidate(page,10);await tryRoute(page,'rejected');metrics.push(await aboveFold(page));await page.screenshot({path:shot('a01-c-rejected-es-1280.png')});
 await candidate(page,12);await tryRoute(page,'accepted');metrics.push(await aboveFold(page));await page.screenshot({path:shot('a01-c-accepted-es-1280.png')});await axe(page,'a01-c-accepted-es-1280');
 await choose(page,103).click();await history(page,['terminal:92','edge:103','root:10']);metrics.push(await aboveFold(page));
 if(evidence)writeFileSync(join(evidence,'a01-c-layout-metrics.json'),JSON.stringify(metrics,null,2));
 await page.getByRole('link',{name:'Volver al Showcase'}).click();await expect(page.locator('[data-demo="A01"] .ready-label')).toHaveText('Disponible');
});
test('C: mobile illustration stays by controls, graph and activity jumps and complete trial diagnostic',async({page})=>{
 await page.setViewportSize({width:390,height:844});await page.goto(path);await history(page,['root:10']);
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(feedback(page)).toHaveAttribute('data-preview-state','ready');
 await candidate(page,10);await tryRoute(page,'rejected');
 await expect(page.locator('.cr-state .cr-box-illustration')).toHaveCount(1);await expect(page.locator('.cr-box-illustration')).toHaveCount(1);
 await expect(trial(page)).toContainText('custom_rule_failed');await history(page,['root:10']);
 await page.getByRole('link',{name:/Ir al grafo/}).click();await expect(page.locator('#demo-graph-title')).toBeFocused();
 await expect(page.locator('.cr-graph-preview')).toHaveAttribute('data-layout','portrait');await page.getByRole('button',{name:'Ajustar',exact:true}).click();
 await page.getByRole('link',{name:/Volver a la ejecución/}).click();await page.getByRole('link',{name:/Ir a la actividad/}).click();await expect(page.locator('#demo-activity-title')).toBeFocused();
 await history(page,['root:10']);await labelsVisible(page);
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:shot('a01-c-mobile-es.png'),fullPage:true});await axe(page,'a01-c-mobile-es');
});
