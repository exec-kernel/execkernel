import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync} from 'node:fs';
import {join} from 'node:path';

const path='/webhook-lab/',prefix=path+'api/',evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
const journal='execkernel-showcase-webhook-lab-journal-v1';
const wait=(ms=75)=>new Promise<void>(r=>setTimeout(r,ms));
const choose=(p:Page)=>p.getByTestId('wl-choose'),receiver=(p:Page)=>p.getByTestId('wl-receiver'),code=(p:Page)=>p.getByTestId('wl-json');
const node=(p:Page,id:number)=>p.locator('.react-flow__node[data-id="'+id+'"]');
const product={product:'monitor-27',quantity:4},dispatch={warehouse:'valencia',priority:'urgent'};
const unobserved={status:'unconfirmed',attemptsObserved:null,request:null,httpStatus:null,receivedBody:null};
const id=(r:any,lang='en')=>({workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,lang});
async function server(p:Page,lang='en'){await wait();const r=await p.request.get(prefix+'run?lang='+lang);expect(r.ok(),await r.text()).toBe(true);return (await r.json()).run;}
async function current(p:Page,n:number){await expect(p.getByTestId('wl-current')).toBeVisible();await expect(node(p,n)).toHaveClass(/ek-graph-current/);await expect(p.locator('.wl-node>span')).toHaveText('#'+n);}
async function open(p:Page){
 await p.addInitScript(()=>{if(!localStorage.getItem('execkernel-showcase-language'))localStorage.setItem('execkernel-showcase-language','en');});
 await p.goto(path);await current(p,10);
}
async function fillProduct(p:Page,values=product){await p.locator('#wl-product').selectOption(values.product);await p.locator('#wl-quantity').fill(String(values.quantity));}
async function fillDispatch(p:Page,values=dispatch){await p.locator('#wl-warehouse').selectOption(values.warehouse);await p.locator('#wl-priority').selectOption(values.priority);}
async function middle(p:Page){await fillProduct(p);await expect(choose(p)).toBeEnabled();await choose(p).click();await current(p,20);}
async function terminal(p:Page){await fillDispatch(p);await expect(choose(p)).toBeEnabled();await choose(p).click();await current(p,90);await expect(receiver(p)).toHaveAttribute('data-status','received');}
async function finish(p:Page){await middle(p);await terminal(p);}
async function shot(p:Page,name:string,fullPage=true){if(evidence){mkdirSync(evidence,{recursive:true});await p.screenshot({path:join(evidence,'a03-b-'+name+'.png'),fullPage});}}
async function axe(p:Page,name:string){
 const report=await new AxeBuilder({page:p}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence){mkdirSync(evidence,{recursive:true});writeFileSync(join(evidence,'a03-b-'+name+'-axe.json'),JSON.stringify(report.violations,null,2));}
 expect(report.violations).toEqual([]);
}
async function assertReceipt(p:Page,r:any){
 expect(r.delivery.status).toBe('received');expect(r.delivery.httpStatus).toBe(200);expect(r.delivery.attemptsObserved).toBe(1);
 expect(r.delivery.receivedBody).toBe(r.delivery.request.body);
 await expect(receiver(p)).toHaveAttribute('data-status','received');
 await expect(p.getByTestId('wl-http-status')).toHaveText('200 OK');await expect(p.getByTestId('wl-attempts')).toHaveText('1');
 await expect(p.getByTestId('wl-content-type')).toContainText('application/json');
 await expect(p.getByTestId('wl-body')).toHaveAttribute('data-evidence','receipt');
 await expect(p.getByTestId('wl-view-formatted')).toHaveAttribute('aria-pressed','true');
 expect(await code(p).textContent()).toBe(JSON.stringify(JSON.parse(r.delivery.receivedBody),null,2));
 await p.getByTestId('wl-view-raw').click();expect(await code(p).textContent()).toBe(r.delivery.receivedBody);
 await p.getByTestId('wl-view-formatted').click();
}
test('A03 B: metadata inputs, drafts, one real terminal receipt and exact raw copy',async({page,context})=>{
 await context.grantPermissions(['clipboard-read','clipboard-write']);const writes:string[]=[],external:string[]=[],errors:string[]=[];
 page.on('request',r=>{if(r.method()==='POST'&&r.url().includes(prefix))writes.push(r.url().split(prefix)[1]!);if(r.url().includes('showcase-webhook-http:8082'))external.push(r.url());});
 page.on('pageerror',e=>errors.push(e.message));
 await open(page);await expect(choose(page)).toBeDisabled();await expect(receiver(page)).toHaveAttribute('data-status','not_triggered');await expect(code(page)).toHaveCount(0);
 await expect(page.getByTestId('wl-attempts')).toHaveText('0');await expect(page.locator('#wl-product')).toHaveValue('');await expect(page.locator('#wl-quantity')).toHaveValue('');
 const before=await server(page);expect(before.state.context).toEqual([]);
 await page.locator('#wl-product').selectOption('monitor-27');
 for(const q of ['0','101','1.5','-1','1e2']){await page.locator('#wl-quantity').fill(q);await expect(choose(page)).toBeDisabled();}
 await fillProduct(page);await expect(choose(page)).toBeEnabled();expect(await server(page)).toEqual(before);
 await expect(page.getByTestId('wl-context-product')).toHaveText('Not confirmed');
 await axe(page,'root');await shot(page,'root');
 await choose(page).click();await current(page,20);await expect(receiver(page)).toHaveAttribute('data-status','not_triggered');await expect(code(page)).toHaveCount(0);
 const m=await server(page);expect(m.state.context).toEqual(product);expect(m.delivery.attemptsObserved).toBe(0);
 await expect(page.getByTestId('wl-context-product')).toContainText('27-inch monitor');await expect(page.getByTestId('wl-context-quantity')).toHaveText('4');
 await expect(page.getByTestId('wl-context-warehouse')).toHaveText('Not confirmed');await expect(choose(page)).toBeDisabled();
 await fillDispatch(page);expect(await server(page)).toEqual(m);await axe(page,'middle');await shot(page,'middle');
 await choose(page).click();await current(page,90);await expect(receiver(page)).toHaveAttribute('data-status','received');
 const t=await server(page);expect(t.state.context).toEqual({...product,...dispatch});await assertReceipt(page,t);
 expect(JSON.parse(t.delivery.receivedBody).context).toEqual(t.state.context);
 await page.getByTestId('wl-copy').click();await expect(page.getByTestId('wl-copy-feedback')).toHaveText('Original JSON copied.');
 expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(t.delivery.receivedBody);
 expect(writes).toEqual(['run/start','run/choose','run/choose']);expect(external).toEqual([]);expect(errors).toEqual([]);
 expect(await server(page)).toEqual(t);
 if(evidence)writeFileSync(join(evidence,'a03-b-real-received.json'),t.delivery.receivedBody);
 await axe(page,'terminal');await shot(page,'terminal');
});
test('A03 B: locale, reload and explicit reset preserve receipt until new run',async({page})=>{
 await open(page);await middle(page);await fillDispatch(page);
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(choose(page)).toContainText('Confirmar expedición');await expect(page.locator('#wl-warehouse')).toHaveValue('valencia');await expect(page.locator('#wl-priority')).toHaveValue('urgent');
 await choose(page).click();await current(page,90);await expect(receiver(page)).toHaveAttribute('data-status','received');
 const before=await server(page,'es');let writes=0;page.on('request',r=>{if(r.method()==='POST'&&r.url().includes(prefix))writes++;});
 await page.getByRole('button',{name:'EN',exact:true}).click();await expect(receiver(page)).toContainText('JSON received');
 await page.reload();await current(page,90);await expect(receiver(page)).toHaveAttribute('data-status','received');
 const en=await server(page);expect(en.state).toEqual(before.state);expect(en.revision).toBe(before.revision);expect(en.delivery).toEqual(before.delivery);expect(writes).toBe(0);
 await assertReceipt(page,en);
 await page.getByTestId('wl-reset').click();await expect(page.getByTestId('wl-reset-confirm')).toContainText('does not undo a delivery');await page.getByRole('button',{name:'Cancel',exact:true}).click();expect(await server(page)).toEqual(en);expect(writes).toBe(0);
 await page.getByTestId('wl-reset').click();await page.getByTestId('wl-confirm-reset').click();await current(page,10);
 await expect(receiver(page)).toHaveAttribute('data-status','not_triggered');await expect(code(page)).toHaveCount(0);await expect(page.getByTestId('wl-attempts')).toHaveText('0');
 expect((await server(page)).runId).not.toBe(en.runId);expect(writes).toBe(1);
});
test('A03 B: lost committed terminal response survives reload and reads real receipt without replay',async({page})=>{
 await open(page);await middle(page);let sends=0;
 await page.route('**/webhook-lab/api/run/choose',async r=>{sends++;expect((await r.fetch()).ok()).toBe(true);await r.abort('failed');});
 await fillDispatch(page);await choose(page).click();await expect(page.getByTestId('wl-recovery')).toBeVisible();
 await expect(code(page)).toHaveCount(0);await expect(receiver(page)).toHaveAttribute('data-status','unknown');
 const committed=await server(page);expect(committed.state.isTerminal).toBe(true);expect(committed.delivery.status).toBe('received');
 await page.reload();await expect(page.getByTestId('wl-recovery')).toBeVisible();await expect(code(page)).toHaveCount(0);
 await page.getByTestId('wl-read').click();await current(page,90);await assertReceipt(page,committed);expect(sends).toBe(1);
 expect(await server(page)).toEqual(committed);expect(await page.evaluate(k=>sessionStorage.getItem(k),journal)).toBeNull();
});
test('A03 B: interrupted before commit preserves candidate after explicit read; no blind retry',async({page})=>{
 await open(page);await middle(page);const before=await server(page);let sends=0;
 await page.route('**/webhook-lab/api/run/choose',async r=>{sends++;await r.abort();});
 await fillDispatch(page);await choose(page).click();await expect(page.getByTestId('wl-recovery')).toBeVisible();await expect(code(page)).toHaveCount(0);
 await page.getByTestId('wl-read').click();await current(page,20);await expect(page.locator('#wl-warehouse')).toHaveValue('valencia');await expect(page.locator('#wl-priority')).toHaveValue('urgent');
 expect(await server(page)).toEqual(before);expect(sends).toBe(1);await expect(receiver(page)).toHaveAttribute('data-status','not_triggered');
 await page.unroute('**/webhook-lab/api/run/choose');await choose(page).click();await current(page,90);await expect(receiver(page)).toHaveAttribute('data-status','received');
});
test('A03 B: same terminal with different data requires explicit adoption, never expected receipt',async({page,baseURL})=>{
 await open(page);await middle(page);const before=await server(page);let sends=0;
 await page.route('**/webhook-lab/api/run/choose',async r=>{
  sends++;const x=await page.request.post(prefix+'run/choose',{data:{...id(before),edgeId:201,values:{warehouse:'madrid',priority:'standard'}},headers:{Origin:new URL(baseURL!).origin}});expect(x.ok()).toBe(true);await r.abort();
 });
 await fillDispatch(page);await choose(page).click();await expect(page.getByTestId('wl-recovery')).toBeVisible();await page.getByTestId('wl-read').click();
 await expect(page.getByTestId('wl-adopt')).toBeVisible();await expect(code(page)).toHaveCount(0);
 const observed=await server(page);expect(observed.state.context.warehouse).toBe('madrid');
 await page.getByTestId('wl-adopt').click();await current(page,90);await assertReceipt(page,observed);expect(sends).toBe(1);
});
test('A03 B: receipt may become confirmed at same revision, checking only reads',async({page})=>{
 await open(page);await middle(page);let sends=0;
 // Simulate observation during the durable commit-to-ack window, using the
 // actual terminal execution/revision from the real backend.
 await page.route('**/webhook-lab/api/run/choose',async route=>{
  sends++;const response=await route.fetch(),body=await response.json();expect(body.run.delivery.status).toBe('received');body.run.delivery=unobserved;await route.fulfill({response,json:body});
 });
 await fillDispatch(page);await choose(page).click();await current(page,90);await expect(receiver(page)).toHaveAttribute('data-status','unconfirmed');
 await expect(code(page)).toHaveCount(0);await expect(page.getByTestId('wl-attempts')).toHaveText('Not recorded');await axe(page,'unconfirmed');await shot(page,'unconfirmed');
 const before=await server(page);await page.getByTestId('wl-check-receipt').click();await expect(receiver(page)).toHaveAttribute('data-status','received');await assertReceipt(page,before);
 expect((await server(page)).revision).toBe(before.revision);expect(sends).toBe(1);
});
test('A03 B: HTTP failure or unconfirmed observed POST is not a received JSON',async({page})=>{
 await open(page);await middle(page);let writes=0;
 await page.route('**/webhook-lab/api/run/choose',async route=>{
  writes++;const response=await route.fetch(),body=await response.json();const actual=body.run.delivery;expect(actual.status).toBe('received');
  // Inject a valid rejected observation at the response boundary, not a
  // fabricated claim that the real test receiver returned 503.
  body.run.delivery={...actual,status:'rejected',httpStatus:503,receivedBody:null};await route.fulfill({response,json:body});
 });
 await fillDispatch(page);await choose(page).click();await current(page,90);
 await expect(receiver(page)).toHaveAttribute('data-status','rejected');await expect(page.getByTestId('wl-http-status')).toHaveText('HTTP 503');
 await expect(page.getByTestId('wl-body')).toHaveAttribute('data-evidence','request');await expect(page.getByTestId('wl-body')).toContainText('not proof of receipt');
 await expect(page.getByTestId('wl-check-receipt')).toHaveCount(0);await expect(choose(page)).toHaveCount(0);expect(writes).toBe(1);await axe(page,'rejected');await shot(page,'rejected');
});
test('A03 B: malformed receipt and same-revision receipt downgrade fail closed',async({page})=>{
 await open(page);await middle(page);let sends=0;
 await page.route('**/webhook-lab/api/run/choose',async route=>{
  sends++;const response=await route.fetch(),body=await response.json();body.run.delivery.receivedBody='{}';await route.fulfill({response,json:body});
 });
 await fillDispatch(page);await choose(page).click();await expect(page.getByTestId('wl-recovery')).toBeVisible();await expect(code(page)).toHaveCount(0);
 await page.getByTestId('wl-read').click();await current(page,90);const actual=await server(page);await assertReceipt(page,actual);expect(sends).toBe(1);
 await page.route('**/webhook-lab/api/run?lang=es',async route=>{const response=await route.fetch(),body=await response.json();body.run.delivery=unobserved;await route.fulfill({response,json:body});});
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(page.getByTestId('wl-recovery')).toContainText('no coincide');
 await expect(code(page)).toHaveCount(0);await expect(page.getByTestId('wl-adopt')).toHaveCount(0);
 await page.unroute('**/webhook-lab/api/run?lang=es');await page.getByTestId('wl-read').click();await current(page,90);
 await expect(receiver(page)).toHaveAttribute('data-status','received');expect((await server(page,'es')).delivery).toEqual(actual.delivery);
});
test('A03 B: uncertain reset hides old receipt; journal survives and no resend',async({page})=>{
 await open(page);await finish(page);const old=await server(page);let resets=0;
 await page.route('**/webhook-lab/api/run/reset',async r=>{resets++;expect((await r.fetch()).ok()).toBe(true);await r.abort();});
 await page.getByTestId('wl-reset').click();await page.getByTestId('wl-confirm-reset').click();await expect(page.getByTestId('wl-recovery')).toBeVisible();await expect(code(page)).toHaveCount(0);
 await page.reload();await expect(page.getByTestId('wl-recovery')).toBeVisible();await page.getByTestId('wl-read').click();await current(page,10);
 expect((await server(page)).runId).not.toBe(old.runId);expect(resets).toBe(1);await expect(receiver(page)).toHaveAttribute('data-status','not_triggered');
});
test('A03 B: mobile ES keyboard form, graph geometry, copy fallback and responsive receipt',async({page})=>{
 await page.setViewportSize({width:390,height:844});await open(page);
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(page.getByLabel('Producto',{exact:true})).toBeVisible();
 await page.locator('#wl-product').focus();await page.keyboard.press('ArrowDown');await expect(page.locator('#wl-product')).toHaveValue('monitor-27');
 await page.keyboard.press('Tab');await expect(page.locator('#wl-quantity')).toBeFocused();await page.keyboard.type('4');await page.keyboard.press('Enter');await current(page,20);
 await fillDispatch(page);await choose(page).click();await current(page,90);await expect(receiver(page)).toHaveAttribute('data-status','received');
 const actual=await server(page,'es');
 await page.evaluate(()=>{Object.defineProperty(navigator,'clipboard',{value:undefined,configurable:true});const orig=document.execCommand.bind(document);Object.defineProperty(document,'execCommand',{value:(cmd:string)=>{if(cmd==='copy'){(window as any).__wlCopied=(document.activeElement as HTMLTextAreaElement).value;return true;}return orig(cmd);},configurable:true});});
 await page.getByTestId('wl-copy').click();await expect(page.getByTestId('wl-copy-feedback')).toHaveText('JSON original copiado.');expect(await page.evaluate(()=>(window as any).__wlCopied)).toBe(actual.delivery.receivedBody);
 await page.getByTestId('wl-view-raw').click();expect(await code(page).textContent()).toBe(actual.delivery.receivedBody);
 await page.getByTestId('wl-view-formatted').click();
 for(const width of [320,390,540,768,900,901,1280,1440]){
  await page.setViewportSize({width,height:width>=901?768:844});
  const fit=page.getByRole('button',{name:'Ajustar',exact:true});await expect(fit).toBeVisible();
  await expect.poll(()=>page.evaluate(()=>{
   const tools=document.querySelector('.ek-graph-tools')!.getBoundingClientRect();
   const graph=document.querySelector('.wl-graph-preview .ek-graph-canvas')!.getBoundingClientRect();
   const nodes=[...document.querySelectorAll('.react-flow__node')];
   return nodes.length===3&&document.documentElement.scrollWidth<=innerWidth+1&&tools.bottom<=Math.min(...nodes.map(n=>n.getBoundingClientRect().top))+1&&nodes.every(n=>{
    const b=n.getBoundingClientRect();return b.left>=graph.left-1&&b.right<=graph.right+1&&b.top>=graph.top-1&&b.bottom<=graph.bottom+1&&[...n.querySelectorAll('.ek-graph-node-label>*')].every(e=>{const l=e.getBoundingClientRect();return l.left>=b.left-1&&l.right<=b.right+1&&l.top>=b.top-1&&l.bottom<=b.bottom+1;});
   });
  })).toBe(true);
 }
 await page.setViewportSize({width:1280,height:768});await page.evaluate(()=>window.scrollTo(0,0));
 await expect.poll(()=>page.evaluate(()=>{
  const g=document.querySelector('.wl-graph-preview .ek-graph-canvas')?.getBoundingClientRect(),ns=[...document.querySelectorAll('.react-flow__node')].map(e=>e.getBoundingClientRect());
  const json=document.querySelector('.wl-json')?.getBoundingClientRect();
  return !!g&&ns.length===3&&ns.every(n=>n.left>=g.left-1&&n.right<=g.right+1&&n.top>=g.top-1&&n.bottom<=g.bottom+1)&&!!json&&json.height>=48;
 })).toBe(true);
 await page.locator('.wl-json').scrollIntoViewIfNeeded();await expect(page.locator('.wl-json')).toBeInViewport();
 await page.evaluate(()=>window.scrollTo(0,0));await shot(page,'terminal-es-1280',false);
 await page.setViewportSize({width:390,height:844});await page.getByRole('link',{name:/Ir al grafo/}).click();await expect(page.locator('#demo-graph-title')).toBeFocused();
 await axe(page,'mobile-es');await shot(page,'mobile-es');
});
test('A03 B: direct UI and C catalogue exist; private receiver remains inaccessible',async({page,request})=>{
 await page.goto('/');await expect(page.locator('a[data-demo]')).toHaveCount(12);await expect(page.locator('[data-planned]')).toHaveCount(0);
 await expect(page.locator('[data-planned="A03"]')).toHaveCount(0);await expect(page.locator('[data-demo="A03"]')).toHaveAttribute('href','/webhook-lab/');
 await page.goto('/webhook-lab');await expect(page).toHaveURL(/\/webhook-lab\/$/);await current(page,10);
 await expect(page.getByRole('button',{name:'Graph JSON',exact:true})).toBeVisible();await expect(page.getByRole('button',{name:'FlowDSL',exact:true})).toBeVisible();
 for(const p of ['/webhook/receive','/__webhook-lab/receive','/webhook-lab/api/receive','/webhook-lab/assets/not-real.js','/webhook-lab/arbitrary'])expect((await request.get(p)).status()).toBe(404);
});
