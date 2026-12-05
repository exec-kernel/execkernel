import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync} from 'node:fs';
import {join} from 'node:path';
const evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
function shot(name:string){if(evidence){mkdirSync(evidence,{recursive:true});return join(evidence,name);}return undefined;}
const prefix='/graph-basics/api/';
const node=(page:Page,id:number)=>page.locator('.react-flow__node[data-id="'+id+'"]');
const edge=(page:Page,id:number)=>page.locator('.react-flow__edge[data-id="'+id+'"]');
const button=(page:Page,id:number)=>page.locator('button[data-edge-id="'+id+'"]');
const server=async(page:Page)=>(await (await page.request.get(prefix+'run')).json()).run;
async function expectState(page:Page,current:number,nodes:number[],edges:number[],available:number[]){
 await expect(page.getByTestId('gb-current').locator('.gb-node-id')).toHaveText('#'+current);
 await expect(node(page,current)).toHaveClass(/ek-graph-current/);
 await expect(page.locator('.react-flow__node.ek-graph-current')).toHaveCount(1);
 for(const id of [10,20,90,91]){
  const n=node(page,id);
  await expect(n).toHaveClass(new RegExp(id===10?'ek-didactic-root':id>=90?'ek-didactic-terminal':'ek-didactic-node'));
  if(id!==current)await expect(n).toHaveClass(new RegExp(nodes.includes(id)?'ek-graph-visited':'ek-graph-plain'));
 }
 for(const id of [101,102,201,202]){
  const status=available.includes(id)?'available':edges.includes(id)?'visited':'unknown';
  await expect(edge(page,id)).toHaveClass(new RegExp('ek-didactic-edge-'+status));
  const expected=available.includes(id)?'Available':edges.includes(id)?'Traversed':'Not reported';
  await expect(page.getByTestId('gb-edge-'+id)).toContainText(expected);
 }
 expect(await page.locator('button[data-edge-id]').evaluateAll(es=>es.map(e=>Number(e.getAttribute('data-edge-id'))))).toEqual(available);
 const actual=await server(page);
 expect(actual.state.history.nodes).toEqual(nodes);expect(actual.state.history.edges).toEqual(edges);
 expect(actual.state.isTerminal).toBe(available.length===0);
 expect(actual.payload.edges.map((e:any)=>e.id)).toEqual(available);
}
async function geometry(page:Page){
 return page.locator('.react-flow__node').evaluateAll(es=>es.map(e=>({id:e.getAttribute('data-id'),transform:(e as HTMLElement).style.transform})).sort((a,b)=>a.id!.localeCompare(b.id!)));
}
async function routes(page:Page){
 return page.locator('.react-flow__edge').evaluateAll(es=>es.map(e=>({id:e.getAttribute('data-id'),path:e.querySelector('path.react-flow__edge-path')?.getAttribute('d')})).sort((a,b)=>a.id!.localeCompare(b.id!)));
}
async function viewport(page:Page){return page.locator('.react-flow__viewport').evaluate(e=>(e as HTMLElement).style.transform);}
async function fitBounds(page:Page){
 const canvas=await page.getByTestId('graph-canvas').boundingBox();
 expect(canvas).toBeTruthy();
 const bounds=await page.locator('.react-flow__node,.react-flow__edge path.react-flow__edge-path').evaluateAll(es=>es.map(e=>{const r=e.getBoundingClientRect();return {left:r.left,right:r.right,top:r.top,bottom:r.bottom};}));
 expect(bounds).toHaveLength(8);
 for(const r of bounds){
  expect(r.left).toBeGreaterThanOrEqual(canvas!.x-1);
  expect(r.right).toBeLessThanOrEqual(canvas!.x+canvas!.width+1);
  expect(r.top).toBeGreaterThanOrEqual(canvas!.y-1);
  expect(r.bottom).toBeLessThanOrEqual(canvas!.y+canvas!.height+1);
 }
}
test('B01 all three actual UI paths, fixed topology, edge and node state, reset',async({page})=>{
 const errors:string[]=[];page.on('pageerror',e=>errors.push(e.message));
 await page.setViewportSize({width:1440,height:900});
 await page.goto('/graph-basics/');
 await expect(page.getByTestId('graph-canvas')).toBeVisible();
 await expectState(page,10,[10],[],[101,102]);
 await expect(page.locator('.react-flow__edge path.react-flow__edge-path')).toHaveCount(4);
 await fitBounds(page);
 const g=await geometry(page),p=await routes(page),v=await viewport(page);
 expect(p.every(x=>x.path?.startsWith('M')&&!/[CQ]/.test(x.path))).toBe(true);
 await page.screenshot({path:shot('b01-c-root.png'),fullPage:true});
 for(const [ids,nodes] of [[[102],[10,91]],[[101,201],[10,20,90]],[[101,202],[10,20,91]]]){
  for(const [i,id] of ids.entries()){
   const n=nodes[i+1]!;
   await button(page,id).click();
   await expectState(page,n,nodes.slice(0,i+2),ids.slice(0,i+1),n===20?[201,202]:[]);
   expect(await geometry(page)).toEqual(g);expect(await routes(page)).toEqual(p);expect(await viewport(page)).toEqual(v);
   if(n===20){
    await page.screenshot({path:shot('b01-c-node20.png'),fullPage:true});
    await expect(page.getByRole('heading',{name:'Ordinary node'})).toBeFocused();
   }
  }
  await expect(page.getByTestId('gb-route')).toContainText('#'+nodes.at(-1));
  await expect(page.getByText('Execution complete',{exact:true})).toBeVisible();
  await page.screenshot({path:shot('b01-c-terminal-'+ids.join('-')+'.png'),fullPage:true});
  await page.getByRole('button',{name:'Reset',exact:true}).click();
  await expectState(page,10,[10],[],[101,102]);
  expect(await geometry(page)).toEqual(g);expect(await routes(page)).toEqual(p);
 }
 expect(errors).toEqual([]);
});
test('B01 real zoom and fit, responsive geometry, EN/ES and keyboard',async({page})=>{
 await page.setViewportSize({width:1440,height:900});await page.goto('/graph-basics/');
 await expect(page.getByTestId('graph-canvas')).toBeVisible();await expectState(page,10,[10],[],[101,102]);
 const initial=await viewport(page);
 await page.getByRole('button',{name:'Zoom in'}).click();
 await expect.poll(()=>viewport(page)).not.toBe(initial);
 const zoomed=await viewport(page);
 await page.getByRole('button',{name:'Zoom out'}).click();
 await expect.poll(()=>viewport(page)).not.toBe(zoomed);
 await page.getByRole('button',{name:'Fit',exact:true}).click();await fitBounds(page);
 await button(page,101).focus();await page.keyboard.press('Enter');await expectState(page,20,[10,20],[101],[201,202]);
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(page.getByTestId('gb-current')).toContainText('Nodo ordinario');
 await expect(page.getByTestId('gb-edge-101')).toContainText('Recorrida');
 await expect(node(page,10)).toContainText('Raíz');
 await expect(node(page,20)).toContainText('Actual');
 const before=await server(page);
 await page.reload();await expect(page.getByTestId('gb-current')).toContainText('Nodo ordinario');
 expect(await server(page)).toEqual(before);
 for(const width of [320,390,768,901,1440]){
  await page.setViewportSize({width,height:844});
  await page.getByRole('button',{name:'Ajustar',exact:true}).click();
  await fitBounds(page);
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
 }
 await page.setViewportSize({width:390,height:844});await page.getByRole('button',{name:'Ajustar',exact:true}).click();
 await page.screenshot({path:shot('b01-c-es-mobile.png'),fullPage:true});
 const ax=await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence)writeFileSync(join(evidence,'b01-c-es-mobile-axe.json'),JSON.stringify(ax.violations,null,2));
 expect(ax.violations).toEqual([]);
 await button(page,202).click();
 await expect(node(page,91)).toHaveClass(/ek-graph-current/);
 await expect(page.getByText('Ejecución completada',{exact:true})).toBeVisible();
});
test('B01 lost choose response survives reload, read-only reconciliation and no replay',async({page})=>{
 await page.goto('/graph-basics/');await expectState(page,10,[10],[],[101,102]);
 const before=await server(page);
 let writes=0;
 await page.route('**/graph-basics/api/run/choose',async route=>{writes++;await route.fetch();await route.abort();});
 await button(page,101).click();
 await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await expect(page.getByRole('button',{name:'Reset',exact:true})).toBeDisabled();
 await expect(page.locator('.react-flow__node.ek-graph-current')).toHaveCount(0);
 await page.reload();
 await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await expect(page.getByRole('button',{name:'Reset',exact:true})).toBeDisabled();
 await page.getByRole('button',{name:'Read current execution'}).click();
 await expectState(page,20,[10,20],[101],[201,202]);
 expect(writes).toBe(1);
 const after=await server(page);expect(after.runId).toBe(before.runId);expect(after.revision).not.toBe(before.revision);
 await expect(page.getByText('The expected state was observed.',{exact:false})).toBeVisible();
 await page.unroute('**/graph-basics/api/run/choose');
 await button(page,201).click();await expectState(page,90,[10,20,90],[101,201],[]);
});
test('B01 stale concurrent choice requires explicit adoption, not a replay',async({page,context})=>{
 await page.goto('/graph-basics/');await expectState(page,10,[10],[],[101,102]);
 const second=await context.newPage();await second.goto('/graph-basics/');
 await expectState(second,10,[10],[],[101,102]);
 await button(second,102).click();await expectState(second,91,[10,91],[102],[]);
 await button(page,101).click();
 await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await page.getByRole('button',{name:'Read current execution'}).click();
 await expect(page.getByRole('alert')).toContainText('differs from the pending action');
 await expect(page.getByRole('button',{name:'Reset',exact:true})).toBeDisabled();
 await page.getByRole('button',{name:'Adopt observed execution'}).click();
 await expectState(page,91,[10,91],[102],[]);
 await second.close();
});
test('B01 interrupted choice before commit, then explicit recovery without replay',async({page})=>{
 await page.goto('/graph-basics/');await expectState(page,10,[10],[],[101,102]);
 const before=await server(page);let writes=0;
 await page.route('**/graph-basics/api/run/choose',async route=>{writes++;await route.abort();});
 await button(page,101).click();await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await page.getByRole('button',{name:'Read current execution'}).click();
 await expectState(page,10,[10],[],[101,102]);
 expect(await server(page)).toEqual(before);expect(writes).toBe(1);
 await expect(page.getByText('The previous state is unchanged.',{exact:false})).toBeVisible();
 await page.unroute('**/graph-basics/api/run/choose');
 await button(page,102).click();await expectState(page,91,[10,91],[102],[]);
});
test('B01 cannot reconcile a lost workspace; opening the current workspace is explicit',async({page,context})=>{
 await page.goto('/graph-basics/');await expectState(page,10,[10],[],[101,102]);
 const before=await server(page);let writes=0;
 await page.route('**/graph-basics/api/run/choose',async route=>{writes++;await route.fetch();await route.abort();});
 await button(page,101).click();await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await context.clearCookies();
 await page.reload();await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await page.getByRole('button',{name:'Read current execution'}).click();
 await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await expect(page.getByRole('button',{name:'Reset',exact:true})).toBeDisabled();
 await expect(page.getByTestId('gb-current')).toHaveCount(0);
 await page.getByRole('button',{name:'Open current workspace'}).click();
 await expectState(page,10,[10],[],[101,102]);
 expect((await server(page)).workspaceId).not.toBe(before.workspaceId);expect(writes).toBe(1);
});
