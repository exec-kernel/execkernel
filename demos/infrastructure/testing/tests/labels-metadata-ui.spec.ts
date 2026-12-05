import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync,readFileSync} from 'node:fs';
import {join,resolve} from 'node:path';
const evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
function shot(name:string){if(evidence){mkdirSync(evidence,{recursive:true});return join(evidence,name);}return undefined;}
const fixture=JSON.parse(readFileSync(resolve('../../labels-metadata/graphs/labels-metadata.v1.json'),'utf8'));
const prefix='/labels-metadata/api/';
const state=(p:Page)=>p.getByTestId('lm-current');
const edge=(p:Page,id:number)=>p.locator('.react-flow__edge[data-id="'+id+'"]');
const node=(p:Page,id:number)=>p.locator('.react-flow__node[data-id="'+id+'"]');
const choose=(p:Page,id:number)=>p.locator('button[data-edge-id="'+id+'"]');
const server=async(p:Page,lang='en')=>(await (await p.request.get(prefix+'run?lang='+lang)).json()).run;
function invariant(r:any){return {...r,lang:undefined,payload:{nodeId:r.payload.nodeId,type:r.payload.type,outputs:r.payload.outputs,edges:r.payload.edges.map(({labels,...e}:any)=>e)}};}
async function verified(p:Page,id:number,lang:'en'|'es',nodes:number[],edges:number[]){
 const m=fixture.metadata.find((m:any)=>m.node_id===id&&m.lang===lang);
 await expect(state(p).locator('h3').first()).toHaveText(m.title);
 await expect(p.getByTestId('lm-subtitle')).toHaveText(m.subtitle);
 await expect(p.getByTestId('lm-description')).toHaveText(m.description);
 await expect(p.getByTestId('lm-metadata')).toHaveAttribute('data-tone',m.extras.tone);
 await expect(p.getByTestId('lm-metadata').locator('svg')).toHaveAttribute('data-icon',m.extras.icon);
 await expect(node(p,id)).toHaveClass(/ek-graph-current/);
 await expect(p.locator('.react-flow__node.ek-graph-current')).toHaveCount(1);
 const actual=await server(p,lang);
 expect(actual.lang).toBe(lang);expect(actual.state.history.nodes).toEqual(nodes);expect(actual.state.history.edges).toEqual(edges);
 expect(actual.payload.title).toBe(m.title);expect(actual.payload.extras).toEqual(m.extras);
 const available=actual.payload.edges.map((e:any)=>e.id);
 expect(await p.locator('button[data-edge-id]').evaluateAll(es=>es.map(e=>Number(e.getAttribute('data-edge-id'))))).toEqual(available);
 for(const n of fixture.nodes){
  const title=fixture.metadata.find((m:any)=>m.node_id===n.id&&m.lang===lang).title;
  await expect(node(p,n.id).locator('.ek-localized-node-title')).toHaveText(title);
 }
 for(const e of fixture.edges){
  const l=fixture.labels.find((l:any)=>l.edge_id===e.id&&l.lang===lang);
  const text=edge(p,e.id).locator('.react-flow__edge-textwrapper');
  await expect(text).toHaveAttribute('visibility','visible');
  await expect(text.locator('text')).toHaveText('#'+e.id+' · '+l.text);
  await expect(edge(p,e.id)).toHaveClass(new RegExp('ek-didactic-edge-'+(available.includes(e.id)?'available':edges.includes(e.id)?'visited':'unknown')));
  if(available.includes(e.id)){
   await expect(choose(p,e.id)).toContainText(l.text);await expect(choose(p,e.id)).toContainText(l.description);
   await expect(choose(p,e.id).locator('svg')).toHaveAttribute('data-icon',l.extras.icon);
  }
 }
 return actual;
}
async function geometry(p:Page){return {
 nodes:await p.locator('.react-flow__node').evaluateAll(es=>es.map(e=>({id:e.getAttribute('data-id'),transform:(e as HTMLElement).style.transform,width:(e as HTMLElement).style.width,height:(e as HTMLElement).style.height})).sort((a,b)=>a.id!.localeCompare(b.id!))),
 edges:await p.locator('.react-flow__edge').evaluateAll(es=>es.map(e=>({id:e.getAttribute('data-id'),path:e.querySelector('path.react-flow__edge-path')?.getAttribute('d')})).sort((a,b)=>a.id!.localeCompare(b.id!))),
 viewport:await p.locator('.react-flow__viewport').evaluate(e=>(e as HTMLElement).style.transform)
};}
async function axe(p:Page,name:string){
 const result=await new AxeBuilder({page:p}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence)writeFileSync(join(evidence,name+'-axe.json'),JSON.stringify(result.violations,null,2));
 expect(result.violations).toEqual([]);
}
test('B02 both real paths, complete metadata and localized labels with invariant execution and geometry',async({page})=>{
 const errors:string[]=[];page.on('pageerror',e=>errors.push(e.message));
 await page.setViewportSize({width:1440,height:900});await page.goto('/labels-metadata/');
 let r=await verified(page,10,'en',[10],[]);
 const g=await geometry(page);expect(g.edges.every(e=>e.path?.startsWith('M')&&!/[CQ]/.test(e.path))).toBe(true);
 const writes:string[]=[];page.on('request',req=>{if(req.url().includes(prefix)&&req.method()==='POST')writes.push(req.url());});
 await page.screenshot({path:shot('b02-b-root-en.png'),fullPage:true});
 for(const [path,nodes] of [[[102],[10,90]],[[101,201],[10,20,90]]]){
  let h=[10],traversed:number[]=[];
  for(const id of path){
   const before=r;
   const beforeWrites=writes.length;
   await page.getByRole('button',{name:'ES',exact:true}).click();
   r=await verified(page,h.at(-1)!,'es',h,traversed);
   expect(invariant(r)).toEqual(invariant(before));
   await expect(page.getByTestId('lm-locale-change')).toContainText('EN → ES');
   expect(writes).toHaveLength(beforeWrites);expect(await geometry(page)).toEqual(g);
   await page.getByRole('button',{name:'EN',exact:true}).click();
   r=await verified(page,h.at(-1)!,'en',h,traversed);expect(invariant(r)).toEqual(invariant(before));
   expect(writes).toHaveLength(beforeWrites);expect(await geometry(page)).toEqual(g);
   await choose(page,id).click();traversed.push(id);h.push(id===101?20:90);
   r=await verified(page,h.at(-1)!,'en',h,traversed);
   expect(r.runId).toBe(before.runId);expect(r.revision).not.toBe(before.revision);
   expect(await geometry(page)).toEqual(g);await expect(page.getByTestId('lm-locale-change')).toHaveCount(0);
   if(id===101){await page.screenshot({path:shot('b02-b-node20-en.png'),fullPage:true});await expect(state(page).getByRole('heading',{name:'Introduction',exact:true})).toBeFocused();}
  }
  expect(h).toEqual(nodes);await expect(page.getByTestId('lm-terminal')).toBeVisible();
  const old=r,oldWrites=writes.length;
  await page.getByRole('button',{name:'ES',exact:true}).click();
  r=await verified(page,90,'es',h,traversed);expect(invariant(r)).toEqual(invariant(old));expect(writes).toHaveLength(oldWrites);
  await page.screenshot({path:shot('b02-b-terminal-'+path.join('-')+'-es.png'),fullPage:true});
  await page.reload();r=await verified(page,90,'es',h,traversed);expect(invariant(r)).toEqual(invariant(old));
  await page.getByRole('button',{name:'Reiniciar',exact:true}).click();r=await verified(page,10,'es',[10],[]);
  expect(r.runId).not.toBe(old.runId);expect(r.workspaceId).toBe(old.workspaceId);
  await page.getByRole('button',{name:'EN',exact:true}).click();r=await verified(page,10,'en',[10],[]);
  // The same fixed geometry survives a reload as well as a state/locale change.
  expect(await geometry(page)).toEqual(g);
 }
 expect(errors).toEqual([]);
});
test('B02 field provenance exposes exact SDK payload and follows language, with safe extras',async({page})=>{
 await page.goto('/labels-metadata/');await verified(page,10,'en',[10],[]);
 await page.getByTestId('lm-provenance').locator('summary').click();
 const before=await server(page);
 const fields=page.getByTestId('lm-node-fields');
 await expect(fields).toContainText('extras.icon');await expect(fields).toContainText('compass');
 await expect(page.getByTestId('lm-label-fields-101')).toContainText('Discover what this tour is about.');
 await page.getByRole('button',{name:'ES',exact:true}).click();await verified(page,10,'es',[10],[]);
 await expect(page.getByTestId('lm-provenance')).toHaveAttribute('open','');
 await expect(fields).toContainText('Elige cómo continuar');
 await expect(page.getByTestId('lm-label-fields-101')).toContainText('Descubre en qué consiste esta visita.');
 expect(invariant(await server(page,'es'))).toEqual(invariant(before));
 await page.screenshot({path:shot('b02-b-provenance-es.png'),fullPage:true});await axe(page,'b02-b-provenance-es');
 await choose(page,101).click();await verified(page,20,'es',[10,20],[101]);
 await expect(page.getByTestId('lm-label-fields-101')).toHaveCount(0);
 await expect(page.getByTestId('lm-label-fields-201')).toContainText('Finalizar visita');
});
test('B02 concurrent advance during locale read requires explicit adoption, never a translation-only claim',async({page,context})=>{
 await page.goto('/labels-metadata/');const before=await verified(page,10,'en',[10],[]);
 const other=await context.newPage();await other.goto('/labels-metadata/');await verified(other,10,'en',[10],[]);
 await choose(other,101).click();await verified(other,20,'en',[10,20],[101]);
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(page.getByRole('alert')).toContainText('La ejecución ha cambiado');
 await expect(page.getByTestId('lm-locale-change')).toHaveCount(0);
 await expect(page.getByRole('button',{name:'Reiniciar',exact:true})).toBeDisabled();
 await expect(page.locator('.react-flow__node.ek-graph-current')).toHaveCount(0);
 await page.getByRole('button',{name:'Adoptar ejecución observada'}).click();
 const observed=await verified(page,20,'es',[10,20],[101]);
 expect(observed.runId).toBe(before.runId);expect(observed.revision).not.toBe(before.revision);
 await expect(page.getByTestId('lm-locale-change')).toHaveCount(0);await other.close();
});
test('B02 rejects incorrect localized payload and recovers by explicit read',async({page})=>{
 await page.goto('/labels-metadata/');const before=await verified(page,10,'en',[10],[]);
 await page.route('**/labels-metadata/api/run?lang=es',async route=>{
  const response=await route.fetch();const json=await response.json();json.run.payload.title='Unverified';
  await route.fulfill({json});
 });
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(page.getByRole('alert')).toContainText('No se ha podido verificar');
 await expect(page.getByTestId('lm-current')).toHaveCount(0);await expect(page.getByTestId('lm-locale-change')).toHaveCount(0);
 await page.unroute('**/labels-metadata/api/run?lang=es');
 await page.getByRole('button',{name:'Consultar ejecución actual'}).click();
 expect(invariant(await verified(page,10,'es',[10],[]))).toEqual(invariant(before));
 await expect(page.getByTestId('lm-locale-change')).toContainText('EN → ES');
});
test('B02 uncertain navigation survives reload and language change without replay',async({page})=>{
 await page.goto('/labels-metadata/');await verified(page,10,'en',[10],[]);
 let writes=0;await page.route('**/labels-metadata/api/run/choose',async route=>{writes++;await route.fetch();await route.abort();});
 await choose(page,101).click();await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await page.reload();await expect(page.getByRole('alert')).toContainText('No se ha podido confirmar');
 await expect(page.getByRole('button',{name:'Reiniciar',exact:true})).toBeDisabled();
 await page.getByRole('button',{name:'Consultar ejecución actual'}).click();
 await verified(page,20,'es',[10,20],[101]);expect(writes).toBe(1);
 await expect(page.getByTestId('lm-locale-change')).toHaveCount(0);
 await page.unroute('**/labels-metadata/api/run/choose');
 await choose(page,201).click();await verified(page,90,'es',[10,20,90],[101,201]);
});
test('B02 responsive and keyboard, graph fit and accessible metadata/action cards',async({page})=>{
 await page.setViewportSize({width:1440,height:900});await page.goto('/labels-metadata/');await verified(page,10,'en',[10],[]);
 await axe(page,'b02-b-root-en');
 const initial=(await geometry(page)).viewport;
 await page.getByRole('button',{name:'Zoom in'}).click();await expect.poll(async()=>(await geometry(page)).viewport).not.toBe(initial);
 await page.getByRole('button',{name:'Fit',exact:true}).click();
 for(const width of [320,390,540,768,900,901,1024,1440]){
  await page.setViewportSize({width,height:844});
  await expect(page.locator('.lm-graph-preview')).toHaveAttribute('data-layout',width<=540?'portrait':'landscape');
  await expect(page.locator('.react-flow__node')).toHaveCount(3);
  await page.getByRole('button',{name:'Fit',exact:true}).click();
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),String(width)).toBe(true);
  const canvas=await page.getByTestId('graph-canvas').boundingBox();
  const bounds=await page.locator('.react-flow__node,.react-flow__edge path.react-flow__edge-path,.react-flow__edge text').evaluateAll(es=>es.map(e=>e.getBoundingClientRect().toJSON()));
  expect(bounds).toHaveLength(9);
  for(const b of bounds){expect(b.left).toBeGreaterThanOrEqual(canvas!.x-1);expect(b.right).toBeLessThanOrEqual(canvas!.x+canvas!.width+1);expect(b.top).toBeGreaterThanOrEqual(canvas!.y-1);expect(b.bottom).toBeLessThanOrEqual(canvas!.y+canvas!.height+1);}
 }
 await page.setViewportSize({width:390,height:844});
 await page.getByRole('button',{name:'ES',exact:true}).click();await verified(page,10,'es',[10],[]);
 await page.getByRole('link',{name:'Ir al grafo',exact:false}).click();await expect(page.locator('#demo-graph-title')).toBeFocused();
 await page.getByRole('button',{name:'Ajustar',exact:true}).click();
 await page.getByRole('link',{name:'Volver a la ejecución',exact:false}).click();await expect(page.locator('#demo-interaction-title')).toBeFocused();
 await choose(page,101).focus();await page.keyboard.press('Enter');await verified(page,20,'es',[10,20],[101]);
 await page.screenshot({path:shot('b02-b-mobile-es.png'),fullPage:true});await axe(page,'b02-b-mobile-es');
 await expect(page.getByRole('button',{name:'Graph JSON',exact:true})).toHaveCount(1);
 await expect(page.getByRole('button',{name:'FlowDSL',exact:true})).toHaveCount(1);
});
