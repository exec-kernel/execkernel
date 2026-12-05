import {test,expect,type APIRequestContext} from '@playwright/test';
const prefix='/configurator/api/';
const pace=()=>new Promise<void>(r=>setTimeout(r,45));
const origin=(baseURL?:string)=>({Origin:new URL(baseURL!).origin});
const startInput={profileId:'development',budgetMinor:100000,lang:'en'};
function identity(c:any,lang='en'){return{caseId:c.caseId,revision:c.revision,lang};}
async function get(client:APIRequestContext,path:string){
 await pace();const r=await client.get(prefix+path);expect(r.status(),path+' '+await r.text()).toBe(200);return r.json();
}
async function post(client:APIRequestContext,path:string,data:object,h:Record<string,string>,status=200){
 await pace();const r=await client.post(prefix+path,{data,headers:h});expect(r.status(),path+' '+await r.text()).toBe(status);return r.json();
}
async function next(client:APIRequestContext,c:any,edgeId:number,h:Record<string,string>,sku?:string,lang='en'){
 return (await post(client,'case/next',{...identity(c,lang),edgeId,...(sku?{sku}:{})},h)).case;
}
async function choose(client:APIRequestContext,c:any,edge:number,sku:string,h:Record<string,string>){
 const p=await post(client,'case/preview',{...identity(c),sku},h);
 expect(p.options).toHaveLength(1);expect(p.options[0].edge).toMatchObject({id:edge,availability:'available'});
 const before=c.configuration.totalMinor;
 c=await next(client,c,edge,h,sku);
 expect(c.configuration.totalMinor).toBe(p.options[0].projectedTotalMinor);
 expect(c.configuration.totalMinor-before).toBe(p.options[0].deltaMinor);
 expect(c.state.nodeId).toBe(1000+edge);
 return next(client,c,2000+edge,h);
}
function available(c:any){return c.payload.edges.filter((e:any)=>e.availability==='available').map((e:any)=>e.id).sort((a:number,b:number)=>a-b);}
test('Configurator catalog and graph, input allowlists and ownership before start',async({request,baseURL})=>{
 const h=origin(baseURL),catalog=await get(request,'catalog');
 expect(catalog.profiles).toHaveLength(4);expect(catalog.budgets_minor).toEqual([100000,150000,220000]);
 expect(Object.values(catalog.components).flat()).toHaveLength(13);
 expect((await get(request,'case')).case).toBeNull();
 const g=await get(request,'inspection');expect(g.provenance).toBe('sdk-inspect');expect(g.graph.nodes).toHaveLength(27);expect(g.graph.edges).toHaveLength(39);expect(g.state).toBeUndefined();
 await post(request,'case',startInput,h,409);await get(request,'workspace');
 await post(request,'case',startInput,{},403);
 for(const bad of [{...startInput,budgetMinor:1},{...startInput,profileId:'unknown'},{...startInput,budgetMinor:'100000'},{...startInput,context:{cpu_socket:'A5'}},{...startInput,totalMinor:1},{...startInput,sessionId:'x'}]){
  await post(request,'case',bad,h,400);
 }
 expect((await get(request,'case')).case).toBeNull();
});
test('Configurator batch previews are independent, revision-bound, and never persist candidate prices',async({request,baseURL})=>{
 const h=origin(baseURL);await get(request,'workspace');
 const c=(await post(request,'case',{profileId:'ai',budgetMinor:150000,lang:'en'},h,201)).case;
 expect(c.configuration).toMatchObject({selected:{},totalMinor:24000,remainingMinor:126000});
 const p=await post(request,'case/preview',identity(c),h);
 expect(p).toMatchObject({category:'cpu',nodeId:10,revision:c.revision,provenance:'candidate-preview'});
 expect(p.options.map((o:any)=>[o.sku,o.edge.id,o.projectedTotalMinor,o.deltaMinor])).toEqual([['cpu-l4',101,40000,16000],['cpu-a5',102,52000,28000]]);
 expect(p.options.every((o:any)=>o.edge.availability==='available')).toBe(true);
 expect((await get(request,'case')).case).toEqual(c);
 await post(request,'case/preview',{...identity(c),sku:'gpu-16'},h,404);
 await post(request,'case/preview',{...identity(c),candidate:{choice:'cpu-a5',total_minor:1}},h,400);
 await post(request,'case/next',{...identity(c),edgeId:102,sku:'cpu-l4'},h,400);
 await post(request,'case/next',{...identity(c),edgeId:101},h,400);
 const ack=await next(request,c,102,h,'cpu-a5');
 expect(ack.state.nodeId).toBe(1102);expect(ack.configuration.totalMinor).toBe(52000);expect(ack.revision).not.toBe(c.revision);
 await post(request,'case/preview',identity(c),h,409);
 await post(request,'case/preview',identity(ack),h,409);
 await post(request,'case/next',{...identity(ack),edgeId:2102,sku:'cpu-a5'},h,400);
 const board=await next(request,ack,2102,h);
 const options=await post(request,'case/preview',identity(board),h);
 expect(options.options.map((o:any)=>[o.sku,o.edge.availability])).toEqual([['board-l4','blocked'],['board-a5','available']]);
 const bad=await post(request,'case/next',{...identity(board),edgeId:201,sku:'board-l4'},h,422);
 expect(bad).toEqual({error:'transition_rejected',ekCode:'EK-SEC-NAV-002'});
 expect((await get(request,'case')).case).toEqual(board);
 const ins=await get(request,'inspection');
 expect(ins.provenance).toBe('active-session');expect(ins.state).toEqual(board.state);expect(ins.payload).toEqual(board.payload);
 expect(JSON.stringify(ins)).not.toMatch(/sessionId|engine_id|api-token|definition_digest/);
 expect((await get(request,'case?lang=es')).case.revision).toBe(board.revision);
});
test('Configurator full build reconsiders GPU and replaces cost instead of adding a second GPU',async({request,baseURL})=>{
 const h=origin(baseURL);await get(request,'workspace');
 let c=(await post(request,'case',{profileId:'video',budgetMinor:150000,lang:'en'},h,201)).case;
 for(const [e,sku] of [[102,'cpu-a5'],[202,'board-a5'],[304,'ram-d5-64'],[403,'gpu-16'],[502,'psu-850']] as const)c=await choose(request,c,e,sku,h);
 expect(c.state.nodeId).toBe(60);expect(c.configuration.totalMinor).toBe(173000);expect(available(c)).toEqual([602,603]);
 await post(request,'case/next',{...identity(c),edgeId:601},h,422);
 c=await next(request,c,603,h);
 const preview=await post(request,'case/preview',identity(c),h);
 expect(preview.options.map((o:any)=>[o.sku,o.edge.availability])).toEqual([['gpu-8','blocked'],['gpu-12','available'],['gpu-16','blocked']]);
 const alternative=preview.options[1];expect(alternative.projectedTotalMinor).toBe(145000);expect(alternative.deltaMinor).toBe(-28000);
 expect((await get(request,'case')).case.configuration.totalMinor).toBe(173000);
 c=await choose(request,c,702,'gpu-12',h);
 expect(c.configuration.totalMinor).toBe(145000);expect(c.state.context.initial_gpu_id).toBe('gpu-16');
 expect(c.state.context.psu_id).toBe('psu-850');expect(c.configuration.selected.gpu.id).toBe('gpu-12');
 expect(available(c)).toEqual([801]);
 c=await next(request,c,801,h,undefined,'es');
 expect(c.state.nodeId).toBe(90);expect(c.payload.outputs[0].lang).toBe('es');
 await post(request,'case/next',{...identity(c),edgeId:603},h,409);
 await post(request,'workspace/reset',{},h);expect((await get(request,'case')).case).toBeNull();
});
test('Configurator profile and PSU restrictions, keep GPU, exact budget and explicit above-budget acceptance',async({request,baseURL})=>{
 const h=origin(baseURL);await get(request,'workspace');
 let c=(await post(request,'case',{profileId:'ai',budgetMinor:150000,lang:'en'},h,201)).case;
 for(const [e,sku] of [[102,'cpu-a5'],[202,'board-a5'],[303,'ram-d5-32']] as const)c=await choose(request,c,e,sku,h);
 let p=await post(request,'case/preview',identity(c),h);
 expect(p.options.map((o:any)=>o.edge.availability)).toEqual(['blocked','blocked','available']);
 await post(request,'case/next',{...identity(c),edgeId:402,sku:'gpu-12'},h,422);
 c=await choose(request,c,403,'gpu-16',h);
 p=await post(request,'case/preview',identity(c),h);
 expect(p.options.map((o:any)=>o.edge.availability)).toEqual(['blocked','available']);
 await post(request,'case/next',{...identity(c),edgeId:501,sku:'psu-650'},h,422);
 c=await choose(request,c,502,'psu-850',h);expect(c.configuration.totalMinor).toBe(165000);
 c=await next(request,c,603,h);
 p=await post(request,'case/preview',identity(c),h);expect(p.options.every((o:any)=>o.edge.availability==='blocked')).toBe(true);
 expect(available(c)).toEqual([704]);c=await next(request,c,704,h);c=await next(request,c,2704,h);
 expect(c.configuration.totalMinor).toBe(165000);expect(available(c)).toEqual([802]);
 c=await next(request,c,802,h);expect(c.state.nodeId).toBe(91);
 await post(request,'workspace/reset',{},h);
 c=(await post(request,'case',{profileId:'virtualization',budgetMinor:100000,lang:'en'},h,201)).case;
 for(const [e,sku] of [[101,'cpu-l4'],[201,'board-l4']] as const)c=await choose(request,c,e,sku,h);
 p=await post(request,'case/preview',identity(c),h);
 expect(p.options.map((o:any)=>o.edge.availability)).toEqual(['blocked','available','blocked','blocked']);
 for(const [e,sku] of [[302,'ram-d4-64'],[401,'gpu-8'],[501,'psu-650']] as const)c=await choose(request,c,e,sku,h);
 expect(c.configuration.totalMinor).toBe(100000);expect(c.configuration.remainingMinor).toBe(0);expect(available(c)).toEqual([601,603]);
 c=await next(request,c,601,h);expect(c.state.nodeId).toBe(90);
});
test('Configurator visitor isolation and concurrent mutations preserve one confirmed choice',async({playwright,baseURL})=>{
 const h=origin(baseURL),a=await playwright.request.newContext({baseURL}),b=await playwright.request.newContext({baseURL});
 try{
  await get(a,'workspace');await get(b,'workspace');
  const starts=await Promise.all([1,2].map(()=>a.post(prefix+'case',{headers:h,data:startInput})));
  expect(starts.map(r=>r.status()).sort()).toEqual([201,409]);
  const one=(await get(a,'case')).case,two=(await post(b,'case',{profileId:'ai',budgetMinor:150000,lang:'en'},h,201)).case;
  await post(b,'case/preview',identity(one),h,404);
  await post(b,'case/next',{...identity(one),edgeId:101,sku:'cpu-l4'},h,404);
  const attempt={...identity(one),edgeId:101,sku:'cpu-l4'};
  const replies=await Promise.all([1,2].map(()=>a.post(prefix+'case/next',{headers:h,data:attempt})));
  expect(replies.map(r=>r.status()).sort()).toEqual([200,409]);
  const actual=(await get(a,'case')).case;expect(actual.state.history.edges).toEqual([101]);expect(actual.configuration.totalMinor).toBe(40000);
  await post(a,'case/next',attempt,h,409);
  await post(a,'workspace/reset',{},h);expect((await get(a,'case')).case).toBeNull();expect((await get(b,'case')).case).toEqual(two);
 }finally{await a.dispose();await b.dispose();}
});
