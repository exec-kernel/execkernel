import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync} from 'node:fs';
import {join} from 'node:path';
const evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
function shot(name:string){if(evidence){mkdirSync(evidence,{recursive:true});return join(evidence,name);}return undefined;}
const prefix='/labels-metadata/api/';
const rows=(p:Page)=>p.getByTestId('lm-activity-list').locator('li');
const choose=(p:Page,id:number)=>p.locator('button[data-edge-id="'+id+'"]');
const server=async(p:Page,lang='en')=>(await (await p.request.get(prefix+'run?lang='+lang)).json()).run;
function invariant(r:any){return {...r,lang:undefined,payload:{nodeId:r.payload.nodeId,type:r.payload.type,outputs:r.payload.outputs,edges:r.payload.edges.map(({labels,...e}:any)=>e)}};}
async function history(p:Page,expected:string[]){
 await expect.poll(()=>rows(p).evaluateAll(es=>es.map(e=>e.getAttribute('data-kind')+':'+e.getAttribute('data-element-id')))).toEqual(expected);
}
async function axe(p:Page,name:string){
 const result=await new AxeBuilder({page:p}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence)writeFileSync(join(evidence,name+'-axe.json'),JSON.stringify(result.violations,null,2));
 expect(result.violations).toEqual([]);
}
async function labelsVisible(p:Page){
 for(const id of [101,102,201]){
  await expect(p.locator('.react-flow__edge[data-id="'+id+'"] .react-flow__edge-textwrapper')).toHaveAttribute('visibility','visible');
 }
}
async function aboveFold(p:Page){
 await labelsVisible(p);
 const result=await p.evaluate(()=>{
  const canvas=document.querySelector('[data-testid="graph-canvas"]')!,first=document.querySelector('[data-testid="lm-activity-list"] li:first-child')!;
  const b=(el:Element)=>{const r=el.getBoundingClientRect();return {top:r.top,bottom:r.bottom};};
  return {width:innerWidth,height:innerHeight,scrollY,graph:b(canvas),latest:b(first),execution:b(document.querySelector('[data-testid="lm-card-execution"]')!)};
 });
 expect(result.scrollY).toBe(0);
 expect(result.graph.top).toBeGreaterThanOrEqual(0);expect(result.graph.bottom).toBeLessThanOrEqual(result.height);
 expect(result.execution.top).toBeGreaterThanOrEqual(0);expect(result.execution.bottom).toBeLessThanOrEqual(result.height);
 return result;
}
test('C: B02 activity reconstructs both complete paths and changes language without fake events',async({page})=>{
 await page.setViewportSize({width:1440,height:900});await page.goto('/labels-metadata/');
 await expect(page.getByRole('heading',{name:'What you can try'})).toBeVisible();
 await expect(page.getByRole('heading',{name:'What the elements mean'})).toBeVisible();
 await expect(page.locator('.lm-concepts dt')).toHaveCount(4);
 await history(page,['root:10']);
 await expect(rows(page).first()).toContainText('The SDK returns “Welcome”');
 const before=await server(page);
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await history(page,['root:10']);await expect(rows(page).first()).toContainText('El SDK devuelve «Bienvenida»');
 await expect(page.getByTestId('lm-locale-change')).toContainText('EN → ES');
 expect(invariant(await server(page,'es'))).toEqual(invariant(before));
 await labelsVisible(page);await page.screenshot({path:shot('b02-c-root-es.png'),fullPage:true});
 await choose(page,102).click();await history(page,['terminal:90','edge:102','root:10']);
 await expect(rows(page).first()).toContainText('metadata del terminal, no un output');
 await expect(page.getByTestId('lm-terminal-explanation')).toContainText('no devuelve ningún output terminal');
 const terminal=await server(page,'es');
 await page.reload();await history(page,['terminal:90','edge:102','root:10']);
 expect(await server(page,'es')).toEqual(terminal);
 await page.getByRole('button',{name:'Reiniciar',exact:true}).click();await history(page,['root:10']);
 await choose(page,101).click();await history(page,['node:20','edge:101','root:10']);
 await expect(rows(page).first()).toContainText('El SDK devuelve «Introducción»');
 await expect(rows(page).nth(1)).toContainText('Su label en la definición es «Ver introducción»');
 await expect(rows(page).last()).toContainText('En la definición');
 await page.getByRole('button',{name:'EN',exact:true}).click();await history(page,['node:20','edge:101','root:10']);
 await expect(rows(page).nth(1)).toContainText('Its label in the definition is “Read the introduction”');
 await labelsVisible(page);await page.screenshot({path:shot('b02-c-node20-en.png'),fullPage:true});
 await choose(page,201).click();await history(page,['terminal:90','edge:201','node:20','edge:101','root:10']);
 await expect(page.getByTestId('lm-terminal-explanation')).toContainText('returns no terminal output');
 await labelsVisible(page);await page.screenshot({path:shot('b02-c-terminal-en.png'),fullPage:true});
 await axe(page,'b02-c-terminal-en');
});
test('C: activity remains unavailable on uncertain mutation and locale conflict, then reconciles from history',async({page,context})=>{
 await page.goto('/labels-metadata/');await history(page,['root:10']);
 const other=await context.newPage();await other.goto('/labels-metadata/');await history(other,['root:10']);
 await choose(other,101).click();await history(other,['node:20','edge:101','root:10']);
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(page.getByRole('alert')).toContainText('La ejecución ha cambiado');
 await expect(page.getByTestId('lm-activity-unavailable')).toBeVisible();
 await expect(rows(page)).toHaveCount(0);await expect(page.getByTestId('lm-locale-change')).toHaveCount(0);
 await page.getByRole('button',{name:'Adoptar ejecución observada'}).click();await history(page,['node:20','edge:101','root:10']);
 await other.close();
 let writes=0;await page.route('**/labels-metadata/api/run/choose',async route=>{writes++;await route.fetch();await route.abort();});
 await choose(page,201).click();await expect(page.getByTestId('lm-activity-unavailable')).toBeVisible();await expect(rows(page)).toHaveCount(0);
 await page.reload();await expect(page.getByTestId('lm-activity-unavailable')).toBeVisible();
 await page.getByRole('button',{name:'Consultar ejecución actual'}).click();
 await history(page,['terminal:90','edge:201','node:20','edge:101','root:10']);expect(writes).toBe(1);
});
test('C: B02 shared source viewers display and copy exact bilingual JSON/FlowDSL without changing state',async({page,context,baseURL})=>{
 await context.grantPermissions(['clipboard-read','clipboard-write'],{origin:new URL(baseURL!).origin});
 await page.setViewportSize({width:1440,height:900});await page.goto('/labels-metadata/');await history(page,['root:10']);
 const before=await server(page),source=await (await page.request.get(prefix+'source')).json();
 for(const [label,key] of [['Graph JSON','json'],['FlowDSL','dsl']]){
  const trigger=page.getByRole('button',{name:label,exact:true});await trigger.click();
  const dialog=page.getByRole('dialog'),code=dialog.getByTestId('source-code');
  await expect(code).toBeVisible();expect(await code.textContent()).toBe(source[key]);
  await expect(code.locator('.ek-code-string').first()).toBeVisible();
  await dialog.getByRole('button',{name:'Copy code'}).click();await expect(dialog.getByRole('status')).toHaveText('Code copied.');
  expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(source[key]);
  await page.screenshot({path:shot('b02-c-'+key+'-viewer.png'),fullPage:true});await axe(page,'b02-c-'+key+'-viewer');
  await page.keyboard.press('Escape');await expect(dialog).not.toBeVisible();await expect(trigger).toBeFocused();
 }
 expect(await server(page)).toEqual(before);await history(page,['root:10']);
});
test('C: invalid source is rejected, retry and real clipboard fallback preserve exact text in mobile ES',async({page,context,baseURL})=>{
 await context.grantPermissions(['clipboard-read','clipboard-write'],{origin:new URL(baseURL!).origin});
 await page.setViewportSize({width:320,height:844});await page.goto('/labels-metadata/');await history(page,['root:10']);
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(rows(page).first()).toContainText('Bienvenida');
 const before=await server(page,'es'),source=await (await page.request.get(prefix+'source')).json();
 const invalid=JSON.parse(source.json);invalid.metadata[0].title='Incorrect';
 await page.route('**/labels-metadata/api/source',route=>route.fulfill({json:{...source,json:JSON.stringify(invalid)}}));
 await page.getByRole('button',{name:'Graph JSON',exact:true}).click();const dialog=page.getByRole('dialog');
 await expect(dialog.getByRole('alert')).toContainText('No se ha podido verificar');await expect(dialog.getByRole('button',{name:'Copiar código'})).toBeDisabled();
 await page.unroute('**/labels-metadata/api/source');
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
test('C: index, both desktop heights, readable activity and real blocker-selector regression',async({page})=>{
 await page.setViewportSize({width:1440,height:900});
 await page.addInitScript(()=>{document.addEventListener('DOMContentLoaded',()=>{const style=document.createElement('style');style.textContent='[class^="ad-"],[class*=" ad-"],[id^="ad-"]{display:none!important}';document.head.append(style);});});
 await page.goto('/');await expect(page.locator('[data-catalog]')).toHaveCount(3);
 for(const cat of ['basic','advanced','app'])await expect(page.locator('[data-catalog="'+cat+'"] .demo-card')).toHaveCount(4);
 await expect(page.locator('a[data-demo]')).toHaveCount(12);await expect(page.locator('[data-planned]')).toHaveCount(0);
 await expect(page.locator('[data-planned] a,[data-planned] button')).toHaveCount(0);
 await expect(page.locator('[data-slot=APP04]')).toHaveAttribute('href','/configurator/');
 await expect(page.locator('[data-demo="B02"] .ready-label')).toHaveText('Available');
 await page.screenshot({path:shot('b02-c-index-en.png'),fullPage:true});
 await page.locator('[data-demo="B02"]').click();await history(page,['root:10']);await labelsVisible(page);
 expect(await page.locator('[class^="ad-"],[class*=" ad-"],[id^="ad-"]').count()).toBe(0);
 const metrics=[await aboveFold(page)];
 await choose(page,101).click();await history(page,['node:20','edge:101','root:10']);metrics.push(await aboveFold(page));
 await choose(page,201).click();await history(page,['terminal:90','edge:201','node:20','edge:101','root:10']);metrics.push(await aboveFold(page));
 const list=page.getByTestId('lm-activity-list');await list.focus();await page.keyboard.press('End');await expect.poll(()=>list.evaluate(e=>e.scrollTop)).toBeGreaterThan(0);
 await page.getByRole('button',{name:'Reset',exact:true}).click();await history(page,['root:10']);await expect.poll(()=>list.evaluate(e=>e.scrollTop)).toBe(0);
 await page.setViewportSize({width:1280,height:768});await page.evaluate(()=>window.scrollTo(0,0));
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(rows(page).first()).toContainText('Bienvenida');
 await page.getByRole('button',{name:'Ajustar',exact:true}).click();metrics.push(await aboveFold(page));
 await choose(page,101).click();await expect(rows(page).first()).toContainText('Introducción');metrics.push(await aboveFold(page));
 await page.screenshot({path:shot('b02-c-node20-es-1280.png')});
 if(evidence)writeFileSync(join(evidence,'b02-c-layout-metrics.json'),JSON.stringify(metrics,null,2));
 await axe(page,'b02-c-node20-es-1280');
 await page.getByRole('link',{name:'Volver al Showcase'}).click();
 await expect(page.getByRole('heading',{level:1})).toHaveText('Explora ExecKernel');
 await expect(page.locator('[data-demo="B02"] .ready-label')).toHaveText('Disponible');
});
test('C: portrait graph improves fit and keeps labels and execution stable across locale and state',async({page})=>{
 await page.setViewportSize({width:390,height:844});await page.goto('/labels-metadata/');await history(page,['root:10']);
 await expect(page.locator('.lm-graph-preview')).toHaveAttribute('data-layout','portrait');
 await page.getByRole('button',{name:'Fit',exact:true}).click();await labelsVisible(page);
 const measure=async()=>page.evaluate(()=>{
  const box=(el:Element)=>el.getBoundingClientRect().toJSON();
  const labels=[...document.querySelectorAll('.react-flow__edge text')].map(e=>({id:e.closest('.react-flow__edge')!.getAttribute('data-id'),rect:box(e)}));
  const nodes=[...document.querySelectorAll('.react-flow__node')].map(e=>({id:e.getAttribute('data-id'),rect:box(e),transform:(e as HTMLElement).style.transform}));
  return {labels,nodes,canvas:box(document.querySelector('[data-testid="graph-canvas"]')!),viewport:(document.querySelector('.react-flow__viewport') as HTMLElement).style.transform,
    paths:[...document.querySelectorAll('.react-flow__edge path.react-flow__edge-path')].map(e=>e.getAttribute('d'))};
 });
 const first=await measure();expect(first.labels).toHaveLength(3);
 const fitted=(m:Awaited<ReturnType<typeof measure>>)=>{
  for(const {rect} of [...m.labels,...m.nodes]){expect(rect.left).toBeGreaterThanOrEqual(m.canvas.left-1);expect(rect.right).toBeLessThanOrEqual(m.canvas.right+1);expect(rect.top).toBeGreaterThanOrEqual(m.canvas.top-1);expect(rect.bottom).toBeLessThanOrEqual(m.canvas.bottom+1);}
 };
 fitted(first);
 const stable=(m:Awaited<ReturnType<typeof measure>>)=>({nodes:m.nodes.map(n=>[n.id,n.transform]),paths:m.paths,viewport:m.viewport});
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(rows(page).first()).toContainText('Bienvenida');await labelsVisible(page);
 const localized=await measure();expect(stable(localized)).toEqual(stable(first));fitted(localized);
 await choose(page,101).click();await history(page,['node:20','edge:101','root:10']);await labelsVisible(page);
 expect(stable(await measure())).toEqual(stable(first));
 await page.getByRole('link',{name:'Ir al grafo',exact:false}).click();await expect(page.locator('#demo-graph-title')).toBeFocused();
 await page.locator('.lm-edge-details summary').click();await expect(page.getByTestId('lm-edge-201')).toContainText('Finalizar visita');
 await page.getByRole('link',{name:'Volver a la ejecución',exact:false}).click();await page.getByRole('link',{name:'Ir a la actividad',exact:false}).click();await expect(page.locator('#demo-activity-title')).toBeFocused();
 await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:shot('b02-c-mobile-es.png'),fullPage:true});await axe(page,'b02-c-mobile-es');
});

