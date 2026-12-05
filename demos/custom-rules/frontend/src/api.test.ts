import {describe,it,expect} from 'vitest';
import {parseDefinition,parseRun,parseWorkspace,parseContext,parsePreview,parseTrial,matchesPreview,matchesTrial,canChoose,compareExecution,parseSource,extensionSource,type Context} from './api';
import {makeIntent,outcome,parseJournal} from './recovery';
import {presentation,liveGraph} from './graphPresentation';
import {activity} from './didactic';
import {codeTokens} from '../shared/ui/code-tokens';
const hex=(c:string,n:number)=>c.repeat(n);
const w=parseWorkspace({app:'custom-rules',workspaceId:hex('a',32),expiresAt:2000000000});
const ids=[10,90,91,92],ctx=(quantity=1)=>({quantity});
const rawDef={graphCode:'custom-rules',graphRevision:'1.0.0',checksum:hex('b',64),extensionChecksum:hex('f',64),rootNodeId:10,
 nodes:ids.map(id=>({id,isTerminal:id!==10})),
 edges:[90,91,92].map((toNode,i)=>({id:101+i,fromNode:10,toNode})),
 metadata:ids.flatMap(nodeId=>['en','es'].map(lang=>({nodeId,lang,title:'title '+nodeId+' '+lang,subtitle:null,description:null,extras:null}))),
 labels:[101,102,103].flatMap(edgeId=>['en','es'].map(lang=>({edgeId,lang,text:'edge '+edgeId+' '+lang,description:'desc '+lang,extras:null}))),
 conditions:[{edgeId:102,rule:'context_value',params:{key:'quantity',operator:'>=',value:6}},{edgeId:103,rule:'context_value',params:{key:'quantity',operator:'>=',value:6}},{edgeId:103,rule:'custom_rule',params:{handler:'full_boxes',args:{box_size:6}}}],
 initialContext:ctx(),extension:{rule:'custom_rule',handler:'full_boxes',args:{box_size:6},driver:'FiberTimeoutDriver',execution:'trusted-fixed-handler'}};
