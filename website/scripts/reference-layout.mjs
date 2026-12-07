import { readFileSync } from 'node:fs';
import { relative, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { toString } from 'mdast-util-to-string';
import { docsLanguages, navigation } from './docs-site.mjs';

const root = fileURLToPath(new URL('../', import.meta.url));
const dir = resolve(root, 'src/content/docs');
const referenceSlugs = navigation.flatMap(g=>g.pages.map(p=>p.slug))
  .filter(slug=>slug.startsWith('reference/')).map(slug=>slug.slice('reference/'.length));
const plans = Object.fromEntries(docsLanguages.map(lang=>{
  const plan=JSON.parse(readFileSync(new URL(`./reference-plan.${lang}.json`, import.meta.url),'utf8'));
  if (Object.keys(plan).length!==referenceSlugs.length || referenceSlugs.some(slug=>!Object.hasOwn(plan,slug)))
    throw new Error('Reference layout inventory differs from canonical '+lang+' navigation');
  return [lang,plan];
}));

// Render semantic HTML from the parsed Markdown. These reusable reference
// components contain no duplicated contract data and introduce no MDX dependency.
const text = value => ({ type: 'text', value });
const node = (tag, children = [], props = {}) => ({
  type: 'ekReference',
  data: { hName: tag, hProperties: props },
  children,
});
const cls = (tag, className, children, props = {}) =>
  node(tag, children, { className: className.split(' '), ...props });
const ui = (label, className = 'ek-ref-caption') =>
  cls('span', className, [text(label)], { 'data-ref-ui': 'true' });
const code = value => {
  const result = cls('code', 'ek-ref-code-text', [text(value)]);
  // mdast's text handler trims indentation at line boundaries; a literal HAST
  // child preserves the formatting of signatures without touching their tokens.
  result.data.hChildren = [{ type: 'text', value }];
  return result;
};

function formatSignature(value) {
  // Break long argument lists at top-level commas only; preserve tokens, quotes,
  // nested expressions and array/object defaults. No inferred parameter names.
  if (value.length < 78 || !value.includes('(')) return value;
  const start = value.indexOf('(');
  let paren = 1, bracket = 0, brace = 0, angle = 0, quote = '', escaped = false;
  const pieces = [];
  let from = start + 1, end = -1;
  for (let i = from; i < value.length; i++) {
    const ch = value[i];
    if (quote) {
      if (escaped) escaped = false;
      else if (ch === '\\') escaped = true;
      else if (ch === quote) quote = '';
      continue;
    }
    if (ch === '"' || ch === "'" || ch === '`') { quote = ch; continue; }
    if (ch === '(') paren++;
    else if (ch === ')') {
      paren--;
      if (paren === 0) { end = i; pieces.push(value.slice(from, i).trim()); break; }
    } else if (ch === '[') bracket++;
    else if (ch === ']') bracket--;
    else if (ch === '{') brace++;
    else if (ch === '}') brace--;
    else if (ch === '<') angle++;
    else if (ch === '>' && angle > 0) angle--;
    else if (ch === ',' && paren === 1 && bracket === 0 && brace === 0 && angle === 0) {
      pieces.push(value.slice(from, i + 1).trim());
      from = i + 1;
    }
  }
  if (end < 0 || pieces.length < 2) return value;
  return value.slice(0, start + 1) + '\n' +
    pieces.map(p => '    ' + p).join('\n') + '\n' + value.slice(end);
}

const signatureLike = n => n.type === 'inlineCode' && /\([^)]*\)/.test(n.value);
function signatureBlock(value) {
  return cls('div', 'ek-ref-signature-block', [code(value.includes('\n') ? value : formatSignature(value))]);
}

function inlineSignature(n) {
  return n.type === 'inlineCode'
    ? code(formatSignature(n.value))
    : n;
}

