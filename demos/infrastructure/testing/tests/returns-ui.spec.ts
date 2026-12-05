import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync} from 'node:fs';
import {join} from 'node:path';

const screenshotDir=process.env.SHOWCASE_SCREENSHOT_DIR;
async function shot(page:Page,name:string){
  if(!screenshotDir)return;
  mkdirSync(screenshotDir,{recursive:true});
  await page.screenshot({path:join(screenshotDir,name),fullPage:true});
}
async function begin(page:Page,item='1042-A'){
  await page.goto('/returns/');
  await expect(page.getByRole('heading',{level:2,name:'Which item would you like to return?'})).toBeVisible();
  await page.getByTestId('item-'+item).click();
  await expect(page.getByTestId('start-request')).toBeEnabled();
  await page.getByTestId('start-request').click();
  await expect(page.getByRole('heading',{name:'Tell us why'})).toBeVisible();
}
async function reason(page:Page,value:'changed_mind'|'defective'){
  await page.getByTestId('reason-'+value).click();
  await expect(page.getByTestId('candidate-preview')).toContainText('Not yet saved');
  await expect(page.getByTestId('confirm-reason')).toBeEnabled();
  await page.getByTestId('confirm-reason').click();
}
async function caseState(page:Page){
  return await page.evaluate(async()=> (await (await fetch('/returns/api/case')).json()).case);
}
async function advance(page:Page,edge?:number){
  if(edge!==undefined)await page.getByTestId('edge-'+edge).click();
  await expect(page.getByTestId('confirm-edge')).toBeEnabled();
  await page.getByTestId('confirm-edge').click();
}
async function reset(page:Page){
  await page.getByTestId('reset-request').click();
  await page.getByTestId('confirm-reset').click();
  await expect(page.getByRole('heading',{name:'Which item would you like to return?'})).toBeVisible();
}

test('Returns visual ordinary flow, candidate separation, saved state, inspector and reset',async({page})=>{
  const errors:string[]=[];page.on('pageerror',e=>errors.push(e.message));
  await page.goto('/returns/');
  await expect(page.locator('.order-line')).toHaveCount(7);
  await expect(page.getByTestId('start-request')).toBeDisabled();
  await page.getByTestId('item-1042-A').click();
  await shot(page,'returns-catalog-en.png');
  await page.getByTestId('start-request').click();
  await expect(page.getByRole('heading',{name:'Tell us why'})).toBeVisible();
  const initial=await caseState(page);
  await page.getByTestId('reason-defective').click();
  await expect(page.getByTestId('candidate-preview')).toContainText('Continue with a defective item');
  await page.getByTestId('reason-changed_mind').click();
  await expect(page.getByTestId('candidate-preview')).toContainText('Continue with ordinary return');
  expect(await caseState(page)).toEqual(initial);
  await shot(page,'returns-reason-en.png');
  await page.getByRole('button',{name:'Technical inspector'}).click();
  const dialog=page.getByRole('dialog');
  await expect(dialog.locator('[data-provenance]')).toHaveAttribute('data-provenance','active-session');
  await expect(dialog.getByTestId('graph-canvas')).toBeVisible({timeout:20000});
  await expect(dialog.locator('.react-flow__node')).toHaveCount(12);
  await expect(dialog.locator('tbody tr')).toHaveCount(15);
  await dialog.locator('[data-tab="context"]').click();
  await expect(dialog.locator('.ek-info')).not.toContainText('changed_mind');
  await page.keyboard.press('Escape');
  await expect(dialog).not.toBeVisible();
  await expect(page.getByRole('button',{name:'Technical inspector'})).toBeFocused();
  await page.getByTestId('confirm-reason').click();
  await expect(page.getByTestId('edge-201')).toHaveAttribute('data-availability','available');
  await expect(page.getByTestId('edge-202').locator('input')).toBeDisabled();
  await advance(page);
  await expect(page.getByTestId('edge-401')).toBeVisible();
  await expect(page.getByTestId('confirm-edge')).toBeDisabled();
  await page.getByTestId('edge-401').click();
  await shot(page,'returns-resolution-en.png');
  await advance(page);
  await expect(page.getByTestId('receipt')).toContainText('Return request accepted');
  await expect(page.getByTestId('receipt')).toContainText('No refund or shipment has been made');
  const terminal=await caseState(page);
  await shot(page,'returns-receipt-en.png');
  await page.reload();
  await expect(page.getByTestId('receipt')).toBeVisible();
  expect(await caseState(page)).toEqual(terminal);
  await page.getByRole('button',{name:'ES',exact:true}).click();
  await expect(page.getByTestId('receipt')).toContainText('Solicitud de devolución aceptada');
  expect((await caseState(page)).revision).toBe(terminal.revision);
  await shot(page,'returns-receipt-es.png');
  await page.getByRole('button',{name:'EN',exact:true}).click();
  await expect(page.getByTestId('receipt')).toContainText('Return request accepted');
  await page.getByTestId('reset-request').click();
  await page.getByRole('button',{name:'Keep request'}).click();
  await expect(page.getByTestId('receipt')).toBeVisible();
  await reset(page);
  expect(await caseState(page)).toBeNull();
  expect(errors).toEqual([]);
});

