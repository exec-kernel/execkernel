import {parseGraph,type GraphView} from '../shared/contracts/inspection';
import type {Locale} from '../shared/ui/locale';

export const nodes=[10,20,30,40,90] as const;
export const edgeIds=[101,201,301,401] as const;
export const keys=['department_a','department_b','department_c','department_d'] as const;
export type InputKey=typeof keys[number];
export type Mode='base'|'plugin';
export type Context={dataset:'production'} & Partial<Record<InputKey,number>>;
export type Input={key:InputKey;type:'number';min:number;max:number;step:number;label:string};
export type Metadata={nodeId:number;lang:Locale;title:string;input?:Input};
export type Definition={graph:GraphView;graphCode:'chart-lab';graphRevision:'1.0.0';checksum:string;extensionChecksum:string;rootNodeId:10;metadata:Metadata[];initialContext:Context};
export type Workspace={workspaceId:string;expiresAt:number};
export type ChartPoint={department:string;quantity:number;sharePercent:number|null};
export type Chart={schema:'chart-lab.v1';unit:'units';series:ChartPoint[];statistics:{count:number;total:number;average:number|null;max:number|null};complete:boolean};
export type Run={workspaceId:string;runId:string;revision:string;mode:Mode;lang:Locale;state:{nodeId:number;isTerminal:boolean;history:{nodes:number[];edges:number[]};context:Context};metadata:Metadata;edges:{id:number;from:number;to:number;label:string;availability:'available';enabled:true}[];chart?:Chart};
const invalid=():never=>{throw new Error('Invalid Chart Lab response');};
export const obj=(x:unknown):Record<string,unknown>=>x!==null&&typeof x==='object'&&!Array.isArray(x)?x as Record<string,unknown>:invalid();
const list=(x:unknown):unknown[]=>Array.isArray(x)&&x.length<=40?x:invalid();
export const integer=(x:unknown):number=>typeof x==='number'&&Number.isSafeInteger(x)?x:invalid();
const finite=(x:unknown,min:number,max:number):number=>typeof x==='number'&&Number.isFinite(x)&&x>=min&&x<=max?x:invalid();
const str=(x:unknown):string=>typeof x==='string'&&x.length>0&&x.length<=4096?x:invalid();
export const hex=(x:unknown,n:number):string=>typeof x==='string'&&x.length===n&&/^[a-f0-9]+$/.test(x)?x:invalid();
export const mode=(x:unknown):Mode=>x==='base'||x==='plugin'?x:invalid();
const locale=(x:unknown):Locale=>x==='en'||x==='es'?x:invalid();
export const same=(a:unknown,b:unknown)=>JSON.stringify(a)===JSON.stringify(b);
export function quantity(x:unknown,min=0,max=1000):number{const n=integer(x);if(n<min||n>max)return invalid();return n;}
export function candidate(text:string,input:Input):number|undefined{
 if(!/^\d+$/.test(text))return undefined;
 const n=Number(text);return Number.isSafeInteger(n)&&n>=input.min&&n<=input.max&&(n-input.min)%input.step===0?n:undefined;
}
export function parseContext(x:unknown,count:number):Context{
 if(count<0||count>4)return invalid();
 const v=obj(x),expected=['dataset',...keys.slice(0,count)];
 if(v.dataset!=='production'||!same(Object.keys(v).sort(),[...expected].sort()))return invalid();
 const out:Context={dataset:'production'};
 for(const k of keys.slice(0,count))out[k]=quantity(v[k]);
 return out;
}
function input(x:unknown,index:number):Input{
 const v=obj(x);
 if(v.key!==keys[index]||v.type!=='number'||v.min!==0||v.max!==1000||v.step!==1)return invalid();
 return {key:keys[index]!,type:'number',min:0,max:1000,step:1,label:str(v.label)};
}
function metadata(v:Record<string,unknown>,nodeId:number,lang:Locale):Metadata{
 const index=nodes.findIndex(n=>n===nodeId),terminal=index===4;
 if(index<0)return invalid();
 const extras=v.extras===null||v.extras===undefined?{}:obj(v.extras);
 const ins=extras.inputs===undefined?[]:list(extras.inputs);
 if(ins.length!==(terminal?0:1))return invalid();
 return {nodeId,lang,title:str(v.title),...(terminal?{}:{input:input(ins[0],index)})};
}
export function parseDefinition(x:unknown):Definition{
 const v=obj(x),graph=parseGraph(v),ext=obj(v.extension);
 if(v.graphCode!=='chart-lab'||v.graphRevision!=='1.0.0'||v.rootNodeId!==10||
 !same(graph.nodes,nodes.map((id,i)=>({id,isTerminal:i===4})))||
 !same(graph.edges,edgeIds.map((id,i)=>({id,fromNode:nodes[i],toNode:nodes[i+1]})))||
 list(v.conditions).length!==0||ext.name!=='showcase-chart-lab'||ext.version!=='1.0.0'||ext.capability!=='output_hook'||!same(ext.modes,['base','plugin']))return invalid();
 const ms=list(v.metadata).map(x=>{const m=obj(x);return metadata(m,integer(m.nodeId),locale(m.lang));});
 if(ms.length!==10||nodes.some(id=>['en','es'].some(l=>ms.filter(m=>m.nodeId===id&&m.lang===l).length!==1))||
 graph.labels.length!==8||edgeIds.some(id=>['en','es'].some(l=>graph.labels.filter(m=>m.edgeId===id&&m.lang===l).length!==1)))return invalid();
 return {graph,graphCode:'chart-lab',graphRevision:'1.0.0',checksum:hex(v.checksum,64),extensionChecksum:hex(v.extensionChecksum,64),rootNodeId:10,metadata:ms,initialContext:parseContext(v.initialContext,0)};
}
export function parseWorkspace(x:unknown):Workspace{
 const v=obj(x);if(v.app!=='chart-lab')return invalid();
 return {workspaceId:hex(v.workspaceId,32),expiresAt:integer(v.expiresAt)};
}
/** Validate identity/shape/context projection, never calculate the statistics in JS. */
export function parseChart(x:unknown,context:Context,count:number):Chart{
 const v=obj(x),s=obj(v.statistics);
 if(v.schema!=='chart-lab.v1'||v.unit!=='units'||v.complete!==(count===4)||s.count!==count)return invalid();
 const total=quantity(s.total,0,4000);
 const points=list(v.series);
 if(points.length!==count)return invalid();
 const series=points.map((raw,i):ChartPoint=>{
  const p=obj(raw),q=quantity(p.quantity);
  if(p.department!=='ABCD'[i]||q!==context[keys[i]!])return invalid();
  const sharePercent=total===0?(p.sharePercent===null?null:invalid()):finite(p.sharePercent,0,100);
  return {department:str(p.department),quantity:q,sharePercent};
 });
 if(count===0&&(total!==0||s.average!==null||s.max!==null))return invalid();
 const average=count===0?null:finite(s.average,0,1000),max=count===0?null:quantity(s.max);
 return {schema:'chart-lab.v1',unit:'units',series,statistics:{count,total,average,max},complete:count===4};
}
export function parseRun(x:unknown,d:Definition,w:Workspace,lang:Locale):Run{
 const v=obj(obj(x).run),s=obj(v.state),p=obj(v.payload),h=obj(s.history);
 const nodeId=integer(s.nodeId),index=nodes.findIndex(n=>n===nodeId),terminal=index===4,m=mode(v.mode);
 if(index<0||v.workspaceId!==w.workspaceId||v.graphCode!==d.graphCode||v.graphRevision!==d.graphRevision||v.definitionChecksum!==d.checksum||v.extensionChecksum!==d.extensionChecksum||v.lang!==lang||
 s.isTerminal!==terminal||p.nodeId!==nodeId||p.type!==(terminal?'terminal':'node')||!same(h.nodes,nodes.slice(0,index+1))||!same(h.edges,edgeIds.slice(0,index))||list(p.outputs).length!==0)return invalid();
 const context=parseContext(s.context,index),md=metadata(p,nodeId,lang);
 if(!same(md,d.metadata.find(m=>m.nodeId===nodeId&&m.lang===lang)))return invalid();
 const outgoing=list(p.edges);
 if(outgoing.length!==(terminal?0:1))return invalid();
 const edges=outgoing.map(raw=>{
  const e=obj(raw),id=integer(e.id),from=integer(e.from),to=integer(e.to),labels=list(e.labels),label=obj(labels[0]);
  if(id!==edgeIds[index]||from!==nodeId||to!==nodes[index+1]||e.enabled!==true||e.availability!=='available'||labels.length!==1||label.text!==d.graph.labels.find(l=>l.edgeId===id&&l.lang===lang)?.text)return invalid();
  return {id,from,to,label:str(label.text),availability:'available' as const,enabled:true as const};
 });
 const extras=p.extras==null?{}:obj(p.extras);
 if(Object.hasOwn(extras,'chart')!==(m==='plugin'))return invalid();
 const chart=m==='plugin'?parseChart(extras.chart,context,index):undefined;
 return {workspaceId:w.workspaceId,runId:hex(v.runId,32),revision:hex(v.revision,64),mode:m,lang,state:{nodeId,isTerminal:terminal,history:{nodes:list(h.nodes).map(integer),edges:list(h.edges).map(integer)},context},metadata:md,edges,chart};
}
async function request(path:string,data?:object):Promise<unknown>{
 const r=await fetch('/chart-lab/api/'+path,{credentials:'same-origin',cache:'no-store',signal:AbortSignal.timeout(20000),...(data?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data)}:{})});
 if(!r.ok)throw new Error('Chart Lab request failed: '+r.status);
 return r.json();
}
export const definition=async()=>parseDefinition(await request('definition'));
export const workspace=async()=>parseWorkspace(await request('workspace'));
export const read=async(d:Definition,w:Workspace,lang:Locale):Promise<Run|null>=>{
 const v=await request('run?lang='+lang);return obj(v).run===null?null:parseRun(v,d,w,lang);
};
export const start=async(d:Definition,w:Workspace,lang:Locale,m:Mode)=>{
 const r=parseRun(await request('run/start',{workspaceId:w.workspaceId,lang,mode:m}),d,w,lang);
 if(r.mode!==m)return invalid();return r;
};
const identity=(r:Run,lang:Locale)=>({workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,lang});
export const choose=async(d:Definition,w:Workspace,r:Run,edgeId:number,q:number,lang:Locale)=>parseRun(await request('run/choose',{...identity(r,lang),edgeId,quantity:q}),d,w,lang);
export const reset=async(d:Definition,w:Workspace,r:Run,m:Mode,lang:Locale)=>parseRun(await request('run/reset',{...identity(r,lang),mode:m}),d,w,lang);

