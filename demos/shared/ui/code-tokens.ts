export type CodeLanguage='json'|'flowdsl'|'php'|'javascript';
export type CodeToken={text:string;kind:'plain'|'key'|'string'|'number'|'keyword'|'literal'|'operator'};
// A display tokenizer, not a parser or evaluator. Every byte of the input text is retained.
export function codeTokens(text:string,language:CodeLanguage):CodeToken[]{
 const tokens:CodeToken[]=[];
 const matcher=language==='json'
  ? /"(?:[^"\\]|\\.)*"(?=\s*:)|"(?:[^"\\]|\\.)*"|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?|\b(?:true|false|null)\b|[{}\[\]:,]/g
  : language==='php'
  ? /<\?php|\/\*[\s\S]*?\*\/|\/\/[^\n]*|'(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*"|\$[a-zA-Z_][a-zA-Z0-9_]*|\b(?:return|if|foreach|as|new|class|final|public|private|static|function|const|declare|namespace|use|throw|true|false|null|int|string|void)\b|\b\d+\b|===|!==|>=|<=|=>|->|::|&&|\|\||[{}\[\]():;,=%!<>]/g
  : language==='javascript'
  ? /\/\*[\s\S]*?\*\/|\/\/[^\n]*|'(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*"|`(?:[^`\\]|\\.)*`|\b(?:const|let|var|function|async|await|return|if|else|try|catch|throw|new|typeof|class|export|import|require|true|false|null|undefined)\b|\b\d+\b|===|!==|=>|&&|\|\||[{}\[\]():;,=%!<>]/g
  : /"(?:[^"\\]|\\.)*"|\b(?:flow|graph_id|lang|default_lang|version|dsl_version|schema_version|nodes|node|root|terminal|terminals|meta|id|title|edges|edge|label|true|false|null)\b|\b\d+\b|->|[{}:,]/g;
 let cursor=0;
 for(const m of text.matchAll(matcher)){
  const at=m.index!,value=m[0];
  if(at>cursor)tokens.push({text:text.slice(cursor,at),kind:'plain'});
  const kind=(value.startsWith('"')||(language==='php'||language==='javascript')&&value.startsWith("'")||language==='javascript'&&value.startsWith('`'))?(language==='json'&&/^\s*:/.test(text.slice(at+value.length))?'key':'string')
   : /^-?\d/.test(value)?'number':/^(true|false|null)$/.test(value)?'literal':/^(?:->|[{}\[\]:,])$/.test(value)?'operator':'keyword';
  tokens.push({text:value,kind:(language==='php'||language==='javascript')&&(value.startsWith('//')||value.startsWith('/*'))?'plain':kind});cursor=at+value.length;
 }
 if(cursor<text.length)tokens.push({text:text.slice(cursor),kind:'plain'});
 return tokens;
}
