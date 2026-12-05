import {useLayoutEffect,useRef,useState} from 'react';
import {barChart,pieChart} from 'chartist';
import 'chartist/styles.css';
import type {Chart} from './api';
import {useLocale} from '../shared/ui/locale';
import {copy} from './copy';
import {teaching} from './didactic';
import {Button} from '../shared/ui/primitives';
import {buildChartSvg,downloadChartSvg} from './exportSvg';

type ChartCleanup={destroy():void};
function ChartDrawing({chart,terminal,disabled}:{chart:Chart;terminal:boolean;disabled:boolean}){
 const bar=useRef<HTMLDivElement>(null),pie=useRef<HTMLDivElement>(null);
 const [failed,setFailed]=useState(false);
 const [drawn,setDrawn]=useState<Chart|null>(null);
 const [downloadState,setDownloadState]=useState<'prepared'|'error'|null>(null);
 const {lang}=useLocale(),c=copy[lang],t=teaching[lang];
 useLayoutEffect(()=>{
  const handles:ChartCleanup[]=[];
  setFailed(false);setDrawn(null);setDownloadState(null);
  try{
   if(bar.current){
    handles.push(barChart(bar.current,{labels:chart.series.map(p=>p.department),series:[chart.series.map(p=>p.quantity)]},
     {labels:'svg',low:0,high:1000,axisX:{showGrid:false},axisY:{onlyInteger:true,offset:40},chartPadding:{top:10,right:10,bottom:0,left:0}}));
   }
   if(pie.current&&chart.statistics.total>0){
    // Chartist draws the geometry from actual quantities; percentages shown
    // in the table are the original PHP values, never derived in this UI.
    handles.push(pieChart(pie.current,{series:chart.series.map(p=>p.quantity)},
     {total:chart.statistics.total,donut:true,donutWidth:24,showLabel:false,chartPadding:7}));
   }
   setDrawn(chart);
  }catch{setFailed(true);}
  return ()=>{for(const h of handles)h.destroy();};
 },[chart]);
 function download(){
  if(!terminal||disabled||failed||drawn!==chart)return;
  try{
   const bars=bar.current?.querySelector('svg');
   const donut=pie.current?.querySelector('svg')??null;
   if(!bars)throw new Error('Missing chart');
   downloadChartSvg(buildChartSvg(chart,lang,bars,donut));setDownloadState('prepared');
  }catch{setDownloadState('error');}
 }
 return <>{failed?<p role="alert" className="cl-note">{c.renderError}</p>:null}
 <div className="cl-charts">
  <figure><figcaption>{c.bar}</figcaption><div ref={bar} className="cl-bar ct-chart" data-testid="cl-bar" aria-hidden="true"/></figure>
  {chart.statistics.total>0?<figure><figcaption>{c.distribution}</figcaption><div ref={pie} className="cl-pie ct-chart" data-testid="cl-pie" aria-hidden="true"/></figure>:<p className="cl-zero" data-testid="cl-zero">{c.zeroChart}</p>}
 </div>{terminal?<div className="cl-download"><Button className="cl-primary" data-testid="cl-download" disabled={disabled||failed||drawn!==chart} onClick={download}>{t.download}</Button><p className="cl-note">{t.downloadNote}</p>{downloadState?<p role={downloadState==='error'?'alert':'status'} className="cl-note">{downloadState==='error'?t.downloadError:t.downloadPrepared}</p>:null}</div>:null}</>;
}
export default function ChartPanel({chart,terminal,disabled}:{chart:Chart;terminal:boolean;disabled:boolean}){
 const {lang}=useLocale(),c=copy[lang],s=chart.statistics;
 const format=(n:number|null)=>n===null?'—':new Intl.NumberFormat(lang,{maximumFractionDigits:2}).format(n);
 return <section className="cl-chart-panel" data-testid="cl-chart" aria-labelledby="cl-chart-title">
  <div className="cl-chart-heading"><h3 id="cl-chart-title">{c.chart}</h3><span className="cl-code">extras.chart</span><span className="cl-note cl-count" data-testid="cl-chart-count">{c.count}: {s.count}/4</span></div>
  <p className="cl-note">{c.chartNote}</p>
  <dl className="cl-stats">
   {([['total',s.total],['average',s.average],['maximum',s.max]] as const).map(([k,v])=><div key={k}><dt>{c[k]}</dt><dd data-testid={'cl-stat-'+k}>{format(v)}</dd></div>)}
  </dl>
  {chart.series.length===0?<p className="cl-empty" data-testid="cl-chart-empty">{c.emptyChart}</p>:<>
   <ChartDrawing chart={chart} terminal={terminal} disabled={disabled}/>
   <table className="cl-series" data-testid="cl-series">
    <caption className="cl-sr">{c.chart} · {c.units}</caption>
    <thead><tr><th scope="col">{c.department}</th><th scope="col">{c.quantity}</th><th scope="col">{c.share}</th></tr></thead>
    <tbody>{chart.series.map((p,i)=><tr key={p.department}><th scope="row"><i aria-hidden="true" className={'cl-swatch cl-swatch-'+i}/>{p.department}</th><td>{format(p.quantity)}</td><td>{p.sharePercent===null?'—':format(p.sharePercent)+'%'}</td></tr>)}</tbody>
   </table>
  </>}
 </section>;
}
