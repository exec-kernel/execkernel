import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync} from 'node:fs';
import {join} from 'node:path';
const evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
function shot(name:string){if(evidence){mkdirSync(evidence,{recursive:true});return join(evidence,name);}return undefined;}
const rows=(p:Page)=>p.getByTestId('gb-activity-list').locator('li');
const choose=(p:Page,id:number)=>p.locator('button[data-edge-id="'+id+'"]');
async function axe(page:Page,name:string){
 const result=await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence)writeFileSync(join(evidence,name+'-axe.json'),JSON.stringify(result.violations,null,2));
 expect(result.violations).toEqual([]);
}
async function aboveFold(page:Page){
 await page.evaluate(()=>window.scrollTo(0,0));
 // React Flow measures SVG text asynchronously on locale/viewport change.
 for(const id of [101,102,201,202]){
  const label=page.locator('.react-flow__edge[data-id="'+id+'"] .react-flow__edge-textwrapper');
  await expect(label).toHaveAttribute('visibility','visible');
  await expect(label.locator('text')).toHaveText('#'+id);
 }
 const result=await page.evaluate(()=>{
  const canvas=document.querySelector('[data-testid="graph-canvas"]')!,first=document.querySelector('[data-testid="gb-activity-list"] li:first-child')!,state=document.querySelector('[data-testid="gb-current"]')!;
  const bounds=(el:Element)=>{const r=el.getBoundingClientRect();return {top:r.top,bottom:r.bottom};};
  return {height:innerHeight,scrollY,graph:bounds(canvas),latest:bounds(first),state:bounds(state)};
 });
 expect(result.scrollY).toBe(0);
 expect(result.graph.top).toBeGreaterThanOrEqual(0);
 expect(result.graph.bottom).toBeLessThanOrEqual(result.height);
 expect(result.latest.bottom).toBeGreaterThan(result.latest.top);
 expect(result.state.top).toBeGreaterThanOrEqual(0);
 return result;
}
test('E: three approved catalogue sections, provisional slots and accessible B01 in both locales',async({page,request})=>{
 await page.setViewportSize({width:1440,height:900});
 await page.goto('/');
 await expect(page.locator('[data-catalog]')).toHaveCount(3);
 for(const category of ['basic','advanced','app'])await expect(page.locator('[data-catalog="'+category+'"] .demo-card')).toHaveCount(4);
 await expect(page.locator('a[data-demo]')).toHaveCount(12);
 await expect(page.locator('[data-planned]')).toHaveCount(0);
 await expect(page.locator('[data-planned] a,[data-planned] button')).toHaveCount(0);
 for(const path of ['/support/','/returns/','/booking/','/configurator/','/graph-basics/','/labels-metadata/','/terminal-outputs/','/context-conditions/','/custom-rules/'])expect((await request.get(path)).ok()).toBe(true);
 await page.screenshot({path:shot('b01-e-index-en.png'),fullPage:true});await axe(page,'b01-e-index-en');
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(page.locator('[data-demo="B01"]')).toContainText('Conceptos básicos del grafo');
 await expect(page.locator('[data-slot=APP04]')).toHaveAttribute('href','/configurator/');
 await page.locator('[data-demo="B01"]').click();
 await expect(page).toHaveURL(/\/graph-basics\/$/);
 await expect(page.getByRole('heading',{level:1})).toHaveText('Conceptos básicos del grafo');
 await expect(rows(page).first()).toContainText('Nodo raíz #10');
 await page.getByRole('link',{name:'Volver al Showcase'}).click();
 await expect(page.getByRole('heading',{level:1})).toHaveText('Explora ExecKernel');
 await page.setViewportSize({width:390,height:844});
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 await page.screenshot({path:shot('b01-e-index-es-mobile.png'),fullPage:true});await axe(page,'b01-e-index-es-mobile');
});
test('E: the latest activity and graph are visible together at 900px and 768px',async({page})=>{
 await page.setViewportSize({width:1440,height:900});await page.goto('/graph-basics/');
 await expect(rows(page).first()).toContainText('Root node #10');
 await expect(page.getByTestId('graph-canvas')).toBeVisible();
 const evidenceRows=[];
 evidenceRows.push(await aboveFold(page));
 await page.screenshot({path:shot('b01-e-root-1440.png')});
 await choose(page,101).click();await expect(rows(page).first()).toContainText('Node #20 visited');
 evidenceRows.push(await aboveFold(page));
 await page.screenshot({path:shot('b01-e-node20-1440.png')});
 await choose(page,201).click();await expect(rows(page).first()).toContainText('Terminal #90 reached');
 evidenceRows.push(await aboveFold(page));
 await expect(rows(page)).toHaveCount(5);
 await page.screenshot({path:shot('b01-e-terminal-1440.png')});await axe(page,'b01-e-terminal-1440');
 const list=page.getByTestId('gb-activity-list');
 await list.focus();await page.keyboard.press('End');
 await expect.poll(()=>list.evaluate(e=>e.scrollTop)).toBeGreaterThan(0);
 await page.getByRole('button',{name:'Reset',exact:true}).click();await expect(rows(page)).toHaveCount(1);
 await expect.poll(()=>list.evaluate(e=>e.scrollTop)).toBe(0);
 await page.setViewportSize({width:1280,height:768});await page.evaluate(()=>window.scrollTo(0,0));
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(rows(page).first()).toContainText('Nodo raíz #10');
 await page.getByRole('button',{name:'Ajustar',exact:true}).click();
 evidenceRows.push(await aboveFold(page));
 await choose(page,101).click();await expect(rows(page).first()).toContainText('Nodo #20 visitado');
 evidenceRows.push(await aboveFold(page));
 await page.screenshot({path:shot('b01-e-node20-es-1280.png')});
 if(evidence)writeFileSync(join(evidence,'b01-e-layout-metrics.json'),JSON.stringify(evidenceRows,null,2));
 await page.locator('.gb-edge-details summary').click();
 await expect(page.getByTestId('gb-edge-101')).toBeVisible();
 await expect(page.getByTestId('gb-edge-101')).toContainText('Recorrida');
 await axe(page,'b01-e-edges-expanded');
});
test('E: mobile navigation, detailed statuses and blocker-selector regression',async({page})=>{
 await page.setViewportSize({width:390,height:844});
 // Reproduce the known cosmetic blocker class/id pattern, not an installed Opera extension.
 await page.addInitScript(()=>{
  document.addEventListener('DOMContentLoaded',()=>{
   const style=document.createElement('style');
   style.textContent='[class^="ad-"],[class*=" ad-"],[id^="ad-"]{display:none!important}';
   document.head.append(style);
  });
 });
 await page.goto('/');await expect(page.locator('[data-demo="B01"]')).toBeVisible();
 await page.locator('[data-demo="B01"]').click();await expect(rows(page).first()).toContainText('Root node #10');
 await expect(page.getByTestId('graph-canvas')).toBeVisible();
 expect(await page.locator('[class^="ad-"],[class*=" ad-"],[id^="ad-"]').count()).toBe(0);
 for(const width of [320,390,540,768,900,901,1024,1440]){
  await page.setViewportSize({width,height:844});
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 }
 await page.setViewportSize({width:390,height:844});await page.evaluate(()=>window.scrollTo(0,0));
 await choose(page,101).click();await expect(rows(page).first()).toContainText('Node #20 visited');
 await page.getByRole('link',{name:'Go to graph',exact:false}).click();
 await expect(page.locator('#demo-graph-title')).toBeFocused();
 await page.getByRole('button',{name:'Fit',exact:true}).click();
 await page.locator('.gb-edge-details summary').click();await expect(page.getByTestId('gb-edge-201')).toBeVisible();
 await page.getByRole('link',{name:'Back to execution',exact:false}).click();await expect(page.locator('#demo-interaction-title')).toBeFocused();
 await page.getByRole('link',{name:'Go to activity',exact:false}).click();await expect(page.locator('#demo-activity-title')).toBeFocused();
 await page.getByRole('button',{name:'Graph JSON',exact:true}).click();await expect(page.getByTestId('source-code')).toBeVisible();await page.keyboard.press('Escape');
 await choose(page,202).click();await expect(rows(page).first()).toContainText('Terminal #91 reached');
 await page.evaluate(()=>window.scrollTo(0,0));
 await page.screenshot({path:shot('b01-e-mobile-terminal.png'),fullPage:true});await axe(page,'b01-e-mobile-terminal');
});
