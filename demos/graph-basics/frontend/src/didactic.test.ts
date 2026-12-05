import {describe,it,expect} from 'vitest';
import {activity} from './didactic';
import {parseSource,type Definition,type Run} from './api';
import {codeTokens} from '../shared/ui/code-tokens';
const hash='a'.repeat(64);
const d:Definition={graphCode:'graph-basics',graphRevision:'1.0.0',checksum:hash,rootNodeId:10,graph:{
 nodes:[{id:10,isTerminal:false},{id:20,isTerminal:false},{id:90,isTerminal:true},{id:91,isTerminal:true}],
 edges:[{id:101,fromNode:10,toNode:20},{id:102,fromNode:10,toNode:91},{id:201,fromNode:20,toNode:90},{id:202,fromNode:20,toNode:91}],labels:[]}};
function run(nodes:number[],edges:number[]):Run{
 const nodeId=nodes.at(-1)!;
 return {workspaceId:'a'.repeat(32),runId:'b'.repeat(32),revision:hash,title:'test',
 state:{nodeId,isTerminal:nodeId>=90,history:{nodes,edges}},edges:d.graph.edges.filter(e=>e.fromNode===nodeId).map(e=>({id:e.id,from:e.fromNode,to:e.toNode,label:'test',availability:'available',enabled:true}))};
}
describe('B01 didactic evidence',()=>{
 it('reconstructs the root, followed by actual nodes and edges, latest first',()=>{
  const r=run([10,20,90],[101,201]);
  expect(activity(d,r,'en').map(x=>[x.kind,x.id,x.ordinal])).toEqual([['terminal',90,5],['edge',201,4],['node',20,3],['edge',101,2],['root',10,1]]);
  expect(activity(d,r,'es')[1]?.detail).toContain('del nodo #20 al nodo #90');
  expect(activity(d,r,'en')[2]?.detail).toContain('In the definition, #201, #202');
 });
 it('uses the current reported edges, not invented historical availability',()=>{
  const r=run([10,20],[101]);
  expect(activity(d,r,'es')[0]?.detail).toContain('informa como disponibles #201, #202');
  expect(activity(d,r,'es').at(-1)?.detail).toContain('En la definición salen de él #101, #102');
 });
 it('does not invent a node 20 visit on the direct path, and reset is only the root',()=>{
  expect(activity(d,run([10,91],[102]),'en').map(x=>x.id)).toEqual([91,102,10]);
  expect(activity(d,run([10,20,91],[101,202]),'es').map(x=>x.id)).toEqual([91,202,20,101,10]);
  expect(activity(d,run([10],[]),'es').map(x=>x.id)).toEqual([10]);
 });
 it('accepts exact source text and rejects mismatching identity',()=>{
  const json='{"graph_code":"graph-basics","graph_version":"1.0.0","root_node_id":10}\n';
  const raw={graphCode:d.graphCode,graphRevision:d.graphRevision,checksum:d.checksum,json,dsl:'flow graph-basics {}\n'};
  expect(parseSource(raw,d)).toEqual({json,dsl:raw.dsl});
  expect(()=>parseSource({...raw,checksum:'b'.repeat(64)},d)).toThrow();
  expect(()=>parseSource({...raw,json:json.replace('10','20')},d)).toThrow();
  expect(()=>parseSource({...raw,dsl:''},d)).toThrow();
 });
 it('syntax tokens retain all text verbatim, including quotes and whitespace',()=>{
  for(const [lang,text] of [['json','{\n  "lang": "es", "title": "Nodo raíz \\"10\\"", "id": 10, "ok": true\n}\n'],['flowdsl','flow graph-basics {\n  node 10 root { title "Nodo raíz" }\n  edge 101: 10 -> 20\n}\n']] as const){
   const tokens=codeTokens(text,lang);
   expect(tokens.map(t=>t.text).join('')).toBe(text);
   expect(tokens.some(t=>t.kind==='string')).toBe(true);
   expect(tokens.some(t=>t.kind==='number')).toBe(true);
  }
 });
});
