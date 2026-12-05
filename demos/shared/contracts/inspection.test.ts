import {describe,it,expect} from 'vitest';
import {parseInspection,projectSession,parseGraph,edgeLabel} from './inspection';
const graph={nodes:[{id:0,isTerminal:false},{id:-1,isTerminal:true}],edges:[{id:-2,fromNode:0,toNode:-1}],labels:[{edgeId:-2,lang:'en',text:'Continue',extras:{secret:'private'}},{edgeId:-2,lang:'es',text:'Continuar'}]};
describe('inspector contract',()=>{
 it('keeps graph structure and leaves unavailable session absent',()=>{
   const m=parseInspection({mode:'remote',graphCode:'sample',provenance:'sdk-inspect',graph},[]);
   expect(m.session).toBeUndefined();expect(m.graph.nodes[0]?.id).toBe(0);
   expect(edgeLabel(m.graph,-2,'es')).toBe('Continuar');
   expect(JSON.stringify(m)).not.toContain('private');
 });
 it('projects real-shaped SDK context/history/availability without guessing metadata',()=>{
   const m=parseInspection({mode:'local',graphCode:'sample',provenance:'isolated-sample',graph,state:{nodeId:0,isTerminal:false,context:{score:15,secret:'hidden'},history:{nodes:[0],edges:[]},sessionId:'private-session'},payload:{nodeId:0,title:'Test',edges:[{id:-2,availability:'blocked',enabled:false,disabledReason:'condition'}]}},['score']);
   expect(m.session?.edges?.[0]?.availability).toBe('blocked');
   expect(m.session?.context).toEqual({score:15});
   expect(m.session?.graphVersion).toBeUndefined();
   expect(JSON.stringify(m)).not.toMatch(/private-session|hidden/);
 });
 it('supports remote snake case and does not guess an ambiguous legacy history',()=>{
   const s=projectSession({current_node:-1,is_terminal:true,graph_version:'1.0',history:[-2],context:{}},{type:'terminal',nodeId:-1,outputs:[{type:'content',content:'Done'}]},[]);
   expect(s.history).toBeUndefined();expect(s.graphVersion).toBe('1.0');expect(s.outputs?.[0]?.content).toBe('Done');
 });
 it('rejects broken graph and mismatched payload or terminal identity',()=>{
   expect(()=>parseGraph({...graph,edges:[{id:1,fromNode:0,toNode:9}]})).toThrow();
   expect(()=>projectSession({nodeId:0,isTerminal:false},{nodeId:-1,edges:[]},[])).toThrow();
   expect(()=>parseInspection({mode:'remote',graphCode:'sample',provenance:'active-session',graph,state:{nodeId:0,isTerminal:true},payload:{nodeId:0,outputs:[]}},[])).toThrow();
 });
});
