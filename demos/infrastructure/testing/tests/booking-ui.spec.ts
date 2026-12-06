import {test,expect,type Page} from '@playwright/test';
import {mkdirSync,writeFileSync} from 'node:fs';
import AxeBuilder from '@axe-core/playwright';
import {join} from 'node:path';
const evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
// Keep browser flows within the real shared private gateway rate budget.
const pace=()=>new Promise<void>(r=>setTimeout(r,350));
test.beforeEach(async()=>{await new Promise(r=>setTimeout(r,900));});
async function shot(page:Page,name:string){if(evidence){mkdirSync(evidence,{recursive:true});await page.screenshot({path:join(evidence,name),fullPage:true});}}
async function read(page:Page,lang='en'){await pace();return page.evaluate(async lang=>await (await fetch('/booking/api/case?lang='+lang)).json(),lang);}
async function node(page:Page,id:number){await expect(page.getByTestId('current-node')).toHaveAttribute('data-node',String(id));}
async function begin(page:Page,service='oil-service'){
 await page.getByTestId('service-'+service).click();await expect(page.getByTestId('start-booking')).toBeEnabled();
 await pace();await page.getByTestId('start-booking').click();await node(page,10);
}
async function choose(page:Page,id:string){
 await page.getByTestId('day-'+id[1]).click();await page.getByTestId('slot-'+id).click();
}
async function select(page:Page,id:string,edge=101,target=20){
 await choose(page,id);await expect(page.getByTestId('edge-'+edge)).toBeEnabled();await pace();await page.getByTestId('edge-'+edge).click();await node(page,target);
}
async function edge(page:Page,id:number,target:number){
 await expect(page.getByTestId('edge-'+id)).toBeEnabled();await pace();await page.getByTestId('edge-'+id).click();
 if([102,203,302,402].includes(id))await page.getByTestId('confirm-cancel').click();
 await node(page,target);
}
async function reset(page:Page,ack=false){
 await page.getByTestId('reset-workspace').click();if(ack)await page.getByTestId('ack-reset').check();
 await pace();await page.getByTestId('confirm-reset').click();await expect(page.getByTestId('service-picker')).toBeVisible();
 await expect(page.getByTestId('booking-recovery')).toHaveCount(0);
}
test('Milepost service calendar, candidate separation, real inspector and confirmed booking',async({page})=>{
 test.setTimeout(45000);await page.setViewportSize({width:1440,height:960});
 const errors:string[]=[];page.on('pageerror',e=>errors.push(e.message));
 await page.goto('/booking/');await expect(page.getByTestId('service-oil-service')).toBeEnabled();
 expect((await read(page)).case).toBeNull();await shot(page,'milepost-services-en.png');
 await begin(page);await expect(page.getByTestId('booking-timer')).toBeVisible();
 const before=(await read(page)).case;
 expect(before.state.context.slot_id).toBe('');expect(before.agenda.slots).toHaveLength(12);
 await choose(page,'D2-0900');await expect(page.getByTestId('candidate')).toContainText('09:00 UTC');
 await expect(page.getByTestId('summary-time')).toHaveText('—');
 expect((await read(page)).case.revision).toBe(before.revision);await shot(page,'milepost-calendar-en.png');
 await page.getByTestId('inspect-booking').click();const dialog=page.getByRole('dialog');
 await expect(dialog.getByTestId('graph-canvas')).toBeVisible({timeout:20000});
 await expect(dialog.locator('.react-flow__node')).toHaveCount(7);
 await dialog.locator('[data-tab="context"]').click();await expect(dialog.locator('.ek-info')).toContainText('slot_id');
 await expect(dialog.locator('.ek-info')).not.toContainText('D2-0900');await page.keyboard.press('Escape');
 await page.getByTestId('edge-101').click();await node(page,20);
 await expect(page.getByTestId('summary-time')).toHaveText('09:00 UTC');await shot(page,'milepost-review-en.png');
 await edge(page,201,90);await expect(page.getByTestId('terminal-result')).toContainText('confirmed');
 expect((await read(page)).case.state.history.edges).toEqual([101,201]);
 await expect(page.getByTestId('booking-timer')).toHaveCount(0);await shot(page,'milepost-confirmed-en.png');expect(errors).toEqual([]);
});
test('Milepost server rejects insufficient lead and unavailable slot without optimistic mutation',async({page})=>{
 test.setTimeout(45000);await page.goto('/booking/');await begin(page);
 const before=(await read(page)).case;
 for(const id of ['D0-0900','D2-1100','D3-1500']){
  await choose(page,id);await pace();await page.getByTestId('edge-101').click();
  await expect(page.getByTestId('booking-feedback')).toContainText('EK-SEC-NAV-002');
  await expect(page.getByTestId('edge-101')).toBeEnabled();
  const after=(await read(page)).case;expect(after.revision).toBe(before.revision);expect(after.state).toEqual(before.state);
 }
 await shot(page,'milepost-rejection-en.png');
 await select(page,'D3-0900');await edge(page,201,90);
});
test('Milepost bounded reselection, localized restore and cancellation',async({page})=>{
 test.setTimeout(45000);await page.goto('/booking/');await begin(page,'diagnostics');await select(page,'D2-0900');
 await edge(page,202,30);await expect(page.getByTestId('summary-time')).toHaveText('09:00 UTC');
 await choose(page,'D3-1500');await expect(page.getByTestId('candidate')).toContainText('15:00 UTC');
 await expect(page.getByTestId('summary-time')).toHaveText('09:00 UTC');
 await page.getByTestId('edge-301').click();await node(page,40);
 const saved=(await read(page)).case;
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(page.getByTestId('edge-401')).toBeEnabled();
 await expect(page.getByTestId('review')).toContainText('Revisa');
 await page.reload();await node(page,40);await expect(page.getByTestId('summary-time')).toHaveText('15:00 UTC');
 expect((await read(page,'es')).case.revision).toBe(saved.revision);
 expect((await read(page,'es')).case.agenda).toEqual(saved.agenda);
 await expect(page.getByTestId('edge-202')).toHaveCount(0);await shot(page,'milepost-reselected-es.png');
 await edge(page,402,92);await expect(page.getByTestId('terminal-result')).toContainText('cancelada');
 expect((await read(page)).case.state.history.edges).toEqual([101,202,301,402]);await reset(page);
});
test('Milepost lost candidate response reconciles exact slot; unconfirmed write survives reload',async({page})=>{
 test.setTimeout(45000);await page.goto('/booking/');await begin(page);let writes=0;
 await page.route('**/booking/api/case/next',async r=>{writes++;await r.fetch();await r.abort('failed');});
 await select(page,'D2-0900');await expect(page.getByTestId('summary-time')).toHaveText('09:00 UTC');
 expect(writes).toBe(1);await expect(page.getByTestId('booking-recovery')).toHaveCount(0);
 await page.unroute('**/booking/api/case/next');
 await page.route('**/booking/api/case/next',async r=>{writes++;await r.abort('failed');});
 await page.getByTestId('edge-201').click();await expect(page.getByTestId('booking-recovery')).toBeVisible();await expect(page.getByTestId('edge-201')).toBeDisabled();
 const before=(await read(page)).case;expect(before.state.nodeId).toBe(20);
 await page.unroute('**/booking/api/case/next');await page.reload();await node(page,20);
 await expect(page.getByTestId('booking-recovery')).toBeVisible();await expect(page.getByTestId('edge-201')).toBeDisabled();
 expect((await read(page)).case.revision).toBe(before.revision);expect(writes).toBe(2);
 await reset(page);
});
test('Milepost lost start/reset acknowledgement requires explicit recovery',async({page})=>{
 test.setTimeout(45000);await page.goto('/booking/');await page.getByTestId('service-oil-service').click();
 let starts=0;await page.route('**/booking/api/case',async r=>{if(r.request().method()==='POST'){starts++;await r.abort('failed');}else await r.continue();});
 await page.getByTestId('start-booking').click();await expect(page.getByTestId('booking-recovery')).toBeVisible();
 await page.unroute('**/booking/api/case');await page.reload();await expect(page.getByTestId('booking-recovery')).toBeVisible();await expect(page.getByTestId('start-booking')).toBeDisabled();
 await page.route('**/booking/api/workspace/reset',r=>r.abort('failed'));
 await page.getByTestId('reset-workspace').click();await expect(page.getByTestId('confirm-reset')).toBeDisabled();
 await page.getByTestId('ack-reset').check();await page.getByTestId('confirm-reset').click();await expect(page.getByTestId('booking-recovery')).toBeVisible();
 await page.unroute('**/booking/api/workspace/reset');await page.reload();await expect(page.getByTestId('booking-recovery')).toBeVisible();
 await reset(page);expect(starts).toBe(1);
});
test('Milepost mobile calendar at 390px and keyboard selection',async({page})=>{
 await page.setViewportSize({width:390,height:844});await page.goto('/booking/');
 await expect(page.getByTestId('service-vehicle-check')).toBeEnabled();await page.getByTestId('service-vehicle-check').focus();await page.keyboard.press('Enter');
 await page.getByTestId('start-booking').focus();await page.keyboard.press('Enter');await node(page,10);
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 await page.getByTestId('day-3').focus();await page.keyboard.press('Enter');await page.getByTestId('slot-D3-1500').focus();await page.keyboard.press('Enter');
 await expect(page.getByTestId('candidate')).toContainText('15:00 UTC');await shot(page,'milepost-mobile-calendar.png');
 await page.getByTestId('edge-101').click();await node(page,20);await shot(page,'milepost-mobile-review.png');
 await expect(page.getByTestId('edge-203')).toBeEnabled();
});
// The four real business windows run concurrently in independent browser contexts.
// All writes are driven by the application controls; BFF reads serve as the oracle.
test('Milepost countdown reaches real server expiry in all four stages without automatic navigation',async({page,browser})=>{
 test.setTimeout(210000);await page.goto('/booking/');await begin(page);await select(page,'D3-0900');
 const sessions=[{p:page,node:20,close:204,history:[101]}];
 const contexts=[];
 try{
  for(const n of [10,30,40]){
   const ctx=await browser.newContext({baseURL:new URL(page.url()).origin});contexts.push(ctx);
   const p=await ctx.newPage();await pace();await p.goto('/booking/');await begin(p);
   if(n>=30){await select(p,'D3-0900');await edge(p,202,30);}
   if(n===40)await select(p,'D2-0900',301,40);
   sessions.push({p,node:n,close:n===10?103:n===30?303:403,history:n===10?[]:n===30?[101,202]:[101,202,301]});
  }
  const graph=await page.evaluate(async()=>await (await fetch('/booking/api/inspection?lang=en')).json());
  const baselines=[];
  for(const s of sessions){
   const before=(await read(s.p)).case;expect(before.state.nodeId).toBe(s.node);expect(before.state.history.edges).toEqual(s.history);
   let writes=0;s.p.on('request',r=>{if(r.method()==='POST'&&r.url().includes('/booking/api/'))writes++;});
   baselines.push({s,before,writes:()=>writes});
  }
  // The original review scenario must auto-refresh from its informational timer, not a test clock.
  await page.bringToFront();await expect(page.getByTestId('expired-window')).toBeVisible({timeout:135000});
  const seen=[];
  for(const {s,before,writes} of baselines){
   await s.p.bringToFront();await expect(s.p.getByTestId('expired-window')).toBeVisible({timeout:45000});
   expect(writes()).toBe(0);await node(s.p,s.node);
   await expect(s.p.getByTestId('countdown')).toHaveText('00:00');
   const after=(await read(s.p)).case;expect(after.revision).toBe(before.revision);expect(after.state).toEqual(before.state);
   const blocked=s.node===10?101:s.node===20?201:s.node===30?301:401;
   if(s.node===10||s.node===30)await expect(s.p.getByTestId('edge-'+blocked)).toHaveCount(0);
   else await expect(s.p.getByTestId('edge-'+blocked)).toBeDisabled();
   await expect(s.p.getByTestId('edge-'+s.close)).toBeEnabled();
   if(s.node===20){await shot(s.p,'milepost-expired-window-en.png');await audit(s.p,'expired-window');}
   await edge(s.p,s.close,91);expect(writes()).toBe(1);
   const result=(await read(s.p)).case;
   expect(result.state.history.edges).toEqual([...s.history,s.close]);
   expect(result.state.isTerminal).toBe(true);
   await expect(s.p.getByTestId('terminal-result')).toBeVisible();
   expect(await s.p.locator('[data-testid^="history-edge-"]').evaluateAll(xs=>xs.map(x=>Number(x.getAttribute('data-testid')?.split('-').at(-1))))).toEqual([...s.history,s.close]);
   seen.push(s.close);
  }
  expect(seen.sort((a,b)=>a-b)).toEqual(graph.graph.edges.filter((e:any)=>e.toNode===91).map((e:any)=>e.id).sort((a:number,b:number)=>a-b));
  expect(seen).toHaveLength(4);
 }finally{for(const ctx of contexts)await ctx.close();}
});
test('Milepost complete non-expired browser routes cover all other graph edges and outcomes',async({page})=>{
 test.setTimeout(90000);await page.goto('/booking/');
 const graph=await page.evaluate(async()=>await (await fetch('/booking/api/inspection?lang=en')).json());
 const seen=new Set<number>(),terminals=new Set<number>();
 const paths=[[102],[101,203],[101,201],[101,202,302],[101,202,301,401],[101,202,301,402]];
 for(const [index,path] of paths.entries()){
  if(index)await reset(page);
  await begin(page,'diagnostics');
  for(const id of path){
   const target=graph.graph.edges.find((x:any)=>x.id===id).toNode;
   if(id===101||id===301)await select(page,id===101?'D2-0900':'D3-1500',id,target);else await edge(page,id,target);
  }
  const saved=(await read(page)).case;
  expect(saved.state.isTerminal).toBe(true);expect(saved.state.history.edges).toEqual(path);
  expect(await page.locator('[data-testid^="history-edge-"]').evaluateAll(xs=>xs.map(x=>Number(x.getAttribute('data-testid')?.split('-').at(-1))))).toEqual(path);
  await expect(page.getByTestId('terminal-result')).toBeVisible();
  expect(await page.locator('[data-testid^="edge-"]').count()).toBe(0);
  saved.state.history.edges.forEach((id:number)=>seen.add(id));terminals.add(saved.state.nodeId);
 }
 expect([...seen].sort((a,b)=>a-b)).toEqual(graph.graph.edges.filter((e:any)=>e.toNode!==91).map((e:any)=>e.id).sort((a:number,b:number)=>a-b));
 expect(seen.size).toBe(9);expect([...terminals].sort()).toEqual([90,92]);
 await shot(page,'milepost-cancelled-en.png');
});
test('Milepost committed start and reset response loss reconciles without replay',async({page})=>{
 test.setTimeout(45000);await page.goto('/booking/');await expect(page.getByTestId('service-oil-service')).toBeEnabled();
 const old=await page.evaluate(async()=>await (await fetch('/booking/api/workspace')).json());
 let starts=0,resets=0;
 await page.route('**/booking/api/case',async route=>{
  if(route.request().method()!=='POST'){await route.continue();return;}
  starts++;const r=await route.fetch();expect(r.status()).toBe(201);await route.abort('failed');
 });
 await begin(page);await expect(page.getByTestId('booking-recovery')).toHaveCount(0);expect(starts).toBe(1);
 await page.unroute('**/booking/api/case');await select(page,'D3-0900');
 // Use the real browser cookie jar for the committed reset, then drop the UI response.
 await page.route('**/booking/api/workspace/reset',async route=>{
  resets++;const r=await page.request.post('/booking/api/workspace/reset',{headers:{Origin:new URL(page.url()).origin},data:{acknowledgeUnknown:false}});
  expect(r.status()).toBe(200);expect((await r.json()).workspaceId).not.toBe(old.workspaceId);await route.abort('failed');
 });
 await reset(page);expect(resets).toBe(1);await page.unroute('**/booking/api/workspace/reset');
 await page.reload();await expect(page.getByTestId('service-oil-service')).toBeEnabled();
 expect((await read(page)).case).toBeNull();expect(starts).toBe(1);expect(resets).toBe(1);
});
test('Milepost missing cookie requires explicit renewal and preserves old booking',async({page})=>{
 test.setTimeout(45000);await page.goto('/booking/');await begin(page);await select(page,'D3-0900');
 const old=(await read(page)).case;
 const cookie=(await page.context().cookies()).find(c=>c.name==='ek_booking_assistant_v')!;
 expect(cookie).toBeDefined();
 let writes=0,starts=0,opens=0;page.on('request',r=>{
  if(r.method()==='POST'&&r.url().endsWith('/case/next'))writes++;
  if(r.method()==='POST'&&r.url().endsWith('/case'))starts++;
  if(r.method()==='GET'&&r.url().endsWith('/workspace'))opens++;
 });
 await page.context().clearCookies({name:'ek_booking_assistant_v'});
 await pace();await page.getByTestId('edge-201').click();await expect(page.getByTestId('unverified')).toBeVisible();
 expect(writes).toBe(1);expect(starts).toBe(0);expect(opens).toBe(0);
 await expect(page.getByTestId('edge-201')).toBeDisabled();await page.getByTestId('refresh').click();
 await expect(page.getByTestId('service-oil-service')).toBeEnabled();expect(opens).toBe(1);expect(starts).toBe(0);
 const fresh=(await page.context().cookies()).find(c=>c.name==='ek_booking_assistant_v')!;expect(fresh.value).not.toBe(cookie.value);
 await page.context().addCookies([cookie]);expect((await read(page)).case.revision).toBe(old.revision);
 await page.context().addCookies([fresh]);expect((await read(page)).case).toBeNull();
 await begin(page);expect(starts).toBe(1);
});
test('Milepost generic reconciliation read failure keeps a pending candidate locked',async({page})=>{
 test.setTimeout(45000);await page.goto('/booking/');await begin(page);
 const before=(await read(page)).case;
 let sends=0;
 await page.route('**/booking/api/case/next',async route=>{sends++;await route.abort('failed');});
 const listRoute=/\/booking\/api\/case\?lang=/;
 await page.route(listRoute,async route=>{
  const response=await route.fetch();const actual=await response.json();
  await route.fulfill({response,json:{case:null,recovery:'case_reconciliation_required',serverNow:actual.serverNow}});
 });
 await choose(page,'D3-0900');await pace();await page.getByTestId('edge-101').click();
 await expect(page.getByTestId('booking-recovery')).toBeVisible();
 await expect(page.getByTestId('current-node')).toHaveCount(0);
 await expect(page.getByTestId('refresh')).toBeEnabled();await page.unroute(listRoute);await page.unroute('**/booking/api/case/next');
 await page.getByTestId('refresh').click();await node(page,10);await expect(page.getByTestId('edge-101')).toBeDisabled();
 await page.reload();await node(page,10);await expect(page.getByTestId('booking-recovery')).toBeVisible();
 await expect(page.getByTestId('edge-101')).toBeDisabled();expect((await read(page)).case.revision).toBe(before.revision);expect(sends).toBe(1);
 await reset(page);
});
test('Milepost 320px Spanish keyboard navigation, cancellation and inspector focus',async({page})=>{
 test.setTimeout(45000);await page.setViewportSize({width:320,height:760});await page.goto('/booking/');
 await expect(page.getByTestId('service-oil-service')).toBeEnabled();
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(page.locator('html')).toHaveAttribute('lang','es');
 await expect(page.getByTestId('service-oil-service')).toBeEnabled();
 await page.getByRole('link',{name:'Ir a la reserva'}).focus();await page.keyboard.press('Enter');await expect(page.locator('#booking-content')).toBeFocused();
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 await page.getByTestId('service-oil-service').focus();await page.keyboard.press('Enter');
 await page.getByTestId('start-booking').focus();await page.keyboard.press('Enter');await node(page,10);
 await expect(page.locator('#booking-content')).toBeFocused();
 await page.getByTestId('day-3').focus();await page.keyboard.press('Enter');await page.getByTestId('slot-D3-0900').focus();await page.keyboard.press('Enter');
 await expect(page.getByTestId('candidate')).toContainText('09:00 UTC');
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 await shot(page,'milepost-mobile-320-es.png');
 await page.getByTestId('edge-101').focus();await page.keyboard.press('Enter');await node(page,20);
 await expect(page.locator('#booking-content')).toBeFocused();
 await page.getByTestId('edge-203').focus();await page.keyboard.press('Enter');await expect(page.getByRole('dialog')).toBeVisible();
 await page.keyboard.press('Escape');await expect(page.getByTestId('edge-203')).toBeFocused();
 expect((await read(page)).case.state.history.edges).toEqual([101]);
 await page.getByTestId('inspect-booking').focus();await page.keyboard.press('Enter');
 const dialog=page.getByRole('dialog');await expect(dialog.getByTestId('graph-canvas')).toBeVisible({timeout:20000});
 expect((await dialog.boundingBox())?.width).toBeLessThanOrEqual(320);
 await dialog.locator('[data-tab="state"]').click();await expect(dialog.locator('.ek-edge-list')).toContainText('Disponible');
 await page.keyboard.press('Escape');await expect(page.getByTestId('inspect-booking')).toBeFocused();
 await page.getByTestId('edge-203').focus();await page.keyboard.press('Enter');await page.getByTestId('confirm-cancel').focus();await page.keyboard.press('Enter');
 await node(page,92);await expect(page.locator('#booking-content')).toBeFocused();
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
});
async function audit(page:Page,name:string){
 const result=await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 const violations=result.violations.map(v=>({id:v.id,impact:v.impact,nodes:v.nodes.map(n=>({target:n.target,summary:n.failureSummary}))}));
 if(evidence){mkdirSync(evidence,{recursive:true});writeFileSync(join(evidence,'axe-milepost-'+name+'.json'),JSON.stringify(violations,null,2));}
 expect.soft(violations,name).toEqual([]);
}
test('Milepost axe checks on eight representative views plus elapsed-window audit in expiry test',async({page})=>{
 test.setTimeout(90000);await page.setViewportSize({width:1440,height:960});await page.goto('/booking/');
 await expect(page.getByTestId('service-oil-service')).toBeEnabled();await audit(page,'services');
 await begin(page);await choose(page,'D2-1100');await audit(page,'candidate-unoffered');
 await pace();await page.getByTestId('edge-101').click();await expect(page.getByTestId('booking-feedback')).toContainText('EK-SEC-NAV-002');await audit(page,'rejected-candidate');
 await select(page,'D3-0900');await audit(page,'review');
 await page.getByTestId('edge-203').click();await expect(page.getByRole('dialog')).toBeVisible();await audit(page,'cancel-dialog');await page.keyboard.press('Escape');
 await page.getByTestId('inspect-booking').click();await expect(page.getByRole('dialog').getByTestId('graph-canvas')).toBeVisible({timeout:20000});
 await page.getByRole('dialog').locator('[data-tab="state"]').click();await audit(page,'inspector-state');await page.keyboard.press('Escape');
 await edge(page,201,90);await page.getByRole('button',{name:'ES',exact:true}).click();await expect(page.getByTestId('terminal-result')).toContainText('confirmada');await audit(page,'terminal-es');
 await reset(page);await page.setViewportSize({width:320,height:760});await begin(page,'diagnostics');await choose(page,'D3-1500');await audit(page,'mobile-calendar-es');
});
