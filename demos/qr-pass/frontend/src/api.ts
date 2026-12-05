import {parseGraph,type GraphView} from '../shared/contracts/inspection';
import type {Locale} from '../shared/ui/locale';

export const nodes=[10,90] as const;
export const edgeIds=[101] as const;
export const outputPath='/qr-pass/pass/';
export const outputType='qr-pass';
export const sourceFiles=['qr-pass-plugin.json','QrPassType.php','QrPassPayloadHook.php','QrPassPlugin.php','PluginRegistration.php'] as const;
export type Context={name?:string};
export type Values={name:string};
export type Draft={name?:string};
export type Input={key:'name';type:'text';label:string;minLength:1;maxLength:30;characterClass:'unicode-letter'};
export type Metadata={nodeId:number;lang:Locale;title:string;subtitle:string|null;description:string|null;inputs:Input[]};
export type Definition={graph:GraphView;graphCode:'qr-pass';graphRevision:'1.0.0';checksum:string;extensionChecksum:string;rootNodeId:10;metadata:Metadata[];initialContext:Context;outputOrigin:string;outputPath:typeof outputPath};
export type Workspace={workspaceId:string;expiresAt:number};
export type PassOutput={node_id:90;type:typeof outputType;url:string;label:string;open_behavior:'new_tab';lang:Locale;content:string};
export type Run={workspaceId:string;runId:string;revision:string;lang:Locale;outputOrigin:string;extensionChecksum:string;state:{nodeId:number;isTerminal:boolean;history:{nodes:number[];edges:number[]};context:Context};metadata:Metadata;edges:{id:number;from:number;to:number;label:string;availability:'available';enabled:true}[];output:PassOutput|null};

const invalid=():never=>{throw new Error('Invalid QR Pass response');};
export const obj=(x:unknown):Record<string,unknown>=>x!==null&&typeof x==='object'&&!Array.isArray(x)?x as Record<string,unknown>:invalid();
const list=(x:unknown):unknown[]=>Array.isArray(x)&&x.length<=40?x:invalid();
export const integer=(x:unknown):number=>typeof x==='number'&&Number.isSafeInteger(x)?x:invalid();
const str=(x:unknown):string=>typeof x==='string'&&x.length>0&&x.length<=8192?x:invalid();
const nullable=(x:unknown):string|null=>x===null?null:typeof x==='string'&&x.length<=4096?x:invalid();
export const hex=(x:unknown,n:number):string=>typeof x==='string'&&x.length===n&&!/[^a-f0-9]/.test(x)?x:invalid();
const locale=(x:unknown):Locale=>x==='en'||x==='es'?x:invalid();
export const same=(a:unknown,b:unknown)=>JSON.stringify(a)===JSON.stringify(b);
export function fields(x:Record<string,unknown>,expected:readonly string[]){
 if(!same(Object.keys(x).sort(),[...expected].sort()))return invalid();
}
/** Code points, not UTF-16 code units. Invalid drafts are visible and never
 * silently filtered, normalized or truncated into a different name. */
