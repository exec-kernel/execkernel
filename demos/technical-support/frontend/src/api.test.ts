import {describe,it,expect} from 'vitest';
import {parseResult,selectable} from './api';
import {diagnosticRows,transcript} from './presentation';
const scenario={id:'device-persistent',name:{en:'Device issue',es:'Incidencia'},description:{en:'Example',es:'Ejemplo'}};
const root={caseId:'a'.repeat(32),revision:'b'.repeat(64),graphCode:'technical-support',scenario,
 state:{nodeId:10,isTerminal:false,context:{scenario_id:scenario.id,scope:'device',wifi_connected:false,operator_incident:false,router_online:true,dns_ok:true,connection_restored:false},history:{nodes:[10],edges:[]},graphVersion:'1.0.0'},
 payload:{type:'node',nodeId:10,title:'Where is the problem?',edges:[{id:101,availability:'available',enabled:true,label:'One device'},{id:102,availability:'blocked',enabled:false,label:'Several devices'}]}};
describe('Support frontend contract',()=>{
 it('decodes only explicit recovery variants and matching case identities',()=>{
   expect(parseResult({case:null,recovery:'start_uncertain'}).recovery).toBe('start_uncertain');
   expect(()=>parseResult({case:null,recovery:'transition_uncertain'})).toThrow();
   expect(()=>parseResult({case:root,recovery:'delete_uncertain'})).toThrow();
   expect(()=>parseResult({case:{...root,graphCode:'other'},recovery:null})).toThrow();
   expect(()=>parseResult({case:{...root,state:{...root.state,nodeId:20}},recovery:null})).toThrow();
 });
 it('never selects blocked, pending or unknown edges',()=>{
   expect(selectable({id:1,label:'a',availability:'available'})).toBe(true);
   expect(selectable({id:1,label:'a',availability:'available',enabled:false})).toBe(false);
   expect(selectable({id:1,label:'a',availability:'pending',enabled:true})).toBe(false);
   expect(selectable({id:1,label:'a',enabled:true})).toBe(false);
 });
 it('does not present unperformed fixture facts as checked',()=>{
   const c=parseResult({case:root,recovery:null}).case!;
   expect(diagnosticRows(c,'en').every(r=>r.status==='unknown')).toBe(true);
   const visited=parseResult({case:{...root,state:{...root.state,nodeId:20,history:{nodes:[10,20],edges:[101]}},payload:{type:'node',nodeId:20,edges:[]}},recovery:null}).case!;
   const rows=diagnosticRows(visited,'en');
   expect(rows.find(r=>r.key==='scope')?.value).toBe('One device');
   expect(rows.find(r=>r.key==='wifi')?.status).toBe('unknown');
   expect(rows.find(r=>r.key==='dns')?.status).toBe('unknown');
 });
 it('uses graph labels only when edge endpoints agree with committed history',()=>{
   const c=parseResult({case:{...root,state:{...root.state,nodeId:20,history:{nodes:[10,20],edges:[101]}},payload:{type:'node',nodeId:20,edges:[]}},recovery:null}).case!;
   const graph={nodes:[{id:10,isTerminal:false},{id:20,isTerminal:false}],edges:[{id:101,fromNode:10,toNode:20}],labels:[{edgeId:101,lang:'es',text:'Un dispositivo'}]};
   expect(transcript(c,graph,'es')[0]?.label).toBe('Un dispositivo');
   expect(transcript(c,{...graph,edges:[{id:101,fromNode:20,toNode:10}]},'es')[0]?.label).toBe('#101');
   expect(transcript(c,null,'en')[0]?.label).toBe('#101');
 });
});

import {decodePending,reconciled} from './recovery';
describe('tab recovery journal',()=>{
 const pending={operation:'start' as const,baseline:null,workspaceId:'c'.repeat(32),unknownStart:true};
 const absent={case:null,recovery:null} as const;
 it('validates a non-secret persisted intent and rejects malformed input',()=>{
  expect(decodePending(pending)).toEqual(pending);expect(decodePending({...pending,workspaceId:'bad'})).toBeNull();
 });
 it('does not treat an empty read or unchanged workspace as successful start/reset',()=>{
  expect(reconciled(pending,absent,pending.workspaceId)).toBe(false);
  expect(reconciled({...pending,operation:'reset'},absent,pending.workspaceId)).toBe(false);
  expect(reconciled({...pending,operation:'reset'},absent,'d'.repeat(32))).toBe(true);
  expect(reconciled(pending,{case:null,recovery:'start_uncertain'},pending.workspaceId)).toBe(true);
 });
});
