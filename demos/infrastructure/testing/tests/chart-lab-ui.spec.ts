import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync} from 'node:fs';
import {join} from 'node:path';
const path='/chart-lab/',prefix=path+'api/',evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
const journal='execkernel-showcase-chart-lab-journal-v1';
const wait=(ms=100)=>new Promise<void>(r=>setTimeout(r,ms));
const q=(p:Page)=>p.locator('#cl-quantity');
const choose=(p:Page)=>p.getByTestId('cl-choose');
const chart=(p:Page)=>p.getByTestId('cl-chart');
const ctx=(p:Page,i:number)=>p.getByTestId('cl-context-department_'+'abcd'[i]);
const node=(p:Page,id:number)=>p.locator('.react-flow__node[data-id="'+id+'"]');
const edge=(p:Page,id:number)=>p.locator('.react-flow__edge[data-id="'+id+'"]');
const server=async(p:Page,lang='en')=>{await wait();const r=await p.request.get(prefix+'run?lang='+lang);expect(r.ok(),await r.text()).toBe(true);return (await r.json()).run;};
const current=(p:Page)=>p.getByTestId('cl-current');
async function open(p:Page){
 await p.addInitScript(()=>{if(!localStorage.getItem('execkernel-showcase-language'))localStorage.setItem('execkernel-showcase-language','en');});
 await p.goto(path);await expect(current(p)).toBeVisible();await expect(node(p,10)).toHaveClass(/ek-graph-current/);
}
async function commit(p:Page,v:number,id:number){
 await q(p).fill(String(v));await expect(choose(p)).toBeEnabled();await choose(p).click();await expect(node(p,id)).toHaveClass(/ek-graph-current/);await expect(current(p)).toContainText('#'+id);
}
async function mode(p:Page,m:'plugin'|'base'){
 await p.getByTestId('cl-mode-'+m).click();await expect(p.getByTestId('cl-mode-confirm')).toBeVisible();
 await p.getByTestId('cl-confirm-reset').click();await expect(p.getByTestId('cl-mode-'+m)).toHaveAttribute('aria-pressed','true');await expect(node(p,10)).toHaveClass(/ek-graph-current/);
}
async function shot(p:Page,name:string){
 if(evidence){mkdirSync(evidence,{recursive:true});await p.screenshot({path:join(evidence,'a02-'+name+'.png'),fullPage:true});}
}
async function graphLabelsFit(p:Page){
 const fit=p.getByRole('button',{name:/^(Fit|Ajustar)$/});await fit.click();
 await expect.poll(()=>p.locator('.react-flow__node .ek-graph-node-label').evaluateAll(labels=>labels.every(l=>{
  const outer=l.closest('.react-flow__node')!.getBoundingClientRect();
  return [...l.children].every(child=>{const b=child.getBoundingClientRect();return b.top>=outer.top-1&&b.bottom<=outer.bottom+1&&b.left>=outer.left-1&&b.right<=outer.right+1;});
 }))).toBe(true);
 for(const id of [101,201,301,401]){
  const label=edge(p,id).locator('.react-flow__edge-textwrapper');
  await expect(label).toHaveAttribute('visibility','visible');
  await expect(label.locator('text')).toHaveText('#'+id);
 }
}
async function axe(p:Page,name:string){
 const report=await new AxeBuilder({page:p}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence){mkdirSync(evidence,{recursive:true});writeFileSync(join(evidence,'a02-'+name+'-axe.json'),JSON.stringify(report.violations,null,2));}
 expect(report.violations).toEqual([]);
}
test('A02 UI: real graph, draft not committed, incremental SVG and statistics, terminal',async({page})=>{
 await open(page);await expect(chart(page)).toBeVisible();await expect(page.getByTestId('cl-chart-empty')).toBeVisible();
 await expect(choose(page)).toBeDisabled();await expect(q(page)).toHaveAttribute('min','0');await expect(q(page)).toHaveAttribute('max','1000');await expect(q(page)).toHaveAttribute('step','1');
 const initial=await server(page);let writes=0;page.on('request',req=>{if(req.method()==='POST'&&req.url().includes('/run/choose'))writes++;});
 for(const v of ['-1','1001','1.5','1e2']){await q(page).fill(v);await expect(choose(page)).toBeDisabled();}
 await q(page).fill('120');await expect(chart(page)).toContainText('0/4');await expect(ctx(page,0)).toHaveText('Not confirmed');await expect(page.getByTestId('cl-stat-total')).toHaveText('0');expect(await server(page)).toEqual(initial);expect(writes).toBe(0);
 await axe(page,'root');await shot(page,'root');
 for(const [i,value] of [120,280,190,260].entries()){
  await commit(page,value,[20,30,40,90][i]!);
  const r=await server(page);expect(r.payload.extras.chart.series).toHaveLength(i+1);
  await expect(page.getByTestId('cl-series').locator('tbody tr')).toHaveCount(i+1);
  await expect(page.getByTestId('cl-bar').locator('svg')).toHaveCount(1);
  await expect(page.getByTestId('cl-pie').locator('svg')).toHaveCount(1);
  await expect(page.getByTestId('cl-stat-total')).toHaveText(String(r.payload.extras.chart.statistics.total));
  await expect(ctx(page,i)).toHaveText(String(value));
  await expect(edge(page,(i+1)*100+1)).toHaveClass(/ek-didactic-edge-traversed/);
  if(i===1){await axe(page,'incremental');await shot(page,'incremental');}
 }
 expect(writes).toBe(4);
 await expect(q(page)).toHaveCount(0);await expect(page.getByTestId('cl-stat-average')).toHaveText('212.5');await expect(page.getByTestId('cl-stat-maximum')).toHaveText('280');
 await expect(page.getByTestId('cl-series').locator('tbody tr').first()).toContainText('14.12%');
 await expect(page.getByText('Report complete',{exact:true})).toBeVisible();await expect(page.getByRole('button',{name:/download/i})).toBeEnabled();
 await graphLabelsFit(page);await axe(page,'terminal');await shot(page,'terminal');
});
test('A02 UI: explicit mode reset and same real execution without plugin',async({page})=>{
 await open(page);await commit(page,120,20);const before=await server(page);
 await page.getByTestId('cl-mode-base').click();
 await expect(page.getByTestId('cl-mode-plugin')).toHaveAttribute('aria-pressed','true');await expect(page.getByTestId('cl-mode-confirm')).toContainText('clears its confirmed quantities');
 expect(await server(page)).toEqual(before);await page.getByRole('button',{name:'Cancel',exact:true}).click();await expect(page.getByTestId('cl-mode-confirm')).toHaveCount(0);
 await mode(page,'base');await expect(chart(page)).toHaveCount(0);await expect(page.getByTestId('cl-base')).toBeVisible();
 const b=await server(page);expect(b.runId).not.toBe(before.runId);expect(b.mode).toBe('base');expect(b.state.context).toEqual({dataset:'production'});
 await commit(page,120,20);const base=await server(page);expect(base.state).toEqual(before.state);expect(base.payload.extras.chart).toBeUndefined();await expect(ctx(page,0)).toHaveText('120');
 await page.reload();await expect(page.getByTestId('cl-mode-base')).toHaveAttribute('aria-pressed','true');await expect(node(page,20)).toHaveClass(/ek-graph-current/);
 expect(await server(page)).toEqual(base);await axe(page,'base');await shot(page,'base');
 await mode(page,'plugin');await expect(page.getByTestId('cl-chart-empty')).toBeVisible();
});
test('A02 UI: zero versus absent, no donut for zero total, locale and reload',async({page})=>{
 await open(page);await commit(page,0,20);await expect(ctx(page,0)).toHaveText('0');await expect(ctx(page,1)).toHaveText('Not confirmed');
 await expect(page.getByTestId('cl-zero')).toBeVisible();await expect(page.getByTestId('cl-pie')).toHaveCount(0);await expect(page.getByTestId('cl-series').locator('tbody tr')).toHaveCount(1);
 await expect(page.getByTestId('cl-series').locator('tbody tr').first()).toContainText('—');
 await q(page).fill('1000');const before=await server(page);await page.getByRole('button',{name:'ES',exact:true}).click();await expect(page.getByLabel('Unidades producidas')).toHaveValue('1000');
 const es=await server(page,'es');expect(es.revision).toBe(before.revision);expect(es.state).toEqual(before.state);await expect(ctx(page,1)).toHaveText('Sin confirmar');
 await commit(page,1000,30);await expect(page.getByTestId('cl-pie').locator('svg')).toHaveCount(1);await expect(page.getByTestId('cl-stat-total')).toHaveText('1000');
 const saved=await server(page,'es');await page.reload();await expect(page.getByLabel('Unidades producidas')).toBeVisible();expect(await server(page,'es')).toEqual(saved);await expect(node(page,30)).toHaveClass(/ek-graph-current/);
 await page.getByRole('button',{name:'Reiniciar',exact:true}).click();await expect(page.getByTestId('cl-mode-confirm')).toBeVisible();await page.getByTestId('cl-confirm-reset').click();await expect(node(page,10)).toHaveClass(/ek-graph-current/);await expect(page.getByTestId('cl-chart-empty')).toBeVisible();
});
test('A02 UI: lost committed response, reload and read-only recovery, no replay',async({page})=>{
 await open(page);let writes=0;
 await page.route('**/chart-lab/api/run/choose',async route=>{writes++;const r=await route.fetch();expect(r.status()).toBe(200);await route.abort();});
 await q(page).fill('120');await choose(page).click();await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await expect(chart(page)).toHaveCount(0);await expect(current(page)).toHaveCount(0);expect(await page.evaluate(k=>sessionStorage.getItem(k),journal)).not.toBeNull();
 await page.reload();await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await page.getByRole('button',{name:'Read current execution'}).click();await expect(node(page,20)).toHaveClass(/ek-graph-current/);await expect(page.getByTestId('cl-stat-total')).toHaveText('120');
 await expect(page.getByText('The expected state was observed. No action was replayed.')).toBeVisible();expect(writes).toBe(1);expect(await page.evaluate(k=>sessionStorage.getItem(k),journal)).toBeNull();
});
test('A02 UI: interrupted before commit preserves candidate only, explicit retry',async({page})=>{
 await open(page);let writes=0;
 const stop=async(route:any)=>{writes++;await route.abort();};
 await page.route('**/chart-lab/api/run/choose',stop);
 await q(page).fill('0');await choose(page).click();await expect(page.getByRole('alert')).toBeVisible();await page.unroute('**/chart-lab/api/run/choose',stop);
 await page.getByRole('button',{name:'Read current execution'}).click();
 await expect(q(page)).toHaveValue('0');await expect(ctx(page,0)).toHaveText('Not confirmed');await expect(page.getByTestId('cl-chart-empty')).toBeVisible();expect(writes).toBe(1);
 await commit(page,0,20);await expect(ctx(page,0)).toHaveText('0');
});
test('A02 UI: concurrent different quantity at the same target requires explicit adoption',async({page,context})=>{
 await open(page);const second=await context.newPage();await open(second);
 await q(page).fill('120');await commit(second,280,20);await choose(page).click();await expect(page.getByRole('alert')).toBeVisible();
 await page.getByRole('button',{name:'Read current execution'}).click();await expect(page.getByRole('alert')).toContainText('differs');await expect(current(page)).toHaveCount(0);
 await page.getByRole('button',{name:'Adopt observed execution'}).click();await expect(ctx(page,0)).toHaveText('280');await expect(page.getByTestId('cl-stat-total')).toHaveText('280');await expect(q(page)).toHaveValue('');
 await second.close();
});
test('A02 UI: lost reset response reconciles requested mode and new identity',async({page})=>{
 await open(page);await commit(page,10,20);const before=await server(page);let resets=0;
 await page.route('**/chart-lab/api/run/reset',async route=>{resets++;expect((await route.fetch()).ok()).toBe(true);await route.abort();});
 await page.getByTestId('cl-mode-base').click();await page.getByTestId('cl-confirm-reset').click();await expect(page.getByRole('alert')).toBeVisible();await expect(current(page)).toHaveCount(0);
 await page.getByRole('button',{name:'Read current execution'}).click();await expect(page.getByTestId('cl-mode-base')).toHaveAttribute('aria-pressed','true');expect(resets).toBe(1);
 const r=await server(page);expect(r.runId).not.toBe(before.runId);expect(r.mode).toBe('base');await expect(chart(page)).toHaveCount(0);
});
test('A02 UI: altered chart payload fails closed; recover without second write',async({page})=>{
 await open(page);let writes=0;
 await page.route('**/chart-lab/api/run/choose',async route=>{
  writes++;const response=await route.fetch();const body=await response.json();body.run.payload.extras.chart.series[0].quantity=999;await route.fulfill({response,json:body});
 });
 await q(page).fill('12');await choose(page).click();await expect(page.getByRole('alert')).toBeVisible();await expect(chart(page)).toHaveCount(0);
 await page.getByRole('button',{name:'Read current execution'}).click();await expect(page.getByTestId('cl-stat-total')).toHaveText('12');expect(writes).toBe(1);
});
test('A02 UI: mobile ES, actual SVG, keyboard and graph bounds',async({page})=>{
 await page.setViewportSize({width:390,height:844});await open(page);await page.getByRole('button',{name:'ES',exact:true}).click();await expect(page.getByLabel('Unidades producidas')).toBeVisible();
 await q(page).fill('120');await q(page).press('Enter');await expect(node(page,20)).toHaveClass(/ek-graph-current/);await expect(page.getByTestId('cl-bar').locator('svg')).toHaveCount(1);
 await expect(page.locator('.cl-graph-preview')).toHaveAttribute('data-layout','portrait');
 for(const width of [320,390,540,768,900,901,1280,1440]){
  await page.setViewportSize({width,height:844});await expect.poll(()=>page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);await graphLabelsFit(page);
 }
 await page.setViewportSize({width:390,height:844});await axe(page,'mobile-es');await shot(page,'mobile-es');
});
test('A02 UI: direct route, isolated source and MIT notice, catalog entry after C',async({page,request})=>{
 const license=await request.get(path+'licenses/chartist-MIT.txt');expect(license.ok()).toBe(true);expect(await license.text()).toContain('Permission is hereby granted');
 for(const bad of ['backend/src/ChartPlugin.php','assets/missing.js','licenses/other.txt'])expect((await request.get(path+bad)).status()).toBe(404);
 await page.goto('/');expect(await page.locator('a[href="/chart-lab/"]').count()).toBe(1);
 await open(page);await expect(page.getByRole('heading',{name:'Chart Lab'})).toBeVisible();
});
