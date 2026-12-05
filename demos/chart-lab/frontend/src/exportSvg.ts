import type {Chart} from './api';
import type {Locale} from '../shared/ui/locale';
import {copy} from './copy';
import {teaching} from './didactic';

const ns='http://www.w3.org/2000/svg';
const xml='http://www.w3.org/XML/1998/namespace';
const colors=['#2458d5','#167663','#a45a18','#7856a6'];
const allowedTags=new Set(['g','line','path','rect','circle','ellipse','polyline','polygon','text','tspan','title','desc']);
const geometry=['x','y','x1','y1','x2','y2','cx','cy','r','rx','ry','width','height','d','points','dx','dy','rotate','transform','textLength','lengthAdjust'] as const;
const appearance=['fill','fill-opacity','fill-rule','stroke','stroke-width','stroke-opacity','stroke-dasharray','stroke-dashoffset','stroke-linecap','stroke-linejoin','stroke-miterlimit','opacity','font-family','font-size','font-weight','font-style','letter-spacing','text-anchor','dominant-baseline','alignment-baseline','visibility','display'] as const;
const fail=():never=>{throw new Error('Chart SVG cannot be exported');};

function el<K extends keyof SVGElementTagNameMap>(doc:XMLDocument,name:K,attrs:Record<string,string|number>={},text?:string):SVGElementTagNameMap[K]{
 const n=doc.createElementNS(ns,name);for(const [k,v] of Object.entries(attrs))n.setAttribute(k,String(v));if(text!==undefined)n.textContent=text;return n;
}
function safeValue(value:string){if(/url\s*\(|javascript:|https?:|@import/i.test(value))return fail();return value;}
/** Copy the actual rendered geometry, resolving styles instead of shipping CSS or HTML. */
function copyGeometry(doc:XMLDocument,source:Element):SVGElement{
 if(source.namespaceURI!==ns||!allowedTags.has(source.localName))return fail();
 const target=doc.createElementNS(ns,source.localName);
 for(const name of geometry){const value=source.getAttribute(name);if(value!==null)target.setAttribute(name,safeValue(value));}
 const computed=getComputedStyle(source);
 for(const name of appearance){const value=computed.getPropertyValue(name).trim();if(value)target.setAttribute(name,safeValue(value));}
 for(const child of source.childNodes){
  if(child.nodeType===Node.ELEMENT_NODE)target.append(copyGeometry(doc,child as Element));
  else if(child.nodeType===Node.TEXT_NODE)target.append(doc.createTextNode(child.textContent??''));
 }
 return target;
}
function embeddedChart(doc:XMLDocument,source:SVGSVGElement,x:number,y:number,width:number,height:number,kind:'bar'|'pie'){
 if(!source.isConnected||source.querySelector('foreignObject,script,image,use,a,iframe,style'))return fail();
 const bounds=source.getBoundingClientRect();
 if(!Number.isFinite(bounds.width)||!Number.isFinite(bounds.height)||bounds.width<=0||bounds.height<=0)return fail();
 const native=source.viewBox.baseVal;
 const viewBox=native.width>0&&native.height>0?[native.x,native.y,native.width,native.height].join(' '):'0 0 '+bounds.width+' '+bounds.height;
 const svg=el(doc,'svg',{x,y,width,height,viewBox,preserveAspectRatio:'xMidYMid meet','data-chart':kind});
 for(const child of source.children)svg.append(copyGeometry(doc,child));
 if(!svg.querySelector(kind==='bar'?'line':'path'))return fail();
 return svg;
}
/** Export only a complete verified payload and the currently drawn chart SVGs. */
export function buildChartSvg(chart:Chart,lang:Locale,bar:SVGSVGElement,pie:SVGSVGElement|null):string{
 if(!chart.complete||chart.series.length!==4||chart.statistics.count!==4||
 (chart.statistics.total>0)!==!!pie)return fail();
 const c=copy[lang],t=teaching[lang],s=chart.statistics;
 const format=(n:number|null)=>n===null?'—':new Intl.NumberFormat(lang,{maximumFractionDigits:2}).format(n);
 const doc=document.implementation.createDocument(ns,'svg',null),root=doc.documentElement;
 const attr:Record<string,string>={width:'900',height:'590',viewBox:'0 0 900 590',role:'img','aria-labelledby':'report-title report-desc','font-family':'system-ui, sans-serif',fill:'#182339'};
 for(const [k,v] of Object.entries(attr))root.setAttribute(k,v);
 root.setAttributeNS(xml,'xml:lang',lang);
 root.append(el(doc,'title',{id:'report-title'},t.exportTitle),el(doc,'desc',{id:'report-desc'},t.exportNote));
 const text=(x:number,y:number,value:string,attrs:Record<string,string|number>={})=>root.append(el(doc,'text',{x,y,'font-size':14,...attrs},value));
 const rect=(x:number,y:number,width:number,height:number,fill:string,rx=0)=>root.append(el(doc,'rect',{x,y,width,height,fill,rx}));
 rect(0,0,900,590,'#fff');text(30,40,t.exportTitle,{'font-size':24,'font-weight':700});text(30,64,t.exportNote,{'font-size':12,fill:'#53667f'});
 for(const [i,[label,value]] of [[c.total,s.total],[c.average,s.average],[c.maximum,s.max]].entries()){
  const x=30+i*284;rect(x,82,272,60,'#f2f6ff',7);
  text(x+12,103,String(label),{'font-size':12,fill:'#53667f'});
  text(x+12,130,format(value as number|null),{'font-size':22,'font-weight':700});
 }
 text(30,166,c.bar+' · '+c.units,{'font-weight':650});text(590,166,c.distribution,{'font-weight':650});
 root.append(embeddedChart(doc,bar,30,178,530,215,'bar'));
 if(pie)root.append(embeddedChart(doc,pie,590,178,280,215,'pie'));
 else {
  const lines=lang==='es'?['El total es cero.','No hay distribución proporcional.']:['The total is zero.','No proportional distribution is defined.'];
  lines.forEach((line,i)=>text(590,270+i*18,line,{'font-size':12,fill:'#53667f'}));
 }
 text(30,416,c.department,{'font-weight':650});text(485,416,c.quantity,{'font-weight':650,'text-anchor':'end'});text(870,416,c.share,{'font-weight':650,'text-anchor':'end'});
 chart.series.forEach((point,i)=>{
  const y=440+i*28;
  root.append(el(doc,'line',{x1:30,x2:870,y1:y-16,y2:y-16,stroke:'#e5eaf2'}));
  rect(30,y-11,10,10,colors[i]!,2);text(50,y,point.department);
  text(485,y,format(point.quantity),{'text-anchor':'end'});
  text(870,y,point.sharePercent===null?'—':format(point.sharePercent)+'%',{'text-anchor':'end'});
 });
 text(30,573,t.exportLicense,{'font-size':11,fill:'#53667f'});
 return '<?xml version="1.0" encoding="UTF-8"?>\n'+new XMLSerializer().serializeToString(doc);
}
export function downloadChartSvg(svg:string){
 const url=URL.createObjectURL(new Blob([svg],{type:'image/svg+xml;charset=utf-8'}));
 const a=document.createElement('a');a.href=url;a.download='chart-lab.svg';
 try{document.body.append(a);a.click();}
 finally{a.remove();window.setTimeout(()=>URL.revokeObjectURL(url),1000);}
}
