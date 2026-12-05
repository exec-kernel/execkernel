import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync} from 'node:fs';
import {join} from 'node:path';
const evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
async function shot(page:Page,name:string){if(evidence){mkdirSync(evidence,{recursive:true});await page.screenshot({path:join(evidence,name),fullPage:true});}}
async function saved(page:Page){return page.evaluate(async()=>{const r=await fetch('/configurator/api/case');if(!r.ok)throw new Error('case '+r.status);return (await r.json()).case;});}
async function begin(page:Page,profile='development',budget=100000){
 await page.goto('/configurator/');
 await expect(page.getByTestId('profile-'+profile).locator('input')).toBeEnabled();
 await page.getByTestId('profile-'+profile).click();
 await page.getByTestId('budget-'+budget).click();
 await expect(page.getByTestId('start-build')).toBeEnabled();
 await page.getByTestId('start-build').click();
 await expect(page.getByTestId('part-cpu-l4')).toHaveAttribute('data-availability','available');
}
async function select(page:Page,sku:string,edge:number){
 const p=page.getByTestId('part-'+sku);
 await expect(p).toHaveAttribute('data-availability','available');
 await p.click();
 await expect(page.getByTestId('confirm-part')).toBeEnabled();
 await page.getByTestId('confirm-part').click();
 await expect(page.getByTestId('component-ack')).toBeVisible();
 await expect(page.getByTestId('edge-'+(2000+edge))).toBeEnabled();
 await page.getByTestId('edge-'+(2000+edge)).click();
}
async function action(page:Page,id:number){const e=page.getByTestId('edge-'+id);await expect(e).toBeEnabled();await e.click();}
async function reset(page:Page){await page.getByTestId('reset-build').click();await page.getByTestId('confirm-reset').click();await expect(page.getByTestId('profile-development').locator('input')).toBeEnabled();}
test('Vector catalog and real candidate preview remain separate from committed build and inspector',async({page})=>{
 const errors:string[]=[];page.on('pageerror',e=>errors.push(e.message));
 await page.goto('/configurator/');
 await expect(page.locator('.profile-tile')).toHaveCount(4);
 await expect(page.getByTestId('start-build')).toBeDisabled();
 await page.getByTestId('profile-ai').click();await page.getByTestId('budget-150000').click();
 await shot(page,'vector-setup-en.png');
 await page.getByTestId('start-build').click();
 await expect(page.getByTestId('part-cpu-l4')).toHaveAttribute('data-availability','available');
 const before=await saved(page);
 expect(before.configuration.totalMinor).toBe(24000);
 await page.getByTestId('part-cpu-a5').click();
 await expect(page.getByTestId('preview-summary')).toBeVisible();
 await expect(page.getByTestId('projected-total')).toContainText('520');
 await expect(page.getByTestId('committed-total')).toContainText('240');
 expect(await saved(page)).toEqual(before);
 await shot(page,'vector-cpu-preview-en.png');
 await page.getByRole('button',{name:'Technical inspector'}).click();
 const dialog=page.getByRole('dialog');
 await expect(dialog.locator('[data-provenance]')).toHaveAttribute('data-provenance','active-session');
 await expect(dialog.getByTestId('graph-canvas')).toBeVisible({timeout:20000});
 await expect(dialog.locator('.react-flow__node')).toHaveCount(27);await expect(dialog.locator('tbody tr')).toHaveCount(39);
 await dialog.locator('[data-tab="context"]').click();
 await expect(dialog.locator('.ek-info')).not.toContainText('cpu-a5');
 await page.keyboard.press('Escape');await expect(page.getByRole('button',{name:'Technical inspector'})).toBeFocused();
 await page.getByTestId('confirm-part').click();
 await expect(page.getByTestId('component-ack')).toBeVisible();
 await expect(page.getByTestId('committed-total')).toContainText('520');
 const committed=await saved(page);expect(committed.state.nodeId).toBe(1102);expect(committed.state.context.cpu_id).toBe('cpu-a5');
 await page.reload();await expect(page.getByTestId('component-ack')).toBeVisible();expect(await saved(page)).toEqual(committed);
 await action(page,2102);
 await expect(page.getByTestId('part-board-l4')).toHaveAttribute('data-availability','blocked');
 await expect(page.getByTestId('part-board-l4').locator('input')).toBeDisabled();
 await expect(page.getByTestId('part-board-l4')).toContainText('The socket constraint is not met.');
 await expect(page.getByTestId('part-board-a5').locator('input')).toBeEnabled();
 await page.getByRole('button',{name:'Available only'}).click();await expect(page.getByTestId('part-board-l4')).toHaveCount(0);
 await page.getByRole('button',{name:'All parts'}).click();await expect(page.getByTestId('part-board-l4')).toBeVisible();
 expect(errors).toEqual([]);
});
test('Vector video build goes from 1730 to 1450 by replacing GPU; keeps PSU and saved history',async({page})=>{
 await begin(page,'video',150000);
 for(const [sku,e] of [['cpu-a5',102],['board-a5',202],['ram-d5-64',304],['gpu-16',403],['psu-850',502]] as const)await select(page,sku,e);
 await expect(page.getByTestId('current-node')).toContainText('Review the configuration');
 await expect(page.getByTestId('edge-601')).toBeDisabled();await expect(page.getByTestId('edge-602')).toBeEnabled();
 const first=await saved(page);expect(first.configuration.totalMinor).toBe(173000);
 await shot(page,'vector-over-budget-en.png');
 await action(page,603);
 await expect(page.getByTestId('part-gpu-8')).toHaveAttribute('data-availability','blocked');
 await expect(page.getByTestId('part-gpu-16')).toHaveAttribute('data-availability','blocked');
 await page.getByTestId('part-gpu-12').click();await expect(page.getByTestId('preview-summary')).toBeVisible();
 await expect(page.getByTestId('projected-delta')).toContainText('280');
 expect((await saved(page)).configuration.totalMinor).toBe(173000);
 await shot(page,'vector-gpu-reconsider-en.png');
 await page.getByTestId('confirm-part').click();await expect(page.getByTestId('component-ack')).toBeVisible();
 await action(page,2702);await expect(page.getByTestId('edge-801')).toBeEnabled();
 const revised=await saved(page);expect(revised.configuration.totalMinor).toBe(145000);expect(revised.state.context.initial_gpu_id).toBe('gpu-16');expect(revised.state.context.psu_id).toBe('psu-850');
 await action(page,801);await expect(page.getByTestId('build-result')).toBeVisible();
 expect((await saved(page)).state.nodeId).toBe(90);
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(page.getByTestId('current-node')).toContainText('Configuración completada dentro del presupuesto');
 await shot(page,'vector-result-es.png');
 await page.reload();await expect(page.getByTestId('current-node')).toContainText('Configuración completada dentro del presupuesto');
});
test('Vector mobile AI profile blocks low VRAM and low PSU and permits keeping current GPU',async({page})=>{
 await page.setViewportSize({width:390,height:844});
 await begin(page,'ai',150000);
 for(const [sku,e] of [['cpu-a5',102],['board-a5',202],['ram-d5-32',303]] as const)await select(page,sku,e);
 await expect(page.getByTestId('part-gpu-8')).toHaveAttribute('data-availability','blocked');
 await expect(page.getByTestId('part-gpu-12').locator('input')).toBeDisabled();
 await expect(page.getByTestId('part-gpu-16').locator('input')).toBeEnabled();
 await page.getByTestId('part-gpu-16').click();
 await expect(page.getByTestId('preview-summary')).toBeVisible();
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 await expect(page.getByTestId('committed-cpu')).not.toBeVisible();
 await page.getByRole('button',{name:'Show saved components'}).click();
 await expect(page.getByTestId('committed-cpu')).toBeVisible();
 await page.getByRole('button',{name:'Hide saved components'}).click();
 await shot(page,'vector-mobile-gpu-en.png');
 await select(page,'gpu-16',403);
 await expect(page.getByTestId('part-psu-650')).toHaveAttribute('data-availability','blocked');
 await select(page,'psu-850',502);await action(page,603);
 await expect(page.getByTestId('part-gpu-16')).toHaveAttribute('data-availability','blocked');
 await expect(page.getByTestId('confirm-part')).toBeDisabled();
 await action(page,704);await action(page,2704);await action(page,802);
 await expect(page.getByTestId('build-result')).toBeVisible();expect((await saved(page)).state.nodeId).toBe(91);
 await reset(page);expect(await saved(page)).toBeNull();
});
test('Vector batch preview failure is retryable and never enables an unevaluated part',async({page})=>{
 await page.route('**/configurator/api/case/preview',r=>r.fulfill({status:503,contentType:'application/json',body:'{"error":"workspace_unavailable"}'}));
 await page.goto('/configurator/');
 await expect(page.getByTestId('profile-development').locator('input')).toBeEnabled();
 await page.getByTestId('profile-development').click();await page.getByTestId('budget-100000').click();await page.getByTestId('start-build').click();
 await expect(page.getByRole('alert')).toContainText('Could not evaluate the current options');
 await expect(page.getByTestId('part-cpu-l4').locator('input')).toBeDisabled();await expect(page.getByTestId('confirm-part')).toBeDisabled();
 await page.unroute('**/configurator/api/case/preview');await page.getByRole('button',{name:'Retry',exact:true}).click();
 await expect(page.getByTestId('part-cpu-l4').locator('input')).toBeEnabled();expect((await saved(page)).state.history.edges).toEqual([]);
});
test('Vector lost transition response restores confirmed component without retry; uncertain read survives reload',async({page})=>{
 await begin(page);
 let attempts=0;
 await page.route('**/configurator/api/case/next',async r=>{attempts++;const actual=await r.fetch();expect(actual.status()).toBe(200);await r.abort('failed');});
 await page.getByTestId('part-cpu-l4').click();await page.getByTestId('confirm-part').click();
 await expect(page.getByTestId('component-ack')).toBeVisible();
 await expect(page.getByTestId('recovery-panel')).toContainText('No mutation was retried');
 expect(attempts).toBe(1);expect((await saved(page)).state.history.edges).toEqual([101]);
 await page.unroute('**/configurator/api/case/next');
 await page.route('**/configurator/api/case/next',async r=>{attempts++;await r.abort('failed');});
 await action(page,2101);await expect(page.getByTestId('recovery-panel')).toContainText('saved outcome is uncertain');
 await page.unroute('**/configurator/api/case/next');await page.reload();
 await expect(page.getByTestId('edge-2101')).toBeDisabled();await expect(page.getByTestId('recovery-panel')).toContainText('saved outcome is uncertain');
 expect(attempts).toBe(2);expect((await saved(page)).state.history.edges).toEqual([101]);
 await reset(page);
});

