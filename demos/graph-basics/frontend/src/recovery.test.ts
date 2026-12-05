import {describe,it,expect} from 'vitest';
import {makeIntent,outcome,parseJournal} from './recovery';
import {edgeObservation,liveGraph} from './liveGraph';
import type {Definition,Run} from './api';
const hex=(c:string,n:number)=>c.repeat(n);
const w={workspaceId:hex('a',32),expiresAt:2000000000};
const d:Definition={graphCode:'graph-basics',graphRevision:'1.0.0',checksum:hex('b',64),rootNodeId:10,
 graph:{nodes:[{id:10,isTerminal:false},{id:20,isTerminal:false},{id:91,isTerminal:true}],edges:[{id:101,fromNode:10,toNode:20},{id:102,fromNode:10,toNode:91}],labels:[]}};
const root:Run={workspaceId:w.workspaceId,runId:hex('c',32),revision:hex('d',64),state:{nodeId:10,isTerminal:false,history:{nodes:[10],edges:[]}},title:'Root node',edges:[{id:101,from:10,to:20,label:'Go to node 20',availability:'available',enabled:true}]};
const next:Run={...root,revision:hex('e',64),state:{nodeId:20,isTerminal:false,history:{nodes:[10,20],edges:[101]}},title:'Ordinary node',edges:[]};
describe('B01 mutation reconciliation',()=>{
 it('requires the exact expected edge, destination, run identity, revision and history',()=>{
  const i=makeIntent(root,'choose',101);
  expect(outcome(i,next,d)).toBe('expected');
  expect(outcome(i,root,d)).toBe('unchanged');
  expect(outcome(i,{...next,runId:hex('f',32)},d)).toBe('diverged');
  expect(outcome(i,{...next,workspaceId:hex('f',32)},d)).toBe('diverged');
  expect(outcome(i,{...next,revision:root.revision},d)).toBe('diverged');
  expect(outcome(i,{...next,state:{nodeId:91,isTerminal:true,history:{nodes:[10,91],edges:[102]}}},d)).toBe('diverged');
  expect(()=>makeIntent(root,'choose',102)).toThrow();
 });
 it('accepts only a new root run in the same workspace as the expected reset observation',()=>{
  const i=makeIntent(next,'reset');
  expect(outcome(i,{...root,runId:hex('f',32)},d)).toBe('expected');
  expect(outcome(i,next,d)).toBe('unchanged');
  expect(outcome(i,root,d)).toBe('diverged');
  expect(outcome(i,{...root,workspaceId:hex('f',32),runId:hex('e',32)},d)).toBe('diverged');
 });
 it('validates the durable pending intent before using it',()=>{
  const j={w,checksum:d.checksum,intent:makeIntent(root,'choose',101)};
  expect(parseJournal(JSON.parse(JSON.stringify(j)))).toEqual(j);
  expect(()=>parseJournal({...j,w:{...w,workspaceId:hex('f',32)}})).toThrow();
  expect(()=>parseJournal({...j,intent:{...j.intent,before:{...j.intent.before,nodes:[]}}})).toThrow();
 });
 it('distinguishes historical traversal and actual availability; absence is unknown',()=>{
  expect(edgeObservation(root,101)).toEqual({availability:'available',traversed:false});
  expect(edgeObservation(next,101)).toEqual({availability:'unknown',traversed:true});
  expect(edgeObservation(root,102)).toEqual({availability:'unknown',traversed:false});
  expect(liveGraph(d,next).session?.history).toEqual(next.state.history);
  expect(liveGraph(d,undefined).session).toBeUndefined();
 });
});
