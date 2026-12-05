import {describe,it,expect} from 'vitest';
import {confirmed,decodeIntent,nextIntent,needsAck} from './recovery';
import {parseResult,expired,type CaseView,type Edge,type Result} from './api';
const service={id:'oil-service',name:{en:'Oil service',es:'Aceite'},description:{en:'Service',es:'Servicio'},duration_minutes:45};
const createdAt=Date.parse('2026-12-31T23:59:59Z')/1000;
const slotId='D2-0900',epoch=Date.parse('2027-01-02T09:00:00Z')/1000;
const slots=Array.from({length:4},(_,dayOffset)=>['09:00','11:00','15:00'].map(timeUtc=>{
 const date=new Date(Date.UTC(2026,11,31+dayOffset)).toISOString().slice(0,10);
 return {id:'D'+dayOffset+'-'+timeUtc.replace(':',''),dayOffset,date,timeUtc,startEpoch:Date.parse(date+'T'+timeUtc+':00Z')/1000,offered:true};
})).flat();
const root={caseId:'a'.repeat(32),revision:'b'.repeat(64),graphCode:'booking-assistant',service,createdAt,
 agenda:{timezone:'UTC',anchorDate:'2026-12-31',slots},
 state:{nodeId:10,isTerminal:false,graphVersion:'1.0.0',context:{service_code:'oil-service',slot_id:'',slot_start_epoch:0,slot_service_available:false,lead_seconds:-1,slot_reselected:false},history:{nodes:[10],edges:[]}},
 payload:{type:'node',nodeId:10,title:'Choose',edges:[{id:101,from:10,to:20,label:'Select',availability:'blocked'},{id:102,from:10,to:92,label:'Cancel',availability:'available'},{id:103,from:10,to:91,label:'Close expired',availability:'blocked'}]}};
const decode=(v:unknown)=>parseResult({case:v,recovery:null,serverNow:createdAt});
const moved={...root,revision:'c'.repeat(64),state:{...root.state,nodeId:20,history:{nodes:[10,20],edges:[101]},context:{...root.state.context,slot_id:slotId,slot_start_epoch:epoch,slot_service_available:true,lead_seconds:86400}},payload:{type:'node',nodeId:20,title:'Review',edges:[{id:201,from:20,to:90,label:'Confirm',availability:'available'}]}};
const w='d'.repeat(32);
describe('Booking presentation and intent interlock',()=>{
 it('validates anchored dates across the year and separates candidate from committed facts',()=>{
  const c=decode(root).case!;expect(c.agenda.slots[3]?.date).toBe('2027-01-01');expect(c.state.context.slot_id).toBe('');
  expect(decode(moved).case?.state.context.slot_id).toBe(slotId);
  expect(()=>decode({...moved,state:{...moved.state,context:{...moved.state.context,slot_start_epoch:epoch+1}}})).toThrow();
 });
 it('uses motor availability, not elapsed time, to identify an expired window',()=>{
  expect(expired(decode(root).case!)).toBe(false);
  const response={...root,payload:{...root.payload,edges:root.payload.edges.map(e=>e.id===103?{...e,availability:'available'}:e)}};
  expect(expired(decode(response).case!)).toBe(true);
 });
 it('requires exact new revision, history, target and slot for lost-response confirmation',()=>{
  const c=decode(root).case!,edge=c.payload.edges[0]!,i=nextIntent(w,c,edge,slotId);
  expect(confirmed(i,decode(moved))).toBe(true);
  expect(confirmed(i,decode(root))).toBe(false);
  expect(confirmed(i,{...decode(moved),recovery:'transition_uncertain'})).toBe(false);
  expect(confirmed(i,decode({...moved,caseId:'e'.repeat(32)}))).toBe(false);
  expect(confirmed(i,decode({...moved,state:{...moved.state,context:{...moved.state.context,slot_id:'D3-0900',slot_start_epoch:Date.parse('2027-01-03T09:00:00Z')/1000}}}))).toBe(false);
  expect(decodeIntent(i)).toEqual(i);
  expect(decodeIntent({...i,workspaceId:'forged'})).toBeNull();
 });
 it('does not settle reset from empty case or infer confirmation from generic read failure',()=>{
  const r={case:null,recovery:null,serverNow:createdAt} as Result;
  expect(confirmed({workspaceId:w,kind:'reset'},r)).toBe(false);
  expect(confirmed({workspaceId:w,kind:'start',serviceId:'oil-service'},{...r,recovery:'case_reconciliation_required'})).toBe(false);
  expect(needsAck({workspaceId:w,kind:'start',serviceId:'oil-service'},r)).toBe(true);
 });
});