test('B02 layout pilot: four distinct cards, provenance and terminal explanation outside execution',async({page})=>{
 await page.setViewportSize({width:1440,height:900});await page.goto('/labels-metadata/');await history(page,['root:10']);
 const card=(name:string)=>page.getByTestId('lm-card-'+name);
 const names=['try','execution','path','didactic'];
 const checkCards=async()=>{
  for(const name of names)await expect(card(name)).toBeVisible();
  expect(await page.locator('.lm-card-layout > section[data-testid^="lm-card-"]').evaluateAll(es=>es.map(e=>e.getAttribute('data-testid')))).toEqual(names.map(n=>'lm-card-'+n));
  const rects=await Promise.all(names.map(n=>card(n).boundingBox()));
  for(let i=1;i<rects.length;i++)expect(rects[i]!.y).toBeGreaterThanOrEqual(rects[i-1]!.y+rects[i-1]!.height+10);
  expect(await card('try').evaluate(e=>getComputedStyle(e).backgroundColor)).toBe('rgb(255, 255, 255)');
  expect(await card('execution').evaluate(e=>getComputedStyle(e).backgroundColor)).toBe('rgb(255, 255, 255)');
  expect(await card('path').evaluate(e=>getComputedStyle(e).backgroundColor)).toBe('rgb(243, 245, 248)');
  expect(await card('didactic').evaluate(e=>getComputedStyle(e).backgroundColor)).toBe('rgb(237, 244, 255)');
  await expect(card('try').locator('.lm-info-icon svg')).toHaveCount(1);
  await expect(card('didactic').locator('.lm-info-icon svg')).toHaveCount(1);
  await expect(card('execution').locator('.ek-demo-card-heading svg')).toHaveCount(0);
  await expect(card('execution').getByTestId('lm-current')).toHaveCount(1);
  await expect(card('path').getByTestId('lm-route')).toHaveCount(1);
  await expect(card('didactic').getByTestId('lm-provenance')).toHaveCount(1);
  await expect(card('execution').locator('.lm-concepts,.lm-route,.lm-provenance,.lm-terminal-explanation')).toHaveCount(0);
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 };
 await checkCards();await page.screenshot({path:shot('b02-cards-root-en.png'),fullPage:true});
 const initial=await server(page);
 await card('didactic').getByTestId('lm-provenance').locator('summary').click();
 expect(await server(page)).toEqual(initial);
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await history(page,['root:10']);await checkCards();await expect(card('didactic').getByTestId('lm-provenance')).toHaveAttribute('open','');
 expect(invariant(await server(page,'es'))).toEqual(invariant(initial));
 await choose(page,101).click();await history(page,['node:20','edge:101','root:10']);
 await expect(card('path').getByTestId('lm-route')).toHaveText('#10─ #101 →#20');
 await choose(page,201).click();await history(page,['terminal:90','edge:201','node:20','edge:101','root:10']);
 await expect(card('didactic').getByTestId('lm-terminal-explanation')).toContainText('no devuelve ningún output terminal');
 await checkCards();await page.screenshot({path:shot('b02-cards-terminal-es.png'),fullPage:true});await axe(page,'b02-cards-terminal-es');
 await page.getByRole('button',{name:'Reiniciar',exact:true}).click();await history(page,['root:10']);
 await card('didactic').getByTestId('lm-provenance').locator('summary').click();
 await page.setViewportSize({width:390,height:844});await checkCards();
 const graph=await page.locator('.ek-demo-graph').boundingBox(),didactic=await card('didactic').boundingBox(),path=await card('path').boundingBox();
 expect(graph!.y).toBeGreaterThan(path!.y+path!.height);expect(didactic!.y).toBeGreaterThan(graph!.y+graph!.height);
 await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:shot('b02-cards-mobile-es.png'),fullPage:true});await axe(page,'b02-cards-mobile-es');
});
