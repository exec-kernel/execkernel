import {describe,it,expect} from 'vitest';
import {parseDefinition,parseRun,parseWorkspace,compareExecution,parseSource,type Definition,type Run} from './api';
import {iconKey,toneKey} from './Presentation';
import {makeIntent,outcome,parseJournal} from './recovery';
import {presentation,liveGraph} from './graphPresentation';
import {activity} from './didactic';
const hex=(c:string,n:number)=>c.repeat(n);
const w=parseWorkspace({app:'labels-metadata',workspaceId:hex('a',32),expiresAt:2000000000});
const rawDef={graphCode:'labels-metadata',graphRevision:'1.0.0',checksum:hex('b',64),rootNodeId:10,
 nodes:[{id:10,isTerminal:false},{id:20,isTerminal:false},{id:90,isTerminal:true}],
 edges:[{id:101,fromNode:10,toNode:20},{id:102,fromNode:10,toNode:90},{id:201,fromNode:20,toNode:90}],
 metadata:[10,20,90].flatMap(nodeId=>['en','es'].map(lang=>({nodeId,lang,title:'title '+nodeId+' '+lang,subtitle:'subtitle '+lang,description:'desc '+lang,extras:{icon:'compass',tone:'blue'}}))),
 labels:[101,102,201].flatMap(edgeId=>['en','es'].map(lang=>({edgeId,lang,text:'edge '+edgeId+' '+lang,description:'desc '+lang,extras:{icon:'book-open'}})))};
const d=parseDefinition(rawDef);
function raw(lang:'en'|'es',nodeId=10,edges:number[]=[],nodes:number[]=[10]){
 const {nodeId:_,lang:__,...m}=d.metadata.find(m=>m.nodeId===nodeId&&m.lang===lang)!;
 return {run:{workspaceId:w.workspaceId,runId:hex('c',32),revision:hex('d',64),graphCode:d.graphCode,graphRevision:d.graphRevision,definitionChecksum:d.checksum,lang,
 state:{nodeId,isTerminal:nodeId===90,history:{nodes,edges,overflow_policy:'preserve'},context:[]},
 payload:{nodeId,type:nodeId===90?'terminal':'node',...m,outputs:[],edges:d.graph.edges.filter(e=>e.fromNode===nodeId).map(e=>{
  const {edgeId:_,lang:__,...label}=d.labels.find(l=>l.edgeId===e.id&&l.lang===lang)!;
  return {id:e.id,from:e.fromNode,to:e.toNode,availability:'available',enabled:true,labels:[label]};
 })}}};
}
const en=parseRun(raw('en'),d,w,'en'),es=parseRun(raw('es'),d,w,'es');
describe('B02 verified presentation',()=>{
 it('maps complete localized metadata and label payload, without using the definition as a replacement',()=>{
  expect(en.metadata).toEqual({title:'title 10 en',subtitle:'subtitle en',description:'desc en',extras:{icon:'compass',tone:'blue'}});
  expect(es.edges[0]?.label.text).toBe('edge 101 es');
  expect(compareExecution(en,es)).toBe('same');
  expect(presentation(d,'es').didactic?.localized?.nodeTitles[90]).toBe('title 90 es');
  expect(presentation(d,'en').layout).toEqual(presentation(d,'es').layout);
  expect(liveGraph(d,es).session?.history).toEqual(es.state.history);
 });
 it('rejects malformed, wrong-locale, wrong-identity and mismatching presentation responses',()=>{
  expect(()=>parseDefinition({...rawDef,metadata:rawDef.metadata.slice(1)})).toThrow();
  expect(()=>parseDefinition({...rawDef,labels:[...rawDef.labels.slice(1),rawDef.labels[1]]})).toThrow();
  expect(()=>parseRun(raw('es'),d,w,'en')).toThrow();
  const r=raw('en');
  expect(()=>parseRun({run:{...r.run,definitionChecksum:hex('a',64)}},d,w,'en')).toThrow();
  expect(()=>parseRun({run:{...r.run,payload:{...r.run.payload,title:'not actual metadata'}}},d,w,'en')).toThrow();
  expect(()=>parseRun({run:{...r.run,payload:{...r.run.payload,edges:[{...r.run.payload.edges[0],labels:[{text:'unverified',description:'x',extras:{icon:'book-open'}}]}]}}},d,w,'en')).toThrow();
 });
 it('distinguishes another execution/revision from an inconsistent same-revision read',()=>{
  expect(compareExecution(en,{...es,runId:hex('e',32)})).toBe('changed');
  expect(compareExecution(en,{...es,revision:hex('e',64)})).toBe('changed');
  expect(compareExecution(en,{...es,edges:es.edges.slice(1)})).toBe('inconsistent');
  expect(compareExecution(en,{...es,checksum:hex('e',64)})).toBe('inconsistent');
 });
 it('accepts a terminal with metadata and no output, rejects an impossible history',()=>{
  const terminal=parseRun(raw('es',90,[102],[10,90]),d,w,'es');
  expect(terminal.metadata.title).toBe('title 90 es');expect(terminal.edges).toEqual([]);
  expect(()=>parseRun(raw('en',90,[101],[10,90]),d,w,'en')).toThrow();
 });
 it('maps extras only through explicit safe keys',()=>{
  expect(iconKey('compass')).toBe('compass');expect(iconKey('<svg onload=evil>')).toBe('neutral');
  expect(toneKey('green')).toBe('green');expect(toneKey('url(https://example.com)')).toBe('neutral');
 });
 it('validates choose/reset intent exactly and does not confuse locale with mutation',()=>{
  const i=makeIntent(en,'choose',101);
  expect(outcome(i,es,d)).toBe('unchanged');
  const next=parseRun(raw('es',20,[101],[10,20]),d,w,'es');
  expect(outcome(i,{...next,revision:hex('e',64)},d)).toBe('expected');
  expect(outcome(i,{...next,revision:hex('e',64),runId:hex('f',32)},d)).toBe('diverged');
  const j={w,checksum:d.checksum,intent:i};expect(parseJournal(JSON.parse(JSON.stringify(j)))).toEqual(j);
 });
});

