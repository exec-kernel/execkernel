import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync,readFileSync} from 'node:fs';
import {join,resolve} from 'node:path';

const path='/webhook-lab/',prefix=path+'api/',evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
const rows=(p:Page)=>p.getByTestId('wl-activity-list').locator('li');
const choose=(p:Page)=>p.getByTestId('wl-choose'),receiver=(p:Page)=>p.getByTestId('wl-receiver');
const root=['root:10'],middlePath=['node:20','edge:101',...root],terminalPath=['terminal:90','edge:201',...middlePath];
const receiptPath=['delivery:90',...terminalPath];
const unobserved={status:'unconfirmed',attemptsObserved:null,request:null,httpStatus:null,receivedBody:null};
async function server(p:Page,lang='en'){const r=await p.request.get(prefix+'run?lang='+lang);expect(r.ok(),await r.text()).toBe(true);return (await r.json()).run;}
async function history(p:Page,path:string[]){await expect(rows(p)).toHaveCount(path.length);expect(await rows(p).evaluateAll(es=>es.map(e=>e.getAttribute('data-kind')+':'+e.getAttribute('data-element-id')))).toEqual(path);}
async function open(p:Page){await p.addInitScript(()=>{if(!localStorage.getItem('execkernel-showcase-language'))localStorage.setItem('execkernel-showcase-language','en');});await p.goto(path);await history(p,root);}
async function draftProduct(p:Page){await p.locator('#wl-product').selectOption('monitor-27');await p.locator('#wl-quantity').fill('4');}
async function middle(p:Page){await draftProduct(p);await choose(p).click();await history(p,middlePath);}
async function draftDispatch(p:Page){await p.locator('#wl-warehouse').selectOption('valencia');await p.locator('#wl-priority').selectOption('urgent');}
async function shot(p:Page,name:string,fullPage=true){if(evidence){mkdirSync(evidence,{recursive:true});await p.screenshot({path:join(evidence,'a03-c-'+name+'.png'),fullPage});}}
async function axe(p:Page,name:string){
 const report=await new AxeBuilder({page:p}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence){mkdirSync(evidence,{recursive:true});writeFileSync(join(evidence,'a03-c-'+name+'-axe.json'),JSON.stringify(report.violations,null,2));}
 expect(report.violations).toEqual([]);
}
test('A03 C: confirmed alternating history, actual context and receipt only; locale, reload and reset',async({page})=>{
 await open(page);await expect(page.getByRole('heading',{name:'What you can try'})).toBeVisible();await expect(page.getByRole('heading',{name:'How the webhook works'})).toBeVisible();
 const initial=await server(page);await draftProduct(page);await history(page,root);expect(await server(page)).toEqual(initial);
 await choose(page).click();await history(page,middlePath);await expect(rows(page).nth(1)).toContainText('product = monitor-27 · quantity = 4');
 const before=await server(page);await draftDispatch(page);await history(page,middlePath);expect(await server(page)).toEqual(before);
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(choose(page)).toHaveText(/Confirmar expedición/);await history(page,middlePath);await expect(rows(page).nth(1)).toContainText('Arista #101 recorrida');
 await choose(page).click();await history(page,receiptPath);
 const end=await server(page,'es'),bytes=Buffer.byteLength(end.delivery.receivedBody);
 await expect(rows(page).first()).toHaveAttribute('data-delivery-status','received');await expect(rows(page).first()).toContainText('JSON recibido · HTTP 200');await expect(rows(page).first()).toContainText(bytes+' bytes');
 await expect(rows(page).nth(2)).toContainText('warehouse = valencia · priority = urgent');
 await expect(rows(page).nth(4)).toContainText('product = monitor-27 · quantity = 4');
 await page.getByRole('button',{name:'EN',exact:true}).click();await expect(rows(page).first()).toContainText('JSON received · HTTP 200');
 await page.reload();await history(page,receiptPath);await expect(rows(page).first()).toContainText('JSON received · HTTP 200');
 const en=await server(page);expect(en.delivery).toEqual(end.delivery);expect(en.revision).toBe(end.revision);
 await page.getByTestId('wl-reset').click();await page.getByTestId('wl-confirm-reset').click();await history(page,root);expect((await server(page)).runId).not.toBe(end.runId);
});
test('A03 C: no fabricated delivery event on unobserved terminal; read adds only the verified receipt',async({page})=>{
 await open(page);await middle(page);let sends=0;
 await page.route('**/webhook-lab/api/run/choose',async route=>{
  sends++;const response=await route.fetch(),body=await response.json();expect(body.run.delivery.status).toBe('received');body.run.delivery=unobserved;await route.fulfill({response,json:body});
 });
 await draftDispatch(page);await choose(page).click();await history(page,terminalPath);await expect(receiver(page)).toHaveAttribute('data-status','unconfirmed');await expect(rows(page).first()).toContainText('Delivery is a separate outcome');
 await expect(page.locator('.wl-activity-list li[data-delivery-status]')).toHaveCount(0);
 await axe(page,'unobserved');await shot(page,'unobserved');
 const saved=await server(page);await page.getByTestId('wl-check-receipt').click();await history(page,receiptPath);await expect(rows(page).first()).toContainText('JSON received · HTTP 200');
 expect(await server(page)).toEqual(saved);expect(sends).toBe(1);
});
test('A03 C: observed failure is not a received event; hide history while mutation is uncertain',async({page})=>{
 await open(page);await middle(page);
 await page.route('**/webhook-lab/api/run/choose',async route=>{await route.abort();});
 await draftDispatch(page);await choose(page).click();await expect(page.getByTestId('wl-activity-unavailable')).toBeVisible();await expect(rows(page)).toHaveCount(0);
 await page.getByTestId('wl-read').click();await history(page,middlePath);
 await page.unroute('**/webhook-lab/api/run/choose');
 await page.route('**/webhook-lab/api/run/choose',async route=>{
  const response=await route.fetch(),body=await response.json();expect(body.run.delivery.status).toBe('received');
  body.run.delivery={...body.run.delivery,status:'rejected',httpStatus:503,receivedBody:null};await route.fulfill({response,json:body});
 });
 await choose(page).click();await history(page,receiptPath);await expect(rows(page).first()).toHaveAttribute('data-delivery-status','rejected');await expect(rows(page).first()).toContainText('Delivery rejected · HTTP 503');await expect(rows(page).first()).not.toContainText('JSON received');
 await axe(page,'rejected');await shot(page,'rejected');
});
test('A03 C: exact graph JSON, real FlowDSL and three fixed implementation files, copy and no mutation',async({page,context})=>{
 await context.grantPermissions(['clipboard-read','clipboard-write']);await open(page);
 const src=await (await page.request.get(prefix+'source')).json(),before=await server(page);
 expect(src.json).toBe(readFileSync(resolve('../../webhook-lab/graphs/webhook-lab.v1.json'),'utf8'));
 expect(src.dsl).toContain('execkernel.node.terminal');expect(src.dsl).toContain('http://showcase-webhook-http:8082/webhook/receive');
 let writes=0;page.on('request',r=>{if(r.method()==='POST'&&r.url().includes(prefix))writes++;});
 for(const [label,value] of [['Graph JSON',src.json],['FlowDSL',src.dsl]]){
  const trigger=page.getByRole('button',{name:label,exact:true});await trigger.click();const dialog=page.getByRole('dialog'),code=dialog.getByTestId('source-code');
  await expect(code).toBeVisible();expect(await code.textContent()).toBe(value);
  await dialog.getByRole('button',{name:'Copy code'}).click();await expect(dialog.getByRole('status')).toHaveText('Code copied.');expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(value);
  await page.keyboard.press('Escape');await expect(trigger).toBeFocused();
 }
 const trigger=page.getByRole('button',{name:'Source code',exact:true});await trigger.click();const dialog=page.getByRole('dialog'),code=dialog.getByTestId('source-code');
 for(const [name,file,language] of [['Delivery.php','backend/src/Delivery.php','PHP'],['WebhookLabService.php','backend/src/WebhookLabService.php','PHP'],['receive.cjs','receiver/receive.cjs','JavaScript']]){
  const value=readFileSync(resolve('../../webhook-lab',file!),'utf8'),tab=dialog.getByRole('button',{name:name,exact:true});await tab.click();
  await expect(tab).toHaveAttribute('aria-pressed','true');await expect(code).toBeVisible();expect(await code.textContent()).toBe(value);
  await expect(dialog.locator('.ek-code-viewer-toolbar')).toContainText(language+' · Read-only');
  await dialog.getByRole('button',{name:'Copy code'}).click();await expect(dialog.getByRole('status')).toHaveText('Code copied.');expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(value);
  if(name==='receive.cjs'){await axe(page,'receiver-source');await shot(page,'receiver-source');}
 }
 await page.keyboard.press('Escape');await expect(trigger).toBeFocused();expect(writes).toBe(0);expect(await server(page)).toEqual(before);await history(page,root);
});
test('A03 C: changed fixture and wrong source identity fail closed; explicit retry',async({page})=>{
 await page.setViewportSize({width:390,height:844});await open(page);
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(page.getByRole('heading',{name:'Cómo funciona el webhook'})).toBeVisible();
 const before=await server(page,'es'),route='**/webhook-lab/api/source';
 await page.route(route,async r=>{const response=await r.fetch(),body=await response.json();body.json+=' ';await r.fulfill({response,json:body});});
 await page.getByRole('button',{name:'Graph JSON',exact:true}).click();const dialog=page.getByRole('dialog');
 await expect(dialog.getByRole('alert')).toContainText('No se ha podido verificar');await expect(dialog.getByTestId('source-code')).toHaveCount(0);await expect(dialog.getByRole('button',{name:'Copiar código'})).toBeDisabled();
 await page.unroute(route);await dialog.getByRole('button',{name:'Reintentar'}).click();const code=dialog.getByTestId('source-code');await expect(code).toBeVisible();
 const original=readFileSync(resolve('../../webhook-lab/graphs/webhook-lab.v1.json'),'utf8');expect(await code.textContent()).toBe(original);
 await page.keyboard.press('Escape');
 await page.route(route,async r=>{const response=await r.fetch(),body=await response.json();body.checksum='a'.repeat(64);await r.fulfill({response,json:body});});
 await page.getByRole('button',{name:'Source code',exact:true}).click();await expect(dialog.getByRole('alert')).toBeVisible();await expect(dialog.getByTestId('source-code')).toHaveCount(0);
 await page.unroute(route);await dialog.getByRole('button',{name:'Reintentar'}).click();await expect(dialog.getByTestId('source-code')).toBeVisible();await page.keyboard.press('Escape');
 expect(await server(page,'es')).toEqual(before);await history(page,root);
});
test('A03 C: catalogue EN/ES, live desktop and mobile graph, activity and terminal JSON',async({page})=>{
 await page.setViewportSize({width:1280,height:768});await page.goto('/');
 await expect(page.locator('[data-catalog=advanced] a[data-demo]')).toHaveCount(4);await expect(page.locator('a[data-demo]')).toHaveCount(12);
 await expect(page.locator('[data-planned]')).toHaveCount(0);await expect(page.locator('[data-demo=A04]')).toHaveAttribute('href','/qr-pass/');await expect(page.locator('[data-slot=APP04]')).toHaveAttribute('href','/configurator/');
 await expect(page.locator('[data-demo=A03]')).toContainText('Webhooks · Webhook Lab');
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(page.locator('[data-demo=A03]')).toContainText('JSON HTTP real');
 await shot(page,'catalog-es');await page.locator('[data-demo=A03]').click();await history(page,root);
 await expect(page.getByRole('heading',{name:'Qué puedes probar'})).toBeVisible();
 await middle(page);await page.evaluate(()=>window.scrollTo(0,0));await page.getByRole('button',{name:'Ajustar',exact:true}).click();
 await expect.poll(()=>page.evaluate(()=>{
  const g=document.querySelector('.wl-graph-preview .ek-graph-canvas')!.getBoundingClientRect(),ns=[...document.querySelectorAll('.react-flow__node')].map(e=>e.getBoundingClientRect());
  const a=document.querySelector('[data-testid=wl-activity-list] li')!.getBoundingClientRect(),button=document.querySelector('[data-testid=wl-choose]')!.getBoundingClientRect();
  const tools=document.querySelector('.ek-graph-tools')!.getBoundingClientRect();
  return ns.length===3&&ns.every(n=>n.left>=g.left-1&&n.right<=g.right+1)&&g.bottom<=innerHeight&&tools.bottom<=Math.min(...ns.map(n=>n.top))+1&&a.bottom>a.top&&button.bottom>button.top;
 })).toBe(true);
 await shot(page,'desktop-es',false);
 await draftDispatch(page);await choose(page).click();await history(page,receiptPath);await expect(receiver(page)).toHaveAttribute('data-status','received');await page.evaluate(()=>window.scrollTo(0,0));
 await axe(page,'terminal');await shot(page,'terminal');
 await page.setViewportSize({width:390,height:844});await page.getByRole('link',{name:/Ir al grafo/}).click();await expect(page.locator('#demo-graph-title')).toBeFocused();
 await page.getByRole('button',{name:'Ajustar',exact:true}).click();
 await expect.poll(()=>page.evaluate(()=>{
  const g=document.querySelector('.wl-graph-preview .ek-graph-canvas')!.getBoundingClientRect(),ns=[...document.querySelectorAll('.react-flow__node')].map(e=>e.getBoundingClientRect());
  const tools=document.querySelector('.ek-graph-tools')!.getBoundingClientRect();
  return ns.length===3&&document.documentElement.scrollWidth<=innerWidth+1&&tools.bottom<=Math.min(...ns.map(n=>n.top))+1&&ns.every(n=>n.left>=g.left-1&&n.right<=g.right+1&&n.top>=g.top-1&&n.bottom<=g.bottom+1);
 })).toBe(true);
 await page.getByRole('link',{name:/Ir a la actividad/}).click();await expect(page.locator('#demo-activity-title')).toBeFocused();await expect(rows(page).first()).toContainText('JSON recibido');
 await axe(page,'mobile');await shot(page,'mobile');
});
