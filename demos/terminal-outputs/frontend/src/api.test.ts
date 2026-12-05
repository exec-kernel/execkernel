import {describe,it,expect} from 'vitest';
import {parseDefinition,parseRun,parseWorkspace,parseOutput,compareExecution,parseSource,DESTINATION} from './api';
import {makeIntent,outcome,parseJournal} from './recovery';
import {presentation,liveGraph} from './graphPresentation';
import {activity} from './didactic';
const hex=(c:string,n:number)=>c.repeat(n);
const w=parseWorkspace({app:'terminal-outputs',workspaceId:hex('a',32),expiresAt:2000000000});
const redirect=(lang:'en'|'es')=>({type:'redirect',url:DESTINATION,label:'redirect '+lang,open_behavior:'same_tab',lang,content:null});
const url={type:'url',url:DESTINATION,label:null,open_behavior:'new_tab',lang:null,content:null};
const content=(lang:'en'|'es')=>({type:'content',url:null,label:null,open_behavior:null,lang,content:'content '+lang});
const mixed=(lang:'en'|'es')=>({type:'mixed',url:DESTINATION,label:'mixed '+lang,open_behavior:'new_tab',lang,content:'content '+lang});
const ids=[10,90,91,92,93];
const rawDef={graphCode:'terminal-outputs',graphRevision:'1.0.0',checksum:hex('b',64),rootNodeId:10,
 nodes:ids.map(id=>({id,isTerminal:id!==10})),
 edges:[90,91,92,93].map((toNode,i)=>({id:101+i,fromNode:10,toNode})),
 metadata:ids.flatMap(nodeId=>['en','es'].map(lang=>({nodeId,lang,title:'title '+nodeId+' '+lang,subtitle:null,description:null,extras:null}))),
 labels:[101,102,103,104].flatMap(edgeId=>['en','es'].map(lang=>({edgeId,lang,text:'edge '+edgeId+' '+lang,description:'desc '+lang,extras:null}))),
 outputDefinitions:[{nodeId:90,...redirect('en')},{nodeId:90,...redirect('es')},{nodeId:91,...url},{nodeId:92,...content('en')},{nodeId:92,...content('es')},{nodeId:93,...mixed('en')},{nodeId:93,...mixed('es')}]};
const d=parseDefinition(rawDef);
function raw(lang:'en'|'es',nodeId=10){
 const {nodeId:_,lang:__,...m}=d.metadata.find(m=>m.nodeId===nodeId&&m.lang===lang)!;
 return {run:{workspaceId:w.workspaceId,runId:hex('c',32),revision:hex(nodeId===10?'d':'e',64),graphCode:d.graphCode,graphRevision:d.graphRevision,definitionChecksum:d.checksum,lang,
 state:{nodeId,isTerminal:nodeId!==10,history:{nodes:nodeId===10?[10]:[10,nodeId],edges:nodeId===10?[]:[nodeId+11],overflow_policy:'preserve'},context:[]},
 payload:{nodeId,type:nodeId===10?'node':'terminal',...m,outputs:d.outputDefinitions.filter(o=>o.nodeId===nodeId&&(o.lang===null||o.lang===lang)).map(({nodeId,...o})=>o),
 edges:d.graph.edges.filter(e=>e.fromNode===nodeId).map(e=>{
  const {edgeId:_,lang:__,...label}=d.labels.find(l=>l.edgeId===e.id&&l.lang===lang)!;
  return {id:e.id,from:e.fromNode,to:e.toNode,availability:'available',enabled:true,disabled_reason:null,labels:[label]};
 })}}};
}
describe('B03 terminal output projection and consumption boundary',()=>{
 it('preserves all six actual fields including explicit nulls, all four types, both languages',()=>{
  for(const node of ids){
   const en=parseRun(raw('en',node),d,w,'en'),es=parseRun(raw('es',node),d,w,'es');
   expect(compareExecution(en,es)).toBe('same');
   expect(en.outputs).toEqual(raw('en',node).run.payload.outputs);
   expect(es.outputs).toEqual(raw('es',node).run.payload.outputs);
   if(node===91){expect(en.outputs).toEqual(es.outputs);expect(en.outputs[0]?.label).toBeNull();expect(en.outputs[0]?.lang).toBeNull();}
  }
 });
 it('rejects unknown types, destination escapes, mismatched opening and missing fields',()=>{
  for(const value of ['https://example.invalid','//example.invalid/','javascript:alert(1)','/terminal-outputs/destination/?next=evil','/terminal-outputs/destination/#x','/terminal-outputs/../destination/']){
   expect(()=>parseOutput({...url,url:value})).toThrow();
  }
  expect(()=>parseOutput({...url,type:'custom'})).toThrow();
  expect(()=>parseOutput({...url,open_behavior:'same_tab'})).toThrow();
  expect(()=>parseOutput({...url,label:'unexpected'})).toThrow();
  expect(()=>parseOutput({...url,lang:'en'})).toThrow();
  expect(()=>parseOutput({...content('en'),content:null})).toThrow();
  expect(()=>parseOutput({...mixed('es'),url:null})).toThrow();
  const {label:_,...missing}=url;expect(()=>parseOutput(missing)).toThrow();
 });
 it('does not trust outputs merely because the run identity matches',()=>{
  const terminal=raw('en',93);
  expect(()=>parseRun({run:{...terminal.run,payload:{...terminal.run.payload,outputs:[{...mixed('en'),content:'tampered'}]}}},d,w,'en')).toThrow();
  expect(()=>parseRun({run:{...terminal.run,payload:{...terminal.run.payload,outputs:[url]}}},d,w,'en')).toThrow();
  expect(()=>parseRun({run:{...terminal.run,payload:{...terminal.run.payload,outputs:[]}}},d,w,'en')).toThrow();
  expect(()=>parseDefinition({...rawDef,outputDefinitions:rawDef.outputDefinitions.slice(1)})).toThrow();
  expect(()=>parseRun(raw('en',93),d,w,'es')).toThrow();
 });
 it('checks mutation recovery and locale semantics without replay',()=>{
  const root=parseRun(raw('en'),d,w,'en'),terminal=parseRun(raw('es',93),d,w,'es');
  const i=makeIntent(root,'choose',104);expect(outcome(i,terminal,d)).toBe('expected');
  expect(outcome(i,parseRun(raw('es'),d,w,'es'),d)).toBe('unchanged');
  expect(compareExecution(root,terminal)).toBe('changed');
  expect(compareExecution(root,{...root,edges:root.edges.slice(1)})).toBe('inconsistent');
  const j={w,checksum:d.checksum,intent:i};expect(parseJournal(JSON.parse(JSON.stringify(j)))).toEqual(j);
 });
 it('derives graph terminal type captions from declarations, stable layout for each breakpoint',()=>{
  for(const narrow of [false,true]){
   const en=presentation(d,'en',narrow),es=presentation(d,'es',narrow);
   expect(en.layout).toEqual(es.layout);
   expect(en.didactic?.localized?.nodeTitles[93]).toBe('mixed');
   expect(en.didactic?.localized?.edgeIdsOnly).toBe(true);
  }
  expect(liveGraph(d,parseRun(raw('es',92),d,w,'es')).session?.nodeId).toBe(92);
 });
});

