import {describe,it,expect} from 'vitest';
import {parseDefinition,parseRun,parseWorkspace,parseContext,parsePreview,matchesPreview,compareExecution,parseSource,type Context} from './api';
import {makeIntent,outcome,parseJournal} from './recovery';
import {presentation,liveGraph} from './graphPresentation';
import {activity} from './didactic';
const hex=(c:string,n:number)=>c.repeat(n);
const w=parseWorkspace({app:'context-conditions',workspaceId:hex('a',32),expiresAt:2000000000});
const ids=[10,90,91,92],ctx=(score=0,bonus=false)=>({score,bonus});
const rawDef={graphCode:'context-conditions',graphRevision:'1.0.0',checksum:hex('b',64),rootNodeId:10,
 nodes:ids.map(id=>({id,isTerminal:id!==10})),
 edges:[90,91,92].map((toNode,i)=>({id:101+i,fromNode:10,toNode})),
 metadata:ids.flatMap(nodeId=>['en','es'].map(lang=>({nodeId,lang,title:'title '+nodeId+' '+lang,subtitle:null,description:null,extras:null}))),
 labels:[101,102,103].flatMap(edgeId=>['en','es'].map(lang=>({edgeId,lang,text:'edge '+edgeId+' '+lang,description:'desc '+lang,extras:null}))),
 conditions:[{edgeId:102,rule:'context_value',params:{key:'score',operator:'>=',value:10}},{edgeId:103,rule:'context_value',params:{key:'score',operator:'>=',value:20}},{edgeId:103,rule:'context_value',params:{key:'bonus',operator:'==',value:true}}],initialContext:ctx()};
