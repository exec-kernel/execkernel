import {test,expect,type APIRequestContext} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {readFileSync,mkdirSync,writeFileSync} from 'node:fs';
import {resolve,join} from 'node:path';
import {request as rawRequest} from 'node:http';
const p='/qr-pass/api/',pass='/qr-pass/pass/',evidence=process.env.SHOWCASE_SCREENSHOT_DIR;
const pace=()=>new Promise<void>(r=>setTimeout(r,75));
const files=['qr-pass-plugin.json','QrPassType.php','QrPassPayloadHook.php','QrPassPlugin.php','PluginRegistration.php'];
async function get(c:APIRequestContext,path:string,status=200){
 await pace();const r=await c.get(p+path);expect(r.status(),path+' '+await r.text()).toBe(status);
 expect(r.headers()['cache-control']).toBe('no-store');return r.json();
}
async function post(c:APIRequestContext,path:string,data:object,h:Record<string,string>,status=200){
 await pace();const r=await c.post(p+path,{data,headers:h});expect(r.status(),path+' '+await r.text()).toBe(status);
 expect(r.headers()['cache-control']).toBe('no-store');return r.json();
}
const id=(r:any,lang='en')=>({workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,lang});
const output=(origin:string,name:string,lang='en')=>({node_id:90,type:'qr-pass',url:origin+pass+encodeURIComponent(name),label:lang==='es'?'Abrir acreditación':'Open pass',open_behavior:'new_tab',lang,content:name});
function verify(r:any,origin:string,name?:string,lang='en'){
 expect(r.graphCode).toBe('qr-pass');expect(r.graphRevision).toBe('1.0.0');expect(r.outputOrigin).toBe(origin);
 expect(r.lang).toBe(lang);expect(r.revision).toMatch(/^[a-f0-9]{64}$/);expect(r.definitionChecksum).toMatch(/^[a-f0-9]{64}$/);expect(r.extensionChecksum).toMatch(/^[a-f0-9]{64}$/);
 const terminal=name!==undefined;
 expect(r.state).toEqual({nodeId:terminal?90:10,isTerminal:terminal,history:{edges:terminal?[101]:[],nodes:terminal?[10,90]:[10],overflow_policy:'preserve'},context:terminal?{name}:[]});
 expect(r.payload.nodeId).toBe(r.state.nodeId);expect(r.payload.type).toBe(terminal?'terminal':'node');
 if(terminal){
  expect(r.payload.edges).toEqual([]);expect(r.payload.extras).toBeNull();expect(r.payload.outputs).toEqual([output(origin,name!,lang)]);
 }else{
  expect(r.payload.outputs).toEqual([]);expect(r.payload.edges).toHaveLength(1);expect(r.payload.edges[0]).toMatchObject({id:101,from:10,to:90,enabled:true,availability:'available'});
  expect(r.payload.extras.inputs).toEqual([{key:'name',type:'text',label:lang==='es'?'Nombre':'First name',minLength:1,maxLength:30,characterClass:'unicode-letter'}]);
 }
 expect(JSON.stringify(r)).not.toMatch(/owner_hash|token_hash|api-token|engine_id|\/app\//);
}
test('A04 A: strict graph and exact installed extension sources',async({request,baseURL})=>{
 expect(await get(request,'healthz')).toEqual({status:'ok',app:'qr-pass',mode:'local'});
 const d=await get(request,'definition'),s=await get(request,'source');
 expect(d.graphCode).toBe('qr-pass');expect(d.nodes).toEqual([{id:10,isTerminal:false},{id:90,isTerminal:true}]);
 expect(d.edges).toEqual([{id:101,fromNode:10,toNode:90}]);expect(d.rootNodeId).toBe(10);expect(d.conditions).toEqual([]);expect(d.initialContext).toEqual([]);
 expect(d.metadata).toHaveLength(4);expect(d.labels).toHaveLength(2);
 expect(d.extension).toEqual({name:'showcase-qr-pass',version:'1.0.0',terminalOutputType:'qr-pass',outputHook:'Showcase\\QrPass\\QrPassPayloadHook',files});
 expect(d.outputOrigin).toBe(new URL(baseURL!).origin);expect(d.outputPath).toBe(pass);
 expect(s.graphCode).toBe(d.graphCode);expect(s.checksum).toBe(d.checksum);expect(s.extensionChecksum).toBe(d.extensionChecksum);
 expect(s.json).toBe(readFileSync(resolve('../../qr-pass/graphs/qr-pass.v1.json'),'utf8'));
 expect(JSON.parse(s.json).outputs).toEqual([]);expect(s.dsl).toContain('qr-pass');
 expect(Object.keys(s.files)).toEqual(files);
 for(const name of files)expect(s.files[name]).toBe(readFileSync(resolve('../../qr-pass/backend/src',name),'utf8'));
 await get(request,'source?file=../index.php',400);await get(request,'definition?graph=other',400);
 for(const path of ['/qr-pass/assets/a.js','/qr-pass/arbitrary','/qr-pass/api','/qr-pass/api/receive','/qr-pass/backend/src/QrPassType.php'])expect((await request.get(path)).status()).toBe(404);
});
test('A04 A: real custom output, name Unicode matrix, reload, locale and independent destination',async({request,baseURL,playwright})=>{
 const origin=new URL(baseURL!).origin,h={Origin:origin},visitor=await playwright.request.newContext({baseURL});
 try{
  const w=await get(request,'workspace');expect(await get(request,'run')).toEqual({run:null});
  let root=(await post(request,'run/start',{workspaceId:w.workspaceId,lang:'en'},h)).run;verify(root,origin);
  const names=['A','Álvaro','Ñandú','山田','Αλέξανδρος','Юлия','a'.repeat(30),'𐐀'.repeat(30)];
  for(const name of names){
   const old=root,es=(await post(request,'run/choose',{...id(root,'es'),edgeId:101,values:{name}},h)).run;verify(es,origin,name,'es');
   expect(es.runId).toBe(old.runId);expect(es.revision).not.toBe(old.revision);
   const target=es.payload.outputs[0].url;
   const page=await visitor.get(target);
   expect(page.status()).toBe(200);expect(page.headers()['content-type']).toContain('text/html');expect(page.headers()['cache-control']).toBe('no-store');expect(page.headers()['set-cookie']).toBeUndefined();
   expect(await page.text()).toContain('<bdi>'+name+'</bdi>');
   const en=(await get(request,'run')).run;verify(en,origin,name);expect(en.state).toEqual(es.state);expect(en.revision).toBe(es.revision);expect(en.payload.outputs[0].url).toBe(target);
   expect((await post(request,'run/start',{workspaceId:w.workspaceId,lang:'es'},h)).run).toEqual(es);
   await post(request,'run/choose',{...id(old),edgeId:101,values:{name:'Alice'}},h,409);
   await post(request,'run/choose',{...id(es),edgeId:101,values:{name:'Alice'}},h,409);
   if(name==='Álvaro'&&evidence){mkdirSync(evidence,{recursive:true});writeFileSync(join(evidence,'a04-a-real-output.json'),JSON.stringify(es.payload.outputs[0]));}
   root=(await post(request,'run/reset',id(es),h)).run;verify(root,origin);expect(root.runId).not.toBe(es.runId);
  }
  expect(await visitor.storageState()).toEqual({cookies:[],origins:[]});
 }finally{await visitor.dispose();}
});
test('A04 A: invalid names, revision, owner, header and origin boundaries; only one concurrent write',async({request,baseURL,playwright})=>{
 const origin=new URL(baseURL!).origin,h={Origin:origin},other=await playwright.request.newContext({baseURL});
 try{
  const w=await get(request,'workspace'),v=await get(other,'workspace');
  const root=(await post(request,'run/start',{workspaceId:w.workspaceId,lang:'en'},h)).run;
  const before=await get(request,'run'),next={...id(root),edgeId:101,values:{name:'Álvaro'}};
  for(const name of ['', 'A1','Ana María','-Ana',' Ana','Ana ','A/','Ana%20','<script>','A\n','A\u0000','A\u200D','A\u0301','😀','a'.repeat(31),'𐐀'.repeat(31),null,1,true,[]])
   await post(request,'run/choose',{...next,values:{name}},h,400);
  await post(request,'run/choose',{...next,values:{name:'Alice',url:'https://elsewhere.test/'}},h,400);
  await post(request,'run/choose',{...next,values:{}},h,400);
  await post(request,'run/choose',{...next,values:[]},h,400);
  await post(request,'run/choose',{...next,edgeId:201},h,400);
  await post(request,'run/choose',{...next,url:'https://elsewhere.test/'},h,400);
  await post(request,'run/choose',next,{},403);
  await post(request,'run/choose',next,{Origin:'https://elsewhere.test'},403);
  await post(request,'run/choose',{...next,workspaceId:v.workspaceId},h,409);
  await post(other,'run/choose',{...next,workspaceId:v.workspaceId},h,404);
  expect(await get(request,'run')).toEqual(before);
  const results=await Promise.all([
   request.post(p+'run/choose',{data:next,headers:{...h,'X-Forwarded-Host':'elsewhere.test','X-Forwarded-Proto':'https'}}),
   request.post(p+'run/choose',{data:{...next,values:{name:'Bob'}},headers:h})
  ]);
  expect(results.map(r=>r.status()).sort()).toEqual([200,409]);
  const final=(await get(request,'run')).run;verify(final,origin,final.state.context.name);
  expect(['Álvaro','Bob']).toContain(final.state.context.name);
  expect((await results.find(r=>r.status()===200)!.json()).run).toEqual(final);
  const otherRoot=(await post(other,'run/start',{workspaceId:v.workspaceId,lang:'en'},h)).run;
  const otherEnd=(await post(other,'run/choose',{...id(otherRoot),edgeId:101,values:{name:'山田'}},h)).run;verify(otherEnd,origin,'山田');
  const wh=await (await request.get('/webhook-lab/api/workspace')).json();
  const wr=await (await request.post('/webhook-lab/api/run/start',{data:{workspaceId:wh.workspaceId,lang:'en'},headers:h})).json();
  expect(wr.run.state.nodeId).toBe(10);
  const reset=(await post(request,'run/reset',id(final),h)).run;verify(reset,origin);expect((await get(other,'run')).run).toEqual(otherEnd);
  expect(await (await request.get('/webhook-lab/api/run')).json()).toEqual(wr);
 }finally{await other.dispose();}
});
test('A04 A: canonical read-only destination, invalid path aliases and accessible bilingual welcome',async({page,request,baseURL})=>{
 const origin=new URL(baseURL!).origin,name='Álvaro',target=origin+pass+encodeURIComponent(name),requests:string[]=[];
 page.on('request',r=>requests.push(r.url()));
 const response=await page.goto(target);expect(response?.status()).toBe(200);
 expect(response?.headers()['cache-control']).toBe('no-store');expect(response?.headers()['referrer-policy']).toBe('no-referrer');expect(response?.headers()['x-robots-tag']).toBe('noindex, nofollow');
 await expect(page.getByRole('heading',{name:'Welcome, Álvaro!',exact:true})).toBeVisible();await expect(page.getByRole('heading',{name:'¡Bienvenido, Álvaro!',exact:true})).toBeVisible();
 await expect(page.getByText('This is a fictional visitor pass, not an access credential.')).toBeVisible();
 await expect(page.locator('script')).toHaveCount(0);expect(await page.context().cookies()).toEqual([]);
 expect(requests.every(u=>new URL(u).origin===origin)).toBe(true);
 await page.setViewportSize({width:320,height:740});
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
 const report=await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 expect(report.violations).toEqual([]);
 if(evidence){mkdirSync(evidence,{recursive:true});writeFileSync(join(evidence,'a04-a-destination-axe.json'),JSON.stringify(report.violations,null,2));await page.screenshot({path:join(evidence,'a04-a-destination.png'),fullPage:true});}
 expect((await request.head(target)).status()).toBe(200);
 expect((await request.post(target,{data:{}})).status()).toBe(405);
 // Use raw HTTP to preserve the exact request target, including dot aliases.
 const raw=(path:string)=>new Promise<{status:number;cookie?:string[]}>( (ok,fail)=>{
  const u=new URL(origin),r=rawRequest({hostname:u.hostname,port:u.port,path,method:'GET'},res=>{res.resume();res.on('end',()=>ok({status:res.statusCode!,cookie:res.headers['set-cookie']}));});r.on('error',fail);r.end();
 });
 for(const suffix of ['', 'A1','Ana%20Maria','%41lice','%2541lice','Alice/','Alice?x=1','%2F','%3Cscript%3E','%00','%c3%81lvaro','A%CC%81','a'.repeat(31),'%2e%2e/api/workspace','../api/workspace']){
  const res=await raw(pass+suffix);if(suffix==='%00')expect([400,404],suffix).toContain(res.status);else expect(res.status,suffix).toBe(404);expect(res.cookie).toBeUndefined();
 }
 expect(await raw('/qr-pass/other/../pass/Alice')).toEqual({status:404,cookie:undefined});
 await get(request,'run',409);
});
