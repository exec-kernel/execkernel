import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync,readFileSync} from 'node:fs';
import {join,resolve} from 'node:path';

const path='/qr-pass/',prefix=path+'api/',evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
const rows=(p:Page)=>p.getByTestId('qp-activity-list').locator('li');
const choose=(p:Page)=>p.getByTestId('qp-choose'),input=(p:Page)=>p.getByTestId('qp-name-input');
const root=['root:10'],terminal=['terminal:90','edge:101','root:10'];
async function server(p:Page,lang='en'){const r=await p.request.get(prefix+'run?lang='+lang);expect(r.ok(),await r.text()).toBe(true);return (await r.json()).run;}
async function history(p:Page,path:string[]){await expect(rows(p)).toHaveCount(path.length);expect(await rows(p).evaluateAll(es=>es.map(e=>e.getAttribute('data-kind')+':'+e.getAttribute('data-element-id')))).toEqual(path);}
async function open(p:Page){await p.addInitScript(()=>{if(!localStorage.getItem('execkernel-showcase-language'))localStorage.setItem('execkernel-showcase-language','en');});await p.goto(path);await history(p,root);}
async function finish(p:Page,name='Álvaro'){await input(p).fill(name);await choose(p).click();await history(p,terminal);await expect(p.getByTestId('qp-qr')).toBeVisible();}
async function shot(p:Page,name:string,fullPage=true){if(evidence){mkdirSync(evidence,{recursive:true});await p.screenshot({path:join(evidence,'a04-c-'+name+'.png'),fullPage});}}
async function axe(p:Page,name:string){
 const report=await new AxeBuilder({page:p}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence){mkdirSync(evidence,{recursive:true});writeFileSync(join(evidence,'a04-c-'+name+'-axe.json'),JSON.stringify(report.violations,null,2));}
 expect(report.violations).toEqual([]);
}
test('A04 C: real alternating activity and output explanation; draft, locale, reload and reset',async({page})=>{
 await open(page);await expect(page.getByRole('heading',{name:'What you can try'})).toBeVisible();
 await expect(page.getByRole('heading',{name:'How custom outputs work'})).toBeVisible();
 await expect(page.locator('.qp-concepts dt')).toHaveCount(6);
 const initial=await server(page);await input(page).fill('Álvaro');await history(page,root);expect(await server(page)).toEqual(initial);
 await choose(page).click();await history(page,terminal);const end=await server(page);
 expect(end.payload.outputs[0].content).toBe('Álvaro');await expect(rows(page).first()).toContainText('Verified qr-pass output: Álvaro');
 await expect(rows(page).first()).toContainText('no scan is recorded');await expect(rows(page).nth(1)).toContainText('name = Álvaro');
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(rows(page).first()).toContainText('Output qr-pass verificado: Álvaro');
 await expect(rows(page).nth(1)).toContainText('Arista #101 recorrida');
 await history(page,terminal);await expect(page.getByTestId('qp-link')).toHaveAttribute('href',end.payload.outputs[0].url);
 await page.reload();await history(page,terminal);const es=await server(page,'es');expect(es.revision).toBe(end.revision);expect(es.state).toEqual(end.state);
 await page.getByTestId('qp-reset').click();await page.getByTestId('qp-confirm-reset').click();await history(page,root);expect((await server(page,'es')).runId).not.toBe(end.runId);
});
test('A04 C: consuming the verified link does not fabricate a scan, visit, event or mutation',async({page,context})=>{
 await open(page);await finish(page);const before=await server(page),original=await rows(page).allTextContents();let writes=0;
 page.on('request',r=>{if(r.method()==='POST'&&r.url().includes(prefix))writes++;});
 const next=context.waitForEvent('page');await page.getByTestId('qp-link').click();const popup=await next;await popup.waitForLoadState('domcontentloaded');
 expect(popup.url()).toBe(before.payload.outputs[0].url);await expect(popup.getByRole('heading',{name:'Welcome, Álvaro!',exact:true})).toBeVisible();await popup.close();
 await history(page,terminal);expect(await rows(page).allTextContents()).toEqual(original);expect(await server(page)).toEqual(before);expect(writes).toBe(0);
 await axe(page,'terminal');await shot(page,'terminal');
});
test('A04 C: uncertain output hides activity until confirmed read; no replay',async({page})=>{
 await open(page);let sends=0;
 await page.route('**/qr-pass/api/run/choose',async route=>{sends++;expect((await route.fetch()).ok()).toBe(true);await route.abort();});
 await input(page).fill('山田');await choose(page).click();await expect(page.getByTestId('qp-recovery')).toBeVisible();
 await expect(page.getByTestId('qp-activity-unavailable')).toBeVisible();await expect(rows(page)).toHaveCount(0);await expect(page.getByTestId('qp-qr')).toHaveCount(0);
 const saved=await server(page);expect(saved.state.context.name).toBe('山田');await axe(page,'uncertain');await shot(page,'uncertain');
 await page.reload();await expect(page.getByTestId('qp-activity-unavailable')).toBeVisible();
 await page.getByTestId('qp-read').click();await history(page,terminal);await expect(rows(page).first()).toContainText('Verified qr-pass output: 山田');
 expect(await server(page)).toEqual(saved);expect(sends).toBe(1);
});
test('A04 C: exact fixture, SDK FlowDSL and five reviewed extension files; copy and no mutation',async({page,context})=>{
 await context.grantPermissions(['clipboard-read','clipboard-write']);await open(page);
 const src=await (await page.request.get(prefix+'source')).json(),before=await server(page);
 expect(src.json).toBe(readFileSync(resolve('../../qr-pass/graphs/qr-pass.v1.json'),'utf8'));
 expect(JSON.parse(src.json).outputs).toEqual([]);expect(src.dsl).toContain('qr-pass');
 let writes=0;page.on('request',r=>{if(r.method()==='POST'&&r.url().includes(prefix))writes++;});
 for(const [label,value] of [['Graph JSON',src.json],['FlowDSL',src.dsl]]){
  const trigger=page.getByRole('button',{name:label,exact:true});await trigger.click();const dialog=page.getByRole('dialog'),code=dialog.getByTestId('source-code');
  await expect(code).toBeVisible();expect(await code.textContent()).toBe(value);
  await dialog.getByRole('button',{name:'Copy code'}).click();await expect(dialog.getByRole('status')).toHaveText('Code copied.');expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(value);
  await page.keyboard.press('Escape');await expect(trigger).toBeFocused();
 }
 const trigger=page.getByRole('button',{name:'Source code',exact:true});await trigger.click();const dialog=page.getByRole('dialog'),code=dialog.getByTestId('source-code');
 for(const name of ['qr-pass-plugin.json','QrPassType.php','QrPassPayloadHook.php','QrPassPlugin.php','PluginRegistration.php']){
  const value=readFileSync(resolve('../../qr-pass/backend/src',name),'utf8'),tab=dialog.getByRole('button',{name,exact:true});await tab.click();
  await expect(tab).toHaveAttribute('aria-pressed','true');await expect(code).toBeVisible();expect(await code.textContent()).toBe(value);expect(src.files[name]).toBe(value);
  await expect(dialog.locator('.ek-code-viewer-toolbar')).toContainText((name.endsWith('.json')?'JSON':'PHP')+' · Read-only');
  await dialog.getByRole('button',{name:'Copy code'}).click();await expect(dialog.getByRole('status')).toHaveText('Code copied.');expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(value);
  if(name==='QrPassPayloadHook.php'){await axe(page,'hook-source');await shot(page,'hook-source');}
 }
 await page.keyboard.press('Escape');await expect(trigger).toBeFocused();expect(writes).toBe(0);expect(await server(page)).toEqual(before);await history(page,root);
});
test('A04 C: altered fixture, extension and checksum fail closed; explicit source-only retry',async({page})=>{
 await page.setViewportSize({width:390,height:844});await open(page);
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(page.getByRole('heading',{name:'Cómo funcionan los outputs personalizados'})).toBeVisible();
 const before=await server(page,'es'),route='**/qr-pass/api/source';
 for(const [label,mutate] of [
  ['Graph JSON',(b:any)=>{b.json+=' ';}],
  ['Source code',(b:any)=>{b.files['QrPassType.php']+=' ';}],
  ['Source code',(b:any)=>{b.extensionChecksum='a'.repeat(64);}]
 ] as const){
  await page.route(route,async r=>{const response=await r.fetch(),body=await response.json();mutate(body);await r.fulfill({response,json:body});});
  await page.getByRole('button',{name:label,exact:true}).click();const dialog=page.getByRole('dialog');
  await expect(dialog.getByRole('alert')).toContainText('No se ha podido verificar');await expect(dialog.getByTestId('source-code')).toHaveCount(0);
  await expect(dialog.getByRole('button',{name:'Copiar código'})).toBeDisabled();
  await page.unroute(route);await dialog.getByRole('button',{name:'Reintentar'}).click();await expect(dialog.getByTestId('source-code')).toBeVisible();
  await page.keyboard.press('Escape');
 }
 expect(await server(page,'es')).toEqual(before);await history(page,root);
});
test('A04 C: full advanced catalogue EN/ES and compact desktop/mobile QR and activity',async({page})=>{
 await page.setViewportSize({width:1280,height:768});await page.goto('/');
 await expect(page.locator('[data-catalog=advanced] a[data-demo]')).toHaveCount(4);await expect(page.locator('a[data-demo]')).toHaveCount(12);
 await expect(page.locator('[data-planned]')).toHaveCount(0);await expect(page.locator('[data-slot=APP04]')).toHaveAttribute('href','/configurator/');
 await expect(page.locator('[data-demo=A04]')).toContainText('Custom outputs · QR Pass');
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(page.locator('[data-demo=A04]')).toContainText('Outputs personalizados · QR Pass');
 await shot(page,'catalog-es');await page.locator('[data-demo=A04]').click();await history(page,root);
 await expect(page.getByRole('heading',{name:'Qué puedes probar'})).toBeVisible();
 await input(page).fill('Álvaro');await page.evaluate(()=>window.scrollTo(0,0));await shot(page,'root-es',false);
 await choose(page).click();await history(page,terminal);await page.evaluate(()=>window.scrollTo(0,0));
 await expect.poll(()=>page.evaluate(()=>{
  const g=document.querySelector('.qp-graph-preview .ek-graph-canvas')!.getBoundingClientRect(),ns=[...document.querySelectorAll('.react-flow__node')].map(e=>e.getBoundingClientRect());
  const a=document.querySelector('[data-testid=qp-activity-list] li')!.getBoundingClientRect(),link=document.querySelector('[data-testid=qp-link]')!.getBoundingClientRect();
  const tools=document.querySelector('.ek-graph-tools')!.getBoundingClientRect();
  return ns.length===2&&ns.every(n=>n.left>=g.left-1&&n.right<=g.right+1&&n.top>=g.top-1&&n.bottom<=g.bottom+1)&&g.bottom<=innerHeight&&tools.bottom<=Math.min(...ns.map(n=>n.top))+1&&a.bottom>a.top&&link.bottom>link.top;
 })).toBe(true);
 await page.getByTestId('qp-link').scrollIntoViewIfNeeded();await expect(page.getByTestId('qp-link')).toBeInViewport();
 await page.evaluate(()=>window.scrollTo(0,0));await shot(page,'desktop-es',false);
 await page.setViewportSize({width:390,height:844});await page.getByRole('link',{name:/Ir al grafo/}).click();await expect(page.locator('#demo-graph-title')).toBeFocused();
 await page.getByRole('link',{name:/Ir a la actividad/}).click();await expect(page.locator('#demo-activity-title')).toBeFocused();
 await expect(rows(page).first()).toContainText('Output qr-pass verificado');
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)).toBe(true);
 await axe(page,'mobile');await shot(page,'mobile');
});