export const sourceFiles=['chart-plugin.json','ChartPlugin.php','ChartPayloadHook.php','PluginRegistration.php'] as const;
export type SourceName=typeof sourceFiles[number];
type ExtensionSource={files:Record<SourceName,string>;checksum:string;fixture:string};
declare const __A02_SOURCE__:ExtensionSource;
export const sourceReference:ExtensionSource=__A02_SOURCE__;
export type GraphSource={json:string;dsl:string;files:Record<SourceName,string>};
export function parseSource(value:unknown,d:Definition):GraphSource{
 const v=obj(value),raw=obj(v.files);
 const code=(x:unknown)=>typeof x==='string'&&x.length>0&&x.length<=131072?x:invalid();
 if(v.graphCode!==d.graphCode||v.graphRevision!==d.graphRevision||v.checksum!==d.checksum||
 v.extensionChecksum!==d.extensionChecksum||d.extensionChecksum!==sourceReference.checksum||
 !same(Object.keys(raw),sourceFiles)||sourceFiles.some(name=>raw[name]!==sourceReference.files[name]))return invalid();
 const json=code(v.json),dsl=code(v.dsl);
 if(json!==sourceReference.fixture)return invalid();
 const fixture=obj(JSON.parse(json));
 if(fixture.graph_code!==d.graphCode||fixture.graph_id!==62106||fixture.graph_version!==d.graphRevision||
 fixture.root_node_id!==d.rootNodeId||fixture.strict_validation!==true||fixture.default_lang!=='en'||
 !same(fixture.allowed_langs,['en','es'])||!same(fixture.outputs,[]))return invalid();
 const projection=parseDefinition({graphCode:fixture.graph_code,graphRevision:fixture.graph_version,rootNodeId:fixture.root_node_id,
 checksum:d.checksum,extensionChecksum:d.extensionChecksum,nodes:fixture.nodes,edges:fixture.edges,labels:fixture.labels,
 metadata:list(fixture.metadata).map(x=>{const m=obj(x);return {nodeId:m.node_id,lang:m.lang,title:m.title,extras:m.extras??null};}),
 conditions:fixture.conditions,initialContext:d.initialContext,extension:{name:'showcase-chart-lab',version:'1.0.0',capability:'output_hook',modes:['base','plugin']}});
 if(!same(projection,d))return invalid();
 return {json,dsl,files:Object.fromEntries(sourceFiles.map(name=>[name,code(raw[name])])) as Record<SourceName,string>};
}
export const source=async(d:Definition)=>parseSource(await request('source'),d);
