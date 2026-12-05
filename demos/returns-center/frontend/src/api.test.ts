import {describe,it,expect} from 'vitest';
import {parsePayload,parseCandidate,parseCase,selectable,singleAvailable,type CaseView} from './api';
const edges=[{id:101,availability:'available',enabled:true,labels:[{text:'Continue'}]},{id:102,availability:'blocked',enabled:false,disabled_reason:'context_value_failed',labels:[{text:'Other'}]}];
const payload={type:'node',nodeId:10,title:'Reason',edges};
const c={caseId:'a'.repeat(32),revision:'b'.repeat(64),graphCode:'returns-center',simulationClock:'2026-11-20T12:00:00Z',currency:'EUR',order:{id:'RC-1042',deliveredAt:'2026-11-12T12:00:00Z'},item:{id:'1042-A',name:{en:'Item',es:'Artículo'},sku:'SKU',price_minor:8900,quantity:1,artwork:'headphones'},state:{nodeId:10,isTerminal:false,context:{order_id:'RC-1042'},history:{nodes:[10],edges:[]},graphVersion:'1.0.0'},payload};
describe('Returns presentation contract',()=>{
 it('uses explicit available state rather than recomputing predicates',()=>{
  const p=parsePayload(payload);expect(singleAvailable(p)?.id).toBe(101);
  expect(selectable({id:3,availability:'pending',enabled:true,label:'Pending'})).toBe(false);
  expect(selectable({id:4,enabled:true,label:'Unknown'})).toBe(false);
 });
 it('keeps labels and actual blocked reason',()=>{
  const p=parsePayload(payload);expect(p.edges[1]).toMatchObject({id:102,label:'Other',availability:'blocked',disabledReason:'context_value_failed'});
 });
 it('rejects mismatched candidate identity and reason',()=>{
  const view=parseCase({case:c})!;
  const value={caseId:c.caseId,revision:c.revision,provenance:'candidate-preview',candidate:{reason:'changed_mind'},payload};
  expect(parseCandidate(value,view,'changed_mind').payload.nodeId).toBe(10);
  expect(()=>parseCandidate({...value,revision:'c'.repeat(64)},view,'changed_mind')).toThrow();
  expect(()=>parseCandidate(value,view,'defective')).toThrow();
 });
 it('rejects inconsistent session/payload identities',()=>{
  expect(()=>parseCase({case:{...c,state:{...c.state,nodeId:20}}})).toThrow();
  expect(()=>parseCase({case:{...c,graphCode:'foreign'}})).toThrow();
  expect(parseCase({case:null})).toBeNull();
 });
});

import {blockedExplanation} from './copy';
describe('localized blocked descriptions',()=>{
 it('uses observed blocked status and stable reason, never fixture-derived rules',()=>{
   const e={id:601,availability:'blocked' as const,disabledReason:'context_value_failed',label:'Replacement'};
   expect(blockedExplanation(e,'es','1.0.0')).toBe('No hay sustitución disponible para este artículo.');
   expect(blockedExplanation(e,'en','2.0.0')).toBe('This option is not available for this request.');
   expect(blockedExplanation({...e,availability:'available'},'en','1.0.0')).toBeUndefined();
   expect(blockedExplanation({...e,disabledReason:'unknown'},'es','1.0.0')).toBe('Esta opción no está disponible para esta solicitud.');
 });
});