describe('B02 didactic evidence and sources',()=>{
 it('reconstructs exactly the visited history, with current payload and localized historical definition',()=>{
  const current=parseRun(raw('es',20,[101],[10,20]),d,w,'es');
  const a=activity(d,current,'es');
  expect(a.map(e=>[e.kind,e.id,e.ordinal])).toEqual([['node',20,3],['edge',101,2],['root',10,1]]);
  expect(a[0]?.detail).toContain('El SDK devuelve «title 20 es»');
  expect(a[1]?.detail).toContain('Su label en la definición es «edge 101 es»');
  expect(a[2]?.detail).toContain('En la definición');
  const en20=parseRun(raw('en',20,[101],[10,20]),d,w,'en');
  expect(activity(d,en20,'en').map(e=>[e.kind,e.id,e.ordinal])).toEqual(a.map(e=>[e.kind,e.id,e.ordinal]));
 });
 it('combines the terminal entry, preserves both paths and resets to root only',()=>{
  expect(activity(d,parseRun(raw('en',90,[102],[10,90]),d,w,'en'),'en').map(e=>e.id)).toEqual([90,102,10]);
  const long=activity(d,parseRun(raw('es',90,[101,201],[10,20,90]),d,w,'es'),'es');
  expect(long.map(e=>e.id)).toEqual([90,201,20,101,10]);
  expect(long[0]?.detail).toContain('metadata del terminal, no un output');
  expect(activity(d,en,'en').map(e=>e.id)).toEqual([10]);
 });
 it('accepts exact bilingual source and rejects inconsistent metadata even with matching envelope',()=>{
  const fixture={graph_code:d.graphCode,graph_id:62102,graph_version:d.graphRevision,root_node_id:d.rootNodeId,nodes:d.graph.nodes,edges:d.graph.edges,
   metadata:d.metadata.map(({nodeId,...m})=>({node_id:nodeId,...m})),labels:d.labels.map(({edgeId,...l})=>({edge_id:edgeId,...l}))};
  const json=JSON.stringify(fixture,null,2)+'\n',dsl='flow labels-metadata {}\n';
  const response={graphCode:d.graphCode,graphRevision:d.graphRevision,checksum:d.checksum,json,dsl};
  expect(parseSource(response,d)).toEqual({json,dsl});
  expect(()=>parseSource({...response,checksum:hex('f',64)},d)).toThrow();
  expect(()=>parseSource({...response,json:JSON.stringify({...fixture,metadata:fixture.metadata.map((m,i)=>i===0?{...m,title:'incorrect'}:m)})},d)).toThrow();
  expect(()=>parseSource({...response,dsl:''},d)).toThrow();
 });
 it('changes only layout at responsive breakpoint, not when language changes',()=>{
  expect(presentation(d,'es',true).layout).toEqual(presentation(d,'en',true).layout);
  expect(presentation(d,'es',true).layout).not.toEqual(presentation(d,'es').layout);
  expect(presentation(d,'es',true).didactic?.localized?.nodeTitles[10]).toBe('title 10 es');
 });
});