test('Returns UI shows unavailable replacement and offers repair for a defect',async({page})=>{
  await begin(page,'1015-A');
  await reason(page,'defective');
  await expect(page.getByTestId('edge-301')).toBeVisible();
  await advance(page);
  await expect(page.getByTestId('edge-601').locator('input')).toBeDisabled();
  await expect(page.getByTestId('edge-601')).toContainText('A replacement is not available for this item.');
  await expect(page.getByTestId('edge-601')).not.toContainText('context_value_failed');
  await expect(page.getByTestId('edge-602').locator('input')).toBeEnabled();
  await expect(page.getByTestId('edge-603').locator('input')).toBeEnabled();
  await page.getByTestId('edge-602').click();
  await shot(page,'returns-defect-en.png');
  await advance(page);
  await expect(page.getByTestId('receipt')).toContainText('Repair request accepted');
  expect((await caseState(page)).state.history.edges).toEqual([102,301,602]);
});

test('Returns UI exposes late exception and rejected ordinary return on mobile',async({page})=>{
  await page.setViewportSize({width:390,height:844});
  await begin(page,'1028-A');
  await reason(page,'changed_mind');
  await expect(page.getByTestId('edge-202')).toHaveAttribute('data-availability','available');
  await advance(page);
  await expect(page.getByTestId('edge-501')).toHaveAttribute('data-availability','available');
  await expect(page.getByTestId('edge-502').locator('input')).toBeDisabled();
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
  await shot(page,'returns-mobile-exception.png');
  await advance(page);
  await expect(page.getByTestId('receipt')).toContainText('Request sent for manual review');
  await reset(page);
  await page.getByTestId('item-1040-A').click();
  await page.getByTestId('start-request').click();
  await expect(page.getByRole('heading',{name:'Tell us why'})).toBeVisible();
  await reason(page,'changed_mind');
  await expect(page.getByTestId('edge-203')).toHaveAttribute('data-availability','available');
  await advance(page);
  await expect(page.getByTestId('receipt')).toContainText('Ordinary return not eligible');
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
  await shot(page,'returns-mobile-reject.png');
  await page.getByRole('button',{name:'Technical inspector'}).click();
  const dialog=page.getByRole('dialog');await expect(dialog.getByTestId('graph-canvas')).toBeVisible({timeout:20000});
  expect((await dialog.boundingBox())?.width).toBeLessThanOrEqual(390);
  await dialog.locator('[data-tab="results"]').click();
  await expect(dialog.locator('.ek-output-list')).toContainText('fictional policy');
});

