import {describe,it,expect} from 'vitest';
import {candidate,parseContext,parseDefinition,parseRun,parseDelivery,parseSource,sourceReference,sourceFiles,notTriggered,unobserved,compareRun,url,event,nodes,edgeIds,keys,type Run,type Workspace} from './api';
import {makeIntent,outcome,parseJournal,toDraft} from './recovery';
import {codeTokens} from '../shared/ui/code-tokens';
import {activity} from './didactic';

const hex=(c:string,n=64)=>c.repeat(n);
const w:Workspace={workspaceId:hex('1',32),expiresAt:2000000000};
const choices={product:['monitor-27','keyboard','mouse'],warehouse:['valencia','madrid','barcelona'],priority:['standard','urgent']} as const;
const md=nodes.flatMap((id,step)=>['en','es'].map(lang=>({nodeId:id,lang,title:'Node '+id,subtitle:null,description:null,extras:step===2?null:{inputs:keys.slice(step*2,step*2+2).map(key=>key==='quantity'?{key,type:'number',label:'Quantity',min:1,max:100,step:1}:{key,type:'select',label:key,options:choices[key].map(value=>({value,label:value}))})}})));
const labels=edgeIds.flatMap(edgeId=>['en','es'].map(lang=>({edgeId,lang,text:'Continue'})));
const rawDef={graphCode:'webhook-lab',graphRevision:'1.0.0',checksum:hex('a'),rootNodeId:10,nodes:nodes.map(id=>({id,isTerminal:id===90})),edges:edgeIds.map((id,i)=>({id,fromNode:nodes[i],toNode:nodes[i+1]})),labels,metadata:md,conditions:[],initialContext:[],webhook:{nodeId:90,event,url}};
const d=parseDefinition(rawDef);
const product={product:'monitor-27',quantity:4},dispatch={warehouse:'valencia',priority:'urgent'},context={...product,...dispatch};
const body=(c=context,id=hex('2',32))=>JSON.stringify({event,version:'1.0',graph:'webhook-lab',graph_version:'1.0.0',event_id:hex('c'),runtime_event_id:hex('d'),operation_id:hex('e',32),timestamp:'2026-12-03T00:00:00Z',session_id:id,context_scope:'result',context:c,node_id:90,outputs:[],subscription_id:hex('f'),delivery_id:hex('a')});
const received=(c=context,id=hex('2',32))=>({status:'received',attemptsObserved:1,request:{method:'POST',url,contentType:'application/json',body:body(c,id)},httpStatus:200,receivedBody:body(c,id)});
function envelope(step:number,delivery:unknown=step===2?received():notTriggered,lang:'en'|'es'='en',id='2',rev='3',c:unknown=step===0?[]:step===1?product:context){
 const nodeId=nodes[step]!,m=md.find(m=>m.nodeId===nodeId&&m.lang===lang)!;
 return {run:{workspaceId:w.workspaceId,runId:hex(id,32),revision:hex(rev),graphCode:'webhook-lab',graphRevision:'1.0.0',definitionChecksum:d.checksum,lang,state:{nodeId,isTerminal:step===2,history:{nodes:nodes.slice(0,step+1),edges:edgeIds.slice(0,step),overflow_policy:'preserve'},context:c},payload:{nodeId,type:step===2?'terminal':'node',title:m.title,subtitle:m.subtitle,description:m.description,extras:m.extras,edges:step===2?[]:[{id:edgeIds[step],from:nodeId,to:nodes[step+1],labels:[{text:'Continue'}],availability:'available',enabled:true}],outputs:[]},delivery}};
}
function run(step:number,delivery:unknown=step===2?received():notTriggered,id='2',rev='3',c?:unknown):Run{return parseRun(envelope(step,delivery,'en',id,rev,c),d,w,'en');}
describe('A03 typed contract',()=>{
 it('accepts fixed metadata and builds candidates with no implicit selection',()=>{
  const root=d.metadata.find(m=>m.nodeId===10&&m.lang==='en')!.inputs;
  expect(candidate({},root)).toBeUndefined();
  for(const quantity of ['0','101','1.5','-1','1e2',' 4'])expect(candidate({product:'monitor-27',quantity},root)).toBeUndefined();
  expect(candidate({product:'monitor-27',quantity:'4'},root)).toEqual(product);
  expect(candidate({product:'unknown',quantity:'4'},root)).toBeUndefined();
 });
 it('rejects altered hook, range, options, topology and missing locale',()=>{
  expect(()=>parseDefinition({...rawDef,webhook:{...rawDef.webhook,url:'https://elsewhere.test/'}})).toThrow();
  expect(()=>parseDefinition({...rawDef,metadata:md.slice(1)})).toThrow();
  const bad=structuredClone(rawDef);(bad.metadata[0]!.extras!.inputs[1] as any).max=101;expect(()=>parseDefinition(bad)).toThrow();
  const opt=structuredClone(rawDef);(opt.metadata[0]!.extras!.inputs[0] as any).options[0].value='unknown';expect(()=>parseDefinition(opt)).toThrow();
  expect(()=>parseDefinition({...rawDef,edges:rawDef.edges.slice(1)})).toThrow();
 });
 it('normalizes empty context and requires exactly confirmed step keys',()=>{
  expect(run(0).state.context).toEqual({});expect(run(1).state.context).toEqual(product);expect(run(2).state.context).toEqual(context);
  expect(()=>parseContext({product:'monitor-27',quantity:4,priority:'urgent'},1)).toThrow();
  expect(()=>run(2,received(), '2','3',{...context,quantity:101})).toThrow();
  expect(()=>run(1,received())).toThrow();
 });
 it('retains the received JSON exactly and separates observed requests from receipts',()=>{
  const d=received(),r=run(2,d);expect(r.delivery.receivedBody).toBe(d.receivedBody);
  const pretty=JSON.stringify(JSON.parse(d.receivedBody),null,2);expect(codeTokens(pretty,'json').map(t=>t.text).join('')).toBe(pretty);
  expect(codeTokens(d.receivedBody,'json').map(t=>t.text).join('')).toBe(d.receivedBody);
  expect(run(2,unobserved).delivery.attemptsObserved).toBeNull();
  expect(run(2,{...d,status:'rejected',httpStatus:503,receivedBody:null}).delivery.status).toBe('rejected');
  expect(run(2,{...d,status:'unconfirmed',httpStatus:null,receivedBody:null}).delivery.status).toBe('unconfirmed');
 });
 it('rejects forged, early, mismatched and malformed evidence',()=>{
  const r=received();
  for(const bad of [{...r,httpStatus:503},{...r,receivedBody:'{}'},{...r,attemptsObserved:0},{...r,status:'rejected',httpStatus:200,receivedBody:null},{...r,status:'unconfirmed',receivedBody:r.receivedBody},{...r,request:{...r.request,url:'https://outside.test'}},{...r,request:{...r.request,body:'{'}},{...r,request:{...r.request,body:body({...context,quantity:5})},receivedBody:body({...context,quantity:5})},{...r,request:{...r.request,body:body(context,hex('9',32))},receivedBody:body(context,hex('9',32))}])expect(()=>parseDelivery(bad,context,hex('2',32),true)).toThrow();
  expect(()=>parseDelivery(notTriggered,context,hex('2',32),true)).toThrow();
 });
 it('accepts only a valid receipt evolution at the same state revision',()=>{
  const waiting=run(2,unobserved),done=run(2);
  expect(compareRun(waiting,done)).toBe('same');
  expect(compareRun(done,waiting)).toBe('inconsistent');
  expect(compareRun(done,run(2,{...received(),status:'rejected',httpStatus:503,receivedBody:null}))).toBe('inconsistent');
  expect(compareRun(run(1),run(2,received(),'2','4'))).toBe('diverged');
 });
});
describe('A03 journal',()=>{
 it('distinguishes unchanged, exact expected and different context at the same target',()=>{
  const root=run(0),i=makeIntent(root,'choose',product);
  expect(outcome(i,root,d)).toBe('unchanged');
  expect(outcome(i,run(1,notTriggered,'2','4'),d)).toBe('expected');
  expect(outcome(i,run(1,notTriggered,'2','4',{...product,quantity:5}),d)).toBe('diverged');
  expect(toDraft(product)).toEqual({product:'monitor-27',quantity:'4'});
 });
 it('accepts a terminal with no receipt or a confirmed receipt as the expected committed transition',()=>{
  const before=run(1),i=makeIntent(before,'choose',dispatch);
  expect(outcome(i,run(2,unobserved,'2','4'),d)).toBe('expected');
  expect(outcome(i,run(2,received(),'2','4'),d)).toBe('expected');
 });
 it('same-revision receipt acquisition does not imply a reset; reset requires new identity',()=>{
  const before=run(2,unobserved),i=makeIntent(before,'reset');
  expect(outcome(i,run(2),d)).toBe('unchanged');
  expect(outcome(i,run(0,notTriggered,'5','6'),d)).toBe('expected');
  expect(outcome(i,run(0,notTriggered,'2','6'),d)).toBe('diverged');
  expect(outcome(makeIntent(run(2),'reset'),before,d)).toBe('inconsistent');
 });
 it('validates journal exact candidates, history and prior receipt',()=>{
  const j={w,checksum:d.checksum,intent:makeIntent(run(1),'choose',dispatch)};
  expect(parseJournal(j)).toEqual(j);
  expect(()=>parseJournal({...j,intent:{...j.intent,values:{...dispatch,quantity:2}}})).toThrow();
  expect(()=>parseJournal({...j,intent:{...j.intent,before:{...j.intent.before,delivery:received()}}})).toThrow();
  expect(()=>parseJournal({...j,intent:{...j.intent,before:{...j.intent.before,edges:[201]}}})).toThrow();
 });
});

