import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync} from 'node:fs';
import {join} from 'node:path';
const evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
async function shot(page:Page,name:string){if(evidence){mkdirSync(evidence,{recursive:true});await page.screenshot({path:join(evidence,name),fullPage:true});}}
const pace=()=>new Promise<void>(r=>setTimeout(r,350));
async function state(page:Page){await pace();return page.evaluate(async()=>await (await fetch('/support/api/case')).json());}
async function begin(page:Page,scenario:string){
 await page.goto('/support/');
 const button=page.getByTestId('scenario-'+scenario);
 await expect(button).toBeEnabled();
 await pace();await button.click();
 await expect(page.getByTestId('current-node')).toBeVisible();
}
async function edge(page:Page,id:number){
 const button=page.getByTestId('edge-'+id);
 await expect(button).toBeEnabled();
 await pace();await button.click();
 await expect(page.getByTestId('history-edge-'+id)).toBeVisible();
}
async function reset(page:Page){
 await page.getByTestId('reset-case').click();
 await page.getByTestId('confirm-reset').click();
 await expect(page.getByTestId('scenario-wifi-reconnect')).toBeEnabled();
}
test('Northline real guided Wi-Fi diagnosis and committed signals',async({page})=>{
 const errors:string[]=[];page.on('pageerror',e=>errors.push(e.message));
 await page.goto('/support/');
 await expect(page.locator('.scenario-card')).toHaveCount(7);
 await expect(page.getByTestId('scenario-wifi-reconnect')).toBeEnabled();
 await shot(page,'northline-catalog-en.png');
 await page.getByTestId('scenario-wifi-reconnect').click();
 await expect(page.getByTestId('current-node')).toContainText('Where is the connection problem?');
 await expect(page.getByTestId('signal-wifi')).toHaveAttribute('data-status','unknown');
 await edge(page,101);
 await expect(page.getByTestId('signal-scope')).toContainText('One device');
 await expect(page.getByTestId('signal-wifi')).toHaveAttribute('data-status','unknown');
 await edge(page,201);
 await expect(page.getByTestId('signal-wifi')).toContainText('Disconnected');
 await expect(page.getByTestId('signal-dns')).toHaveAttribute('data-status','unknown');
 await edge(page,211);
 await expect(page.getByTestId('signal-verification')).toHaveAttribute('data-status','unknown');
 await edge(page,501);
 await expect(page.getByTestId('current-node')).toContainText('Connection restored');
 await expect(page.getByTestId('signal-verification')).toContainText('Passed');
 await expect(page.getByTestId('terminal-result')).toBeVisible();
 await shot(page,'northline-terminal-en.png');
 expect((await state(page)).case.state.history.edges).toEqual([101,201,211,501]);
 await page.reload();
 await expect(page.getByTestId('current-node')).toContainText('Connection restored');
 await reset(page);
 expect((await state(page)).case).toBeNull();
 expect(errors).toEqual([]);
});
test('Northline device Cycle Breaker shows real disabled edge and inspector history',async({page})=>{
 await begin(page,'device-persistent');
 for(const id of [101,201,211,502])await edge(page,id);
 await expect(page.getByTestId('cycle-notice')).toBeVisible();
 await expect(page.getByTestId('edge-201')).toBeDisabled();
 await expect(page.getByTestId('edge-201')).toContainText('Already used in this session');
 await expect(page.getByTestId('edge-203')).toBeEnabled();
 await expect(page.getByTestId('signal-verification')).toContainText('Failed');
 await shot(page,'northline-cycle-en.png');
 await page.getByRole('button',{name:'Technical inspector'}).click();
 const dialog=page.getByRole('dialog');
 await expect(dialog.locator('[data-provenance]')).toHaveAttribute('data-provenance','active-session');
 await expect(dialog.getByTestId('graph-canvas')).toBeVisible({timeout:20000});
 await expect(dialog.locator('.react-flow__node')).toHaveCount(12);
 await expect(dialog.locator('tbody tr')).toHaveCount(19);
 await dialog.locator('[data-tab="state"]').click();
 await expect(dialog.locator('.ek-edge-list')).toContainText('cycle_blocked');
 await dialog.locator('[data-tab="history"]').click();
 await expect(dialog.locator('.ek-info')).toContainText('#101 → #201 → #211 → #502');
 await shot(page,'northline-inspector-en.png');
 await page.keyboard.press('Escape');
 await expect(page.getByRole('button',{name:'Technical inspector'})).toBeFocused();
 await edge(page,203);
 await expect(page.getByTestId('current-node')).toContainText('Escalated to technical support');
});
test('Northline mobile network cycle, Spanish language and resume',async({page})=>{
 await page.setViewportSize({width:390,height:844});
 await begin(page,'network-persistent');
 await edge(page,102);await edge(page,302);await edge(page,321);
 const before=await state(page);
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(page.getByTestId('edge-503')).toContainText('Repetir diagnóstico de la red');
 await expect(page.getByTestId('history-edge-302')).toContainText('El router está desconectado');
 expect((await state(page)).case.revision).toBe(before.case.revision);
 await edge(page,503);
 await expect(page.getByTestId('edge-302')).toBeDisabled();
 await expect(page.getByTestId('cycle-notice')).toContainText('Repetición de acción impedida');
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 await page.getByRole('button',{name:'Ver comprobaciones'}).click();
 await expect(page.getByTestId('signal-router')).toBeVisible();
 await shot(page,'northline-cycle-mobile-es.png');
 await page.reload();
 await expect(page.getByTestId('cycle-notice')).toBeVisible();
 await edge(page,304);
 await expect(page.getByTestId('current-node')).toContainText('Derivado a soporte técnico');
});
test('Northline operator and DNS paths use actual terminal outputs',async({page})=>{
 await begin(page,'operator-incident');
 await edge(page,102);await edge(page,301);await edge(page,311);
 await expect(page.getByTestId('current-node')).toContainText('Operator incident identified');
 await expect(page.getByTestId('signal-operator')).toContainText('Incident reported');
 await expect(page.getByTestId('signal-router')).toHaveAttribute('data-status','unknown');
 await reset(page);
 await begin(page,'dns-refresh');
 for(const id of [101,202,401,411,501])await edge(page,id);
 await expect(page.getByTestId('current-node')).toContainText('Connection restored');
 await expect(page.getByTestId('signal-dns')).toContainText('Failed');
 await expect(page.getByTestId('signal-verification')).toContainText('Passed');
});
test('Northline lost browser transition response reconciles without retry',async({page})=>{
 await begin(page,'wifi-reconnect');
 let attempts=0;
 await page.route('**/support/api/case/next',async r=>{
   attempts++;const response=await r.fetch();expect(response.status()).toBe(200);await r.abort('failed');
 });
 await page.getByTestId('edge-101').click();
 await expect(page.getByTestId('history-edge-101')).toBeVisible();
 await expect(page.getByTestId('recovery-panel')).toContainText('no mutation was repeated');
 expect(attempts).toBe(1);
 expect((await state(page)).case.state.history.edges).toEqual([101]);
 await page.unroute('**/support/api/case/next');
 await edge(page,201);
});
test('Northline uncertain start requires acknowledgement and explicit reset',async({page})=>{
 await page.goto('/support/');
 await expect(page.getByTestId('scenario-wifi-reconnect')).toBeEnabled();
 let starts=0;let resets=0;
 const caseRoute=/\/support\/api\/case(?:\?[^#]*)?$/;
 await page.route(caseRoute,async r=>{
   if(r.request().method()==='POST'){starts++;await r.fulfill({status:503,contentType:'application/json',body:'{"error":"start_uncertain"}'});}
   else await r.fulfill({status:200,contentType:'application/json',body:'{"case":null,"recovery":"start_uncertain"}'});
 });
 await page.getByTestId('scenario-wifi-reconnect').click();
 await expect(page.getByTestId('recovery-panel')).toContainText('cannot locate that remote session');
 await expect(page.getByTestId('scenario-wifi-reconnect')).toBeDisabled();
 await page.getByTestId('reset-case').click();
 await expect(page.getByTestId('confirm-reset')).toBeDisabled();
 await page.getByTestId('ack-unknown').check();
 await expect(page.getByTestId('confirm-reset')).toBeEnabled();
 await page.route('**/support/api/workspace/reset',async r=>{
   resets++;expect(r.request().postDataJSON()).toEqual({acknowledgeUnknown:true});
   await r.continue();
 });
 await page.unroute(caseRoute);
 await page.getByTestId('confirm-reset').click();
 await expect(page.getByTestId('scenario-wifi-reconnect')).toBeEnabled();
 expect(starts).toBe(1);expect(resets).toBe(1);
});
test('Northline unchanged response leaves actions locked until explicit reconciliation',async({page})=>{
 await begin(page,'wifi-reconnect');
 let attempts=0;
 await page.route('**/support/api/case/next',async r=>{attempts++;await r.abort('failed');});
 await page.getByTestId('edge-101').click();
 await expect(page.getByTestId('recovery-panel')).toContainText('request outcome could not be verified');
 await expect(page.getByTestId('edge-101')).toBeDisabled();
 await page.unroute('**/support/api/case/next');
 await page.getByRole('button',{name:'Check saved state'}).click();
 await expect(page.getByRole('button',{name:'Check saved state'})).toBeEnabled();
 await expect(page.getByTestId('edge-101')).toBeDisabled();
 expect(attempts).toBe(1);
 await reset(page);
});

test('Northline remaining visual paths exercise all graph edges and terminal outcomes',async({page})=>{
 for(const [scenario,steps,end] of [
  ['dns-ok',[102,303,402,501],90],
  ['router-restart',[102,302,321,501],90],
  ['device-persistent',[101,201,211,504],93],
 ] as const){
  await begin(page,scenario);
  for(const id of steps)await edge(page,id);
  await expect(page.getByTestId('terminal-result')).toBeVisible();
  const saved=await state(page);
  expect(saved.case.state.nodeId).toBe(end);expect(saved.case.state.history.edges).toEqual([...steps]);
  await reset(page);
 }
});
test('Northline pending browser action survives reload without blind retry',async({page})=>{
 await begin(page,'wifi-reconnect');
 let attempts=0;
 await page.route('**/support/api/case/next',async r=>{attempts++;await r.abort('failed');});
 await page.getByTestId('edge-101').click();
 await expect(page.getByTestId('recovery-panel')).toContainText('request outcome could not be verified');
 await page.unroute('**/support/api/case/next');
 await page.reload();
 await expect(page.getByTestId('recovery-panel')).toContainText('request outcome could not be verified');
 await expect(page.getByTestId('edge-101')).toBeDisabled();
 await page.getByRole('button',{name:'Open or refresh workspace'}).click();
 await expect(page.getByRole('button',{name:'Open or refresh workspace'})).toBeEnabled();
 await expect(page.getByTestId('edge-101')).toBeDisabled();
 expect(attempts).toBe(1);
 expect((await state(page)).case.state.history.edges).toEqual([]);
 await reset(page);
 await page.reload();await expect(page.getByTestId('scenario-wifi-reconnect')).toBeEnabled();
});
test('Northline lost start and reset acknowledgements require verified workspace change',async({page})=>{
 await page.goto('/support/');await expect(page.getByTestId('scenario-wifi-reconnect')).toBeEnabled();
 const route=/\/support\/api\/case(?:\?[^#]*)?$/;
 let starts=0;
 await page.route(route,async r=>{if(r.request().method()==='POST'){starts++;await r.abort('failed');}else await r.continue();});
 await page.getByTestId('scenario-wifi-reconnect').click();
 await expect(page.getByTestId('recovery-panel')).toContainText('request outcome could not be verified');
 await page.unroute(route);await page.reload();
 await expect(page.getByTestId('scenario-wifi-reconnect')).toBeDisabled();
 await page.getByTestId('reset-case').click();
 await expect(page.getByTestId('confirm-reset')).toBeDisabled();
 await page.getByTestId('ack-unknown').check();
 let resets=0;
 await page.route('**/support/api/workspace/reset',async r=>{resets++;await r.abort('failed');});
 await page.getByTestId('confirm-reset').click();
 await expect(page.getByTestId('recovery-panel')).toContainText('request outcome could not be verified');
 await page.unroute('**/support/api/workspace/reset');
 await page.getByRole('button',{name:'Open or refresh workspace'}).click();
 await expect(page.getByRole('button',{name:'Open or refresh workspace'})).toBeEnabled();
 await expect(page.getByTestId('scenario-wifi-reconnect')).toBeDisabled();
 expect(starts).toBe(1);expect(resets).toBe(1);
 // An actual confirmed reset replaces the old workspace.
 await page.getByTestId('reset-case').click();await page.getByTestId('ack-unknown').check();
 await page.getByTestId('confirm-reset').click();
 await expect(page.getByTestId('scenario-wifi-reconnect')).toBeEnabled();
});
test('Northline keyboard and expandable diagnostic panel at 320px',async({page})=>{
 await page.setViewportSize({width:320,height:800});
 await page.goto('/support/');await expect(page.getByTestId('scenario-wifi-reconnect')).toBeEnabled();
 await page.keyboard.press('Tab');await expect(page.getByRole('link',{name:'Skip to content'})).toBeFocused();
 await page.keyboard.press('Enter');await expect(page.locator('#support-content')).toBeFocused();
 const toggle=page.getByRole('button',{name:'Show diagnostic checks'});
 await expect(page.getByTestId('signal-wifi')).not.toBeVisible();await toggle.focus();await page.keyboard.press('Enter');
 await expect(page.getByTestId('signal-wifi')).toBeVisible();
 await page.getByRole('button',{name:'Hide diagnostic checks'}).click();
 await page.getByTestId('scenario-wifi-reconnect').focus();await page.keyboard.press('Enter');
 await expect(page.getByTestId('current-node')).toBeFocused();
 await page.getByTestId('edge-101').focus();await page.keyboard.press('Enter');
 await expect(page.getByTestId('current-node')).toContainText('Check the device and Wi-Fi');
 await expect(page.getByTestId('current-node')).toBeFocused();
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 await page.getByRole('button',{name:'Technical inspector'}).focus();await page.keyboard.press('Enter');
 await expect(page.getByRole('dialog').getByTestId('inspector-body')).toBeVisible();
 await page.keyboard.press('Escape');await expect(page.getByRole('button',{name:'Technical inspector'})).toBeFocused();
 await shot(page,'northline-mobile-320.png');
});
async function audit(page:Page,name:string){
 const result=await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence){
  const {writeFileSync}=await import('node:fs');mkdirSync(evidence,{recursive:true});
  writeFileSync(join(evidence,'axe-northline-'+name+'.json'),JSON.stringify(result.violations.map(v=>({id:v.id,impact:v.impact,nodes:v.nodes.map(n=>({target:n.target,summary:n.failureSummary}))})),null,2));
 }
 expect.soft(result.violations.map(v=>({id:v.id,impact:v.impact,nodes:v.nodes.map(n=>n.target)})),name).toEqual([]);
}
test('Northline axe checks on six representative views',async({page})=>{
 test.setTimeout(45000);
 await page.goto('/support/');await expect(page.getByTestId('scenario-device-persistent')).toBeEnabled();
 await audit(page,'catalog');
 await page.getByTestId('scenario-device-persistent').click();await expect(page.getByTestId('current-node')).toBeVisible();
 await audit(page,'active');
 for(const id of [101,201,211,502])await edge(page,id);
 await expect(page.getByTestId('cycle-notice')).toBeVisible();await audit(page,'cycle');
 await page.getByRole('button',{name:'Technical inspector'}).click();
 await expect(page.getByRole('dialog').getByTestId('inspector-body')).toBeVisible();
 await page.getByRole('dialog').locator('[data-tab="state"]').click();await audit(page,'inspector-state');
 await page.keyboard.press('Escape');
 await page.getByTestId('reset-case').click();await expect(page.getByRole('dialog')).toBeVisible();await audit(page,'reset');
 await page.keyboard.press('Escape');await edge(page,203);
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(page.getByTestId('current-node')).toContainText('Derivado a soporte técnico');
 await audit(page,'terminal-es');
});