const d=parseDefinition(rawDef);
function edges(lang:'en'|'es',availability:readonly boolean[]){
 return d.graph.edges.map((e,i)=>{
  const {edgeId:_,lang:__,...label}=d.labels.find(l=>l.edgeId===e.id&&l.lang===lang)!;
  return {id:e.id,from:e.fromNode,to:e.toNode,labels:[label],enabled:availability[i],availability:availability[i]?'available':'blocked',disabled_reason:availability[i]?null:'context_value_failed'};
 });
}
function raw(lang:'en'|'es',nodeId=10,context=ctx()){
 const {nodeId:_,lang:__,...m}=d.metadata.find(m=>m.nodeId===nodeId&&m.lang===lang)!;
 return {run:{workspaceId:w.workspaceId,runId:hex('c',32),revision:hex(nodeId===10?'d':'e',64),graphCode:d.graphCode,graphRevision:d.graphRevision,definitionChecksum:d.checksum,lang,
 state:{nodeId,isTerminal:nodeId!==10,history:{nodes:nodeId===10?[10]:[10,nodeId],edges:nodeId===10?[]:[nodeId+11],overflow_policy:'preserve'},context},
 payload:{nodeId,type:nodeId===10?'node':'terminal',...m,outputs:[],edges:nodeId===10?edges(lang,[true,false,false]):[]}}};
}
const root=parseRun(raw('en'),d,w,'en');
const pass={rule:'context_value',result:'pass'};
function fail(key:'score'|'bonus',value:number|boolean,actual:number|boolean){
 return {rule:'context_value',result:'fail',reason:'context_value_failed',ek_code:'EK-RULE-003',context:{key,operator:key==='score'?'>=':'==',value,actual,has_key:true}};
}
function observation(edgeId:number,conditions:ReturnType<typeof fail>[]|Array<typeof pass|ReturnType<typeof fail>>){
 const last=conditions.at(-1),blocked=last?.result==='fail';
 const detail=blocked?last as ReturnType<typeof fail>:undefined;
 return {edgeId,availability:blocked?'blocked':'available',allowed:!blocked,conditions,blocked:detail?{type:'condition',rule:detail.rule,reason:detail.reason,ek_code:detail.ek_code,context:detail.context}:null};
}
function previewRaw(candidate:Context,lang:'en'|'es',traces:Array<Array<typeof pass|ReturnType<typeof fail>>>){
 const observations=traces.map((t,i)=>observation(101+i,t));
 return {preview:{workspaceId:w.workspaceId,runId:root.runId,revision:root.revision,graphCode:d.graphCode,graphRevision:d.graphRevision,definitionChecksum:d.checksum,lang,provenance:'candidate-preview',nodeId:10,history:root.state.history,confirmedContext:root.state.context,candidateContext:candidate,edges:edges(lang,observations.map(o=>o.allowed)),observations}};
}
describe('B04 verifies engine observations without evaluating conditions in the UI',()=>{
 it('validates typed context, topology and actual confirmed root/terminal state',()=>{
  expect(root.state.context).toEqual(ctx());expect(root.edges.map(e=>e.availability)).toEqual(['available','blocked','blocked']);
  for(const bad of [{score:'10',bonus:true},{score:10,bonus:'false'},{score:31,bonus:false},{score:0,bonus:false,x:1},{score:1.2,bonus:false}])expect(()=>parseContext(bad)).toThrow();
  expect(()=>parseDefinition({...rawDef,conditions:rawDef.conditions.slice(1)})).toThrow();
  expect(()=>parseRun(raw('en',10,ctx(10)),d,w,'en')).toThrow();
  expect(parseRun(raw('es',92,ctx(20,true)),d,w,'es').state.context).toEqual(ctx(20,true));
 });
 it('preserves actual short circuit and failure operands, not a synthetic second result',()=>{
  const candidate=ctx(19,true),p=parsePreview(previewRaw(candidate,'en',[[],[pass],[fail('score',20,19)]]),d,root,candidate,'en');
  expect(p.observations[2]?.conditions).toHaveLength(1);
  expect(p.observations[2]?.blocked?.context.actual).toBe(19);
  expect(p.observations[2]?.conditions[0]?.result).toBe('fail');
  const next=ctx(22,false),q=parsePreview(previewRaw(next,'en',[[],[pass],[pass,fail('bonus',true,false)]]),d,root,next,'en');
  expect(q.observations[2]?.conditions.map(t=>t.result)).toEqual(['pass','fail']);
  expect(q.observations[2]?.blocked?.context.actual).toBe(false);
 });
 it('rejects stale/foreign/wrong candidate or mismatching diagnostic rows even with a valid envelope',()=>{
  const c=ctx(22,true),v=previewRaw(c,'en',[[],[pass],[pass,pass]]);
  const p=parsePreview(v,d,root,c,'en');expect(matchesPreview(p,root,c,'en')).toBe(true);
  expect(matchesPreview(p,root,ctx(22,false),'en')).toBe(false);
  expect(matchesPreview(p,root,c,'es')).toBe(false);
  expect(matchesPreview(p,{...root,revision:hex('f',64)},c,'en')).toBe(false);
  for(const bad of [{...v.preview,revision:hex('f',64)},{...v.preview,confirmedContext:ctx(1)},{...v.preview,candidateContext:ctx(9)},{...v.preview,observations:v.preview.observations.slice(1)}])expect(()=>parsePreview({preview:bad},d,root,c,'en')).toThrow();
  const blocked=previewRaw(ctx(19,true),'en',[[],[pass],[fail('score',20,19)]]);
  const wrong=structuredClone(blocked);(wrong.preview.observations[2]!.conditions[0] as ReturnType<typeof fail>).context.actual=18;
  expect(()=>parsePreview(wrong,d,root,ctx(19,true),'en')).toThrow();
 });
 it('requires complete pass traces and rejects invented evaluation after a fail',()=>{
  const c=ctx(22,true);
  expect(()=>parsePreview(previewRaw(c,'en',[[],[pass],[pass]]),d,root,c,'en')).toThrow();
  expect(()=>parsePreview(previewRaw(ctx(19,true),'en',[[],[pass],[fail('score',20,19),pass]]),d,root,ctx(19,true),'en')).toThrow();
 });
 it('projects only verified preview edge availability, preserves layout and history',()=>{
  const c=ctx(20,true),p=parsePreview(previewRaw(c,'en',[[],[pass],[pass,pass]]),d,root,c,'en');
  expect(liveGraph(d,root).session?.edges).toEqual([]);
  expect(liveGraph(d,root,p).session?.edges?.map(e=>e.availability)).toEqual(['available','available','available']);
  expect(liveGraph(d,root,p).session?.context).toEqual(ctx());
  expect(presentation(d,'en').layout).toEqual(presentation(d,'es').layout);
  expect(presentation(d,'en',true).layout).toEqual(presentation(d,'es',true).layout);
 });
 it('reconciles an exact committed context, not only the node and history',()=>{
  const candidate=ctx(22,true),i=makeIntent(root,'choose',103,candidate);
  const terminal=parseRun(raw('es',92,candidate),d,w,'es');
  expect(outcome(i,terminal,d)).toBe('expected');
  expect(outcome(i,parseRun(raw('es',92,ctx(30,true)),d,w,'es'),d)).toBe('diverged');
  expect(outcome(i,parseRun(raw('es'),d,w,'es'),d)).toBe('unchanged');
  expect(compareExecution(root,parseRun(raw('es'),d,w,'es'))).toBe('same');
  expect(compareExecution(terminal,{...terminal,state:{...terminal.state,context:ctx(30,true)}})).toBe('inconsistent');
  const j={w,checksum:d.checksum,intent:i};expect(parseJournal(JSON.parse(JSON.stringify(j)))).toEqual(j);
  expect(()=>parseJournal({...j,intent:{...i,candidate:{score:'22',bonus:true}}})).toThrow();
 });
});

