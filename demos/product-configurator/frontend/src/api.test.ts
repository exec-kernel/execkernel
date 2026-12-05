import {describe,it,expect} from 'vitest';
import {parseCase,parseCatalog,parsePreview,selectable} from './api';
import {decodePending,reconciled} from './recovery';
const name={en:'Part',es:'Pieza'};
const part={id:'cpu-l4',name,price_minor:16000,spec:{socket:'L4',cores:8}};
const catalog=parseCatalog({schema_version:1,currency:'EUR',base_bundle:{name,price_minor:24000},profiles:[{id:'development',name,description:name}],budgets_minor:[100000],components:{cpu:[part],board:[],ram:[],gpu:[],psu:[]}});
const raw={caseId:'a'.repeat(32),revision:'b'.repeat(64),graphCode:'product-configurator',currency:'EUR',profileId:'development',budgetMinor:100000,category:'cpu',configuration:{selected:{},baseBundle:catalog.base_bundle,totalMinor:24000,remainingMinor:76000},state:{nodeId:10,isTerminal:false,context:{profile:'development',budget_minor:100000,total_minor:24000,remaining_minor:76000},history:{nodes:[10],edges:[]},graphVersion:'1.0.0'},payload:{type:'node',nodeId:10,title:'Choose CPU',edges:[{id:101,availability:'blocked',enabled:false,labels:[{text:'Core L4'}]}]}};
const c=parseCase({case:raw})!;
const preview={caseId:c.caseId,revision:c.revision,nodeId:10,category:'cpu',provenance:'candidate-preview',options:[{sku:part.id,edge:{id:101,availability:'available',enabled:true,labels:[{text:'Core L4'}]},candidate:{choice:part.id,cpu_id:part.id,total_minor:40000,remaining_minor:60000},projectedTotalMinor:40000,projectedRemainingMinor:60000,deltaMinor:16000}]};
describe('Configurator presentation contracts',()=>{
 it('uses candidate availability, not the no-candidate edge status',()=>{
  expect(selectable(c.payload.edges[0]!)).toBe(false);
  expect(selectable(parsePreview(preview,c,catalog).options[0]!.edge)).toBe(true);
 });
 it('rejects stale, foreign or mismatched candidate data',()=>{
  expect(()=>parsePreview({...preview,revision:'c'.repeat(64)},c,catalog)).toThrow();
  expect(()=>parsePreview({...preview,category:'gpu'},c,catalog)).toThrow();
  expect(()=>parsePreview({...preview,options:[]},c,catalog)).toThrow();
  expect(()=>parsePreview({...preview,options:[{...preview.options[0],deltaMinor:1}]},c,catalog)).toThrow();
 });
 it('rejects inconsistent saved totals and state',()=>{
  expect(()=>parseCase({case:{...raw,configuration:{...raw.configuration,totalMinor:1}}})).toThrow();
  expect(()=>parseCase({case:{...raw,state:{...raw.state,nodeId:20}}})).toThrow();
 });
 it('blocks unknown, pending or explicitly disabled options',()=>{
  expect(selectable({id:1,label:'p',availability:'pending',enabled:true})).toBe(false);
  expect(selectable({id:1,label:'p',enabled:true})).toBe(false);
  expect(selectable({id:1,label:'p',availability:'available',enabled:false})).toBe(false);
 });
 it('retains tab uncertainty on unchanged state, clears only with confirmed progress or workspace change',()=>{
  const p=decodePending({operation:'next',baseline:c.caseId+':'+c.revision,workspaceId:'d'.repeat(32),unknownStart:false})!;
  expect(reconciled(p,{case:c},p.workspaceId)).toBe(false);
  expect(reconciled(p,{case:{...c,revision:'e'.repeat(64)}},p.workspaceId)).toBe(true);
  expect(reconciled({...p,operation:'reset'},{case:null},p.workspaceId)).toBe(false);
  expect(reconciled(p,{case:null},'f'.repeat(32))).toBe(true);
 });
});

import {blockedExplanation} from './copy';
describe('block explanation',()=>{
 it('explains an observed rule family without inferring a particular failing fact',()=>{
  const edge={id:701,label:'GPU',availability:'blocked' as const,disabledReason:'context_value_failed'};
  expect(blockedExplanation(edge,70,'1.0.0','en')).toBe('A workload, existing PSU or GPU replacement constraint is not met.');
  expect(blockedExplanation({...edge,disabledReason:'unknown'},70,'1.0.0','es')).toBe('El motor ha bloqueado esta opción.');
  expect(blockedExplanation({...edge,availability:'available'},70,'1.0.0','en')).toBeUndefined();
  expect(blockedExplanation(edge,70,'2.0.0','en')).toBe('This option is blocked by the engine.');
 });
});