test('Returns preview failure is retryable; lost mutation response reconciles without replay',async({page})=>{
  await begin(page);
  await page.route('**/returns/api/case/preview',r=>r.fulfill({status:503,contentType:'application/json',body:'{"error":"workspace_unavailable"}'}));
  await page.getByTestId('reason-changed_mind').click();
  await expect(page.getByTestId('candidate-preview')).toContainText('Could not preview this reason');
  await expect(page.getByTestId('confirm-reason')).toBeDisabled();
  await page.unroute('**/returns/api/case/preview');
  await page.getByTestId('candidate-preview').getByRole('button',{name:'Retry'}).click();
  await expect(page.getByTestId('confirm-reason')).toBeEnabled();
  let attempts=0;
  await page.route('**/returns/api/case/next',async route=>{
    attempts++;
    const result=await route.fetch();
    expect(result.status()).toBe(200);
    await route.abort('failed');
  });
  await page.getByTestId('confirm-reason').click();
  await expect(page.getByRole('alert')).toContainText('No mutation was retried');
  await expect(page.getByTestId('edge-201')).toHaveAttribute('data-availability','available');
  expect(attempts).toBe(1);expect((await caseState(page)).state.history.edges).toEqual([101]);
  await page.unroute('**/returns/api/case/next');
  await advance(page);
  await expect(page.getByTestId('edge-401')).toBeVisible();
});

test('Returns language change preserves case and reads real localized preview/terminal',async({page})=>{
  await begin(page,'1042-B');
  await page.getByRole('button',{name:'ES',exact:true}).click();
  await expect(page.getByRole('heading',{name:'Cuéntanos el motivo'})).toBeVisible();
  await expect(page.getByTestId('reason-changed_mind').locator('input')).toBeEnabled();
  await page.getByTestId('reason-changed_mind').click();
  await expect(page.getByTestId('candidate-preview')).toContainText('Continuar con devolución ordinaria');
  await page.getByTestId('confirm-reason').click();
  await expect(page.getByTestId('edge-201')).toContainText('Ver opciones de devolución disponibles');
  await advance(page);
  await expect(page.getByTestId('edge-402').locator('input')).toBeDisabled();
  await advance(page);
  await expect(page.getByTestId('receipt')).toContainText('Solicitud de devolución aceptada');
  const final=await caseState(page);
  await page.reload();
  await expect(page.getByTestId('receipt')).toContainText('Solicitud de devolución aceptada');
  expect(await caseState(page)).toEqual(final);
});

test('Returns remaining branches reach every terminal and all fifteen edges from UI',async({page})=>{
  // Existing browser scenarios cover 90,92,93,95; these exercise the remaining actions.
  for(const row of [
    {item:'1042-A',why:'changed_mind',gate:201,edge:402,terminal:91},
    {item:'1042-A',why:'defective',gate:301,edge:601,terminal:91},
    {item:'1042-B',why:'defective',gate:301,edge:603,terminal:93},
    {item:'1003-A',why:'defective',gate:302,edge:701,terminal:93},
    {item:'1031-A',why:'changed_mind',gate:202,edge:502,terminal:95}
  ] as const){
    await begin(page,row.item);
    await reason(page,row.why);
    await expect(page.getByTestId('edge-'+row.gate)).toHaveAttribute('data-availability','available');
    await advance(page);
    await expect(page.getByTestId('edge-'+row.edge)).toHaveAttribute('data-availability','available');
    await advance(page,row.edge);
    await expect(page.getByTestId('receipt')).toBeVisible();
    const c=await caseState(page);expect(c.state.nodeId).toBe(row.terminal);
    expect(c.state.history.edges).toEqual([row.why==='changed_mind'?101:102,row.gate,row.edge]);
    if(row.terminal===91)await expect(page.getByTestId('receipt')).toContainText('Replacement request accepted');
    await reset(page);
  }
});