describe('B03 didactic history and source',()=>{
 it('one root visit, one traversed edge and one terminal entry for each actual output',()=>{
  expect(activity(d,parseRun(raw('en'),d,w,'en'),'en').map(e=>[e.kind,e.id,e.ordinal])).toEqual([['root',10,1]]);
  for(const node of [90,91,92,93]){
   const en=activity(d,parseRun(raw('en',node),d,w,'en'),'en');
   const es=activity(d,parseRun(raw('es',node),d,w,'es'),'es');
   expect(en.map(e=>[e.kind,e.id,e.ordinal])).toEqual([['terminal',node,3],['edge',node+11,2],['root',10,1]]);
   expect(es.map(e=>[e.kind,e.id,e.ordinal])).toEqual(en.map(e=>[e.kind,e.id,e.ordinal]));
   expect(en[0]?.detail).toContain('The SDK returns an output of type '+d.outputDefinitions.find(o=>o.nodeId===node)!.type);
   expect(es[1]?.detail).toContain('Label de la definición');
  }
 });
 it('explains neutral URL and fallback without pretending that an output was consumed',()=>{
  const rows=activity(d,parseRun(raw('es',91),d,w,'es'),'es');
  expect(rows[0]?.detail).toContain('neutra de idioma y sin label');
  expect(rows[0]?.detail).toContain('La aplicación proporciona el texto');
 });
 it('retains exact source and rejects altered output declarations even with matching envelope',()=>{
  const fixture={graph_code:d.graphCode,graph_id:62103,graph_version:d.graphRevision,root_node_id:d.rootNodeId,strict_validation:true,default_lang:'en',allowed_langs:['en','es'],conditions:[],
   nodes:d.graph.nodes,edges:d.graph.edges,metadata:d.metadata.map(({nodeId,...m})=>({node_id:nodeId,...m})),labels:d.labels.map(({edgeId,...l})=>({edge_id:edgeId,...l})),
   outputs:d.outputDefinitions.map(({nodeId,...o})=>({node_id:nodeId,...o}))};
  const json=JSON.stringify(fixture,null,2)+'\n',dsl='flow terminal-outputs {}\n';
  const response={graphCode:d.graphCode,graphRevision:d.graphRevision,checksum:d.checksum,json,dsl};
  expect(parseSource(response,d)).toEqual({json,dsl});
  expect(()=>parseSource({...response,checksum:hex('f',64)},d)).toThrow();
  expect(()=>parseSource({...response,json:JSON.stringify({...fixture,outputs:fixture.outputs.map((o,i)=>i===0?{...o,label:'incorrect'}:o)})},d)).toThrow();
  expect(()=>parseSource({...response,json:JSON.stringify({...fixture,outputs:fixture.outputs.slice(1)})},d)).toThrow();
  expect(()=>parseSource({...response,dsl:''},d)).toThrow();
 });
});