export function validName(name:unknown):name is string{
 return typeof name==='string'&&name.length>0&&name.length<=60&&[...name].length<=30&&!/[^\p{L}]/u.test(name);
}
export function parseOrigin(value:unknown):string{
 const origin=str(value);
 if(origin.length>300||!/^https?:\/\/[A-Za-z0-9.\-:\[\]]+$/.test(origin)||/[^A-Za-z0-9.\-:\/\[\]]/.test(origin))return invalid();
 const m=/^(https?):\/\/(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9.-]+)(?::([1-9]\d{0,4}))?$/.exec(origin);
 if(!m||m[0]!==origin)return invalid();
 const host=m[2]!,port=m[3];
 if(port&&Number(port)>65535)return invalid();
 const u=new URL(origin);
 if(u.protocol!==m[1]+':'||u.pathname!=='/'||u.username||u.password||u.search||u.hash)return invalid();
 if(!host.startsWith('[')){
  if(host.length>253||!host.split('.').every(p=>/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/.test(p))||
    u.hostname.toLowerCase()!==host.toLowerCase())return invalid();
  if(/(?:^|\.)(?:[0-9]+|0[xX][0-9a-fA-F]+)$/.test(host)&&!/^(?:\d{1,3}\.){3}\d{1,3}$/.test(host))return invalid();
 }
 return origin;
}
export function parseValues(x:unknown):Values{
 const v=obj(x);fields(v,['name']);
 return validName(v.name)?{name:v.name}:invalid();
}
export function parseContext(x:unknown,step:number):Context{
 if(step===0&&Array.isArray(x)&&x.length===0)return {};
 if(step===0){fields(obj(x),[]);return {};}
 if(step!==1)return invalid();
 return parseValues(x);
}
function input(x:unknown):Input{
 const v=obj(x);fields(v,['key','type','label','minLength','maxLength','characterClass']);
 if(v.key!=='name'||v.type!=='text'||v.minLength!==1||v.maxLength!==30||v.characterClass!=='unicode-letter')return invalid();
 return {key:'name',type:'text',label:str(v.label),minLength:1,maxLength:30,characterClass:'unicode-letter'};
}
function metadata(v:Record<string,unknown>,nodeId:number,lang:Locale):Metadata{
 if(nodeId!==10&&nodeId!==90)return invalid();
 const extras=v.extras===null?{}:obj(v.extras);
 fields(extras,nodeId===10?['inputs']:[]);
 const ins=nodeId===10?list(extras.inputs):[];
 if(ins.length!==(nodeId===10?1:0))return invalid();
 return {nodeId,lang,title:str(v.title),subtitle:nullable(v.subtitle),description:nullable(v.description),inputs:ins.map(input)};
}
export function candidate(draft:Draft,inputs:Input[]):Values|undefined{
 return inputs.length===1&&inputs[0]?.key==='name'&&validName(draft.name)?{name:draft.name}:undefined;
}
export function parseDefinition(x:unknown):Definition{
 const v=obj(x),graph=parseGraph(v),extension=obj(v.extension);
 fields(extension,['name','version','terminalOutputType','outputHook','files']);
 if(v.graphCode!=='qr-pass'||v.graphRevision!=='1.0.0'||v.rootNodeId!==10||
 !same(graph.nodes,nodes.map(id=>({id,isTerminal:id===90})))||
 !same(graph.edges,[{id:101,fromNode:10,toNode:90}])||list(v.conditions).length!==0||!same(v.initialContext,[])||
 extension.name!=='showcase-qr-pass'||extension.version!=='1.0.0'||extension.terminalOutputType!==outputType||
 extension.outputHook!=='Showcase\\QrPass\\QrPassPayloadHook'||!same(extension.files,sourceFiles)||v.outputPath!==outputPath)return invalid();
 const ms=list(v.metadata).map(x=>{const m=obj(x);return metadata(m,integer(m.nodeId),locale(m.lang));});
 if(ms.length!==4||nodes.some(id=>['en','es'].some(l=>ms.filter(m=>m.nodeId===id&&m.lang===l).length!==1))||
 graph.labels.length!==2||['en','es'].some(l=>graph.labels.filter(m=>m.edgeId===101&&m.lang===l).length!==1))return invalid();
 return {graph,graphCode:'qr-pass',graphRevision:'1.0.0',checksum:hex(v.checksum,64),extensionChecksum:hex(v.extensionChecksum,64),rootNodeId:10,metadata:ms,initialContext:{},outputOrigin:parseOrigin(v.outputOrigin),outputPath};
}
export function parseWorkspace(x:unknown):Workspace{
 const v=obj(x);if(v.app!=='qr-pass')return invalid();
 return {workspaceId:hex(v.workspaceId,32),expiresAt:integer(v.expiresAt)};
}
/** Compare the trusted configured origin and exact canonical name segment.
 * Only validate here. The renderer consumes the original output.url string. */