// Display dense lists of members as separate lines. Split only punctuation in
// prose between Markdown code tokens, never the contents of a signature.
function memberLines(children) {
  const lines = [];
  let current = [];
  for (const n of children) {
    if (n.type === 'text') {
      // Split separators between inline members, while preserving all text.
      const pieces = n.value.split(/([;,]\s+|\.\s+(?=[A-Z]))/);
      for (let i=0; i<pieces.length; i++) {
        const part = pieces[i];
        if (!part) continue;
        current.push(text(part));
        if (i % 2 === 1) {
          if (current.some(x => toString(x).trim())) lines.push(current);
          current = [];
        }
      }
    } else {
      current.push(signatureLike(n) ? inlineSignature(n) : n);
    }
  }
  if (current.some(n => toString(n).trim())) lines.push(current);
  return lines.length > 1
    ? cls('div', 'ek-ref-members', lines.map(line => cls('div','ek-ref-member',line)))
    : cls('div', 'ek-ref-flow', lines[0] || children);
}

function cell(cells, index, mode = 'normal') {
  const children = cells[index]?.children || [];
  let contents = children;
  if (mode === 'signature') {
    if (children.length === 1 && children[0].type === 'inlineCode')
      contents = [signatureBlock(children[0].value)];
    else contents = [memberLines(children)];
  } else if (mode === 'members') contents = [memberLines(children)];
  return cls('div','ek-ref-value',contents,{'data-ref-cell':String(index)});
}

const builderLabels = {
  en: {
    constructor: 'Constructor', factory: 'Factory methods',
    modification: 'Modification methods', serialization: 'Serialization',
    snapshot: 'Snapshot operations', returns: 'All return ',
    snapshotPrefix: 'Snapshot updates are ', snapshotSuffix: '; all return self.',
  },
  es: {
    constructor: 'Constructor', factory: 'Métodos factory',
    modification: 'Métodos de modificación', serialization: 'Serialización',
    snapshot: 'Operaciones de instantánea', returns: 'Todos devuelven ',
    snapshotPrefix: 'Las actualizaciones de la instantánea son ',
    snapshotSuffix: '; todas devuelven self.',
  },
};
function captionFor(header) {
  if (/^Valor predeterminado(?: efectivo)?$/i.test(header)) return 'Valor predeterminado';
  if (/^Tipo(?: estándar)? y (?:valor predeterminado|obligatoriedad|presencia)$/i.test(header)) return 'Tipo y requisitos';
  if (/^(Registro|Colección)$/i.test(header)) return 'Ámbito';
  if (/^(Valor PHP|Tipo admitido)$/i.test(header)) return 'Tipo';
  if (/^(Parámetros opcionales \/ valores predeterminados|Opciones opcionales y valores predeterminados)$/i.test(header)) return 'Parámetros opcionales y valores predeterminados';
  if (/^(Effective )?Default$/i.test(header)) return 'Default';
  if (/^(Standard )?Type and (default|presence)$/i.test(header)) return 'Type and requirements';
  if (/^(Record|Collection)$/i.test(header)) return 'Scope';
  if (/^(PHP value|Accepted type)$/i.test(header)) return 'Type';
  if (/^(Optional parameters \/ defaults|Optional options and defaults)$/i.test(header)) return 'Optional parameters and defaults';
  return header;
}
function item(cells, index, header, mode = 'normal', showLabel = true) {
  return cls('div','ek-ref-detail',[
    ...(showLabel ? [ui(captionFor(header))] : []),
    cell(cells,index,mode),
  ]);
}
function record(kind, title, detail, rowIndex) {
  return cls('div','ek-ref-record ek-ref-' + kind,[
    cls('dt','ek-ref-title',[title]),
    cls('dd','ek-ref-body',detail),
  ],{'data-ref-row':String(rowIndex)});
}