describe('A03 C activity and source provenance',()=>{
 it('shows alternating confirmed nodes and edges with exact context values',()=>{
  const path=(step:number)=>activity(d,run(step),'en').map(e=>e.kind+':'+e.id);
  expect(path(0)).toEqual(['root:10']);expect(path(1)).toEqual(['node:20','edge:101','root:10']);
  expect(path(2)).toEqual(['delivery:90','terminal:90','edge:201','node:20','edge:101','root:10']);
  const rows=activity(d,run(2),'es');expect(rows[0]!.deliveryStatus).toBe('received');
  expect(rows[2]!.detail).toContain('warehouse = valencia · priority = urgent');
  expect(rows[4]!.detail).toContain('product = monitor-27 · quantity = 4');
  expect(rows[0]!.detail).toContain(String(new TextEncoder().encode(received().receivedBody).length)+' bytes');
 });
 it('does not infer an attempt or receipt from a terminal alone',()=>{
  expect(activity(d,run(2,unobserved),'en').map(e=>e.kind)).toEqual(['terminal','edge','node','edge','root']);
  for(const [status,httpStatus] of [['rejected',503],['unconfirmed',null],['unconfirmed',200]] as const){
   const observed=activity(d,run(2,{...received(),status,httpStatus,receivedBody:null}),'en');
   expect(observed.length).toBe(6);expect(observed[0]!.deliveryStatus).toBe(status);
   expect(observed[0]!.title).not.toContain('JSON received');expect(observed[0]!.detail).toContain('No matching acknowledgement');
  }
 });
 it('checks exact build fixture and projected definition before exposing source',()=>{
  const f=JSON.parse(sourceReference.fixture);
  const actual=parseDefinition({graphCode:f.graph_code,graphRevision:f.graph_version,checksum:hex('b'),rootNodeId:f.root_node_id,nodes:f.nodes,edges:f.edges,labels:f.labels,metadata:f.metadata.map((m:any)=>({nodeId:m.node_id,lang:m.lang,title:m.title,subtitle:m.subtitle??null,description:m.description??null,extras:m.extras??null})),conditions:f.conditions,initialContext:[],webhook:{nodeId:90,event,url}});
  const s={graphCode:actual.graphCode,graphRevision:actual.graphRevision,checksum:actual.checksum,json:sourceReference.fixture,dsl:actual.graphCode+' '+event+' '+url};
  expect(parseSource(s,actual)).toEqual({json:s.json,dsl:s.dsl});
  expect(()=>parseSource({...s,json:s.json+' '},actual)).toThrow();
  expect(()=>parseSource({...s,checksum:hex('c')},actual)).toThrow();
  expect(()=>parseSource({...s,dsl:'unrelated'},actual)).toThrow();
  expect(()=>parseSource(s,{...actual,metadata:actual.metadata.map(m=>({...m,title:'Different'}))})).toThrow();
 });
 it('retains every byte of real PHP and JavaScript source in the tokenizer',()=>{
  expect(Object.keys(sourceReference.files)).toEqual(sourceFiles);
  for(const name of sourceFiles){
   const value=sourceReference.files[name],tokens=codeTokens(value,name==='receive.cjs'?'javascript':'php');
   expect(tokens.map(t=>t.text).join('')).toBe(value);expect(tokens.some(t=>t.kind==='keyword')).toBe(true);
  }
  expect(codeTokens("const x='abc'; // a comment",'javascript')).toEqual(expect.arrayContaining([{text:'const',kind:'keyword'},{text:"'abc'",kind:'string'},{text:'// a comment',kind:'plain'}]));
 });
});