export function outputUrl(value:unknown,origin:string,name:string):string{
 if(!validName(name)||value!==origin+outputPath+encodeURIComponent(name))return invalid();
 return value as string;
}
export function parseOutput(x:unknown,context:Context,origin:string,lang:Locale,terminal:boolean):PassOutput|null{
 const outputs=list(x);
 if(!terminal)return outputs.length===0?null:invalid();
 if(outputs.length!==1||!validName(context.name))return invalid();
 const o=obj(outputs[0]);fields(o,['node_id','type','url','label','open_behavior','lang','content']);
 const label=lang==='es'?'Abrir acreditación':'Open pass';
 if(o.node_id!==90||o.type!==outputType||o.lang!==lang||o.content!==context.name||o.label!==label||o.open_behavior!=='new_tab')return invalid();
 return {node_id:90,type:outputType,url:outputUrl(o.url,origin,context.name),label,open_behavior:'new_tab',lang,content:context.name};
}
export function parseRun(x:unknown,d:Definition,w:Workspace,lang:Locale):Run{
 const v=obj(obj(x).run),s=obj(v.state),p=obj(v.payload),h=obj(s.history);
 const nodeId=integer(s.nodeId),index=nodes.findIndex(n=>n===nodeId),terminal=index===1,runId=hex(v.runId,32);
 if(index<0||v.workspaceId!==w.workspaceId||v.graphCode!==d.graphCode||v.graphRevision!==d.graphRevision||v.definitionChecksum!==d.checksum||
 v.extensionChecksum!==d.extensionChecksum||v.outputOrigin!==d.outputOrigin||v.lang!==lang||
 s.isTerminal!==terminal||p.nodeId!==nodeId||p.type!==(terminal?'terminal':'node')||!same(h.nodes,nodes.slice(0,index+1))||!same(h.edges,edgeIds.slice(0,index))||
 h.overflow_policy!=='preserve'||(!terminal&&!same(s.context,[])))return invalid();
 const context=parseContext(s.context,index),md=metadata(p,nodeId,lang);
 if(!same(md,d.metadata.find(m=>m.nodeId===nodeId&&m.lang===lang)))return invalid();
 const outgoing=list(p.edges);
 if(outgoing.length!==(terminal?0:1))return invalid();
 const edges=outgoing.map(raw=>{
  const e=obj(raw),id=integer(e.id),from=integer(e.from),to=integer(e.to),labels=list(e.labels),label=obj(labels[0]);
  if(id!==101||from!==10||to!==90||e.enabled!==true||e.availability!=='available'||labels.length!==1||label.text!==d.graph.labels.find(l=>l.edgeId===id&&l.lang===lang)?.text)return invalid();
  return {id,from,to,label:str(label.text),availability:'available' as const,enabled:true as const};
 });
 return {workspaceId:w.workspaceId,runId,revision:hex(v.revision,64),lang,outputOrigin:d.outputOrigin,extensionChecksum:d.extensionChecksum,
 state:{nodeId,isTerminal:terminal,history:{nodes:list(h.nodes).map(integer),edges:list(h.edges).map(integer)},context},metadata:md,edges,output:parseOutput(p.outputs,context,d.outputOrigin,lang,terminal)};
}
export function compareRun(before:Run,after:Run):'same'|'diverged'|'inconsistent'{
 if(before.workspaceId!==after.workspaceId||before.outputOrigin!==after.outputOrigin||before.extensionChecksum!==after.extensionChecksum)return 'inconsistent';
 if(before.runId!==after.runId||before.revision!==after.revision)return 'diverged';
 return same(before.state,after.state)&&before.output?.url===after.output?.url?'same':'inconsistent';
}
async function request(path:string,data?:object):Promise<unknown>{
 const r=await fetch('/qr-pass/api/'+path,{credentials:'same-origin',cache:'no-store',signal:AbortSignal.timeout(20000),...(data?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data)}:{})});
 if(!r.ok)throw new Error('QR Pass request failed: '+r.status);
 return r.json();
}
export const definition=async()=>parseDefinition(await request('definition'));
export const workspace=async()=>parseWorkspace(await request('workspace'));
export const read=async(d:Definition,w:Workspace,lang:Locale):Promise<Run|null>=>{
 const v=await request('run?lang='+lang);return obj(v).run===null?null:parseRun(v,d,w,lang);
};
export const start=async(d:Definition,w:Workspace,lang:Locale)=>parseRun(await request('run/start',{workspaceId:w.workspaceId,lang}),d,w,lang);
const identity=(r:Run,lang:Locale)=>({workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,lang});
export const choose=async(d:Definition,w:Workspace,r:Run,edgeId:number,values:Values,lang:Locale)=>parseRun(await request('run/choose',{...identity(r,lang),edgeId,values}),d,w,lang);
export const reset=async(d:Definition,w:Workspace,r:Run,lang:Locale)=>parseRun(await request('run/reset',identity(r,lang)),d,w,lang);

