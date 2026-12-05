import {describe,it,expect} from 'vitest';
import {validName,parseOrigin,candidate,parseDefinition,parseRun,parseOutput,parseSource,sourceReference,sourceFiles,outputPath,compareRun,type Run,type Workspace} from './api';
import {makeIntent,outcome,parseJournal,matchesDefinition,toDraft} from './recovery';
import {qrSegments} from './PassCard';
import {activity} from './didactic';
import {codeTokens} from '../shared/ui/code-tokens';

const hex=(c:string,n=64)=>c.repeat(n);
const origin='http://127.0.0.1:14330';
const w:Workspace={workspaceId:hex('1',32),expiresAt:2000000000};
const md=[10,90].flatMap(id=>['en','es'].map(lang=>({nodeId:id,lang,title:'Node '+id,subtitle:null,description:null,extras:id===90?null:{inputs:[{key:'name',type:'text',label:'Name',minLength:1,maxLength:30,characterClass:'unicode-letter'}]}})));
const labels=['en','es'].map(lang=>({edgeId:101,lang,text:'Continue'}));
const rawDef={graphCode:'qr-pass',graphRevision:'1.0.0',checksum:hex('a'),extensionChecksum:hex('b'),rootNodeId:10,
 nodes:[{id:10,isTerminal:false},{id:90,isTerminal:true}],edges:[{id:101,fromNode:10,toNode:90}],labels,metadata:md,conditions:[],initialContext:[],
 extension:{name:'showcase-qr-pass',version:'1.0.0',terminalOutputType:'qr-pass',outputHook:'Showcase\\QrPass\\QrPassPayloadHook',files:sourceFiles},outputOrigin:origin,outputPath};
const d=parseDefinition(rawDef);
const name='Álvaro';
const pass=(name:string,lang:'en'|'es'='en')=>({node_id:90,type:'qr-pass',url:origin+outputPath+encodeURIComponent(name),label:lang==='es'?'Abrir acreditación':'Open pass',open_behavior:'new_tab',lang,content:name});
function envelope(terminal:boolean,n=name,lang:'en'|'es'='en',id='2',rev='3'){
 const nodeId=terminal?90:10,m=md.find(m=>m.nodeId===nodeId&&m.lang===lang)!;
 return {run:{workspaceId:w.workspaceId,runId:hex(id,32),revision:hex(rev),graphCode:'qr-pass',graphRevision:'1.0.0',definitionChecksum:d.checksum,extensionChecksum:d.extensionChecksum,outputOrigin:origin,lang,
 state:{nodeId,isTerminal:terminal,history:{nodes:terminal?[10,90]:[10],edges:terminal?[101]:[],overflow_policy:'preserve'},context:terminal?{name:n}:[]},
 payload:{nodeId,type:terminal?'terminal':'node',title:m.title,subtitle:m.subtitle,description:m.description,extras:m.extras,
 edges:terminal?[]:[{id:101,from:10,to:90,labels:[{text:'Continue'}],availability:'available',enabled:true}],outputs:terminal?[pass(n,lang)]:[]}}};
}
function run(terminal:boolean,n=name,lang:'en'|'es'='en',id='2',rev='3'):Run{return parseRun(envelope(terminal,n,lang,id,rev),d,w,lang);}