const d=parseDefinition(rawDef);
type Status='available'|'blocked'|'pending';
function edges(lang:'en'|'es',statuses:Status[]){
 return d.graph.edges.map((e,i)=>{
  const {edgeId:_,lang:__,...label}=d.labels.find(l=>l.edgeId===e.id&&l.lang===lang)!;
  return {id:e.id,from:e.fromNode,to:e.toNode,labels:[label],enabled:statuses[i]!=='blocked',availability:statuses[i],disabled_reason:statuses[i]==='blocked'?'context_value_failed':null};
 });
}
function raw(lang:'en'|'es',nodeId=10,context=ctx()){
 const {nodeId:_,lang:__,...m}=d.metadata.find(m=>m.nodeId===nodeId&&m.lang===lang)!;
 return {run:{workspaceId:w.workspaceId,runId:hex('c',32),revision:hex(nodeId===10?'d':'e',64),graphCode:d.graphCode,graphRevision:d.graphRevision,definitionChecksum:d.checksum,extensionChecksum:d.extensionChecksum,lang,
 state:{nodeId,isTerminal:nodeId!==10,history:{nodes:nodeId===10?[10]:[10,nodeId],edges:nodeId===10?[]:[nodeId+11],overflow_policy:'preserve'},context},
 payload:{nodeId,type:nodeId===10?'node':'terminal',...m,outputs:[],edges:nodeId===10?edges(lang,['available','blocked','blocked']):[]}}};
}
const root=parseRun(raw('en'),d,w,'en');
const pass={rule:'context_value',result:'pass'},pending={rule:'custom_rule',result:'pending'};
const operands=(q:number)=>({key:'quantity',operator:'>=',value:6,actual:q,has_key:true});
const fail=(q:number)=>({rule:'context_value',result:'fail',reason:'context_value_failed',ek_code:'EK-RULE-003',context:operands(q)});
function envelope(candidate:Context,lang:'en'|'es',provenance:string){
 return {workspaceId:w.workspaceId,runId:root.runId,revision:root.revision,graphCode:d.graphCode,graphRevision:d.graphRevision,definitionChecksum:d.checksum,extensionChecksum:d.extensionChecksum,lang,provenance,nodeId:10,history:root.state.history,confirmedContext:root.state.context,candidateContext:candidate};
}
// The fixtures below represent recorded shapes, not a production evaluator.
function previewRaw(candidate:Context,lang:'en'|'es',deferred:boolean){
 const statuses:Status[]=deferred?['available','available','pending']:['available','blocked','blocked'];
 const observations=statuses.map((status,i)=>({edgeId:101+i,availability:status,allowed:status==='pending'?null:status==='available',
 conditions:i===0?[]:status==='blocked'?[fail(candidate.quantity)]:status==='pending'?[pass,pending]:[pass],
 blocked:status==='blocked'?{type:'condition',rule:'context_value',reason:'context_value_failed',ek_code:'EK-RULE-003',context:operands(candidate.quantity)}:null,pendingReason:status==='pending'?'evaluation_deferred':null}));
 return {preview:{...envelope(candidate,lang,'candidate-preview'),edges:edges(lang,statuses),observations}};
}
function trialRaw(candidate:Context,lang:'en'|'es',result:'accepted'|'custom-reject'|'built-in-reject'){
 const accept=result==='accepted',builtin=result==='built-in-reject';
 return {trial:{...envelope(candidate,lang,'isolated-trial-navigation'),edgeId:103,outcome:accept?'accepted':'rejected',observed:accept?{nodeId:92,context:candidate,history:{nodes:[10,92],edges:[103],overflow_policy:'preserve'}}:null,
 rejection:accept?null:{ekCode:'EK-SEC-NAV-002',blockedEkCode:'EK-RULE-003',rule:builtin?'context_value':'custom_rule',reason:builtin?'context_value_failed':'custom_rule_failed',details:builtin?operands(candidate.quantity):{handler:'full_boxes',args:{box_size:6}}}}};
}
describe('A01 verified deferred evaluation and isolated trial',()=>{
 it('validates typed fixed context, ordered declarations, registration and extension identity',()=>{
  expect(root.state.context).toEqual(ctx());
  for(const bad of [{quantity:'6'},{quantity:0},{quantity:25},{quantity:1.2},{quantity:true},{quantity:6,box_size:3}])expect(()=>parseContext(bad)).toThrow();
  expect(()=>parseDefinition({...rawDef,conditions:[...rawDef.conditions].reverse()})).toThrow();
  expect(()=>parseDefinition({...rawDef,extension:{...rawDef.extension,handler:'other'}})).toThrow();
  expect(()=>parseRun({run:{...raw('en').run,extensionChecksum:hex('0',64)}},d,w,'en')).toThrow();
 });
 it('preserves pending and actual short circuit, never upgrades pending enabled=true to allowed',()=>{
  const q=ctx(6),p=parsePreview(previewRaw(q,'en',true),d,root,q,'en');
  expect(p.observations[2]).toMatchObject({availability:'pending',allowed:null,pendingReason:'evaluation_deferred',conditions:[pass,pending]});
  expect(p.edges[2]?.enabled).toBe(true);
  expect(canChoose(p,undefined,root,103,q,'en')).toBe(false);expect(canChoose(p,undefined,root,102,q,'en')).toBe(true);
  const a=ctx(5),v=parsePreview(previewRaw(a,'en',false),d,root,a,'en');
  expect(v.observations[2]?.conditions).toEqual([fail(5)]);
  expect(canChoose(v,undefined,root,103,a,'en')).toBe(false);
 });
 it('rejects forged preview outcome, unknown trace, wrong extension or candidate',()=>{
  const q=ctx(12),v=previewRaw(q,'en',true);
  for(const changed of [{...v.preview,extensionChecksum:hex('0',64)},{...v.preview,candidateContext:ctx(10)},{...v.preview,revision:hex('0',64)},{...v.preview,observations:v.preview.observations.map((o,i)=>i===2?{...o,allowed:true}:o)},{...v.preview,observations:v.preview.observations.map((o,i)=>i===2?{...o,conditions:[pass,{rule:'custom_rule',result:'pass'}]}:o)}])expect(()=>parsePreview({preview:changed},d,root,q,'en')).toThrow();
  const b=previewRaw(ctx(5),'en',false);
  expect(()=>parsePreview({preview:{...b.preview,observations:b.preview.observations.map((o,i)=>i===2?{...o,conditions:[fail(5),pending]}:o)}},d,root,ctx(5),'en')).toThrow();
 });
 it('accepts actual isolated navigation evidence but does not change the preview or graph',()=>{
  const q=ctx(6),p=parsePreview(previewRaw(q,'en',true),d,root,q,'en');
  const t=parseTrial(trialRaw(q,'en','accepted'),d,root,p,q,'en');
  expect(t.outcome).toBe('accepted');expect(canChoose(p,t,root,103,q,'en')).toBe(true);
  expect(liveGraph(d,root,p).session?.nodeId).toBe(10);expect(liveGraph(d,root,p).session?.edges?.[2]?.availability).toBe('pending');
  expect(root.state.history.nodes).toEqual([10]);expect(root.state.context).toEqual(ctx());
  expect(matchesTrial(t,root,ctx(12),'en')).toBe(false);expect(matchesPreview(p,root,q,'es')).toBe(false);
  expect(canChoose(p,t,{...root,extensionChecksum:hex('0',64)},103,q,'en')).toBe(false);
  expect(canChoose(p,t,root,103,q,'es')).toBe(false);
 });
 it('distinguishes actual built-in/custom rejection and rejects inconsistent trial evidence',()=>{
  const a=ctx(5),pa=parsePreview(previewRaw(a,'en',false),d,root,a,'en');
  expect(parseTrial(trialRaw(a,'en','built-in-reject'),d,root,pa,a,'en').rejection?.rule).toBe('context_value');
  expect(()=>parseTrial(trialRaw(a,'en','accepted'),d,root,pa,a,'en')).toThrow();
  const q=ctx(10),p=parsePreview(previewRaw(q,'en',true),d,root,q,'en');
  const t=parseTrial(trialRaw(q,'en','custom-reject'),d,root,p,q,'en');
  expect(t.rejection?.rule).toBe('custom_rule');expect(canChoose(p,t,root,103,q,'en')).toBe(false);
  const v=trialRaw(q,'en','accepted');
  expect(()=>parseTrial({trial:{...v.trial,observed:{...v.trial.observed,context:ctx(12)}}},d,root,p,q,'en')).toThrow();
  expect(()=>parseTrial({trial:{...v.trial,extensionChecksum:hex('0',64)}},d,root,p,q,'en')).toThrow();
  expect(()=>parseTrial({trial:{...v.trial,edgeId:102}},d,root,p,q,'en')).toThrow();
 });
 it('keeps graph geometry and confirmed history independent of pending preview or trial',()=>{
  const q=ctx(12),p=parsePreview(previewRaw(q,'en',true),d,root,q,'en');
  expect(liveGraph(d,root).session?.edges).toEqual([]);
  expect(liveGraph(d,root,p).session?.edges?.map(e=>e.availability)).toEqual(['available','available','pending']);
  expect(presentation(d,'en').layout).toEqual(presentation(d,'es').layout);
  expect(presentation(d,'en',true).layout).toEqual(presentation(d,'es',true).layout);
 });
 it('reconciles path and context and pins the extension in the journal',()=>{
  const i=makeIntent(root,'choose',103,ctx(12)),terminal=parseRun(raw('es',92,ctx(12)),d,w,'es');
  expect(outcome(i,terminal,d)).toBe('expected');expect(outcome(i,parseRun(raw('es',92,ctx(24)),d,w,'es'),d)).toBe('diverged');
  expect(outcome(i,parseRun(raw('es'),d,w,'es'),d)).toBe('unchanged');
  expect(outcome(i,{...terminal,extensionChecksum:hex('0',64)},d)).toBe('diverged');
  expect(compareExecution(root,parseRun(raw('es'),d,w,'es'))).toBe('same');
  const j={w,checksum:d.checksum,extensionChecksum:d.extensionChecksum,intent:i};
  expect(parseJournal(JSON.parse(JSON.stringify(j)))).toEqual(j);
  expect(()=>parseJournal({...j,extensionChecksum:undefined})).toThrow();
 });
});