export type SourceName=typeof sourceFiles[number];
type SourceReference={fixture:string;files:Record<SourceName,string>;extensionChecksum:string};
declare const __A04_SOURCE__:SourceReference;
export const sourceReference=__A04_SOURCE__;
export type GraphSource={json:string;dsl:string;files:Record<SourceName,string>};
/** Exact fixture and extension bytes are independently bundled at build time.
 * The DSL is the original canonical SDK export, not generated in the UI. */
export function parseSource(value:unknown,d:Definition):GraphSource{
 const v=obj(value);
 fields(v,['graphCode','graphRevision','checksum','extensionChecksum','json','dsl','files']);
 if(v.graphCode!==d.graphCode||v.graphRevision!==d.graphRevision||v.checksum!==d.checksum||
 v.extensionChecksum!==d.extensionChecksum||d.extensionChecksum!==sourceReference.extensionChecksum)return invalid();
 const code=(x:unknown)=>typeof x==='string'&&x.length>0&&x.length<=131072?x:invalid();
 const json=code(v.json),dsl=code(v.dsl),files=obj(v.files);
 fields(files,sourceFiles);
 if(json!==sourceReference.fixture)return invalid();
 const fixture=obj(JSON.parse(json));
 if(fixture.graph_code!==d.graphCode||fixture.graph_id!==62108||fixture.graph_version!==d.graphRevision||
 fixture.root_node_id!==d.rootNodeId||fixture.strict_validation!==true||fixture.default_lang!=='en'||
 !same(fixture.allowed_langs,['en','es'])||!same(fixture.outputs,[]))return invalid();
 const projection=parseDefinition({graphCode:fixture.graph_code,graphRevision:fixture.graph_version,rootNodeId:fixture.root_node_id,
  checksum:d.checksum,extensionChecksum:d.extensionChecksum,nodes:fixture.nodes,edges:fixture.edges,labels:fixture.labels,
  metadata:list(fixture.metadata).map(x=>{const m=obj(x);return {nodeId:m.node_id,lang:m.lang,title:m.title,subtitle:m.subtitle??null,description:m.description??null,extras:m.extras??null};}),
  conditions:fixture.conditions,initialContext:[],extension:{name:'showcase-qr-pass',version:'1.0.0',terminalOutputType:outputType,outputHook:'Showcase\\QrPass\\QrPassPayloadHook',files:sourceFiles},
  outputOrigin:d.outputOrigin,outputPath:d.outputPath});
 if(!same(projection,d)||!dsl.includes(d.graphCode))return invalid();
 const verified={} as Record<SourceName,string>;
 for(const name of sourceFiles){
  const original=code(files[name]);if(original!==sourceReference.files[name])return invalid();
  verified[name]=original;
 }
 return {json,dsl,files:verified};
}
export const source=async(d:Definition)=>parseSource(await request('source'),d);
export const implementationSource=async(d:Definition,name:SourceName)=>{
 if(!sourceFiles.includes(name))return invalid();
 return (await source(d)).files[name];
};