// Parameters, properties, configuration settings and payload fields.
export function RefField(cells, spec, rowIndex) {
  const name = spec.name ?? 0;
  const others = cells.map((_,i)=>i).filter(i=>i!==name);
  const meta = spec.meta || others.slice(0,-1);
  const main = others.filter(i=>!meta.includes(i));
  return cls('div','ek-ref-record ek-ref-field',[
    cls('dt','ek-ref-title',[cell(cells,name)]),
    ...(meta.length ? [cls('dd','ek-ref-meta',meta.map(i=>item(cells,i,spec.headers[i])))] : []),
    cls('dd','ek-ref-body',main.map(i=>item(cells,i,spec.headers[i],'normal',false))),
  ],{'data-ref-row':String(rowIndex)});
}

// A complete method signature followed by its associated contract.
export function RefSignature(cells, spec, rowIndex) {
  return record('signature',cell(cells,0,'signature'),
    cells.slice(1).map((_,i)=>item(cells,i+1,spec.headers[i+1],'normal',false)),rowIndex);
}

function parseBuilderMethods(children) {
  let prefix = '';
  const methods = [];
  for (const n of children) {
    if (n.type === 'text') {
      if (!/^[;.]?\s*(?:static\s+)?$/.test(n.value)) throw new Error('Unexpected PHP builder member separator: ' + n.value);
      prefix = /static\s+$/.test(n.value) ? 'static ' : '';
    } else if (n.type === 'inlineCode') {
      methods.push(prefix + n.value);
      prefix = '';
    } else throw new Error('Unexpected PHP builder member node: ' + n.type);
  }
  return methods;
}
function methodGroup(label, values) {
  if (!values.length) return null;
  return cls('div','ek-ref-method-group',[ui(label),signatureBlock(values.map(formatSignature).join('\n'))]);
}