describe('A04 B input, origin and exact output',()=>{
 it('counts Unicode L code points without normalization or truncation',()=>{
  for(const n of ['A','Álvaro','Ñandú','山田','Αλέξανδρος','Юлия','a'.repeat(30),'𐐀'.repeat(30)])expect(validName(n)).toBe(true);
  for(const n of ['',null,1,{},'A1','Ana María','-Ana',' Ana','Ana ','A/','A\n','A\r','A\u0000','A\u200D','A\u0301','😀','\ud800','a'.repeat(31),'𐐀'.repeat(31)])expect(validName(n)).toBe(false);
  const input=d.metadata.find(m=>m.nodeId===10&&m.lang==='en')!.inputs;
  expect(candidate({},input)).toBeUndefined();expect(candidate({name:'A\u0301'},input)).toBeUndefined();
  expect(candidate({name},input)).toEqual({name});expect(candidate({name:'𐐀'.repeat(30)},input)).toEqual({name:'𐐀'.repeat(30)});
 });
 it('accepts configured HTTP(S) origins and rejects unsafe or noncanonical forms',()=>{
  for(const u of [origin,'https://demo.example','https://Demo.Example:443','http://[::1]:14330','http://[0:0:0:0:0:0:0:1]:80','http://localhost:4330'])expect(parseOrigin(u)).toBe(u);
  for(const u of ['','javascript:alert(1)','//demo.example','https://demo.example/','https://demo.example/x','https://user@demo.example','https://demo.example?x=1','https://demo.example#x','https://demo.example:0','https://demo.example:65536','http://127.1','http://0x7f000001','http://demo.example:00080','http://demo.example\\x','http://demo.example\n','https://demo.1','http://[invalid]'])expect(()=>parseOrigin(u)).toThrow();
 });
 it('rejects modified graph, extension, origin, metadata and topology',()=>{
  expect(()=>parseDefinition({...rawDef,outputPath:'/other/'})).toThrow();
  expect(()=>parseDefinition({...rawDef,outputOrigin:'https://demo.example/x'})).toThrow();
  expect(()=>parseDefinition({...rawDef,extension:{...rawDef.extension,terminalOutputType:'url'}})).toThrow();
  expect(()=>parseDefinition({...rawDef,extensionChecksum:'x'.repeat(64)})).toThrow();
  expect(()=>parseDefinition({...rawDef,metadata:md.slice(1)})).toThrow();
  expect(()=>parseDefinition({...rawDef,edges:[]})).toThrow();
 });
 it('preserves the original verified URL, type and content',()=>{
  expect(run(false).output).toBeNull();expect(run(false).state.context).toEqual({});
  const r=run(true);expect(r.output).toEqual(pass(name));expect(r.output?.url).toBe(origin+outputPath+'%C3%81lvaro');
  expect(run(true,name,'es').output?.url).toBe(r.output?.url);
 });
 it('rejects unknown type, unsafe/noncanonical URL, invalid data, extra fields or early output',()=>{
  const o=pass(name);
  for(const v of [{...o,type:'url'},{...o,content:'Bob'},{...o,url:'https://elsewhere.test/qr-pass/pass/%C3%81lvaro'},{...o,url:origin+outputPath+'%c3%81lvaro'},{...o,url:o.url+'?x=1'},{...o,url:o.url+'#a'},{...o,url:'javascript:alert(1)'},{...o,open_behavior:'same_tab'},{...o,node_id:10},{...o,label:'Wrong'},{...o,lang:'es'},{...o,extra:'a'}])expect(()=>parseOutput([v],{name},origin,'en',true)).toThrow();
  expect(()=>parseOutput([o,o],{name},origin,'en',true)).toThrow();
  expect(()=>parseOutput([], {name},origin,'en',true)).toThrow();
  expect(()=>parseOutput([o],{},origin,'en',false)).toThrow();
 });
 it('rejects changed origin/extension identities, history, locale and context',()=>{
  const a=envelope(true);
  expect(()=>parseRun({run:{...a.run,outputOrigin:'https://elsewhere.test'}},d,w,'en')).toThrow();
  expect(()=>parseRun({run:{...a.run,extensionChecksum:hex('f')}},d,w,'en')).toThrow();
  expect(()=>parseRun({run:{...a.run,state:{...a.run.state,history:{...a.run.state.history,edges:[201]}}}},d,w,'en')).toThrow();
  expect(()=>parseRun({run:{...a.run,state:{...a.run.state,context:{name:'Bob'}}}},d,w,'en')).toThrow();
  expect(()=>parseRun(a,d,w,'es')).toThrow();
 });
});
describe('A04 B journal and read-only recovery',()=>{
 it('compares a locale read without changing output, rejects same revision inconsistency',()=>{
  expect(compareRun(run(true),run(true,name,'es'))).toBe('same');
  expect(compareRun(run(true),run(true,'Bob'))).toBe('inconsistent');
  expect(compareRun(run(false),run(true,name,'en','2','4'))).toBe('diverged');
 });
 it('distinguishes unchanged, exact expected, and different name at the same terminal',()=>{
  const before=run(false),i=makeIntent(before,'choose',{name});
  expect(outcome(i,before,d)).toBe('unchanged');
  expect(outcome(i,run(true,name,'en','2','4'),d)).toBe('expected');
  expect(outcome(i,run(true,'Bob','en','2','4'),d)).toBe('diverged');
  expect(outcome(i,run(true,name,'en','2','3'),d)).toBe('inconsistent');
  expect(toDraft({name})).toEqual({name});
 });
 it('reset requires new run identity and no output',()=>{
  const i=makeIntent(run(true),'reset');
  expect(outcome(i,run(true,name,'es'),d)).toBe('unchanged');
  expect(outcome(i,run(false,name,'en','5','6'),d)).toBe('expected');
  expect(outcome(i,run(false,name,'en','2','6'),d)).toBe('diverged');
 });
 it('pins definition, extension and configured origin in journal; rejects invalid intent and URL',()=>{
  const j={w,checksum:d.checksum,extensionChecksum:d.extensionChecksum,outputOrigin:origin,intent:makeIntent(run(false),'choose',{name})};
  expect(parseJournal(j)).toEqual(j);expect(matchesDefinition(j,d)).toBe(true);
  expect(matchesDefinition(j,{...d,extensionChecksum:hex('f')})).toBe(false);
  expect(matchesDefinition(j,{...d,outputOrigin:'https://different.example'})).toBe(false);
  expect(()=>parseJournal({...j,intent:{...j.intent,values:{name:'A1'}}})).toThrow();
  const i=makeIntent(run(true),'reset');const z={...j,intent:i};expect(parseJournal(z)).toEqual(z);
  expect(()=>parseJournal({...z,intent:{...i,before:{...i.before,outputUrl:'https://elsewhere.test'}}})).toThrow();
  expect(()=>parseJournal({...j,intent:{...j.intent,before:{...j.intent.before,edges:[101]}}})).toThrow();
 });
});