test('Vector six complete browser builds cover every real graph edge and terminal',async({page})=>{
 test.setTimeout(60000);
 const paths=[
  {profile:'virtualization',budget:100000,parts:[['cpu-l4',101],['board-l4',201],['ram-d4-64',302],['gpu-8',401],['psu-650',501]],review:601,revised:null,finish:null,total:100000,terminal:90},
  {profile:'virtualization',budget:100000,parts:[['cpu-l4',101],['board-l4',201],['ram-d4-64',302],['gpu-12',402],['psu-650',501]],review:602,revised:null,finish:null,total:117000,terminal:91},
  {profile:'video',budget:150000,parts:[['cpu-a5',102],['board-a5',202],['ram-d5-64',304],['gpu-16',403],['psu-850',502]],review:603,revised:['gpu-12',702],finish:801,total:145000,terminal:90},
  {profile:'ai',budget:150000,parts:[['cpu-a5',102],['board-a5',202],['ram-d5-32',303],['gpu-16',403],['psu-850',502]],review:603,revised:['keep',704],finish:802,total:165000,terminal:91},
  {profile:'development',budget:100000,parts:[['cpu-l4',101],['board-l4',201],['ram-d4-32',301],['gpu-12',402],['psu-650',501]],review:603,revised:['gpu-8',701],finish:801,total:92000,terminal:90},
  {profile:'development',budget:220000,parts:[['cpu-a5',102],['board-a5',202],['ram-d5-32',303],['gpu-8',401],['psu-850',502]],review:603,revised:['gpu-16',703],finish:801,total:165000,terminal:90},
 ] as const;
 const seen=new Set<number>(),terminals=new Set<number>();
 for(const p of paths){
  await begin(page,p.profile,p.budget);
  const expected:number[]=[];
  for(const [sku,e] of p.parts){await select(page,sku,e);expected.push(e,2000+e);}
  await action(page,p.review);expected.push(p.review);
  if(p.revised){
   const [sku,e]=p.revised;
   if(sku==='keep'){await action(page,e);await action(page,2000+e);}else await select(page,sku,e);
   expected.push(e,2000+e);
   await action(page,p.finish!);expected.push(p.finish!);
  }
  await expect(page.getByTestId('build-result')).toBeVisible();
  const c=await saved(page);
  expect(c.state.nodeId).toBe(p.terminal);expect(c.configuration.totalMinor).toBe(p.total);
  expect(c.state.history.edges).toEqual(expected);
  for(const e of c.state.history.edges)seen.add(e);terminals.add(c.state.nodeId);
  await reset(page);
 }
 const graph=await page.evaluate(async()=>{const r=await fetch('/configurator/api/inspection');if(!r.ok)throw new Error('inspection '+r.status);return (await r.json()).graph;});
 expect([...seen].sort((a,b)=>a-b)).toEqual(graph.edges.map((e:any)=>e.id).sort((a:number,b:number)=>a-b));
 expect(seen.size).toBe(39);expect([...terminals].sort()).toEqual([90,91]);
});
test('Vector explicit workspace renewal after preview expiry, without replay or implicit renewal',async({page})=>{
 await page.goto('/configurator/');
 await expect(page.getByTestId('profile-development').locator('input')).toBeEnabled();
 let renewals=0,previews=0,mutations=0;
 page.on('request',r=>{if(r.url().endsWith('/api/workspace'))renewals++;if(r.url().endsWith('/api/case/next'))mutations++;});
 await page.route('**/configurator/api/case/preview',async r=>{previews++;await r.fulfill({status:409,contentType:'application/json',body:'{"error":"workspace_required"}'});});
 await page.getByTestId('profile-development').click();await page.getByTestId('budget-100000').click();await page.getByTestId('start-build').click();
 await expect(page.getByTestId('recovery-panel')).toContainText('Workspace expired');
 await expect(page.getByTestId('confirm-part')).toBeDisabled();
 expect(renewals).toBe(0);expect(previews).toBe(1);
 await page.getByRole('button',{name:'Check saved state'}).click();
 await expect(page.getByRole('button',{name:'Check saved state'})).toBeEnabled();
 await expect(page.getByTestId('recovery-panel')).toContainText('Workspace expired');
 await expect(page.getByTestId('part-cpu-l4').locator('input')).toBeDisabled();
 expect(renewals).toBe(0);expect(previews).toBe(1);expect(mutations).toBe(0);
 await page.unroute('**/configurator/api/case/preview');
 await page.getByRole('button',{name:'Refresh saved state'}).click();
 await expect(page.getByTestId('part-cpu-l4').locator('input')).toBeEnabled();
 expect(renewals).toBe(1);expect((await saved(page)).state.history.edges).toEqual([]);
});
test('Vector lost reset response never clears uncertainty from an unchanged workspace',async({page})=>{
 await begin(page);
 let resets=0;
 await page.route('**/configurator/api/workspace/reset',async r=>{resets++;await r.abort('failed');});
 await page.getByTestId('reset-build').click();await page.getByTestId('confirm-reset').click();
 await expect(page.getByTestId('recovery-panel')).toContainText('saved outcome is uncertain');
 await page.unroute('**/configurator/api/workspace/reset');
 await page.reload();await expect(page.getByTestId('recovery-panel')).toContainText('saved outcome is uncertain');
 await page.getByRole('button',{name:'Refresh saved state'}).click();
 await expect(page.getByRole('button',{name:'Refresh saved state'})).toBeEnabled();
 await expect(page.getByTestId('part-cpu-l4').locator('input')).toBeDisabled();
 expect(resets).toBe(1);
 await reset(page);await page.reload();await expect(page.getByTestId('profile-development').locator('input')).toBeEnabled();
});
test('Vector keyboard and compact summary remain usable at 320px',async({page})=>{
 await page.setViewportSize({width:320,height:800});
 await page.goto('/configurator/');
 await expect(page.getByTestId('profile-development').locator('input')).toBeEnabled();
 await page.keyboard.press('Tab');await expect(page.getByRole('link',{name:'Skip to configurator'})).toBeFocused();
 await page.keyboard.press('Enter');await expect(page.locator('#vector-content')).toBeFocused();
 await page.getByTestId('profile-development').locator('input').focus();await page.keyboard.press('Space');
 await page.getByTestId('budget-100000').locator('input').focus();await page.keyboard.press('Space');
 await page.getByTestId('start-build').focus();await page.keyboard.press('Enter');
 await expect(page.getByTestId('current-node')).toBeFocused();
 await expect(page.getByTestId('committed-cpu')).not.toBeVisible();
 const toggle=page.getByRole('button',{name:'Show saved components'});await toggle.focus();await page.keyboard.press('Enter');
 await expect(page.getByTestId('committed-cpu')).toBeVisible();await page.getByRole('button',{name:'Hide saved components'}).click();
 const radio=page.getByTestId('part-cpu-l4').locator('input');await expect(radio).toBeEnabled();await radio.focus();await page.keyboard.press('Space');
 await expect(page.getByTestId('confirm-part')).toBeEnabled();
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 await shot(page,'vector-mobile-320-preview.png');
 await page.getByTestId('confirm-part').focus();await page.keyboard.press('Enter');
 await expect(page.getByTestId('component-ack')).toBeVisible();await expect(page.getByTestId('current-node')).toBeFocused();
 await page.getByRole('button',{name:'Technical inspector'}).focus();await page.keyboard.press('Enter');
 await expect(page.getByRole('dialog').getByTestId('inspector-body')).toBeVisible();
 await page.keyboard.press('Escape');await expect(page.getByRole('button',{name:'Technical inspector'})).toBeFocused();
});
async function audit(page:Page,name:string){
 const result=await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence){
  const {writeFileSync}=await import('node:fs');mkdirSync(evidence,{recursive:true});
  writeFileSync(join(evidence,'axe-vector-'+name+'.json'),JSON.stringify(result.violations.map(v=>({id:v.id,impact:v.impact,nodes:v.nodes.map(n=>({target:n.target,summary:n.failureSummary}))})),null,2));
 }
 expect.soft(result.violations.map(v=>({id:v.id,impact:v.impact,nodes:v.nodes.map(n=>n.target)})),name).toEqual([]);
}
test('Vector axe checks on seven representative views',async({page})=>{
 test.setTimeout(45000);
 await page.goto('/configurator/');await expect(page.getByTestId('profile-ai').locator('input')).toBeEnabled();await audit(page,'setup');
 await page.getByTestId('profile-ai').click();await page.getByTestId('budget-150000').click();await page.getByTestId('start-build').click();
 await expect(page.getByTestId('part-cpu-a5').locator('input')).toBeEnabled();await page.getByTestId('part-cpu-a5').click();
 await audit(page,'candidate');
 await page.getByTestId('confirm-part').click();await expect(page.getByTestId('component-ack')).toBeVisible();await audit(page,'ack');
 await action(page,2102);
 await select(page,'board-a5',202);await select(page,'ram-d5-32',303);
 await expect(page.getByTestId('part-gpu-8')).toHaveAttribute('data-availability','blocked');
 await page.getByTestId('part-gpu-16').click();await audit(page,'blocked');
 await page.getByRole('button',{name:'Technical inspector'}).click();
 await expect(page.getByRole('dialog').getByTestId('inspector-body')).toBeVisible();
 await page.getByRole('dialog').locator('[data-tab="state"]').click();await audit(page,'inspector-state');
 await page.keyboard.press('Escape');
 await select(page,'gpu-16',403);await select(page,'psu-850',502);
 await page.getByTestId('reset-build').click();await expect(page.getByRole('dialog')).toBeVisible();await audit(page,'reset-dialog');
 await page.keyboard.press('Escape');await action(page,602);
 await expect(page.getByTestId('build-result')).toBeVisible();
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(page.getByTestId('current-node')).toContainText('Configuración completada por encima del presupuesto');
 await audit(page,'terminal-es');
});
