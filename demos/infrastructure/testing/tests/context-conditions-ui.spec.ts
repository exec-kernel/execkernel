import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync} from 'node:fs';
import {join} from 'node:path';
const evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
function shot(name:string){if(evidence){mkdirSync(evidence,{recursive:true});return join(evidence,name);}return undefined;}
const path='/context-conditions/',prefix=path+'api/';
const ctx=(score=0,bonus=false)=>({score,bonus});
const choose=(p:Page,id:number)=>p.locator('button[data-edge-id="'+id+'"]');
const card=(p:Page,id:number)=>p.getByTestId('cc-route-'+id);
const node=(p:Page,id:number)=>p.locator('.react-flow__node[data-id="'+id+'"]');
const edge=(p:Page,id:number)=>p.locator('.react-flow__edge[data-id="'+id+'"]');
const feedback=(p:Page)=>p.getByTestId('cc-preview-feedback');
const slider=(p:Page)=>p.getByRole('slider',{name:'score'});
const toggle=(p:Page)=>p.getByRole('switch',{name:'bonus'});
const server=async(p:Page,lang='en')=>(await (await p.request.get(prefix+'run?lang='+lang)).json()).run;
async function candidate(p:Page,score:number,bonus:boolean){
 await slider(p).fill(String(score));
 if(await toggle(p).isChecked()!==bonus)await toggle(p).click();
 await expect(p.getByTestId('cc-score-value')).toHaveText(String(score));
 await expect(toggle(p)).toBeChecked({checked:bonus});
}
async function ready(p:Page,score:number,bonus:boolean,lang:'en'|'es'='en'){
 await expect(feedback(p)).toHaveAttribute('data-preview-state','ready');
 await expect(p.getByTestId('cc-current')).toHaveAttribute('lang',lang);
 await expect(p.getByTestId('cc-score-value')).toHaveText(String(score));await expect(toggle(p)).toBeChecked({checked:bonus});
 await expect(p.getByTestId('cc-confirmed-context')).toContainText('score0');await expect(p.getByTestId('cc-confirmed-context')).toContainText('bonusfalse');
 const avail=[true,score>=10,score>=20&&bonus]; // test oracle only
 for(const [i,id] of [101,102,103].entries()){
  const status=avail[i]?'available':'blocked';
  await expect(card(p,id)).toHaveAttribute('data-availability',status);
  if(avail[i])await expect(choose(p,id)).toBeEnabled();else await expect(choose(p,id)).toBeDisabled();
  await expect(edge(p,id)).toHaveClass(new RegExp('ek-didactic-edge-'+status));
  await expect(edge(p,id).locator('.react-flow__edge-textwrapper')).toHaveAttribute('visibility','visible');
  await expect(edge(p,id).locator('.react-flow__edge-textwrapper text')).toHaveText('#'+id);
 }
 await expect(node(p,10)).toHaveClass(/ek-graph-current/);
 const traces=[[],[score>=10?'pass':'fail'],score<20?['fail','not-evaluated']:['pass',bonus?'pass':'fail']];
 for(const [i,id] of [101,102,103].entries())await expect.poll(()=>card(p,id).getByTestId('cc-condition').evaluateAll(es=>es.map(e=>e.getAttribute('data-condition-status')))).toEqual(traces[i]);
 const r=await server(p,lang);expect(r.state.context).toEqual(ctx());expect(r.state.nodeId).toBe(10);expect(r.state.history.nodes).toEqual([10]);expect(r.state.history.edges).toEqual([]);
 return r;
}
async function terminal(p:Page,id:number,score:number,bonus:boolean,lang:'en'|'es'='en'){
 await expect(p.getByTestId('cc-terminal')).toBeVisible();await expect(node(p,id)).toHaveClass(/ek-graph-current/);
 await expect(p.getByTestId('cc-current')).toHaveAttribute('lang',lang);
 await expect(p.getByTestId('cc-confirmed-context')).toContainText('score'+score);
 await expect(p.getByTestId('cc-confirmed-context')).toContainText('bonus'+String(bonus));
 await expect(slider(p)).toHaveCount(0);await expect(p.locator('button[data-edge-id]')).toHaveCount(0);
 await expect(edge(p,id+11)).toHaveClass(/ek-didactic-edge-visited/);
 for(const e of [101,102,103].filter(e=>e!==id+11))await expect(edge(p,e)).toHaveClass(/ek-didactic-edge-unknown/);
 const r=await server(p,lang);expect(r.state.context).toEqual(ctx(score,bonus));expect(r.state.history.nodes).toEqual([10,id]);expect(r.state.history.edges).toEqual([id+11]);expect(r.payload.outputs).toEqual([]);return r;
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
test('B04 candidate controls, real condition observations and unchanged confirmed context',async({page})=>{
 const errors:string[]=[];page.on('pageerror',e=>errors.push(e.message));
 await page.setViewportSize({width:1440,height:900});await page.goto(path);
 const initial=await ready(page,0,false),g=await geometry(page);
 const writes:string[]=[];page.on('request',req=>{if(req.url().includes(prefix)&&req.method()==='POST'&&!req.url().endsWith('/run/preview'))writes.push(req.url());});
 for(const [score,bonus] of [[9,true],[10,false],[19,true],[20,false],[20,true],[30,true]] as const){
  await candidate(page,score,bonus);expect(await ready(page,score,bonus)).toEqual(initial);expect(await geometry(page)).toEqual(g);
  if(score===19){await expect(card(page,103).getByTestId('cc-condition').nth(1)).toContainText('Not evaluated');await page.screenshot({path:shot('b04-b-short-circuit-en.png'),fullPage:true});}
  if(score===20&&!bonus){await expect(card(page,103).getByTestId('cc-blocked-reason')).toContainText('EK-RULE-003');await page.screenshot({path:shot('b04-b-bonus-blocked-en.png'),fullPage:true});await axe(page,'b04-b-bonus-blocked-en');}
 }
 await page.screenshot({path:shot('b04-b-all-available-en.png'),fullPage:true});
 await page.getByRole('button',{name:'Use confirmed values'}).click();expect(await ready(page,0,false)).toEqual(initial);
 expect(writes).toEqual([]);expect(errors).toEqual([]);
});
test('B04 all three choices commit exact preview candidate, restore, locale and reset',async({page})=>{
 await page.goto(path);let r=await ready(page,0,false);
 const g=await geometry(page);
 for(const [edgeId,score,bonus] of [[101,3,true],[102,10,false],[103,22,true]] as const){
  await candidate(page,score,bonus);await ready(page,score,bonus);
  const response=page.waitForRequest(req=>req.url().endsWith(prefix+'run/choose')&&req.method()==='POST');
  await choose(page,edgeId).click();const sent=(await response).postDataJSON();
  expect(sent.candidate).toEqual(ctx(score,bonus));expect(sent.revision).toBe(r.revision);expect(sent.edgeId).toBe(edgeId);
  const next=await terminal(page,edgeId-11,score,bonus);expect(next.runId).toBe(r.runId);expect(next.revision).not.toBe(r.revision);expect(await geometry(page)).toEqual(g);
  await page.getByRole('button',{name:'ES',exact:true}).click();
  const localized=await terminal(page,edgeId-11,score,bonus,'es');expect(localized.state).toEqual(next.state);expect(localized.revision).toBe(next.revision);
  await page.reload();expect(await terminal(page,edgeId-11,score,bonus,'es')).toEqual(localized);
  if(edgeId===103){await page.screenshot({path:shot('b04-b-terminal-es.png'),fullPage:true});await axe(page,'b04-b-terminal-es');}
  await page.getByRole('button',{name:'Reiniciar',exact:true}).click();r=await ready(page,0,false,'es');expect(r.runId).not.toBe(next.runId);
  await page.getByRole('button',{name:'EN',exact:true}).click();r=await ready(page,0,false);
  expect(await geometry(page)).toEqual(g);
 }
});
test('B04 delayed previews cannot enable choices for a newer candidate, unknown graph during pending',async({page})=>{
 await page.goto(path);const initial=await ready(page,0,false);
 let releaseOld!:()=>void,releaseNew!:()=>void,oldStarted!:()=>void,newStarted!:()=>void;
 const oldGate=new Promise<void>(r=>releaseOld=r),newGate=new Promise<void>(r=>releaseNew=r);
 const oldSeen=new Promise<void>(r=>oldStarted=r),newSeen=new Promise<void>(r=>newStarted=r);
 let chooses=0;page.on('request',r=>{if(r.url().endsWith('/run/choose'))chooses++;});
 await page.route('**/context-conditions/api/run/preview',async route=>{
  const data=route.request().postDataJSON();
  if(![30,9].includes(data.candidate.score)){await route.continue();return;}
  const response=await route.fetch();
  if(data.candidate.score===30){oldStarted();await oldGate;}else{newStarted();await newGate;}
  await route.fulfill({response}).catch(()=>{});
 });
 try{
  await candidate(page,30,true);await oldSeen;
  await candidate(page,9,true);await newSeen;
  await expect(feedback(page)).toHaveAttribute('data-preview-state','pending');
  for(const id of [101,102,103]){
   await expect(choose(page,id)).toBeDisabled();await expect(edge(page,id)).toHaveClass(/ek-didactic-edge-unknown/);
  }
  releaseNew();expect(await ready(page,9,true)).toEqual(initial);
  releaseOld();
  await expect(card(page,103)).toHaveAttribute('data-availability','blocked');
  await expect(choose(page,103)).toBeDisabled();expect(chooses).toBe(0);
 }finally{releaseOld();releaseNew();await page.unroute('**/context-conditions/api/run/preview');}
});
test('B04 locale preserves candidate and confirmed execution; re-evaluates for current language',async({page})=>{
 await page.goto(path);const initial=await ready(page,0,false);
 await candidate(page,22,false);await ready(page,22,false);
 const g=await geometry(page);
 const request=page.waitForRequest(r=>r.url().endsWith('/run/preview')&&r.postDataJSON().lang==='es');
 await page.getByRole('button',{name:'ES',exact:true}).click();
 expect((await request).postDataJSON().candidate).toEqual(ctx(22,false));
 const es=await ready(page,22,false,'es');expect(es.state).toEqual(initial.state);expect(es.revision).toBe(initial.revision);
 await expect(page.getByTestId('cc-locale-change')).toContainText('EN → ES');
 await expect(card(page,103).getByTestId('cc-condition').nth(1)).toContainText('Incumplida');
 expect(await geometry(page)).toEqual(g);
 await page.reload();expect(await ready(page,0,false,'es')).toEqual(es);
});
test('B04 rejects inconsistent preview and exposes retry without choosing or inventing observations',async({page})=>{
 await page.goto(path);const initial=await ready(page,0,false);
 await page.route('**/context-conditions/api/run/preview',async route=>{
  const res=await route.fetch(),json=await res.json();json.preview.candidateContext.score=1;
  await route.fulfill({json});
 });
 await candidate(page,22,true);await expect(feedback(page)).toHaveAttribute('data-preview-state','error');
 for(const id of [101,102,103]){await expect(choose(page,id)).toBeDisabled();await expect(edge(page,id)).toHaveClass(/ek-didactic-edge-unknown/);}
 expect(await server(page)).toEqual(initial);
 await page.unroute('**/context-conditions/api/run/preview');
 await page.getByRole('button',{name:'Retry preview'}).click();expect(await ready(page,22,true)).toEqual(initial);
});
test('B04 lost acknowledgement survives reload and reconciles exact committed candidate without replay',async({page})=>{
 await page.goto(path);await ready(page,0,false);await candidate(page,22,true);await ready(page,22,true);
 let writes=0;await page.route('**/context-conditions/api/run/choose',async route=>{writes++;await route.fetch();await route.abort();});
 await choose(page,103).click();await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await expect(page.getByTestId('cc-current')).toHaveCount(0);
 await page.reload();await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await page.getByRole('button',{name:'Consultar ejecución actual'}).click();await terminal(page,92,22,true,'es');
 expect(writes).toBe(1);
});
test('B04 same target but different committed context requires explicit adoption',async({page,context})=>{
 await page.goto(path);await ready(page,0,false);await candidate(page,20,true);await ready(page,20,true);
 // Simulate another tab winning with the same edge and different context while
 // this tab has an unacknowledged mutation. This is not the expected state.
 let writes=0;
 await page.route('**/context-conditions/api/run/choose',async route=>{
  writes++;const input=route.request().postDataJSON();
  const response=await route.fetch({postData:JSON.stringify({...input,candidate:ctx(30,true)})});
  expect(response.ok()).toBe(true);await route.abort();
 });
 await choose(page,103).click();await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await page.getByRole('button',{name:'Read current execution'}).click();
 await expect(page.getByRole('alert')).toContainText('context differs');
 await expect(page.getByTestId('cc-current')).toHaveCount(0);
 await page.getByRole('button',{name:'Adopt observed execution'}).click();await terminal(page,92,30,true);
 expect(writes).toBe(1);expect(context.pages()).toHaveLength(1);
});
test('B04 stale candidate after another tab advances, recovery requires adoption',async({page,context})=>{
 await page.goto(path);await ready(page,0,false);
 const other=await context.newPage();await other.goto(path);await ready(other,0,false);
 await candidate(other,25,true);await ready(other,25,true);await choose(other,103).click();await terminal(other,92,25,true);
 await page.bringToFront();
 // Either visibility recheck or the next candidate preview detects stale identity.
 if(await slider(page).isVisible()&&await slider(page).isEnabled())await slider(page).fill('10').catch(()=>{});
 await expect(page.getByRole('alert')).toBeVisible();await expect(page.getByTestId('cc-current')).toHaveCount(0);
 const adopt=page.getByRole('button',{name:'Adopt observed execution'});
 if(!await adopt.isVisible())await page.getByRole('button',{name:'Read current execution'}).click();
 await expect(adopt).toBeVisible();await adopt.click();await terminal(page,92,25,true);
 await other.close();
});
test('B04 responsive graph, real fit, keyboard controls and no horizontal overflow',async({page})=>{
 await page.setViewportSize({width:1440,height:900});await page.goto(path);await ready(page,0,false);
 const initial=(await geometry(page)).viewport;await page.getByRole('button',{name:'Zoom in'}).click();await expect.poll(async()=>(await geometry(page)).viewport).not.toBe(initial);
 for(const width of [320,390,540,768,900,901,1024,1440]){
  await page.setViewportSize({width,height:844});await expect(page.locator('.cc-graph-preview')).toHaveAttribute('data-layout',width<=540?'portrait':'landscape');
  await expect(page.locator('.react-flow__node')).toHaveCount(4);await page.getByRole('button',{name:'Fit',exact:true}).click();
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),String(width)).toBe(true);
  const canvas=await page.getByTestId('graph-canvas').boundingBox();
  const bounds=await page.locator('.react-flow__node,.react-flow__edge path.react-flow__edge-path,.react-flow__edge text').evaluateAll(es=>es.map(e=>e.getBoundingClientRect().toJSON()));
  expect(bounds).toHaveLength(10);
  for(const b of bounds){expect(b.left).toBeGreaterThanOrEqual(canvas!.x-1);expect(b.right).toBeLessThanOrEqual(canvas!.x+canvas!.width+1);expect(b.top).toBeGreaterThanOrEqual(canvas!.y-1);expect(b.bottom).toBeLessThanOrEqual(canvas!.y+canvas!.height+1);}
 }
 await page.setViewportSize({width:390,height:844});await page.getByRole('button',{name:'ES',exact:true}).click();await ready(page,0,false,'es');
 await slider(page).focus();await page.keyboard.press('End');await toggle(page).focus();await page.keyboard.press('Space');await ready(page,30,true,'es');
 await page.getByRole('link',{name:/Ir al grafo/}).click();await expect(page.locator('#demo-graph-title')).toBeFocused();
 await page.getByRole('button',{name:'Ajustar',exact:true}).click();await page.getByRole('link',{name:/Volver a la ejecución/}).click();await expect(page.locator('#demo-interaction-title')).toBeFocused();
 await page.screenshot({path:shot('b04-b-mobile-es.png'),fullPage:true});await axe(page,'b04-b-mobile-es');
 await choose(page,103).focus();await page.keyboard.press('Enter');await terminal(page,92,30,true,'es');
 await expect(page.getByRole('button',{name:'Graph JSON',exact:true})).toHaveCount(1);
 await expect(page.getByRole('button',{name:'FlowDSL',exact:true})).toHaveCount(1);
});
