import {describe,it,expect} from 'vitest';
import {candidate,parseChart,parseContext,parseDefinition,parseRun,keys,nodes,edgeIds,type Mode,type Run,type Workspace} from './api';
import {makeIntent,outcome,parseJournal} from './recovery';
const hex=(c:string,n=64)=>c.repeat(n);
const w:Workspace={workspaceId:hex('1',32),expiresAt:2000000000};
const metadata=nodes.flatMap((id,i)=>['en','es'].map(lang=>({nodeId:id,lang,title:'Node '+id,extras:i===4?null:{inputs:[{key:keys[i],type:'number',min:0,max:1000,step:1,label:lang==='en'?'Units produced':'Unidades producidas'}]}})));
const definitionRaw={graphCode:'chart-lab',graphRevision:'1.0.0',checksum:hex('a'),extensionChecksum:hex('b'),rootNodeId:10,nodes:nodes.map((id,i)=>({id,isTerminal:i===4})),edges:edgeIds.map((id,i)=>({id,fromNode:nodes[i],toNode:nodes[i+1]})),labels:edgeIds.flatMap(edgeId=>['en','es'].map(lang=>({edgeId,lang,text:'Continue'}))),metadata,conditions:[],initialContext:{dataset:'production'},extension:{name:'showcase-chart-lab',version:'1.0.0',capability:'output_hook',modes:['base','plugin']}};
const d=parseDefinition(definitionRaw);
function envelope(values:number[],mode:Mode='plugin',lang:'en'|'es'='en',id='2',rev='3'){
 const n=values.length,nodeId=nodes[n]!,context={dataset:'production',...Object.fromEntries(values.map((q,i)=>[keys[i],q]))};
 const m=metadata.find(m=>m.nodeId===nodeId&&m.lang===lang)!;
 const total=values.reduce((a,b)=>a+b,0);
 const chart={schema:'chart-lab.v1',unit:'units',series:values.map((quantity,i)=>({department:'ABCD'[i],quantity,sharePercent:total===0?null:Math.round(10000*quantity/total)/100})),statistics:{count:n,total,average:n===0?null:total/n,max:n===0?null:Math.max(...values)},complete:n===4};
 return {run:{workspaceId:w.workspaceId,runId:hex(id,32),revision:hex(rev),graphCode:'chart-lab',graphRevision:'1.0.0',definitionChecksum:d.checksum,extensionChecksum:d.extensionChecksum,mode,lang,state:{nodeId,isTerminal:n===4,history:{nodes:nodes.slice(0,n+1),edges:edgeIds.slice(0,n)},context},payload:{nodeId,type:n===4?'terminal':'node',title:m.title,edges:n===4?[]:[{id:edgeIds[n],from:nodeId,to:nodes[n+1],availability:'available',enabled:true,labels:[{text:'Continue'}]}],outputs:[],extras:{...m.extras,...(mode==='plugin'?{chart}:{})}}}};
}
const run=(values:number[],m:Mode='plugin',id='2',rev='3'):Run=>parseRun(envelope(values,m,'en',id,rev),d,w,'en');
describe('A02 typed contracts',()=>{
 it('uses the declared quantity range; empty differs from zero',()=>{
  const i=d.metadata[0]!.input!;
  for(const x of ['','-1','1001','1.5','1e2','NaN',' 1'])expect(candidate(x,i)).toBeUndefined();
  expect(candidate('0',i)).toBe(0);expect(candidate('1000',i)).toBe(1000);
 });
 it('rejects altered definition and missing locale',()=>{
  expect(()=>parseDefinition({...definitionRaw,metadata:metadata.slice(1)})).toThrow();
  expect(()=>parseDefinition({...definitionRaw,extension:{...definitionRaw.extension,modes:['base']}})).toThrow();
 });
 it('preserves actual context and chart values in both modes',()=>{
  expect(run([]).chart!.statistics).toEqual({count:0,total:0,average:null,max:null});
  expect(run([0]).chart!.series[0]).toEqual({department:'A',quantity:0,sharePercent:null});
  expect(run([0],'base').chart).toBeUndefined();
  expect(run([120,280,190,260]).chart!.statistics).toEqual({count:4,total:850,average:212.5,max:280});
  expect(()=>parseContext({dataset:'production',department_b:1},1)).toThrow();
 });
 it('rejects wrong mode, extension, locale, path, quantity or chart series',()=>{
  const v=envelope([12]);
  expect(()=>parseRun({...v,run:{...v.run,mode:'base'}},d,w,'en')).toThrow();
  expect(()=>parseRun({...v,run:{...v.run,extensionChecksum:hex('c')}},d,w,'en')).toThrow();
  expect(()=>parseRun(v,d,w,'es')).toThrow();
  const bad=structuredClone(v);bad.run.state.history.edges=[201];expect(()=>parseRun(bad,d,w,'en')).toThrow();
  const chart=structuredClone(v.run.payload.extras.chart!);chart.series[0]!.quantity=99;
  expect(()=>parseChart(chart,parseContext(v.run.state.context,1),1)).toThrow();
 });
 it('does not recompute the PHP statistics',()=>{
  const v=envelope([1,1,1,0]).run.payload.extras.chart!;
  v.statistics.average=0.76; // sentinel: verify display consumes server values, not JS arithmetic
  expect(parseChart(v,parseContext(envelope([1,1,1,0]).run.state.context,4),4).statistics.average).toBe(0.76);
 });
});
describe('A02 recovery',()=>{
 it('distinguishes expected, unchanged and different quantity at same node',()=>{
  const b=run([]),i=makeIntent(b,'choose',120);
  expect(outcome(i,b,d)).toBe('unchanged');
  expect(outcome(i,run([120],'plugin','2','4'),d)).toBe('expected');
  expect(outcome(i,run([121],'plugin','2','4'),d)).toBe('diverged');
  expect(outcome(i,run([120],'base','2','4'),d)).toBe('diverged');
 });
 it('requires new identity and exact new mode for reset',()=>{
  const b=run([0]),i=makeIntent(b,'reset','base');
  expect(outcome(i,run([],'base','5','6'),d)).toBe('expected');
  expect(outcome(i,run([],'plugin','5','6'),d)).toBe('diverged');
  expect(outcome(i,run([],'base','2','6'),d)).toBe('diverged');
 });
 it('validates journal quantity, history and mode',()=>{
  const j={w,checksum:d.checksum,extensionChecksum:d.extensionChecksum,intent:makeIntent(run([]),'choose',0)};
  expect(parseJournal(j)).toEqual(j);
  expect(()=>parseJournal({...j,intent:{...j.intent,quantity:1001}})).toThrow();
  expect(()=>parseJournal({...j,intent:{...j.intent,before:{...j.intent.before,mode:'unknown'}}})).toThrow();
 });
});

describe('A02 C confirmed history',()=>{
 it('starts with the real root only and alternates confirmed edges and visits',async()=>{
  const {activity}=await import('./didactic');
  expect(activity(d,run([]),'en').map(e=>[e.kind,e.id])).toEqual([['root',10]]);
  const entries=activity(d,run([120,0,190,260]),'en');
  expect(entries.map(e=>e.kind+':'+e.id)).toEqual(['terminal:90','edge:401','node:40','edge:301','node:30','edge:201','node:20','edge:101','root:10']);
  expect(entries.find(e=>e.id===201)?.detail).toContain('department_b = 0');
  expect(entries.map(e=>e.ordinal)).toEqual([9,8,7,6,5,4,3,2,1]);
 });
 it('does not invent a plugin event in either mode',async()=>{
  const {activity}=await import('./didactic');
  expect(activity(d,run([12],'plugin'),'es')).toEqual(activity(d,run([12],'base'),'es'));
 });
});
