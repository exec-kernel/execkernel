import {test,expect,type Page} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import jsQR from 'jsqr';
import {PNG} from 'pngjs';
import {mkdirSync,writeFileSync,readFileSync} from 'node:fs';
import {join,resolve} from 'node:path';

const path='/qr-pass/',prefix=path+'api/',evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
const journal='execkernel-showcase-qr-pass-journal-v1';
const wait=(ms=75)=>new Promise<void>(r=>setTimeout(r,ms));
const choose=(p:Page)=>p.getByTestId('qp-choose'),input=(p:Page)=>p.getByTestId('qp-name-input');
const qr=(p:Page)=>p.getByTestId('qp-qr'),link=(p:Page)=>p.getByTestId('qp-link');
const node=(p:Page,id:number)=>p.locator('.react-flow__node[data-id="'+id+'"]');
const id=(r:any,lang='en')=>({workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,lang});
async function server(p:Page,lang='en'){await wait();const r=await p.request.get(prefix+'run?lang='+lang);expect(r.ok(),await r.text()).toBe(true);return (await r.json()).run;}
async function current(p:Page,n:number){await expect(p.getByTestId('qp-current')).toBeVisible();await expect(node(p,n)).toHaveClass(/ek-graph-current/);await expect(p.locator('.qp-node>span')).toHaveText('#'+n);}
async function open(p:Page){
 await p.addInitScript(()=>{if(!localStorage.getItem('execkernel-showcase-language'))localStorage.setItem('execkernel-showcase-language','en');});
 await p.goto(path);await current(p,10);
}
async function finish(p:Page,name='Álvaro'){
 await input(p).fill(name);await expect(choose(p)).toBeEnabled();await choose(p).click();await current(p,90);await expect(qr(p)).toBeVisible();
}
async function reset(p:Page){await p.getByTestId('qp-reset').click();await p.getByTestId('qp-confirm-reset').click();await current(p,10);}
async function shot(p:Page,name:string,fullPage=true){if(evidence){mkdirSync(evidence,{recursive:true});await p.screenshot({path:join(evidence,'a04-b-'+name+'.png'),fullPage});}}
async function axe(p:Page,name:string){
 const report=await new AxeBuilder({page:p}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 if(evidence){mkdirSync(evidence,{recursive:true});writeFileSync(join(evidence,'a04-b-'+name+'-axe.json'),JSON.stringify(report.violations,null,2));}
 expect(report.violations).toEqual([]);
}
/** Independent pixel-based decode, never read the generator value/DOM
 * payload to determine the encoded bytes. Also verify the quiet zone. */
async function decoded(p:Page,r:any,name?:string){
 const o=r.payload.outputs[0];
 expect(o.type).toBe('qr-pass');expect(o.content).toBe(r.state.context.name);
 await expect(p.getByTestId('qp-name')).toHaveText(o.content);
 await expect(p.getByTestId('qp-context-name')).toHaveText(o.content);
 await expect(link(p)).toHaveAttribute('href',o.url);
 await expect(link(p)).toHaveText(o.url);
 await expect(link(p)).toHaveAttribute('target','_blank');await expect(link(p)).toHaveAttribute('rel','noopener noreferrer');
 await expect(link(p)).toHaveAttribute('referrerpolicy','no-referrer');
 const viewBox=await qr(p).getAttribute('viewBox'),modules=Number(viewBox?.split(/\s+/)[2]);
 expect(modules).toBeGreaterThan(28);expect((modules-8-17)%4).toBe(0);
 await expect.poll(async()=>{
  const b=await qr(p).boundingBox();return b?Math.abs(b.width/modules-Math.round(b.width/modules))<0.001:false;
 }).toBe(true);
 // Crop only pixels wholly inside the actual rendered SVG from the
 // viewport raster. Locator screenshot's outward-rounded clip can include
 // an extra background row at a fractional edge (recorded preflight PNGs).
 await qr(p).evaluate(e=>e.scrollIntoView({block:'center',inline:'nearest',behavior:'instant'}));
 const rect=await qr(p).boundingBox();expect(rect).not.toBeNull();
 const frame=PNG.sync.read(await p.screenshot({scale:'css'}));
 const x=Math.ceil(rect!.x),y=Math.ceil(rect!.y),right=Math.floor(rect!.x+rect!.width),bottom=Math.floor(rect!.y+rect!.height);
 expect(x).toBeGreaterThanOrEqual(0);expect(y).toBeGreaterThanOrEqual(0);expect(right).toBeLessThanOrEqual(frame.width);expect(bottom).toBeLessThanOrEqual(frame.height);
 const png=new PNG({width:right-x,height:bottom-y});
 PNG.bitblt(frame,png,x,y,png.width,png.height,0,0);
 const bytes=PNG.sync.write(png);
 expect(Math.abs(png.width-png.height)).toBeLessThanOrEqual(1);
 const margin=Math.max(1,Math.floor(4*Math.min(rect!.width,rect!.height)/modules)-1);
 const white=(x:number,y:number)=>{const i=(y*png.width+x)*4;return png.data[i]===255&&png.data[i+1]===255&&png.data[i+2]===255&&png.data[i+3]===255;};
 const bad:number[][]=[];let badCount=0;for(let y=0;y<png.height;y++)for(let x=0;x<png.width;x++)if((x<margin||y<margin||x>=png.width-margin||y>=png.height-margin)&&!white(x,y)){badCount++;if(bad.length<12)bad.push([x,y,...png.data.subarray((y*png.width+x)*4,(y*png.width+x)*4+4)]);}
 if(badCount&&evidence){mkdirSync(evidence,{recursive:true});writeFileSync(join(evidence,'a04-b-failed-margin-'+(name??'recovery')+'-'+Date.now()+'.png'),bytes);}
 expect(badCount,'Four-module quiet zone pixels '+JSON.stringify({width:png.width,height:png.height,modules,margin,bad})).toBe(0);
 const result=jsQR(new Uint8ClampedArray(png.data),png.width,png.height,{inversionAttempts:'dontInvert'});
 if(!result&&evidence){mkdirSync(evidence,{recursive:true});writeFileSync(join(evidence,'a04-b-failed-decode-'+(name??'recovery')+'-'+Date.now()+'.png'),bytes);}
 expect(result,'Independent decoder must read the rendered QR').not.toBeNull();
 expect(result!.data).toBe(o.url);
 expect(Buffer.from(result!.binaryData)).toEqual(Buffer.from(o.url,'utf8'));
 if(name&&evidence){mkdirSync(evidence,{recursive:true});writeFileSync(join(evidence,'a04-b-qr-'+name+'.png'),bytes);writeFileSync(join(evidence,'a04-b-qr-'+name+'.json'),JSON.stringify({name:o.content,url:o.url,decoded:result!.data,version:result!.version,width:png.width,height:png.height,modules,margin},null,2));}
}
test('A04 B: metadata name, invalid drafts, real rendered QR and exact link to stateless welcome',async({page,context,baseURL})=>{
 const origin=new URL(baseURL!).origin,writes:string[]=[],external:string[]=[],errors:string[]=[];
 page.on('request',r=>{if(r.method()==='POST'&&r.url().includes(prefix))writes.push(r.url().split(prefix)[1]!);if(!r.url().startsWith(origin+'/')&&!r.url().startsWith('data:'))external.push(r.url());});
 page.on('pageerror',e=>errors.push(e.message));
 await open(page);await expect(choose(page)).toBeDisabled();await expect(input(page)).toHaveValue('');await expect(qr(page)).toHaveCount(0);await expect(link(page)).toHaveCount(0);
 const before=await server(page);expect(before.state.context).toEqual([]);
 for(const n of ['A1','Ana María','-Ana',' Ana','Ana ','A/','A\u0301','A\u200D','😀','a'.repeat(31),'𐐀'.repeat(31)]){
  await input(page).fill(n);await expect(input(page)).toHaveValue(n);await expect(input(page)).toHaveAttribute('aria-invalid','true');await expect(choose(page)).toBeDisabled();
 }
 await input(page).fill('Álvaro');await expect(input(page)).toHaveAttribute('aria-invalid','false');await expect(page.locator('#qp-name-count')).toHaveText('6/30');
 expect(await server(page)).toEqual(before);await expect(page.getByTestId('qp-context-name')).toHaveText('Not confirmed');
 await axe(page,'root');await shot(page,'root');
 await choose(page).click();await current(page,90);const actual=await server(page);await decoded(page,actual,'alvaro-desktop');
 expect(actual.state.context).toEqual({name:'Álvaro'});expect(writes).toEqual(['run/start','run/choose']);expect(context.pages()).toHaveLength(1);
 await expect(page.getByTestId('qp-reachability')).toContainText('loopback');await expect(page.getByText('Demo only.',{exact:false})).toBeVisible();
 await axe(page,'terminal');await shot(page,'terminal');
 const popupPromise=context.waitForEvent('page');await link(page).click();const popup=await popupPromise;await popup.waitForLoadState('domcontentloaded');
 expect(popup.url()).toBe(actual.payload.outputs[0].url);expect(await popup.evaluate(()=>window.opener)).toBeNull();
 await expect(popup.getByRole('heading',{name:'Welcome, Álvaro!',exact:true})).toBeVisible();await popup.close();
 expect(page.url()).toBe(origin+path);expect(await server(page)).toEqual(actual);expect(writes).toEqual(['run/start','run/choose']);expect(external).toEqual([]);expect(errors).toEqual([]);
});
test('A04 B: independent QR decoder reads non-Latin and maximum-length names at mobile width',async({page})=>{
 await page.setViewportSize({width:390,height:844});await open(page);
 const names=[['Ñandú','accent'],['山田','kanji'],['Αλέξανδρος','greek'],['Юлия','cyrillic'],['a'.repeat(30),'ascii30'],['𐐀'.repeat(30),'supplementary30']];
 for(const [name,tag] of names){
  await input(page).fill(name!);await expect(page.locator('#qp-name-count')).toHaveText([...name!].length+'/30');
  await choose(page).click();await current(page,90);const actual=await server(page);await decoded(page,actual,tag);
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)).toBe(true);
  if(tag==='supplementary30'){await page.setViewportSize({width:320,height:740});await decoded(page,actual,'supplementary30-320');await axe(page,'dense-mobile');await shot(page,'dense-mobile');}
  await reset(page);await expect(input(page)).toHaveValue('');await expect(qr(page)).toHaveCount(0);
 }
});
test('A04 B: locale and reload preserve the exact QR; confirmed reset clears only the run',async({page})=>{
 await open(page);await input(page).fill('Ñandú');
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(choose(page)).toContainText('Crear acreditación');await expect(input(page)).toHaveValue('Ñandú');
 await choose(page).click();await current(page,90);const es=await server(page,'es');await decoded(page,es,'spanish');
 let writes=0;page.on('request',r=>{if(r.method()==='POST'&&r.url().includes(prefix))writes++;});
 await page.getByRole('button',{name:'EN',exact:true}).click();await expect(link(page)).toHaveAttribute('href',es.payload.outputs[0].url);await expect(page.getByText('Open pass · Opens in a new tab')).toBeVisible();
 const en=await server(page);expect(en.state).toEqual(es.state);expect(en.revision).toBe(es.revision);expect(en.payload.outputs[0].url).toBe(es.payload.outputs[0].url);
 await page.reload();await current(page,90);await decoded(page,en);expect(writes).toBe(0);
 await page.getByTestId('qp-reset').click();await expect(page.getByTestId('qp-reset-confirm')).toContainText('not an access credential');await expect(qr(page)).toHaveCount(0);await expect(link(page)).toHaveCount(0);
 await page.getByRole('button',{name:'Cancel',exact:true}).click();await expect(qr(page)).toBeVisible();expect(await server(page)).toEqual(en);expect(writes).toBe(0);
 await reset(page);await expect(qr(page)).toHaveCount(0);await expect(link(page)).toHaveCount(0);expect((await server(page)).runId).not.toBe(en.runId);expect(writes).toBe(1);
 const old=await page.request.get(en.payload.outputs[0].url);expect(old.status()).toBe(200);expect(await old.text()).toContain('<bdi>Ñandú</bdi>');
});
test('A04 B: lost committed response survives reload; exact pass recovered by read without replay',async({page})=>{
 await open(page);let sends=0;
 await page.route('**/qr-pass/api/run/choose',async r=>{sends++;expect((await r.fetch()).ok()).toBe(true);await r.abort('failed');});
 await input(page).fill('Álvaro');await choose(page).click();await expect(page.getByTestId('qp-recovery')).toBeVisible();await expect(qr(page)).toHaveCount(0);await expect(link(page)).toHaveCount(0);
 const actual=await server(page);expect(actual.state.isTerminal).toBe(true);
 await page.reload();await expect(page.getByTestId('qp-recovery')).toBeVisible();await expect(qr(page)).toHaveCount(0);
 await page.getByTestId('qp-read').click();await current(page,90);await decoded(page,actual);expect(sends).toBe(1);
 expect(await server(page)).toEqual(actual);expect(await page.evaluate(k=>sessionStorage.getItem(k),journal)).toBeNull();
});
test('A04 B: interrupted before commit preserves draft only; explicit read before retry',async({page})=>{
 await open(page);const before=await server(page);let sends=0;
 await page.route('**/qr-pass/api/run/choose',async r=>{sends++;await r.abort();});
 await input(page).fill('Álvaro');await choose(page).click();await expect(page.getByTestId('qp-recovery')).toBeVisible();await expect(qr(page)).toHaveCount(0);
 await page.getByTestId('qp-read').click();await current(page,10);await expect(input(page)).toHaveValue('Álvaro');
 expect(await server(page)).toEqual(before);expect(sends).toBe(1);await expect(page.getByTestId('qp-context-name')).toHaveText('Not confirmed');
 await page.unroute('**/qr-pass/api/run/choose');await choose(page).click();await current(page,90);await decoded(page,await server(page));
});
test('A04 B: different confirmed name at same terminal requires explicit adoption',async({page,baseURL})=>{
 await open(page);const before=await server(page);let sends=0;
 await page.route('**/qr-pass/api/run/choose',async r=>{
  sends++;const x=await page.request.post(prefix+'run/choose',{data:{...id(before),edgeId:101,values:{name:'Bob'}},headers:{Origin:new URL(baseURL!).origin}});expect(x.ok()).toBe(true);await r.abort();
 });
 await input(page).fill('Álvaro');await choose(page).click();await expect(page.getByTestId('qp-recovery')).toBeVisible();
 await page.getByTestId('qp-read').click();await expect(page.getByTestId('qp-adopt')).toBeVisible();await expect(qr(page)).toHaveCount(0);await expect(link(page)).toHaveCount(0);
 const actual=await server(page);expect(actual.state.context.name).toBe('Bob');
 await page.getByTestId('qp-adopt').click();await current(page,90);await decoded(page,actual);expect(sends).toBe(1);
});
test('A04 B: forged output and same-revision changed context fail closed',async({page})=>{
 await open(page);let sends=0;
 await page.route('**/qr-pass/api/run/choose',async r=>{
  sends++;const response=await r.fetch(),body=await response.json();body.run.payload.outputs[0].url='https://elsewhere.test/qr-pass/pass/%C3%81lvaro';await r.fulfill({response,json:body});
 });
 await input(page).fill('Álvaro');await choose(page).click();await expect(page.getByTestId('qp-recovery')).toBeVisible();await expect(qr(page)).toHaveCount(0);await expect(link(page)).toHaveCount(0);
 const actual=await server(page);await page.getByTestId('qp-read').click();await current(page,90);await decoded(page,actual);expect(sends).toBe(1);
 await page.route('**/qr-pass/api/run?lang=es',async r=>{
  const response=await r.fetch(),body=await response.json();body.run.state.context.name='Bob';body.run.payload.outputs[0].content='Bob';body.run.payload.outputs[0].url=body.run.outputOrigin+'/qr-pass/pass/Bob';await r.fulfill({response,json:body});
 });
 await page.getByRole('button',{name:'ES',exact:true}).click();
 await expect(page.getByTestId('qp-recovery')).toContainText('no coincide');
 await expect(qr(page)).toHaveCount(0);await expect(link(page)).toHaveCount(0);await expect(page.getByTestId('qp-adopt')).toHaveCount(0);
 await page.unroute('**/qr-pass/api/run?lang=es');await page.getByTestId('qp-read').click();await current(page,90);
 const es=await server(page,'es');expect(es.revision).toBe(actual.revision);expect(es.state).toEqual(actual.state);await decoded(page,es);
});
test('A04 B: uncertain reset hides old QR and link, reload recovers without replay',async({page})=>{
 await open(page);await finish(page);const old=await server(page);let resets=0;
 await page.route('**/qr-pass/api/run/reset',async r=>{resets++;expect((await r.fetch()).ok()).toBe(true);await r.abort();});
 await page.getByTestId('qp-reset').click();await page.getByTestId('qp-confirm-reset').click();await expect(page.getByTestId('qp-recovery')).toBeVisible();await expect(qr(page)).toHaveCount(0);await expect(link(page)).toHaveCount(0);
 await page.reload();await expect(page.getByTestId('qp-recovery')).toBeVisible();await page.getByTestId('qp-read').click();await current(page,10);
 expect((await server(page)).runId).not.toBe(old.runId);expect(resets).toBe(1);await expect(qr(page)).toHaveCount(0);
});
test('A04 B: journal corruption fails closed until opening current workspace explicitly',async({page})=>{
 await open(page);const root=await server(page);let writes=0;
 page.on('request',r=>{if(r.method()==='POST'&&r.url().includes(prefix))writes++;});
 await page.evaluate(k=>sessionStorage.setItem(k,'{"intent":{"kind":"choose"}}'),journal);
 await page.reload();await expect(page.getByTestId('qp-recovery')).toBeVisible();await expect(choose(page)).toHaveCount(0);await expect(qr(page)).toHaveCount(0);
 expect(await server(page)).toEqual(root);expect(writes).toBe(0);
 await page.getByTestId('qp-open').click();await current(page,10);expect(await server(page)).toEqual(root);expect(writes).toBe(0);
});
test('A04 B: responsive graph and QR, keyboard ES flow, readable exact link and no overflow',async({page})=>{
 await page.setViewportSize({width:390,height:844});await open(page);
 await page.getByRole('button',{name:'ES',exact:true}).click();await expect(page.getByLabel('Nombre',{exact:true})).toBeVisible();
 await input(page).focus();await page.keyboard.type('Alvaro');await page.keyboard.press('Enter');await current(page,90);const actual=await server(page,'es');
 for(const width of [320,390,540,768,900,901,1280,1440]){
  await page.setViewportSize({width,height:width>=901?768:844});
  await expect(page.getByRole('button',{name:'Ajustar',exact:true})).toBeVisible();
  await expect.poll(()=>page.evaluate(()=>{
   const tools=document.querySelector('.ek-graph-tools')!.getBoundingClientRect();
   const graph=document.querySelector('.qp-graph-preview .ek-graph-canvas')!.getBoundingClientRect();
   const nodes=[...document.querySelectorAll('.react-flow__node')],q=document.querySelector('[data-testid=qp-qr]')!.getBoundingClientRect();
   const a=document.querySelector('[data-testid=qp-link]')!.getBoundingClientRect();
   return nodes.length===2&&document.documentElement.scrollWidth<=innerWidth+1&&q.width>=180&&a.left>=0&&a.right<=innerWidth+1&&a.top>=q.bottom-1&&tools.bottom<=Math.min(...nodes.map(n=>n.getBoundingClientRect().top))+1&&nodes.every(n=>{
    const b=n.getBoundingClientRect();return b.left>=graph.left-1&&b.right<=graph.right+1&&b.top>=graph.top-1&&b.bottom<=graph.bottom+1&&[...n.querySelectorAll('.ek-graph-node-label>*')].every(e=>{const l=e.getBoundingClientRect();return l.left>=b.left-1&&l.right<=b.right+1&&l.top>=b.top-1&&l.bottom<=b.bottom+1;});
   });
  })).toBe(true);
  if(width===320||width===1280)await decoded(page,actual,'responsive-'+width);
 }
 await page.setViewportSize({width:1280,height:768});await page.evaluate(()=>window.scrollTo(0,0));
 await expect.poll(()=>page.evaluate(()=>{
  const g=document.querySelector('.qp-graph-preview .ek-graph-canvas')?.getBoundingClientRect(),ns=[...document.querySelectorAll('.react-flow__node')].map(e=>e.getBoundingClientRect()),a=document.querySelector('[data-testid=qp-link]')?.getBoundingClientRect();
  return !!g&&ns.length===2&&ns.every(n=>n.left>=g.left-1&&n.right<=g.right+1&&n.top>=g.top-1&&n.bottom<=g.bottom+1)&&!!a&&a.bottom>a.top;
 })).toBe(true);
 await page.getByTestId('qp-link').scrollIntoViewIfNeeded();await expect(page.getByTestId('qp-link')).toBeInViewport();
 await page.evaluate(()=>window.scrollTo(0,0));await shot(page,'terminal-es-1280',false);
 await page.setViewportSize({width:390,height:844});await page.getByRole('link',{name:/Ir al grafo/}).click();await expect(page.locator('#demo-graph-title')).toBeFocused();
 await axe(page,'mobile-es');await shot(page,'mobile-es');
});
test('A04 B: direct UI and local licenses; advanced catalogue complete',async({page,request})=>{
 await page.goto('/');await expect(page.locator('a[data-demo]')).toHaveCount(12);await expect(page.locator('[data-planned]')).toHaveCount(0);
 await expect(page.locator('[data-planned="A04"]')).toHaveCount(0);await expect(page.locator('[data-demo="A04"]')).toHaveAttribute('href','/qr-pass/');
 await page.goto('/qr-pass');await expect(page).toHaveURL(/\/qr-pass\/$/);await current(page,10);
 await expect(page.getByRole('button',{name:'Graph JSON',exact:true})).toBeVisible();await expect(page.getByRole('button',{name:'FlowDSL',exact:true})).toBeVisible();
 for(const f of ['qrcode.react-LICENSE.txt','qrcodegen-MIT.txt']){
  const res=await request.get('/qr-pass/licenses/'+f);expect(res.status()).toBe(200);expect(await res.text()).toBe(readFileSync(resolve('../../qr-pass/frontend/public/licenses',f),'utf8'));
 }
 for(const p of ['/qr-pass/assets/not-real.js','/qr-pass/arbitrary','/qr-pass/licenses/not-real.txt','/qr-pass/backend/src/QrPassType.php','/qr-pass/api/receive','/webhook/receive'])expect((await request.get(p)).status()).toBe(404);
});
