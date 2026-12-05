import {describe,it,expect} from 'vitest';
import {parseDefinition,parseWorkspace,parseRun} from './api';
const hex=(n:number)=>'a'.repeat(n);
const definition={graphCode:'graph-basics',graphRevision:'1.0.0',rootNodeId:10,checksum:hex(64),
 nodes:[{id:10,isTerminal:false},{id:20,isTerminal:false},{id:90,isTerminal:true},{id:91,isTerminal:true}],
 edges:[{id:101,fromNode:10,toNode:20},{id:102,fromNode:10,toNode:91},{id:201,fromNode:20,toNode:90},{id:202,fromNode:20,toNode:91}],
 labels:[]};
const w=parseWorkspace({app:'graph-basics',workspaceId:hex(32),expiresAt:2000000000});
const d=parseDefinition(definition);
const raw={run:{workspaceId:w.workspaceId,runId:'b'.repeat(32),revision:'c'.repeat(64),graphCode:d.graphCode,graphRevision:d.graphRevision,definitionChecksum:d.checksum,
 state:{nodeId:10,isTerminal:false,history:{nodes:[10],edges:[]}},
 payload:{nodeId:10,title:'Root node',type:'node',edges:[{id:101,from:10,to:20,availability:'available',enabled:true,labels:[{text:'Go to node 20'}]}],outputs:[]}}};
describe('B01 definition and run projection',()=>{
 it('projects observed SDK state and transitions',()=>{
  expect(parseRun(raw,d,w)).toMatchObject({state:{nodeId:10,isTerminal:false,history:{nodes:[10],edges:[]}},edges:[{id:101,from:10,to:20,label:'Go to node 20'}]});
 });
 it('rejects identity, definition, checksum and topology mismatches',()=>{
  expect(()=>parseDefinition({...definition,rootNodeId:91})).toThrow();
  expect(()=>parseWorkspace({app:'playground',workspaceId:hex(32),expiresAt:1})).toThrow();
  for(const patch of [{workspaceId:'d'.repeat(32)},{graphRevision:'2.0.0'},{definitionChecksum:'f'.repeat(64)}])expect(()=>parseRun({run:{...raw.run,...patch}},d,w)).toThrow();
 });
 it('does not invent eligibility or accept impossible history',()=>{
  expect(()=>parseRun({run:{...raw.run,state:{...raw.run.state,history:{nodes:[10,20,10],edges:[101,101]}}}},d,w)).toThrow();
  expect(()=>parseRun({run:{...raw.run,payload:{...raw.run.payload,edges:[{...raw.run.payload.edges[0],from:20}]}}},d,w)).toThrow();
 });
 it('accepts actual output-free terminal, not an outgoing edge',()=>{
  const terminal={run:{...raw.run,state:{nodeId:91,isTerminal:true,history:{nodes:[10,91],edges:[102]}},payload:{nodeId:91,type:'terminal',title:'Terminal 91',edges:[],outputs:[]}}};
  expect(parseRun(terminal,d,w).state.isTerminal).toBe(true);
  expect(()=>parseRun({run:{...terminal.run,payload:{...terminal.run.payload,edges:raw.run.payload.edges}}},d,w)).toThrow();
 });
});
