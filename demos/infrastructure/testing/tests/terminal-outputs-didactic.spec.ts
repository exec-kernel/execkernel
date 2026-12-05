import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync} from 'node:fs';
import {join} from 'node:path';
const evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
function shot(name:string){if(evidence){mkdirSync(evidence,{recursive:true});return join(evidence,name);}return undefined;}
const path='/terminal-outputs/',prefix=path+'api/',destination=path+'destination/';
const rows=(p:Page)=>p.getByTestId('to-activity-list').locator('li');
const choose=(p:Page,id:number)=>p.locator('button[data-edge-id="'+id+'"]');
const result=(p:Page)=>p.getByTestId('to-result');
const server=async(p:Page,lang='en')=>(await (await p.request.get(prefix+'run?lang='+lang)).json()).run;
function invariant(r:any){return {...r,lang:undefined,payload:{nodeId:r.payload.nodeId,type:r.payload.type,edges:r.payload.edges.map(({labels,...e}:any)=>e)}};}
async function history(p:Page,expected:string[]){
 await expect.poll(()=>rows(p).evaluateAll(es=>es.map(e=>e.getAttribute('data-kind')+':'+e.getAttribute('data-element-id')))).toEqual(expected);
}
async function axe(p:Page,name:string){
 const report=await new AxeBuilder({page:p}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence)writeFileSync(join(evidence,name+'-axe.json'),JSON.stringify(report.violations,null,2));
 expect(report.violations).toEqual([]);
}
async function labelsVisible(p:Page){
 for(const id of [101,102,103,104]){
  const label=p.locator('.react-flow__edge[data-id="'+id+'"] .react-flow__edge-textwrapper');
  await expect(label).toHaveAttribute('visibility','visible');await expect(label.locator('text')).toHaveText('#'+id);
 }
}
async function aboveFold(p:Page){
 await p.evaluate(()=>window.scrollTo(0,0));
 await labelsVisible(p);
 const m=await p.evaluate(()=>{
  const canvas=document.querySelector('[data-testid="graph-canvas"]')!,latest=document.querySelector('[data-testid="to-activity-list"] li:first-child')!;
  const b=(el:Element)=>{const r=el.getBoundingClientRect();return {top:r.top,bottom:r.bottom};};
  return {width:innerWidth,height:innerHeight,scrollY,graph:b(canvas),latest:b(latest)};
 });
 expect(m.scrollY).toBe(0);
 expect(m.graph.top).toBeGreaterThanOrEqual(0);expect(m.graph.bottom).toBeLessThanOrEqual(m.height);
 expect(m.latest.bottom).toBeGreaterThan(m.latest.top);
 return m;
}
test('C: activity and terminal explanation for all four outputs, locale, reset and reload',async({page,context})=>{
 await page.setViewportSize({width:1440,height:900});await page.goto(path);
 await expect(page.getByRole('heading',{name:'What you can try'})).toBeVisible();
 await expect(page.getByRole('heading',{name:'What the output types mean'})).toBeVisible();
 await expect(page.getByRole('heading',{name:'Optional fields'})).toBeVisible();
 await expect(page.locator('.to-concepts dt')).toHaveCount(7);
 await history(page,['root:10']);await expect(rows(page).first()).toContainText('4 available edges and no terminal output');
 const requests:string[]=[];context.on('request',req=>{if(new URL(req.url()).pathname===destination)requests.push(req.url());});
 for(const [i,type] of ['redirect','url','content','mixed'].entries()){
  const id=90+i,expected=['terminal:'+id,'edge:'+(101+i),'root:10'];
  await choose(page,101+i).click();await history(page,expected);
  await expect(rows(page).first()).toContainText('The SDK returns an output of type '+type);
  await expect(page.getByTestId('to-terminal-explanation')).toContainText('not an additional transition');
  const before=await server(page);
  await page.getByRole('button',{name:'ES',exact:true}).click();
  await history(page,expected);await expect(rows(page).first()).toContainText('El SDK devuelve un output de tipo '+type);
  await expect(page.getByTestId('to-terminal-explanation')).toContainText('no una transición adicional');
  const es=await server(page,'es');expect(invariant(es)).toEqual(invariant(before));
  if(type==='url'){expect(es.payload.outputs).toEqual(before.payload.outputs);await expect(rows(page).first()).toContainText('neutra de idioma y sin label');}
  await labelsVisible(page);
  await page.screenshot({path:shot('b03-c-'+type+'-es.png'),fullPage:true});
  await page.reload();await history(page,expected);expect(await server(page,'es')).toEqual(es);
  await page.getByRole('button',{name:'Reiniciar',exact:true}).click();await history(page,['root:10']);
  await page.getByRole('button',{name:'EN',exact:true}).click();await expect(rows(page).first()).toContainText('Root node');
 }
 expect(requests).toEqual([]);expect(context.pages()).toHaveLength(1);
});
test('C: consuming outputs is not an activity event, destination return preserves the same history',async({page,context})=>{
 await page.goto(path);await history(page,['root:10']);
 await choose(page,101).click();await history(page,['terminal:90','edge:101','root:10']);
 const before=await server(page),original=await rows(page).allTextContents();
 await result(page).getByRole('button',{name:'Try the redirect'}).click();await expect(page).toHaveURL(new RegExp(destination+'$'));
 await expect(page.getByTestId('to-activity-list')).toHaveCount(0);
 await page.getByRole('link',{name:/Return to Terminal outputs/}).click();await history(page,['terminal:90','edge:101','root:10']);
 expect(await rows(page).allTextContents()).toEqual(original);expect(await server(page)).toEqual(before);
 await page.getByRole('button',{name:'Reset',exact:true}).click();await history(page,['root:10']);
 await choose(page,104).click();await history(page,['terminal:93','edge:104','root:10']);
 const mixed=await server(page),mixedRows=await rows(page).allTextContents();
 const [popup]=await Promise.all([context.waitForEvent('page'),result(page).getByRole('link').click()]);
 await expect(popup.getByTestId('to-destination')).toBeVisible();
 await popup.close();await page.bringToFront();
 await history(page,['terminal:93','edge:104','root:10']);expect(await rows(page).allTextContents()).toEqual(mixedRows);expect(await server(page)).toEqual(mixed);
});
test('C: hide uncertain output/activity until verified read; no replay or synthetic events',async({page})=>{
 await page.goto(path);await history(page,['root:10']);
 let writes=0;await page.route('**/terminal-outputs/api/run/choose',async route=>{
  writes++;await route.fetch();await route.abort();
 });
 await choose(page,104).click();await expect(page.getByTestId('to-activity-unavailable')).toBeVisible();
 await expect(result(page)).toHaveCount(0);await expect(rows(page)).toHaveCount(0);
 await page.getByRole('button',{name:'ES',exact:true}).click();await page.reload();
 await expect(page.getByTestId('to-activity-unavailable')).toBeVisible();await page.getByRole('button',{name:'Consultar ejecución actual'}).click();
 await history(page,['terminal:93','edge:104','root:10']);await expect(rows(page).first()).toContainText('tipo mixed');
 await expect(page.getByTestId('to-locale-change')).toHaveCount(0);expect(writes).toBe(1);await expect(page).toHaveURL(new RegExp(path+'$'));
});
test('C: exact bilingual JSON and canonical FlowDSL viewers, clipboard, focus and no state change',async({page,context,baseURL})=>{
 await context.grantPermissions(['clipboard-read','clipboard-write'],{origin:new URL(baseURL!).origin});
 await page.setViewportSize({width:1440,height:900});await page.goto(path);await history(page,['root:10']);
 await choose(page,104).click();await history(page,['terminal:93','edge:104','root:10']);
 const before=await server(page),source=await (await page.request.get(prefix+'source')).json();
 for(const [label,key] of [['Graph JSON','json'],['FlowDSL','dsl']]){
  const trigger=page.getByRole('button',{name:label,exact:true});await trigger.click();
  const dialog=page.getByRole('dialog'),code=dialog.getByTestId('source-code');
  await expect(code).toBeVisible();expect(await code.textContent()).toBe(source[key]);
  await expect(code.locator('.ek-code-string').first()).toBeVisible();
  await dialog.getByRole('button',{name:'Copy code'}).click();await expect(dialog.getByRole('status')).toHaveText('Code copied.');
  expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(source[key]);
  await page.screenshot({path:shot('b03-c-'+key+'-viewer.png'),fullPage:true});await axe(page,'b03-c-'+key+'-viewer');
  await page.keyboard.press('Escape');await expect(dialog).not.toBeVisible();await expect(trigger).toBeFocused();
 }
 expect(await server(page)).toEqual(before);await history(page,['terminal:93','edge:104','root:10']);
});
test('C: source mismatch fails closed, retry, exact clipboard fallback and honest failure in mobile ES',async({page,context,baseURL})=>{
 await context.grantPermissions(['clipboard-read','clipboard-write'],{origin:new URL(baseURL!).origin});
 await page.setViewportSize({width:320,height:844});await page.goto(path);await history(page,['root:10']);
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(rows(page).first()).toContainText('Nodo raíz');
 const before=await server(page,'es'),source=await (await page.request.get(prefix+'source')).json();
 const invalid=JSON.parse(source.json);invalid.outputs[0].label='Incorrect';
 await page.route('**/terminal-outputs/api/source',route=>route.fulfill({json:{...source,json:JSON.stringify(invalid)}}));
 await page.getByRole('button',{name:'Graph JSON',exact:true}).click();const dialog=page.getByRole('dialog');
 await expect(dialog.getByRole('alert')).toContainText('No se ha podido verificar');await expect(dialog.getByRole('button',{name:'Copiar código'})).toBeDisabled();
 await page.unroute('**/terminal-outputs/api/source');
 await dialog.getByRole('button',{name:'Reintentar',exact:true}).click();await expect(dialog.getByTestId('source-code')).toBeVisible();
 await page.evaluate(()=>Object.defineProperty(navigator,'clipboard',{configurable:true,value:undefined}));
 await dialog.getByRole('button',{name:'Copiar código'}).click();await expect(dialog.getByRole('status')).toHaveText('Código copiado.');
 await page.evaluate(()=>{delete (navigator as any).clipboard;});expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(source.json);
 await page.evaluate(()=>{Object.defineProperty(navigator,'clipboard',{configurable:true,value:undefined});document.execCommand=()=>false;});
 await dialog.getByRole('button',{name:'Copiar código'}).click();await expect(dialog.getByRole('status')).toContainText('No se ha podido copiar');
 expect(await dialog.getByTestId('source-code').textContent()).toBe(source.json);
 expect((await dialog.boundingBox())!.width).toBeLessThanOrEqual(320);expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 await page.keyboard.press('Escape');await expect(dialog).not.toBeVisible();expect(await server(page,'es')).toEqual(before);
});
test('C: catalogue, compact desktop view, blocker pattern, mobile activity jump and payload remains visible',async({page})=>{
 await page.setViewportSize({width:1440,height:900});
 await page.addInitScript(()=>{document.addEventListener('DOMContentLoaded',()=>{const style=document.createElement('style');style.textContent='[class^="ad-"],[class*=" ad-"],[id^="ad-"]{display:none!important}';document.head.append(style);});});
 await page.goto('/');await expect(page.locator('[data-catalog]')).toHaveCount(3);
 for(const cat of ['basic','advanced','app'])await expect(page.locator('[data-catalog="'+cat+'"] .demo-card')).toHaveCount(4);
 await expect(page.locator('a[data-demo]')).toHaveCount(12);await expect(page.locator('[data-planned]')).toHaveCount(0);
 await expect(page.locator('[data-planned] a,[data-planned] button')).toHaveCount(0);
 await expect(page.locator('[data-slot=APP04]')).toHaveAttribute('href','/configurator/');
 await expect(page.locator('[data-demo="B03"] .ready-label')).toHaveText('Available');
 await page.screenshot({path:shot('b03-c-index-en.png'),fullPage:true});
 await page.locator('[data-demo="B03"]').click();await history(page,['root:10']);
 expect(await page.locator('[class^="ad-"],[class*=" ad-"],[id^="ad-"]').count()).toBe(0);
 const metrics=[await aboveFold(page)];await page.screenshot({path:shot('b03-c-root-en.png')});
 await choose(page,104).click();await history(page,['terminal:93','edge:104','root:10']);metrics.push(await aboveFold(page));
 await expect(page.getByTestId('to-output-payload')).toBeVisible();
 await page.getByRole('button',{name:'Reset',exact:true}).click();await history(page,['root:10']);
 await page.setViewportSize({width:1280,height:768});await page.evaluate(()=>window.scrollTo(0,0));
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(rows(page).first()).toContainText('Nodo raíz');
 await page.getByRole('button',{name:'Ajustar',exact:true}).click();metrics.push(await aboveFold(page));
 await choose(page,104).click();await history(page,['terminal:93','edge:104','root:10']);metrics.push(await aboveFold(page));
 await page.screenshot({path:shot('b03-c-mixed-es-1280.png')});
 if(evidence)writeFileSync(join(evidence,'b03-c-layout-metrics.json'),JSON.stringify(metrics,null,2));
 await axe(page,'b03-c-mixed-es-1280');
 await page.setViewportSize({width:390,height:844});await expect(page.locator('.to-graph-preview')).toHaveAttribute('data-layout','portrait');
 await page.getByRole('link',{name:/Ir a la actividad/}).click();await expect(page.locator('#demo-activity-title')).toBeFocused();
 await expect(rows(page).first()).toContainText('tipo mixed');await expect(page.getByTestId('to-output-payload')).toBeVisible();
 await page.evaluate(()=>window.scrollTo(0,0));await labelsVisible(page);
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 await page.screenshot({path:shot('b03-c-mobile-es.png'),fullPage:true});await axe(page,'b03-c-mobile-es');
 await page.getByRole('link',{name:'Volver al Showcase'}).click();await expect(page.locator('[data-demo="B03"] .ready-label')).toHaveText('Disponible');
});