describe('A04 B QR segments',()=>{
 it('optimizes only original substrings without changing a single URL byte',()=>{
  for(const name of ['Álvaro','Ñandú','山田','a'.repeat(30),'𐐀'.repeat(30)]){
   const url=origin+outputPath+encodeURIComponent(name),segments=qrSegments(url);
   expect(Array.isArray(segments)?segments.join(''):segments).toBe(url);
   if(name==='𐐀'.repeat(30))expect(Array.isArray(segments)).toBe(true);
  }
 });
});

describe('A04 C verified activity and sources',()=>{
 it('reconstructs root, traversed edge and terminal; no scan or link event',()=>{
  const root=activity(d,run(false),'en'),end=activity(d,run(true),'en'),es=activity(d,run(true,name,'es'),'es');
  expect(root.map(e=>e.kind+':'+e.id)).toEqual(['root:10']);
  expect(end.map(e=>e.kind+':'+e.id)).toEqual(['terminal:90','edge:101','root:10']);
  expect(end.map(e=>e.ordinal)).toEqual([3,2,1]);
  expect(end[0]!.detail).toContain('Verified qr-pass output: Álvaro');
  expect(end[0]!.detail).toContain('no scan is recorded');
  expect(es[1]!.detail).toContain('name = Álvaro');
  expect(es[0]!.detail).toContain('no consta un escaneo');
 });
 it('matches exact fixture and five reviewed files, including extension identity',()=>{
  const f=JSON.parse(sourceReference.fixture);
  const actual=parseDefinition({...rawDef,extensionChecksum:sourceReference.extensionChecksum,
   nodes:f.nodes,edges:f.edges,labels:f.labels,metadata:f.metadata.map((m:any)=>({nodeId:m.node_id,lang:m.lang,title:m.title,subtitle:m.subtitle??null,description:m.description??null,extras:m.extras??null}))});
  const s={graphCode:actual.graphCode,graphRevision:actual.graphRevision,checksum:actual.checksum,extensionChecksum:actual.extensionChecksum,json:sourceReference.fixture,dsl:actual.graphCode,files:sourceReference.files};
  expect(parseSource(s,actual)).toEqual({json:s.json,dsl:s.dsl,files:s.files});
  expect(()=>parseSource({...s,json:s.json+' '},actual)).toThrow();
  expect(()=>parseSource({...s,checksum:hex('c')},actual)).toThrow();
  expect(()=>parseSource({...s,extensionChecksum:hex('d')},actual)).toThrow();
  expect(()=>parseSource({...s,extensionChecksum:hex('d')},{...actual,extensionChecksum:hex('d')})).toThrow();
  expect(()=>parseSource({...s,files:{...s.files,'QrPassType.php':s.files['QrPassType.php']+' '}},actual)).toThrow();
  expect(()=>parseSource({...s,files:{...s.files,'extra.php':'<?php'}},actual)).toThrow();
  expect(()=>parseSource({...s,dsl:'unrelated'},actual)).toThrow();
  expect(()=>parseSource(s,{...actual,metadata:actual.metadata.map(m=>({...m,title:'Different'}))})).toThrow();
 });
 it('preserves all displayed source bytes in the shared tokenizer',()=>{
  for(const name of sourceFiles){
   const code=sourceReference.files[name],tokens=codeTokens(code,name.endsWith('.json')?'json':'php');
   expect(tokens.map(t=>t.text).join('')).toBe(code);
  }
  expect(JSON.parse(sourceReference.files['qr-pass-plugin.json']).provides.terminal_outputs).toEqual(['qr-pass']);
 });
});
