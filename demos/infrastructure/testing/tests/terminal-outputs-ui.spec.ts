import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync} from 'node:fs';
import {join} from 'node:path';
const evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
function shot(name:string){if(evidence){mkdirSync(evidence,{recursive:true});return join(evidence,name);}return undefined;}
const path='/terminal-outputs/',prefix=path+'api/',destination=path+'destination/';
const choose=(p:Page,id:number)=>p.locator('button[data-edge-id="'+id+'"]');
const result=(p:Page)=>p.getByTestId('to-result');
const node=(p:Page,id:number)=>p.locator('.react-flow__node[data-id="'+id+'"]');
const edge=(p:Page,id:number)=>p.locator('.react-flow__edge[data-id="'+id+'"]');
const server=async(p:Page,lang='en')=>(await (await p.request.get(prefix+'run?lang='+lang)).json()).run;
function invariant(r:any){return {...r,lang:undefined,payload:{nodeId:r.payload.nodeId,type:r.payload.type,edges:r.payload.edges.map(({labels,...e}:any)=>e)}};}
async function verify(p:Page,id:number,lang:'en'|'es'){
 await expect(p.getByTestId('to-current')).toHaveAttribute('lang',lang);
 await expect(node(p,id)).toHaveClass(/ek-graph-current/);
 await expect(p.locator('.react-flow__node.ek-graph-current')).toHaveCount(1);
 const r=await server(p,lang);expect(r.state.nodeId).toBe(id);
 expect(r.state.history.nodes).toEqual(id===10?[10]:[10,id]);expect(r.state.history.edges).toEqual(id===10?[]:[id+11]);
 await expect(p.getByTestId('to-metadata').locator('h3')).toHaveText(r.payload.title);
 for(const n of [90,91,92,93])await expect(node(p,n).locator('.ek-localized-node-title')).toHaveText(['redirect','url','content','mixed'][n-90]!);
 for(const e of [101,102,103,104]){
  const label=edge(p,e).locator('.react-flow__edge-textwrapper');
  await expect(label).toHaveAttribute('visibility','visible');await expect(label.locator('text')).toHaveText('#'+e);
  await expect(edge(p,e)).toHaveClass(new RegExp('ek-didactic-edge-'+(id===10?'available':id+11===e?'visited':'unknown')));
 }
 if(id===10){await expect(result(p)).toHaveCount(0);await expect(p.locator('button[data-edge-id]')).toHaveCount(4);expect(r.payload.outputs).toEqual([]);}
 else{
  await expect(result(p)).toHaveAttribute('data-output-type',r.payload.outputs[0].type);await expect(p.locator('button[data-edge-id]')).toHaveCount(0);
  expect(JSON.parse((await p.getByTestId('to-output-payload').textContent())!)).toEqual(r.payload.outputs[0]);
  if(r.payload.outputs[0].content===null)await expect(p.getByTestId('to-content')).toHaveCount(0);
  else await expect(p.getByTestId('to-content')).toHaveText(r.payload.outputs[0].content);
 }
 return r;
}
async function geometry(p:Page){return {
 nodes:await p.locator('.react-flow__node').evaluateAll(es=>es.map(e=>({id:e.getAttribute('data-id'),transform:(e as HTMLElement).style.transform})).sort((a,b)=>a.id!.localeCompare(b.id!))),
 paths:await p.locator('.react-flow__edge').evaluateAll(es=>es.map(e=>({id:e.getAttribute('data-id'),path:e.querySelector('path.react-flow__edge-path')?.getAttribute('d')})).sort((a,b)=>a.id!.localeCompare(b.id!))),
 viewport:await p.locator('.react-flow__viewport').evaluate(e=>(e as HTMLElement).style.transform)
};}
async function axe(p:Page,name:string){
 const report=await new AxeBuilder({page:p}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence)writeFileSync(join(evidence,name+'-axe.json'),JSON.stringify(report.violations,null,2));
 expect(report.violations).toEqual([]);
}
test('B03 four actual terminal results and exact payloads; no automatic output consumption',async({page,context})=>{
 const errors:string[]=[];page.on('pageerror',e=>errors.push(e.message));
 await page.setViewportSize({width:1440,height:900});await page.goto(path);
 let r=await verify(page,10,'en');const g=await geometry(page);
 expect(g.paths.every(e=>e.path?.startsWith('M')&&!/[CQ]/.test(e.path))).toBe(true);
 const destinationRequests:string[]=[];context.on('request',req=>{if(new URL(req.url()).pathname===destination)destinationRequests.push(req.url());});
 await page.screenshot({path:shot('b03-b-root.png'),fullPage:true});
 for(const [i,type] of ['redirect','url','content','mixed'].entries()){
  const root=r,id=90+i;
  await choose(page,101+i).click();r=await verify(page,id,'en');
  expect(r.runId).toBe(root.runId);expect(r.revision).not.toBe(root.revision);expect(await geometry(page)).toEqual(g);
  await expect(result(page)).toHaveAttribute('data-output-type',type);await expect(page).toHaveURL(new RegExp(path+'$'));
  expect(context.pages()).toHaveLength(1);
  if(type==='redirect'){await expect(result(page).getByRole('button',{name:'Try the redirect'})).toBeVisible();await expect(result(page).getByRole('link')).toHaveCount(0);}
  if(type==='url'){await expect(result(page).getByRole('link',{name:/Open resource/})).toHaveAttribute('href',destination);await expect(page.getByTestId('to-fallback')).toContainText('No output label');}
  if(type==='content'){await expect(result(page).getByRole('link')).toHaveCount(0);await expect(result(page).getByRole('button')).toHaveCount(0);}
  if(type==='mixed'){await expect(result(page).getByRole('link',{name:/Read more/})).toHaveAttribute('target','_blank');await expect(page.getByTestId('to-content')).toBeVisible();}
  await page.screenshot({path:shot('b03-b-'+type+'-en.png'),fullPage:true});
  await axe(page,'b03-b-'+type+'-en');
  const before=r;await page.getByRole('button',{name:'ES',exact:true}).click();
  r=await verify(page,id,'es');expect(invariant(r)).toEqual(invariant(before));expect(await geometry(page)).toEqual(g);
  if(type==='url')expect(r.payload.outputs).toEqual(before.payload.outputs);
  await expect(page.getByTestId('to-locale-change')).toContainText('EN → ES');
  await page.reload();r=await verify(page,id,'es');expect(invariant(r)).toEqual(invariant(before));
  await expect(page).toHaveURL(new RegExp(path+'$'));expect(context.pages()).toHaveLength(1);
  await page.getByRole('button',{name:'Reiniciar',exact:true}).click();r=await verify(page,10,'es');expect(r.runId).not.toBe(before.runId);
  await page.getByRole('button',{name:'EN',exact:true}).click();r=await verify(page,10,'en');
  expect(await geometry(page)).toEqual(g);
 }
 expect(destinationRequests).toEqual([]);expect(errors).toEqual([]);
});
test('B03 redirect only on explicit click, destination is read-only and return preserves terminal',async({page,context})=>{
 await page.goto(path);await verify(page,10,'en');await choose(page,101).click();const before=await verify(page,90,'en');
 const writes:string[]=[];context.on('request',req=>{if(req.url().includes(prefix)&&req.method()==='POST')writes.push(req.url());});
 await result(page).getByRole('button',{name:'Try the redirect'}).click();await expect(page).toHaveURL(new RegExp(destination+'$'));
 await expect(page.getByTestId('to-destination')).toBeVisible();await expect(page.getByRole('heading',{name:'Local output destination'})).toBeVisible();
 expect(context.pages()).toHaveLength(1);expect(await server(page)).toEqual(before);expect(writes).toEqual([]);
 await page.screenshot({path:shot('b03-b-destination.png'),fullPage:true});await axe(page,'b03-b-destination');
 await page.getByRole('link',{name:/Return to Terminal outputs/}).click();expect(await verify(page,90,'en')).toEqual(before);
 await expect(page).toHaveURL(new RegExp(path+'$'));
 expect(writes.filter(u=>!u.endsWith('/run/start'))).toEqual([]);
});
test('B03 URL and mixed open new tab only by user action; no opener, no mutation',async({page,context})=>{
 await page.goto(path);await verify(page,10,'en');
 for(const [id,type] of [[91,'url'],[93,'mixed']] as const){
  await choose(page,id+11).click();const before=await verify(page,id,'en');
  const link=result(page).getByRole('link');await expect(link).toHaveAttribute('rel','noopener noreferrer');
  const [popup]=await Promise.all([context.waitForEvent('page'),link.click()]);
  await expect(popup).toHaveURL(new RegExp(destination+'$'));await expect(popup.getByTestId('to-destination')).toBeVisible();
  expect(await popup.evaluate(()=>window.opener===null)).toBe(true);
  expect(await server(page)).toEqual(before);await expect(page).toHaveURL(new RegExp(path+'$'));
  if(type==='url'){await popup.getByRole('link',{name:/Return to Terminal outputs/}).click();expect(await verify(popup,id,'en')).toEqual(before);}
  await popup.close();await page.bringToFront();
  expect(await verify(page,id,'en')).toEqual(before);
  await page.getByRole('button',{name:'Reset',exact:true}).click();await verify(page,10,'en');
 }
});
test('B03 destination rejects arbitrary paths; direct visit does not create workspace or issue API request',async({page,request})=>{
 const requests:string[]=[];page.on('request',req=>{if(req.url().includes(prefix))requests.push(req.url());});
 await page.goto(destination);await expect(page.getByTestId('to-destination')).toBeVisible();
 expect(requests).toEqual([]);expect((await page.context().cookies()).filter(c=>c.name==='ek_terminal_outputs_v')).toEqual([]);
 expect((await request.get(path+'other/')).status()).toBe(404);
 expect((await request.get(path+'assets/missing.js')).status()).toBe(404);
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(page.getByRole('heading',{name:'Destino local del output'})).toBeVisible();
 expect(requests).toEqual([]);
 await page.getByRole('link',{name:/Volver a Salidas terminales/}).click();await verify(page,10,'es');
});
test('B03 invalid output response hides consumption, then explicit reconciliation recovers verified result',async({page,context})=>{
 await page.goto(path);await verify(page,10,'en');
 let writes=0;await page.route('**/terminal-outputs/api/run/choose',async route=>{
  writes++;const response=await route.fetch();const json=await response.json();json.run.payload.outputs[0].url='https://example.invalid/';
  await route.fulfill({json});
 });
 await choose(page,101).click();await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await expect(result(page)).toHaveCount(0);await expect(page.getByRole('button',{name:'Reset',exact:true})).toBeDisabled();
 await expect(page.locator('.react-flow__node.ek-graph-current')).toHaveCount(0);
 await page.reload();await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await page.getByRole('button',{name:'Read current execution'}).click();await verify(page,90,'en');
 expect(writes).toBe(1);await expect(page).toHaveURL(new RegExp(path+'$'));expect(context.pages()).toHaveLength(1);
});
test('B03 locale conflicts require adoption, and changed terminal output is never executed on read',async({page,context})=>{
 await page.goto(path);await verify(page,10,'en');
 const other=await context.newPage();await other.goto(path);await verify(other,10,'en');
 await choose(other,104).click();await verify(other,93,'en');
 // The locale request or visibility recheck must detect the new revision, not claim translation only.
 await page.bringToFront();await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(page.getByRole('alert')).toContainText('La ejecución ha cambiado');
 await expect(result(page)).toHaveCount(0);await expect(page.getByTestId('to-locale-change')).toHaveCount(0);
 await page.getByRole('button',{name:'Adoptar ejecución observada'}).click();await verify(page,93,'es');
 await expect(page.getByTestId('to-locale-change')).toHaveCount(0);await expect(page).toHaveURL(new RegExp(path+'$'));expect(context.pages()).toHaveLength(2);
 await other.close();
});
test('B03 responsive star, zoom, keyboard and payload bounds',async({page})=>{
 await page.setViewportSize({width:1440,height:900});await page.goto(path);await verify(page,10,'en');
 const initial=(await geometry(page)).viewport;await page.getByRole('button',{name:'Zoom in'}).click();await expect.poll(async()=>(await geometry(page)).viewport).not.toBe(initial);
 for(const width of [320,390,540,768,900,901,1024,1440]){
  await page.setViewportSize({width,height:844});
  await expect(page.locator('.to-graph-preview')).toHaveAttribute('data-layout',width<=540?'portrait':'landscape');
  await expect(page.locator('.react-flow__node')).toHaveCount(5);
  await page.getByRole('button',{name:'Fit',exact:true}).click();
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),String(width)).toBe(true);
  const canvas=await page.getByTestId('graph-canvas').boundingBox();
  const bounds=await page.locator('.react-flow__node,.react-flow__edge path.react-flow__edge-path,.react-flow__edge text').evaluateAll(es=>es.map(e=>e.getBoundingClientRect().toJSON()));
  expect(bounds).toHaveLength(13);
  for(const b of bounds){expect(b.left).toBeGreaterThanOrEqual(canvas!.x-1);expect(b.right).toBeLessThanOrEqual(canvas!.x+canvas!.width+1);expect(b.top).toBeGreaterThanOrEqual(canvas!.y-1);expect(b.bottom).toBeLessThanOrEqual(canvas!.y+canvas!.height+1);}
 }
 await page.setViewportSize({width:390,height:844});await page.getByRole('button',{name:'ES',exact:true}).click();await verify(page,10,'es');
 await page.getByRole('link',{name:/Ir al grafo/}).click();await expect(page.locator('#demo-graph-title')).toBeFocused();
 await page.getByRole('button',{name:'Ajustar',exact:true}).click();await page.getByRole('link',{name:/Volver a la ejecución/}).click();await expect(page.locator('#demo-interaction-title')).toBeFocused();
 await choose(page,104).focus();await page.keyboard.press('Enter');await verify(page,93,'es');
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 await page.screenshot({path:shot('b03-b-mobile-mixed-es.png'),fullPage:true});await axe(page,'b03-b-mobile-mixed-es');
 await expect(page.getByRole('button',{name:'Graph JSON',exact:true})).toHaveCount(1);
 await expect(page.getByRole('button',{name:'FlowDSL',exact:true})).toHaveCount(1);
});