test('Returns preview expiry requires explicit renewal and never replays a mutation',async({page})=>{
  await begin(page);
  let previewCalls=0,workspaceCalls=0;
  page.on('request',r=>{if(r.url().endsWith('/api/workspace'))workspaceCalls++;});
  await page.route('**/returns/api/case/preview',async r=>{
    previewCalls++;
    await r.fulfill({status:409,contentType:'application/json',body:'{"error":"workspace_required"}'});
  });
  await page.getByTestId('reason-defective').click();
  await expect(page.getByRole('alert')).toContainText('Your workspace has expired');
  await expect(page.getByTestId('confirm-reason')).toBeDisabled();
  expect(previewCalls).toBe(1);expect(workspaceCalls).toBe(0);
  await page.unroute('**/returns/api/case/preview');
  await page.getByRole('button',{name:'Refresh saved state'}).click();
  await expect(page.getByTestId('reason-defective').locator('input')).toBeEnabled();
  expect(workspaceCalls).toBe(1);
  await page.getByTestId('reason-changed_mind').click();
  await expect(page.getByTestId('candidate-preview')).toContainText('Not yet saved');
  expect((await caseState(page)).state.history.edges).toEqual([]);
});

test('Returns keyboard navigation and mobile selection remain usable at 320px',async({page})=>{
  await page.setViewportSize({width:320,height:800});
  await page.goto('/returns/');
  await expect(page.getByTestId('item-1042-A')).toBeVisible();
  await page.keyboard.press('Tab');
  await expect(page.getByRole('link',{name:'Skip to content'})).toBeFocused();
  await page.keyboard.press('Enter');
  await page.getByTestId('item-1042-A').locator('input').focus();
  await page.keyboard.press('Space');
  await expect(page.getByTestId('item-1042-A').locator('input')).toBeChecked();
  await expect(page.locator('.mobile-selected')).toContainText('Wireless headphones');
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
  await page.getByTestId('start-request').focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('heading',{name:'Tell us why'})).toBeFocused();
  await page.getByTestId('reason-changed_mind').locator('input').focus();
  await page.keyboard.press('Space');
  await expect(page.getByTestId('confirm-reason')).toBeEnabled();
  await page.getByTestId('confirm-reason').focus();await page.keyboard.press('Enter');
  await expect(page.getByTestId('edge-201')).toBeVisible();
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
  await page.getByRole('button',{name:'Technical inspector'}).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('dialog').getByTestId('inspector-body')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.getByRole('button',{name:'Technical inspector'})).toBeFocused();
});

async function audit(page:Page,name:string){
  const result=await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
  if(screenshotDir){
    const {writeFileSync}=await import('node:fs');mkdirSync(screenshotDir,{recursive:true});
    writeFileSync(join(screenshotDir,'axe-'+name+'.json'),JSON.stringify(result.violations.map(v=>({id:v.id,impact:v.impact,nodes:v.nodes.map(n=>({target:n.target,summary:n.failureSummary}))})),null,2));
  }
  expect.soft(result.violations.map(v=>({id:v.id,impact:v.impact,nodes:v.nodes.map(n=>n.target)})),name).toEqual([]);
}
test('Returns axe WCAG A/AA automated checks on catalog, reason, resolution and terminal dialog',async({page})=>{
  await page.goto('/returns/');
  await expect(page.getByTestId('item-1042-A')).toBeVisible();
  await audit(page,'catalog');
  await page.getByTestId('item-1015-A').click();await page.getByTestId('start-request').click();
  await expect(page.getByRole('heading',{name:'Tell us why'})).toBeVisible();
  await audit(page,'reason');
  await reason(page,'defective');await expect(page.getByTestId('edge-301')).toBeVisible();await advance(page);
  await expect(page.getByTestId('edge-602')).toBeVisible();
  await audit(page,'resolution');
  await page.getByRole('button',{name:'Technical inspector'}).click();
  await expect(page.getByRole('dialog').getByTestId('graph-canvas')).toBeVisible({timeout:20000});
  await page.getByRole('dialog').locator('[data-tab="state"]').click();
  await audit(page,'inspector-state');
  await page.keyboard.press('Escape');
  await advance(page,602);await expect(page.getByTestId('receipt')).toBeVisible();
  await page.getByTestId('reset-request').click();await expect(page.getByRole('dialog')).toBeVisible();
  await audit(page,'reset-dialog');
  await page.keyboard.press('Escape');
  await page.getByRole('button',{name:'ES',exact:true}).click();
  await expect(page.getByTestId('receipt')).toContainText('Solicitud de reparación aceptada');
  await audit(page,'receipt-es');
});