// Classes and interfaces group members, while keeping the original cell data.
export function RefType(cells, spec, rowIndex, extra) {
  const title = cell(cells,0);
  let details = [];
  if (spec.style === 'php-builders') {
    const labels = builderLabels[spec.lang || 'en'];
    const methods = parseBuilderMethods(cells[1].children);
    const groups = [
      methodGroup(labels.constructor,methods.filter(s=>s.startsWith('__construct('))),
      methodGroup(labels.factory,methods.filter(s=>s.startsWith('static '))),
      methodGroup(labels.modification,methods.filter(s=>!s.startsWith('__construct(')&&!s.startsWith('static ')&&!/^to(Array|Json)\(/.test(s))),
      methodGroup(labels.serialization,methods.filter(s=>/^to(Array|Json)\(/.test(s))),
    ].filter(Boolean);
    const value = cls('div','ek-ref-value',groups,{'data-ref-cell':'1'});
    details = [value];
    if (extra) {
      const signatures = extra.children.filter(signatureLike).map(n=>n.value);
      if (signatures.length !== 6 || !toString(extra).startsWith(labels.snapshotPrefix) || !toString(extra).endsWith(labels.snapshotSuffix))
        throw new Error('Snapshot builder update contract changed');
      // Keep the signature suffix contract explicit, rather than inventing it.
      details.splice(0,0,cls('div','ek-ref-method-group',[
        ui(labels.snapshot),
        signatureBlock(signatures.join('\n')),
        cls('div','ek-ref-note',[text(labels.returns),code('self'),text('.')]),
      ],{'data-ref-extra':'snapshot-updates'}));
      // Put construction first, then snapshot operations, then serialization.
      details = [cls('div','ek-ref-builder-group',[
        ...groups.filter(g=>toString(g.children[0])!==labels.serialization),
        details[0],
        ...groups.filter(g=>toString(g.children[0])===labels.serialization),
      ],{'data-ref-cell':'1'})];
    }
  } else if (spec.style === 'constructors') {
    details = [item(cells,1,spec.headers[1],'signature')];
  } else if (spec.style === 'port') {
    // Empty first cells continue the previous interface. Preserve the empty cell
    // and style the method as a continuation, instead of creating a blank card.
    details = [item(cells,1,spec.headers[1],'signature',false)];
  } else {
    details = cells.slice(1).map((_,i)=>item(cells,i+1,spec.headers[i+1],
      i===0 ? 'members' : 'normal',false));
  }
  const rendered = record('type',title,details,rowIndex);
  if (spec.style==='port'&&!toString(cells[0]).trim())
    rendered.data.hProperties.className.push('ek-ref-continuation');
  return rendered;
}

function endpointTitle(children) {
  return children.map(n=>{
    if(n.type==='inlineCode') {
      const m = /^(GET|POST|PUT|PATCH|DELETE|HEAD|OPTIONS) (.+)$/.exec(n.value);
      if(m) return cls('span','ek-ref-route',[
        cls('span','ek-ref-verb',[text(m[1])]),text(' '),code(m[2]),
      ]);
    }
    return n;
  });
}

// HTTP method/route, input and response contract; detailed examples remain in
// their original operation sections.
export function RefEndpoint(cells,spec,rowIndex) {
  const title = cls('div','ek-ref-value',endpointTitle(cells[0].children),{'data-ref-cell':'0'});
  return record('endpoint',title,cells.slice(1).map((_,i)=>item(cells,i+1,spec.headers[i+1])),rowIndex);
}

// CLI invocation, arguments, result and exit contract.
export function RefCommand(cells,spec,rowIndex) {
  return record('command',cell(cells,0,'signature'),
    cells.slice(1).map((_,i)=>item(cells,i+1,spec.headers[i+1])),rowIndex);
}

// Event records share a native accessible disclosure format. The summary
// contains identity/phase/description; the body retains the complete contract.
function eventSummaryCell(cells,i,className) {
  return cls('span',className,cells[i].children,{'data-ref-cell':String(i)});
}
function RefEvent(cells,spec,rowIndex) {
  const title=eventSummaryCell(cells,0,'ek-ref-event-name');
  const used=new Set([0]);
  const top=[title];
  const summary=[cls('span','ek-ref-event-top',top)];
  if (spec.summaryMeta!==undefined) {
    const i=spec.summaryMeta;used.add(i);
    top.push(cls('span','ek-ref-event-meta',[
      ...((spec.canonicalHeaders || spec.headers)[i]==='Phase'?[]:[ui(captionFor(spec.headers[i])+': ','ek-ref-event-meta-label')]),
      eventSummaryCell(cells,i,'ek-ref-event-meta-value'),
    ]));
  }
  if (spec.summaryDescription!==undefined) {
    const i=spec.summaryDescription;used.add(i);
    summary.push(eventSummaryCell(cells,i,'ek-ref-event-description'));
  }
  const detail=cells.map((_,i)=>i).filter(i=>!used.has(i)).map(i=>item(cells,i,spec.headers[i],'normal'));
  if (!detail.length) throw new Error('Event has no detail contract: '+toString(cells[0]));
  return cls('details','ek-ref-record ek-ref-contract ek-ref-event',[
    cls('summary','ek-ref-event-summary',summary),
    cls('div','ek-ref-event-body',detail),
  ],{'data-ref-row':String(rowIndex)});
}

// Named rules, clauses, events, migration actions and plugin capabilities.
export function RefContract(cells,spec,rowIndex) {
  if(spec.style==='event-details')return RefEvent(cells,spec,rowIndex);
  const sigs = new Set(spec.signatureColumns || []);
  return record('contract',cell(cells,0,sigs.has(0)?'signature':'normal'),
    cells.slice(1).map((_,i)=>{
      const header=spec.headers[i+1];
      const mode=sigs.has(i+1)?'signature':/^(Required parameters|Optional parameters|Parameters|Required fields|Optional fields)/i.test((spec.canonicalHeaders || spec.headers)[i+1])?'members':'normal';
      return item(cells,i+1,header,mode);
    }),rowIndex);
}

const renderers={field:RefField,signature:RefSignature,type:RefType,endpoint:RefEndpoint,command:RefCommand,contract:RefContract};

export function applyReferenceLayout(tree,slug,lang='en') {
  const specs=plans[lang]?.[slug];
  if (!specs) throw new Error('Missing reviewed reference layout: '+lang+'/'+slug);
  let index=0;
  for(let i=0;i<tree.children.length;i++) {
    const t=tree.children[i];
    if(t.type!=='table')continue;
    const entry=specs[index++];
    if(!entry)throw new Error(slug+': unexpected table '+index);
    const spec={...entry,lang,canonicalHeaders:plans.en[slug][index-1].headers};
    const headers=t.children[0].children.map(c=>toString(c));
    if(JSON.stringify(headers)!==JSON.stringify(spec.headers) || t.children.length-1!==spec.rows)
      throw new Error(slug+': table '+index+' differs from reviewed layout plan');
    if(spec.kind==='table') {
      // Compact lookup columns must not split codes or status labels.
      const errorCatalogue=spec.canonicalHeaders[0]==='Code'&&spec.canonicalHeaders[1]==='Meaning and what to check';
      t.data ||= {};
      t.data.hProperties={...t.data.hProperties,'data-ref-table':String(index),'data-ref-kind':'table',
        ...(errorCatalogue?{className:['ek-error-catalogue']}:{}),
      };
      for(const row of t.children)for(let ci=0;ci<row.children.length;ci++){
        const c=row.children[ci];const header=spec.canonicalHeaders[ci];
        if(/^(Code|Severity|Exit|HTTP|HTTP status)$/.test(header)){
          if(row===t.children[0]||/^(?:`?EK-[A-Z0-9-]+`?|[A-Z_]+|[0-9]+)$/.test(toString(c))){
            c.data ||= {};c.data.hProperties={...c.data.hProperties,className:['ek-ref-nowrap']};
          }
        }
        // Break long qualified names or exception class names at component
        // boundaries without adding characters or splitting individual words.
        c.children=c.children.map(n=>{
          if(n.type!=='inlineCode'||n.value.length<20||!(/^[A-Za-z0-9_\\]+$/.test(n.value)))return n;
          const pieces=n.value.split(/(?<=\\)|(?<=[a-z0-9])(?=[A-Z])/);
          if(pieces.length<2)return n;
          const children=[];
          for(const [i,piece] of pieces.entries()){
            if(i)children.push(node('wbr'));
            children.push(text(piece));
          }
          return cls('code','ek-ref-readable-code',children);
        });
        // Keep the meaning and actionable check in one column, with distinct lines.
        if(errorCatalogue&&ci===1&&row!==t.children[0]){
          const at=c.children.findIndex(x=>x.type==='strong'&&toString(x)===(lang==='es'?'Comprueba:':'Check:'));
          if(at<0)throw new Error('Missing error check');
          c.children.splice(at,0,{type:'break'});
        }
      }
      continue;
    }
    const render=renderers[spec.kind];
    if(!render)throw new Error('Unknown reference layout '+spec.kind);
    let extra;
    if(spec.style==='php-builders') {
      extra=tree.children[i+1];
      if(extra?.type!=='paragraph'||!toString(extra).startsWith(builderLabels[lang].snapshotPrefix))
        throw new Error('Missing snapshot update paragraph');
      tree.children.splice(i+1,1);
    }
    const rows=t.children.slice(1).map((row,ri)=>render(row.children,spec,ri,
      spec.style==='php-builders'&&toString(row.children[0])==='SessionSnapshotBuilder'?extra:undefined));
    const isEvent=spec.style==='event-details';
    tree.children[i]=cls(isEvent?'div':'dl','ek-ref-list ek-ref-'+spec.kind+'-list'+(isEvent?' ek-ref-event-list':''),rows,{
      'data-ref-table':String(index),
      'data-ref-kind':spec.kind,
      'aria-label':spec.headers.join(' / '),
    });
  }
  if(index!==specs.length)throw new Error(slug+': missing reviewed tables');
}

export function referenceLayout(){
  return (tree,file)=>{
    const path=relative(dir,resolve(file.path||'')).split(sep).join('/');
    const match=/^(es\/)?reference\/([^/]+)\.md$/.exec(path);
    if(match)applyReferenceLayout(tree,match[2],match[1]?'es':'en');
  };
}