describe('B04 didactic history and source',()=>{
 it('root activity reflects confirmed availability, never a candidate preview',()=>{
  const initial=activity(d,root,'en');
  const c=ctx(30,true);
  parsePreview(previewRaw(c,'en',[[],[pass],[pass,pass]]),d,root,c,'en');
  expect(activity(d,root,'en')).toEqual(initial);
  expect(initial.map(e=>[e.kind,e.id,e.ordinal])).toEqual([['root',10,1]]);
  expect(initial[0]?.detail).toContain('1 available edge with the confirmed context');
 });
 it('reconstructs only the actual path and committed context for every terminal, with invariant history across language',()=>{
  for(const [node,context] of [[90,ctx(3,true)],[91,ctx(10)],[92,ctx(22,true)]] as const){
   const en=activity(d,parseRun(raw('en',node,context),d,w,'en'),'en');
   const es=activity(d,parseRun(raw('es',node,context),d,w,'es'),'es');
   expect(en.map(e=>[e.kind,e.id,e.ordinal])).toEqual([['terminal',node,3],['edge',node+11,2],['root',10,1]]);
   expect(es.map(e=>[e.kind,e.id,e.ordinal])).toEqual(en.map(e=>[e.kind,e.id,e.ordinal]));
   expect(en[0]?.detail).toContain('Confirmed context: score='+context.score+', bonus='+context.bonus);
   expect(es[1]?.detail).toContain('Label de la definición');
  }
 });
 it('retains exact source and rejects altered typed condition declarations or order with a matching envelope',()=>{
  const fixture={graph_code:d.graphCode,graph_id:62104,graph_version:d.graphRevision,root_node_id:d.rootNodeId,strict_validation:true,default_lang:'en',allowed_langs:['en','es'],outputs:[],
   nodes:d.graph.nodes,edges:d.graph.edges,metadata:d.metadata.map(({nodeId,...m})=>({node_id:nodeId,...m})),labels:d.labels.map(({edgeId,...l})=>({edge_id:edgeId,...l})),
   conditions:d.conditions.map(({edgeId,...c})=>({edge_id:edgeId,...c}))};
  const json=JSON.stringify(fixture,null,2)+'\n',dsl='flow context-conditions {}\n';
  const response={graphCode:d.graphCode,graphRevision:d.graphRevision,checksum:d.checksum,json,dsl};
  expect(parseSource(response,d)).toEqual({json,dsl});
  expect(()=>parseSource({...response,checksum:hex('f',64)},d)).toThrow();
  expect(()=>parseSource({...response,json:JSON.stringify({...fixture,conditions:[...fixture.conditions].reverse()})},d)).toThrow();
  expect(()=>parseSource({...response,json:JSON.stringify({...fixture,conditions:fixture.conditions.map((c,i)=>i===2?{...c,params:{...c.params,value:'true'}}:c)})},d)).toThrow();
  expect(()=>parseSource({...response,dsl:''},d)).toThrow();
 });
});
