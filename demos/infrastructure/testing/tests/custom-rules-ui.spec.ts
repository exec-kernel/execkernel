import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync} from 'node:fs';
import {join} from 'node:path';
const evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
function shot(name:string){if(evidence){mkdirSync(evidence,{recursive:true});return join(evidence,name);}return undefined;}
const path='/custom-rules/',prefix=path+'api/';
const ctx=(quantity=1)=>({quantity});
const choose=(p:Page,id:number)=>p.locator('button[data-edge-id="'+id+'"]');
const card=(p:Page,id:number)=>p.getByTestId('cr-route-'+id);
const node=(p:Page,id:number)=>p.locator('.react-flow__node[data-id="'+id+'"]');
const edge=(p:Page,id:number)=>p.locator('.react-flow__edge[data-id="'+id+'"]');
const feedback=(p:Page)=>p.getByTestId('cr-preview-feedback');
const slider=(p:Page)=>p.getByRole('slider',{name:'quantity'});
const trial=(p:Page)=>p.getByTestId('cr-trial');
const tryButton=(p:Page)=>trial(p).getByRole('button');
const server=async(p:Page,lang='en')=>(await (await p.request.get(prefix+'run?lang='+lang)).json()).run;
async function candidate(p:Page,q:number){await slider(p).fill(String(q));await expect(p.getByTestId('cr-quantity-value')).toHaveText(String(q));}
async function ready(p:Page,q:number,lang:'en'|'es'='en',trialAccepted=false){
 await expect(feedback(p)).toHaveAttribute('data-preview-state','ready');
 await expect(p.getByTestId('cr-current')).toHaveAttribute('lang',lang);
 await expect(p.getByTestId('cr-quantity-value')).toHaveText(String(q));
 await expect(p.getByTestId('cr-confirmed-context')).toContainText('quantity1');
 const statuses=['available',q>=6?'available':'blocked',q>=6?'pending':'blocked'];
 for(const [i,id] of [101,102,103].entries()){
  await expect(card(p,id)).toHaveAttribute('data-availability',statuses[i]!);
  if(id===101||id===102&&q>=6||id===103&&trialAccepted)await expect(choose(p,id)).toBeEnabled();else await expect(choose(p,id)).toBeDisabled();
  await expect(edge(p,id)).toHaveClass(new RegExp('ek-didactic-edge-'+statuses[i]));
  await expect(edge(p,id).locator('.react-flow__edge-textwrapper')).toHaveAttribute('visibility','visible');
  await expect(edge(p,id).locator('.react-flow__edge-textwrapper text')).toHaveText('#'+id);
 }
 await expect(node(p,10)).toHaveClass(/ek-graph-current/);
 const traces=[[],[q>=6?'pass':'fail'],q<6?['fail','not-evaluated']:['pass','pending']];
 for(const [i,id] of [101,102,103].entries())await expect.poll(()=>card(p,id).getByTestId('cr-condition').evaluateAll(es=>es.map(e=>e.getAttribute('data-condition-status')))).toEqual(traces[i]);
 const r=await server(p,lang);expect(r.state.context).toEqual(ctx());expect(r.state.nodeId).toBe(10);expect(r.state.history.nodes).toEqual([10]);expect(r.state.history.edges).toEqual([]);
 return r;
}
async function terminal(p:Page,id:number,q:number,lang:'en'|'es'='en'){
 await expect(p.getByTestId('cr-terminal')).toBeVisible();await expect(node(p,id)).toHaveClass(/ek-graph-current/);
 await expect(p.getByTestId('cr-current')).toHaveAttribute('lang',lang);
 await expect(p.getByTestId('cr-confirmed-context')).toContainText('quantity'+q);
 await expect(slider(p)).toHaveCount(0);await expect(p.locator('button[data-edge-id]')).toHaveCount(0);await expect(trial(p)).toHaveCount(0);
 await expect(edge(p,id+11)).toHaveClass(/ek-didactic-edge-visited/);
 for(const e of [101,102,103].filter(e=>e!==id+11))await expect(edge(p,e)).toHaveClass(/ek-didactic-edge-unknown/);
 const r=await server(p,lang);expect(r.state.context).toEqual(ctx(q));expect(r.state.history.nodes).toEqual([10,id]);expect(r.state.history.edges).toEqual([id+11]);expect(r.payload.outputs).toEqual([]);return r;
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
async function performTrial(p:Page,q:number,outcome:'accepted'|'rejected'){
 const req=p.waitForRequest(r=>r.url().endsWith(prefix+'run/trial')&&r.method()==='POST');
 await tryButton(p).click();expect((await req).postDataJSON().candidate).toEqual(ctx(q));
 await expect(trial(p)).toHaveAttribute('data-trial-state',outcome);
}
test('A01 illustrated boxes, candidate preview and deferred custom trace without automatic trial or mutation',async({page})=>{
 const errors:string[]=[];page.on('pageerror',e=>errors.push(e.message));
 await page.setViewportSize({width:1440,height:900});await page.goto(path);
 const initial=await ready(page,1),g=await geometry(page);
 const writes:string[]=[];page.on('request',req=>{if(req.url().includes(prefix)&&req.method()==='POST'&&!req.url().endsWith('/run/preview'))writes.push(req.url());});
 for(const q of [5,6,10,12,24]){
  await candidate(page,q);expect(await ready(page,q)).toEqual(initial);expect(await geometry(page)).toEqual(g);
  await expect(page.locator('.cr-unit-filled')).toHaveCount(q);await expect(page.locator('.cr-box[data-full=true]')).toHaveCount(Math.floor(q/6));
  await expect(page.getByTestId('cr-box-summary')).toContainText('Remaining units: '+q%6);
  await expect(trial(page)).toHaveAttribute('data-trial-state','idle');
  if(q===5){await expect(card(page,103).getByTestId('cr-condition').nth(1)).toContainText('Not evaluated');await page.screenshot({path:shot('a01-b-short-circuit-en.png'),fullPage:true});}
  if(q===10){await page.screenshot({path:shot('a01-b-deferred-en.png'),fullPage:true});await axe(page,'a01-b-deferred-en');}
 }
 await page.getByRole('button',{name:'Use confirmed values'}).click();expect(await ready(page,1)).toEqual(initial);
 expect(writes).toEqual([]);expect(errors).toEqual([]);
});
test('A01 explicit trial reports real rejection or acceptance separately, preview stays pending and state unchanged',async({page})=>{
 await page.setViewportSize({width:1440,height:900});await page.goto(path);const initial=await ready(page,1),g=await geometry(page);
 let writes=0;page.on('request',r=>{if(r.url().endsWith('/run/choose'))writes++;});
 for(const [q,accepted] of [[5,false],[6,true],[10,false],[12,true],[24,true]] as const){
  await candidate(page,q);await ready(page,q);
  const res=page.waitForResponse(r=>r.url().endsWith(prefix+'run/trial'));
  await performTrial(page,q,accepted?'accepted':'rejected');
  const observed=(await (await res).json()).trial;
  expect(observed.outcome).toBe(accepted?'accepted':'rejected');
  expect(await ready(page,q,'en',accepted)).toEqual(initial);expect(await geometry(page)).toEqual(g);
  if(accepted){await expect(trial(page).getByTestId('cr-trial-observed')).toHaveText('#92 · quantity='+observed.observed.context.quantity);expect(observed.observed.history.nodes).toEqual([10,92]);}
  else await expect(trial(page).getByTestId('cr-trial-rejection')).toContainText(observed.rejection.reason);
  if(q===10){await page.screenshot({path:shot('a01-b-trial-rejected-en.png'),fullPage:true});await axe(page,'a01-b-trial-rejected-en');}
  if(q===12){await page.screenshot({path:shot('a01-b-trial-accepted-en.png'),fullPage:true});await axe(page,'a01-b-trial-accepted-en');}
 }
 expect(writes).toBe(0);
});
test('A01 all three real choices commit exact candidate, not trial copy; EN/ES reload and reset',async({page})=>{
 await page.goto(path);let r=await ready(page,1);const g=await geometry(page);
 for(const [edgeId,q] of [[101,3],[102,10],[103,12]] as const){
  await candidate(page,q);await ready(page,q);
  if(edgeId===103){await performTrial(page,q,'accepted');await ready(page,q,'en',true);}
  const request=page.waitForRequest(req=>req.url().endsWith(prefix+'run/choose')&&req.method()==='POST');
  await choose(page,edgeId).click();const sent=(await request).postDataJSON();
  expect(sent.candidate).toEqual(ctx(q));expect(sent.revision).toBe(r.revision);expect(sent.edgeId).toBe(edgeId);
  expect(Object.keys(sent).sort()).toEqual(['candidate','edgeId','lang','revision','runId','workspaceId']);
  const next=await terminal(page,edgeId-11,q);expect(next.runId).toBe(r.runId);expect(next.revision).not.toBe(r.revision);expect(await geometry(page)).toEqual(g);
  await page.getByRole('button',{name:'ES',exact:true}).click();
  const localized=await terminal(page,edgeId-11,q,'es');expect(localized.state).toEqual(next.state);expect(localized.revision).toBe(next.revision);
  await page.reload();expect(await terminal(page,edgeId-11,q,'es')).toEqual(localized);
  if(edgeId===103){await page.screenshot({path:shot('a01-b-terminal-es.png'),fullPage:true});await axe(page,'a01-b-terminal-es');}
  await page.getByRole('button',{name:'Reiniciar',exact:true}).click();r=await ready(page,1,'es');expect(r.runId).not.toBe(next.runId);
  await page.getByRole('button',{name:'EN',exact:true}).click();r=await ready(page,1);expect(await geometry(page)).toEqual(g);
 }
});
test('A01 delayed previews are discarded and no choices or trial are enabled for pending transport',async({page})=>{
 await page.goto(path);const initial=await ready(page,1);
 let releaseOld!:()=>void,releaseNew!:()=>void,oldStarted!:()=>void,newStarted!:()=>void;
 const oldGate=new Promise<void>(r=>releaseOld=r),newGate=new Promise<void>(r=>releaseNew=r);
 const oldSeen=new Promise<void>(r=>oldStarted=r),newSeen=new Promise<void>(r=>newStarted=r);
 await page.route('**/custom-rules/api/run/preview',async route=>{
  const q=route.request().postDataJSON().candidate.quantity;
  if(![12,5].includes(q)){await route.continue();return;}
  const response=await route.fetch();
  if(q===12){oldStarted();await oldGate;}else{newStarted();await newGate;}
  await route.fulfill({response}).catch(()=>{});
 });
 try{
  await candidate(page,12);await oldSeen;await candidate(page,5);await newSeen;
  await expect(feedback(page)).toHaveAttribute('data-preview-state','pending');await expect(tryButton(page)).toBeDisabled();
  for(const id of [101,102,103]){await expect(choose(page,id)).toBeDisabled();await expect(edge(page,id)).toHaveClass(/ek-didactic-edge-unknown/);}
  releaseNew();expect(await ready(page,5)).toEqual(initial);releaseOld();
  await expect(card(page,103)).toHaveAttribute('data-availability','blocked');
  await expect(choose(page,103)).toBeDisabled();
 }finally{releaseOld();releaseNew();await page.unroute('**/custom-rules/api/run/preview');}
});
test('A01 late accepted trial cannot authorize a different or re-entered candidate',async({page})=>{
 await page.goto(path);const initial=await ready(page,1);await candidate(page,12);await ready(page,12);
 let release!:()=>void,started!:()=>void;
 const gate=new Promise<void>(r=>release=r),seen=new Promise<void>(r=>started=r);
 let writes=0;
 await page.route('**/custom-rules/api/run/trial',async route=>{writes++;const response=await route.fetch();started();await gate;await route.fulfill({response}).catch(()=>{});});
 try{
  await tryButton(page).click();await seen;await expect(trial(page)).toHaveAttribute('data-trial-state','running');
  await expect(choose(page,103)).toBeDisabled();await expect(slider(page)).toBeEnabled();
  await candidate(page,10);await ready(page,10);
  await candidate(page,12);await ready(page,12);release();
  await expect(trial(page)).toHaveAttribute('data-trial-state','idle');await expect(choose(page,103)).toBeDisabled();
  expect(await server(page)).toEqual(initial);expect(writes).toBe(1);
 }finally{release();await page.unroute('**/custom-rules/api/run/trial');}
 await performTrial(page,12,'accepted');await ready(page,12,'en',true);
});
test('A01 locale read preserves candidate but invalidates trial, and reload restores confirmed value',async({page})=>{
 await page.goto(path);const initial=await ready(page,1);await candidate(page,12);await ready(page,12);await performTrial(page,12,'accepted');await ready(page,12,'en',true);
 const g=await geometry(page);
 await page.getByRole('button',{name:'ES',exact:true}).click();
 const es=await ready(page,12,'es');expect(es.state).toEqual(initial.state);expect(es.revision).toBe(initial.revision);
 await expect(trial(page)).toHaveAttribute('data-trial-state','idle');await expect(page.getByTestId('cr-locale-change')).toContainText('EN → ES');
 expect(await geometry(page)).toEqual(g);await performTrial(page,12,'accepted');await ready(page,12,'es',true);
 await page.reload();expect(await ready(page,1,'es')).toEqual(es);
});
test('A01 inconsistent observations and real error codes fail closed; explicit trial retry only',async({page})=>{
 await page.goto(path);const initial=await ready(page,1);
 await page.route('**/custom-rules/api/run/preview',async route=>{const res=await route.fetch(),json=await res.json();json.preview.extensionChecksum='0'.repeat(64);await route.fulfill({json});});
 await candidate(page,12);await expect(feedback(page)).toHaveAttribute('data-preview-state','error');await expect(tryButton(page)).toBeDisabled();
 for(const id of [101,102,103])await expect(choose(page,id)).toBeDisabled();
 await page.unroute('**/custom-rules/api/run/preview');await page.getByRole('button',{name:'Retry preview'}).click();await ready(page,12);
 let calls=0;
 await page.route('**/custom-rules/api/run/trial',async route=>{calls++;await route.fulfill({status:503,json:{error:'trial_unverified',ekCode:'EK-PERF-002'}});});
 await tryButton(page).click();await expect(trial(page)).toHaveAttribute('data-trial-state','error');
 await expect(trial(page).getByTestId('cr-trial-feedback')).toContainText('EK-PERF-002');
 await expect(choose(page,103)).toBeDisabled();await expect(card(page,103)).toHaveAttribute('data-availability','pending');expect(calls).toBe(1);
 await page.unroute('**/custom-rules/api/run/trial');
 await page.route('**/custom-rules/api/run/trial',async route=>{const res=await route.fetch(),json=await res.json();json.trial.observed.context.quantity=24;await route.fulfill({json});});
 await tryButton(page).click();await expect(trial(page)).toHaveAttribute('data-trial-state','error');await expect(choose(page,103)).toBeDisabled();
 await page.unroute('**/custom-rules/api/run/trial');await performTrial(page,12,'accepted');expect(await ready(page,12,'en',true)).toEqual(initial);
});
test('A01 lost real navigation acknowledgement reconciles exact committed context after reload without replay',async({page})=>{
 await page.goto(path);await ready(page,1);await candidate(page,12);await ready(page,12);await performTrial(page,12,'accepted');await ready(page,12,'en',true);
 let writes=0;await page.route('**/custom-rules/api/run/choose',async route=>{writes++;await route.fetch();await route.abort();});
 await choose(page,103).click();await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await expect(page.getByTestId('cr-current')).toHaveCount(0);
 await page.reload();await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await page.getByRole('button',{name:'ES',exact:true}).click();await page.getByRole('button',{name:'Consultar ejecución actual'}).click();
 await terminal(page,92,12,'es');expect(writes).toBe(1);
});
test('A01 same terminal with different context requires explicit adoption, not successful reconciliation',async({page})=>{
 await page.goto(path);await ready(page,1);await candidate(page,12);await ready(page,12);await performTrial(page,12,'accepted');await ready(page,12,'en',true);
 let writes=0;await page.route('**/custom-rules/api/run/choose',async route=>{
  writes++;const input=route.request().postDataJSON(),response=await route.fetch({postData:JSON.stringify({...input,candidate:ctx(24)})});
  expect(response.ok()).toBe(true);await route.abort();
 });
 await choose(page,103).click();await expect(page.getByRole('alert')).toContainText('could not be confirmed');
 await page.getByRole('button',{name:'Read current execution'}).click();await expect(page.getByRole('alert')).toContainText('context differs');
 await expect(page.getByTestId('cr-current')).toHaveCount(0);await page.getByRole('button',{name:'Adopt observed execution'}).click();await terminal(page,92,24);expect(writes).toBe(1);
});
test('A01 concurrent advance invalidates old trial and requires observed adoption',async({page,context})=>{
 await page.goto(path);await ready(page,1);await candidate(page,12);await ready(page,12);await performTrial(page,12,'accepted');await ready(page,12,'en',true);
 const other=await context.newPage();await other.goto(path);await ready(other,1);await candidate(other,18);await ready(other,18);await performTrial(other,18,'accepted');await choose(other,103).click();await terminal(other,92,18);
 await page.bringToFront();
 if(await slider(page).isVisible()&&await slider(page).isEnabled())await slider(page).fill('10').catch(()=>{});
 await expect(page.getByRole('alert')).toBeVisible();await expect(page.getByTestId('cr-current')).toHaveCount(0);
 const adopt=page.getByRole('button',{name:'Adopt observed execution'});
 if(!await adopt.isVisible())await page.getByRole('button',{name:'Read current execution'}).click();
 await expect(adopt).toBeVisible();await adopt.click();await terminal(page,92,18);await other.close();
});
test('A01 responsive graph, real fit, keyboard controls and no horizontal overflow',async({page})=>{
 await page.setViewportSize({width:1440,height:900});await page.goto(path);await ready(page,1);
 const initial=(await geometry(page)).viewport;await page.getByRole('button',{name:'Zoom in'}).click();await expect.poll(async()=>(await geometry(page)).viewport).not.toBe(initial);
 for(const width of [320,390,540,768,900,901,1024,1440]){
  await page.setViewportSize({width,height:844});await expect(page.locator('.cr-graph-preview')).toHaveAttribute('data-layout',width<=540?'portrait':'landscape');
  await expect(page.locator('.react-flow__node')).toHaveCount(4);await page.getByRole('button',{name:'Fit',exact:true}).click();
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),String(width)).toBe(true);
  const canvas=await page.getByTestId('graph-canvas').boundingBox();
  const bounds=await page.locator('.react-flow__node,.react-flow__edge path.react-flow__edge-path,.react-flow__edge text').evaluateAll(es=>es.map(e=>e.getBoundingClientRect().toJSON()));
  expect(bounds).toHaveLength(10);
  for(const b of bounds){expect(b.left).toBeGreaterThanOrEqual(canvas!.x-1);expect(b.right).toBeLessThanOrEqual(canvas!.x+canvas!.width+1);expect(b.top).toBeGreaterThanOrEqual(canvas!.y-1);expect(b.bottom).toBeLessThanOrEqual(canvas!.y+canvas!.height+1);}
 }
 await page.setViewportSize({width:390,height:844});await page.getByRole('button',{name:'ES',exact:true}).click();await ready(page,1,'es');
 await slider(page).focus();await page.keyboard.press('End');await ready(page,24,'es');
 await tryButton(page).focus();await page.keyboard.press('Enter');await ready(page,24,'es',true);
 await page.getByRole('link',{name:/Ir al grafo/}).click();await expect(page.locator('#demo-graph-title')).toBeFocused();
 await page.getByRole('button',{name:'Ajustar',exact:true}).click();await page.getByRole('link',{name:/Volver a la ejecución/}).click();await expect(page.locator('#demo-interaction-title')).toBeFocused();
 await page.screenshot({path:shot('a01-b-mobile-es.png'),fullPage:true});await axe(page,'a01-b-mobile-es');
 await choose(page,103).focus();await page.keyboard.press('Enter');await terminal(page,92,24,'es');
 await expect(page.getByRole('button',{name:'Graph JSON',exact:true})).toHaveCount(1);
 await expect(page.getByRole('button',{name:'Source code',exact:true})).toHaveCount(1);
});
