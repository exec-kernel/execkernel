import {useLayoutEffect,useRef,useState} from 'react';
import {QRCodeSVG} from 'qrcode.react';
import {useLocale} from '../shared/ui/locale';
import {Status} from '../shared/ui/primitives';
import {copy} from './copy';
import type {PassOutput} from './api';

/** QRCodeSVG can use an alphanumeric segment for an already percent-encoded
 * suffix. Both substrings are cut from the original output URL; their
 * concatenation is byte-for-byte identical. No URL reconstruction. */
export function qrSegments(url:string):string|string[]{
 const start=url.lastIndexOf('/')+1,suffix=url.slice(start);
 return suffix.length>=24&&!/[^0-9A-Z $%*+\-./:]/.test(suffix)?[url.slice(0,start),suffix]:url;
}
function LocalQr({url,label}:{url:string;label:string}){
 const host=useRef<HTMLDivElement>(null),[size,setSize]=useState(288);
 useLayoutEffect(()=>{
  if(!host.current)return;
  const target=host.current;
  const measure=()=>{
   const modules=target.querySelector('svg')?.viewBox.baseVal.width??0,style=getComputedStyle(target);
   const available=Math.floor(target.clientWidth-parseFloat(style.paddingLeft)-parseFloat(style.paddingRight));
   if(modules>0&&available>0){
    // Avoid uneven rasterized modules at small/high-density sizes. Only
    // change display dimensions, never alter data or the error correction.
    const pixels=available>=modules?Math.floor(available/modules)*modules:available;
    setSize(pixels);
   }
  };
  measure();const observer=new ResizeObserver(measure);observer.observe(target);
  return()=>observer.disconnect();
 },[url]);
 return <div className="qp-qr" ref={host}>
  <QRCodeSVG value={qrSegments(url)} size={size} marginSize={4} level="M" boostLevel={false}
   bgColor="#ffffff" fgColor="#000000" shapeRendering="crispEdges" role="img" aria-label={label} data-testid="qp-qr"
   style={{width:size,height:'auto'}}/>
 </div>;
}
export function PassCard({output}:{output:PassOutput}){
 const {lang}=useLocale(),c=copy[lang];
 const host=new URL(output.url).hostname.toLowerCase();
 const loopback=host==='localhost'||host.endsWith('.localhost')||/^127\.\d+\.\d+\.\d+$/.test(host)||host==='[::1]';
 return <section className="qp-pass" data-testid="qp-pass" aria-labelledby="qp-pass-title">
  <div className="qp-pass-heading"><span className="qp-pass-kicker">{c.pass}</span><Status kind="success">{c.ready}</Status></div>
  <h3 id="qp-pass-title" data-testid="qp-name"><bdi>{output.content}</bdi></h3>
  <p className="qp-scan">{c.scan}</p>
  <LocalQr url={output.url} label={c.qrLabel}/>
  <div className="qp-link-box">
   <a data-testid="qp-link" href={output.url} target="_blank" rel="noopener noreferrer" referrerPolicy="no-referrer" aria-describedby="qp-link-note"><bdi>{output.url}</bdi></a>
   <span id="qp-link-note" className="qp-note">{output.label} · {c.opens}</span>
  </div>
  <p data-testid="qp-reachability" className="qp-note">{loopback?c.loopback:c.reachable}</p>
  <div className="qp-pass-footer"><span>{c.type}</span><code>{output.type}</code></div>
 </section>;
}
