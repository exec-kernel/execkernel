import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync,readFileSync} from 'node:fs';
import {join,resolve} from 'node:path';
const evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
function shot(name:string){if(evidence){mkdirSync(evidence,{recursive:true});return join(evidence,name);}return undefined;}
const prefix='/graph-basics/api/';
const rows=(page:Page)=>page.getByTestId('gb-activity-list').locator('li');
const choose=(page:Page,id:number)=>page.locator('button[data-edge-id="'+id+'"]').click();
const read=async(page:Page)=>(await (await page.request.get(prefix+'run')).json()).run;
async function history(page:Page,expected:string[]){
 await expect.poll(()=>rows(page).evaluateAll(es=>es.map(e=>e.getAttribute('data-kind')+':'+e.getAttribute('data-element-id')))).toEqual(expected);
}
async function axe(page:Page,name:string){
 const result=await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence)writeFileSync(join(evidence,name+'-axe.json'),JSON.stringify(result.violations,null,2));
 expect(result.violations).toEqual([]);
}
test('B01 didactic history alternates real visits and edges, latest first, all paths and reset',async({page})=>{
 await page.setViewportSize({width:1440,height:900});
 await page.goto('/graph-basics/');
 await expect(page.getByRole('heading',{name:'What you can try'})).toBeVisible();
 await expect(page.getByRole('heading',{name:'What the elements mean'})).toBeVisible();
 await expect(page.locator('.gb-concept-list dt')).toHaveCount(5);
 await history(page,['root:10']);
 await expect(rows(page).first()).toContainText('#101, #102');
 await page.screenshot({path:shot('b01-d-root.png'),fullPage:true});
 for(const [edges,nodes] of [[[102],[10,91]],[[101,201],[10,20,90]],[[101,202],[10,20,91]]]){
  let h=['root:10'];
  for(const [i,id] of edges.entries()){
   const dest=nodes[i+1]!;
   await choose(page,id);
   h=[(dest===20?'node:':'terminal:')+dest,'edge:'+id,...h];
   await history(page,h);
   if(dest===20){
    await expect(rows(page).first()).toContainText('The engine reports #201, #202 as available');
    await page.screenshot({path:shot('b01-d-node20.png'),fullPage:true});
   }
  }
  await expect(page.getByTestId('gb-terminal-explanation')).toContainText('#'+nodes.at(-1));
  await expect(rows(page).first()).toContainText('no further transitions');
  const before=await read(page);await page.reload();await history(page,h);
  expect(await read(page)).toEqual(before);
  await page.screenshot({path:shot('b01-d-terminal-'+edges.join('-')+'.png'),fullPage:true});
  await page.getByRole('button',{name:'Reset',exact:true}).click();await history(page,['root:10']);
 }
});
test('B01 activity is bilingual without duplicate events and hides unverified history',async({page})=>{
 await page.goto('/graph-basics/');await history(page,['root:10']);
 await choose(page,101);await history(page,['node:20','edge:101','root:10']);
 const before=await read(page);
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(rows(page).first()).toContainText('Nodo #20 visitado');
 await expect(rows(page).nth(1)).toContainText('Arista #101 recorrida');
 await expect(rows(page).last()).toContainText('Nodo raíz #10 visitado');
 expect(await read(page)).toEqual(before);
 await page.route('**/graph-basics/api/run/choose',async route=>{await route.fetch();await route.abort();});
 await choose(page,201);
 await expect(page.getByTestId('gb-activity-unavailable')).toBeVisible();
 await expect(rows(page)).toHaveCount(0);
 await page.reload();await expect(page.getByTestId('gb-activity-unavailable')).toBeVisible();
 await page.getByRole('button',{name:'Consultar ejecución actual'}).click();
 await history(page,['terminal:90','edge:201','node:20','edge:101','root:10']);
 await expect(rows(page).first()).toContainText('Terminal #90 alcanzado');
 await expect(page.getByTestId('gb-terminal-explanation')).toContainText('sin output');
 await page.screenshot({path:shot('b01-d-es-terminal.png'),fullPage:true});
});
test('B01 fixed source endpoint returns exact fixture and canonical export only',async({request})=>{
 const d=await (await request.get(prefix+'definition')).json();
 const response=await request.get(prefix+'source');
 expect(response.ok()).toBe(true);expect(response.headers()['cache-control']).toBe('no-store');
 const s=await response.json();
 expect(Object.keys(s).sort()).toEqual(['checksum','dsl','graphCode','graphRevision','json']);
 expect(s.checksum).toBe(d.checksum);expect(s.graphCode).toBe(d.graphCode);
 expect(s.json).toBe(readFileSync(resolve('../../graph-basics/graphs/graph-basics.v1.json'),'utf8'));
 expect(s.dsl).toContain('node 10 root');expect(s.dsl).toContain('edge 202: 20 -> 91');
 expect(s.dsl).toContain('terminal 90');expect(s.dsl).toContain('terminal 91');
 for(const q of ['?path=/etc/passwd','?graph=playground-lab','?lang=es','?file=anything']){
  expect((await request.get(prefix+'source'+q)).status()).toBe(400);
 }
 expect((await request.post(prefix+'source',{data:{path:'x'}})).status()).toBe(405);
});
test('B01 JSON and FlowDSL viewers show and copy exact real source, focus and no mutation',async({page,context,baseURL})=>{
 await context.grantPermissions(['clipboard-read','clipboard-write'],{origin:new URL(baseURL!).origin});
 await page.setViewportSize({width:1440,height:900});await page.goto('/graph-basics/');await history(page,['root:10']);
 const before=await read(page);
 const source=await (await page.request.get(prefix+'source')).json();
 for(const [label,key] of [['Graph JSON','json'],['FlowDSL','dsl']]){
  const trigger=page.getByRole('button',{name:label,exact:true});
  await trigger.click();
  const dialog=page.getByRole('dialog');await expect(dialog).toBeVisible();
  const code=dialog.getByTestId('source-code');
  await expect(code).toBeVisible();
  expect(await code.textContent()).toBe(source[key]);
  await expect(code.locator('.ek-code-string').first()).toBeVisible();
  await dialog.getByRole('button',{name:'Copy code'}).click();
  await expect(dialog.getByRole('status')).toHaveText('Code copied.');
  expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(source[key]);
  await page.screenshot({path:shot('b01-d-'+key+'-viewer.png'),fullPage:true});
  await axe(page,'b01-d-'+key+'-viewer');
  await page.keyboard.press('Escape');await expect(dialog).not.toBeVisible();await expect(trigger).toBeFocused();
 }
 expect(await read(page)).toEqual(before);
 await history(page,['root:10']);
});
test('B01 source viewer rejects wrong checksum, retries, and copy fallback is honest on HTTP',async({page,context,baseURL})=>{
 await context.grantPermissions(['clipboard-read','clipboard-write'],{origin:new URL(baseURL!).origin});
 await page.setViewportSize({width:320,height:844});
 await page.goto('/graph-basics/');await history(page,['root:10']);
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(rows(page).first()).toContainText('Nodo raíz');
 const source=await (await page.request.get(prefix+'source')).json();
 await page.route('**/graph-basics/api/source',route=>route.fulfill({json:{...source,checksum:'b'.repeat(64)}}));
 await page.getByRole('button',{name:'Graph JSON',exact:true}).click();
 const dialog=page.getByRole('dialog');await expect(dialog.getByRole('alert')).toContainText('No se ha podido verificar');
 await expect(dialog.getByRole('button',{name:'Copiar código'})).toBeDisabled();
 await page.unroute('**/graph-basics/api/source');
 await dialog.getByRole('button',{name:'Reintentar',exact:true}).click();
 await expect(dialog.getByTestId('source-code')).toBeVisible();
 // Exercise the real execCommand fallback without the Clipboard API.
 await page.evaluate(()=>{Object.defineProperty(navigator,'clipboard',{configurable:true,value:undefined});});
 await dialog.getByRole('button',{name:'Copiar código'}).click();
 await expect(dialog.getByRole('status')).toHaveText('Código copiado.');
 await page.evaluate(()=>{delete (navigator as any).clipboard;});
 expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe(source.json);
 // Explicit failure when both mechanisms are unavailable; source remains selectable.
 await page.evaluate(()=>{Object.defineProperty(navigator,'clipboard',{configurable:true,value:undefined});document.execCommand=()=>false;});
 await dialog.getByRole('button',{name:'Copiar código'}).click();
 await expect(dialog.getByRole('status')).toContainText('No se ha podido copiar');
 expect(await dialog.getByTestId('source-code').textContent()).toBe(source.json);
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
 const box=await dialog.boundingBox();expect(box!.width).toBeLessThanOrEqual(320);
 await page.screenshot({path:shot('b01-d-es-mobile-code.png'),fullPage:true});
 await page.keyboard.press('Escape');
 await expect(dialog).not.toBeVisible();
});