describe('A01 didactic evidence and installed extension source',()=>{
 it('root history is independent of preview and isolated trial',()=>{
  const initial=activity(d,root,'en'),q=ctx(12);
  const p=parsePreview(previewRaw(q,'en',true),d,root,q,'en');
  parseTrial(trialRaw(q,'en','accepted'),d,root,p,q,'en');
  expect(activity(d,root,'en')).toEqual(initial);
  expect(initial.map(e=>[e.kind,e.id,e.ordinal])).toEqual([['root',10,1]]);
  expect(initial[0]?.detail).toContain('1 available edge with the confirmed context');
 });
 it('reconstructs actual terminal, edge and root with committed quantity in both languages',()=>{
  for(const [node,q] of [[90,3],[91,10],[92,12]] as const){
   const en=activity(d,parseRun(raw('en',node,ctx(q)),d,w,'en'),'en');
   const es=activity(d,parseRun(raw('es',node,ctx(q)),d,w,'es'),'es');
   expect(en.map(e=>[e.kind,e.id,e.ordinal])).toEqual([['terminal',node,3],['edge',node+11,2],['root',10,1]]);
   expect(es.map(e=>[e.kind,e.id,e.ordinal])).toEqual(en.map(e=>[e.kind,e.id,e.ordinal]));
   expect(en[0]?.detail).toContain('Confirmed context: quantity='+q);
   expect(es[1]?.detail).toContain('Label de la definición');
  }
 });
 it('validates exact handler and registration against the immutable build reference and graph declaration',()=>{
  const definition=parseDefinition({...rawDef,extensionChecksum:extensionSource.checksum});
  const fixture={graph_code:d.graphCode,graph_id:62105,graph_version:d.graphRevision,root_node_id:d.rootNodeId,strict_validation:true,default_lang:'en',allowed_langs:['en','es'],outputs:[],
   nodes:d.graph.nodes,edges:d.graph.edges,metadata:d.metadata.map(({nodeId,...m})=>({node_id:nodeId,...m})),labels:d.labels.map(({edgeId,...l})=>({edge_id:edgeId,...l})),
   conditions:d.conditions.map(({edgeId,...c})=>({edge_id:edgeId,...c}))};
  const json=JSON.stringify(fixture,null,2)+'\n',dsl='flow custom-rules {}\n';
  const response={graphCode:d.graphCode,graphRevision:d.graphRevision,checksum:d.checksum,extensionChecksum:extensionSource.checksum,json,dsl,handler:extensionSource.handler,registration:extensionSource.registration};
  expect(parseSource(response,definition)).toEqual({json,dsl,handler:response.handler,registration:response.registration});
  for(const altered of [{...response,handler:'return true;'},{...response,registration:response.registration+' '},{...response,extensionChecksum:hex('0',64)},{...response,json:JSON.stringify({...fixture,conditions:[...fixture.conditions].reverse()})},{...response,dsl:''}])expect(()=>parseSource(altered,definition)).toThrow();
 });
 it('PHP display tokens preserve every character of both source files',()=>{
  for(const source of [extensionSource.handler,extensionSource.registration]){
   const tokens=codeTokens(source,'php');expect(tokens.map(t=>t.text).join('')).toBe(source);
   expect(tokens.some(t=>t.kind==='string')).toBe(true);
   expect(tokens.some(t=>t.kind==='keyword')).toBe(true);
  }
 });
});
