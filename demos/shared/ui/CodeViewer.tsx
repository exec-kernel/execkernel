import {useEffect,useMemo,useRef,useState} from 'react';
import {Button,Notice,Panel} from './primitives';
import {useLocale} from './locale';
import {codeTokens,type CodeLanguage} from './code-tokens';

/** Copy unchanged source; on private HTTP origins the Clipboard API may not exist. */
async function copySource(text:string,host:HTMLElement):Promise<boolean>{
 if(navigator.clipboard?.writeText){
  try{await navigator.clipboard.writeText(text);return true;}catch{}
 }
 const previous=document.activeElement instanceof HTMLElement?document.activeElement:null;
 const field=document.createElement('textarea');
 field.value=text;field.readOnly=true;field.className='ek-code-copy-buffer';
 field.setAttribute('aria-label','Copy buffer');host.append(field);
 try{field.focus({preventScroll:true});field.select();return document.execCommand('copy')===true;}
 catch{return false;}
 finally{field.remove();previous?.focus({preventScroll:true});}
}
const strings={
 en:{copy:'Copy code',copied:'Code copied.',copyFailed:'Copy unavailable. Select the code and copy it manually.',loading:'Loading source…',error:'Source could not be verified.',retry:'Retry',readOnly:'Read-only',code:'Source code'},
 es:{copy:'Copiar código',copied:'Código copiado.',copyFailed:'No se ha podido copiar. Selecciona el código y cópialo manualmente.',loading:'Cargando código…',error:'No se ha podido verificar el código fuente.',retry:'Reintentar',readOnly:'Solo lectura',code:'Código fuente'}
} as const;
type SourceFile={label:string;load:()=>Promise<string>;language?:CodeLanguage};
export function CodeViewer({label,title,description,language,load,files}:{label:string;title:string;description:string;language:CodeLanguage;load:()=>Promise<string>;files?:readonly SourceFile[]}){
 const {lang}=useLocale(),c=strings[lang];
 const [open,setOpen]=useState(false),[attempt,setAttempt]=useState(0),[selected,setSelected]=useState(0);
 const activeLoad=files?.[selected]?.load??load;
 const activeLanguage=files?.[selected]?.language??language;
 const [result,setResult]=useState<{load:()=>Promise<string>;attempt:number;text?:string;error?:true}|null>(null);
 const [copied,setCopied]=useState<'ok'|'failed'|null>(null);
 const host=useRef<HTMLDivElement>(null);
 const active=useRef(false),scope=useRef(0);
 const current=result?.load===activeLoad&&result.attempt===attempt?result:null;
 useEffect(()=>{
  if(!open)return;
  let valid=true;active.current=true;++scope.current;setCopied(null);
  void activeLoad().then(text=>{if(valid)setResult({load:activeLoad,attempt,text});},()=>{if(valid)setResult({load:activeLoad,attempt,error:true});});
  return()=>{valid=false;active.current=false;++scope.current;};
 },[open,activeLoad,attempt]);
 const tokens=useMemo(()=>current?.text!==undefined?codeTokens(current.text,activeLanguage):[],[current,activeLanguage]);
 function change(v:boolean){++scope.current;setOpen(v);if(v){setSelected(0);setResult(null);setCopied(null);setAttempt(n=>n+1);}}
 function select(i:number){if(i!==selected){++scope.current;setSelected(i);setResult(null);setCopied(null);setAttempt(n=>n+1);}}
 async function copy(){
  if(current?.text===undefined||!host.current)return;
  const generation=scope.current;
  const ok=await copySource(current.text,host.current);
  if(active.current&&scope.current===generation)setCopied(ok?'ok':'failed');
 }
 return <Panel open={open} onOpenChange={change} trigger={<Button>{label}</Button>} title={title} description={description}>
  <div ref={host} className="ek-code-viewer">
   {files?.length?<div className="ek-code-files" role="group" aria-label={lang==='es'?'Archivo fuente':'Source file'}>{files.map((file,i)=><Button key={file.label} aria-pressed={i===selected} onClick={()=>select(i)}>{file.label}</Button>)}</div>:null}
   <div className="ek-code-viewer-toolbar"><span>{activeLanguage==='json'?'JSON':activeLanguage==='php'?'PHP':activeLanguage==='javascript'?'JavaScript':'FlowDSL'} · {c.readOnly}</span><Button disabled={current?.text===undefined} onClick={()=>void copy()}>{c.copy}</Button></div>
   {copied?<p className="ek-code-feedback" role="status">{copied==='ok'?c.copied:c.copyFailed}</p>:null}
   {current?.error?<div className="ek-code-error"><Notice error>{c.error}</Notice><Button onClick={()=>setAttempt(n=>n+1)}>{c.retry}</Button></div>:current?.text!==undefined
    ?<pre className="ek-code-pre" tabIndex={0} aria-label={c.code}><code data-testid="source-code">{tokens.map((token,i)=><span className={'ek-code-'+token.kind} key={i}>{token.text}</span>)}</code></pre>
    :<p role="status">{c.loading}</p>}
  </div>
 </Panel>;
}
