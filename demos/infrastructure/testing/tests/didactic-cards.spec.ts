import {test,expect} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {mkdirSync,writeFileSync,readFileSync} from 'node:fs';
import {join} from 'node:path';

const demos=[
 ['graph-basics','gb','gb-route'],['labels-metadata','lm','lm-route'],
 ['terminal-outputs','to','to-route'],['context-conditions','cc','cc-path'],
 ['custom-rules','cr','cr-path'],['chart-lab','cl','cl-path'],
 ['webhook-lab','wl','wl-path'],['qr-pass','qp','qp-path']
] as const;
const advancedHints:Record<string,readonly [string,string,string]> = {
 'custom-rules': ['Click “Source code” to inspect the custom rule and its registration.', 'Pulsa «Source code» para ver el código de la regla personalizada y su registro.', 'handler'],
 'chart-lab': ['Click “Source code” to inspect the plugin and its output hook.', 'Pulsa «Source code» para ver el código del plugin y su output hook.', 'chart-plugin.json'],
 'webhook-lab': ['Click “Source code” to inspect the webhook delivery and receiver implementation.', 'Pulsa «Source code» para ver el código del envío y del receptor del webhook.', 'Delivery.php'],
 'qr-pass': ['Click “Source code” to inspect the custom output type, its validator and output hook.', 'Pulsa «Source code» para ver el código del tipo de output personalizado, su validador y su output hook.', 'qr-pass-plugin.json'],
};
const evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
const roles=['try','execution','path','didactic'] as const;
for(const [app,prefix,pathId] of demos)test('Canonical cards · '+app+' EN/ES and mobile order, real path and accessible separation',async({page})=>{
 const card=(role:string)=>page.getByTestId(prefix+'-card-'+role);
 const path=page.getByTestId(pathId);
 const colors=['rgb(255, 255, 255)','rgb(255, 255, 255)','rgb(243, 245, 248)','rgb(237, 244, 255)'];
 async function verified(lang:'en'|'es'){
  await expect(path).toBeVisible();
  const response=await page.request.get('/'+app+'/api/run?lang='+lang);expect(response.ok()).toBe(true);
  const {run}=await response.json();expect(run).toBeTruthy();
  const {nodes,edges}=run.state.history;
  const expected=nodes.map((id:number,i:number)=>(i?'─ #'+edges[i-1]+' →':'')+'#'+id).join('');
  await expect(path).toHaveText(expected);
  return run;
 }
 async function sourceHint(lang:'en'|'es'){
  const hint=advancedHints[app];if(!hint)return;
  await expect(card('try')).toContainText(hint[lang==='en'?0:1]);
  const before=await verified(lang);
  const response=await page.request.get('/'+app+'/api/source');expect(response.ok()).toBe(true);
  const src=await response.json(),expected=app==='custom-rules'?src.handler:app==='webhook-lab'?readFileSync(join('../../webhook-lab/backend/src',hint[2]),'utf8'):src.files[hint[2]];
  expect(typeof expected).toBe('string');expect(expected.length).toBeGreaterThan(0);
  const trigger=page.getByRole('button',{name:'Source code',exact:true});await trigger.click();
  const code=page.getByRole('dialog').getByTestId('source-code');
  await expect(code).toBeVisible();
  expect(await code.textContent()).toBe(expected);
  await page.keyboard.press('Escape');await expect(trigger).toBeFocused();
  expect(await verified(lang)).toEqual(before);
 }
 async function layout(mobile=false){
  const boxes=[];
  for(const [i,role] of roles.entries()){
   const c=card(role);
   await expect(c).toBeVisible();
   expect(await c.evaluate(e=>getComputedStyle(e).backgroundColor)).toBe(colors[i]);
   boxes.push((await c.boundingBox())!);
   const h=c.getByRole('heading',{level:2});await expect(h).toHaveCount(1);
  }
  for(let i=1;i<boxes.length;i++)expect(boxes[i]!.y).toBeGreaterThanOrEqual(boxes[i-1]!.y+boxes[i-1]!.height+10);
  await expect(card('try').locator('svg[aria-hidden=true]')).toHaveCount(1);
  await expect(card('didactic').locator('h2')).toHaveCount(1);
  await expect(card('didactic').locator('.ek-didactic-card-icon svg,.lm-info-icon svg')).toHaveCount(1);
  await expect(card('execution').locator('.ek-demo-card-heading svg')).toHaveCount(0);
  await expect(card('execution').getByTestId(pathId)).toHaveCount(0);
  await expect(card('execution').locator('.ek-didactic-concepts,.lm-concepts,.lm-provenance,.ek-didactic-terminal-note')).toHaveCount(0);
  const g=(await page.locator('.ek-demo-graph').boundingBox())!;
  const canvas=(await page.getByTestId('graph-canvas').boundingBox())!;
  if(!mobile){
   expect(g.x).toBeGreaterThanOrEqual(boxes[0]!.x+boxes[0]!.width+10);
   expect(Math.abs(g.y-boxes[0]!.y)).toBeLessThanOrEqual(2);
   expect(canvas.y).toBeGreaterThanOrEqual(0);
   expect(canvas.y+canvas.height).toBeLessThanOrEqual(900);
  }else{
   expect(g.y).toBeGreaterThan(boxes[2]!.y+boxes[2]!.height);
   expect(boxes[3]!.y).toBeGreaterThan(g.y+g.height);
  }
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)).toBe(true);
 }
 async function snapshot(lang:string,screen:string){
  if(evidence){mkdirSync(evidence,{recursive:true});await page.screenshot({path:join(evidence,'cards-'+app+'-'+screen+'-'+lang+'.png'),fullPage:true});}
  const a=await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
  if(evidence)writeFileSync(join(evidence,'cards-'+app+'-'+screen+'-'+lang+'-axe.json'),JSON.stringify(a.violations,null,2));
  expect(a.violations).toEqual([]);
 }
 await page.setViewportSize({width:1440,height:900});await page.goto('/'+app+'/');
 const before=await verified('en');await expect(page.getByTestId('graph-canvas')).toBeVisible();await page.evaluate(()=>window.scrollTo(0,0));
 await expect(card('try').getByRole('heading')).toHaveText('What you can try');
 await layout();await sourceHint('en');await snapshot('en','desktop');
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(card('try').getByRole('heading')).toHaveText('Qué puedes probar');
 await expect(card('path').getByRole('heading')).toHaveText('Recorrido');
 const after=await verified('es');expect(after.runId).toBe(before.runId);expect(after.revision).toBe(before.revision);expect(after.state).toEqual(before.state);
 await sourceHint('es');
 await page.setViewportSize({width:1280,height:768});await page.evaluate(()=>window.scrollTo(0,0));await layout();
 await page.setViewportSize({width:390,height:844});await page.evaluate(()=>window.scrollTo(0,0));await layout(true);await snapshot('es','mobile');
});
