import {edgeLabel,type GraphView} from '../shared/contracts/inspection';
import type {CaseView} from './api';
import type {Locale} from '../shared/ui/locale';
import {copy} from './copy';

// Presentation of observed, traversed edges ONLY. No fixture predicates, no navigation decisions.
export function diagnosticRows(c:CaseView|null,lang:Locale){
 const t=copy(lang);
 const rows=[
  {key:'scope',label:t.scope},{key:'wifi',label:t.wifi},{key:'operator',label:t.operator},
  {key:'router',label:t.router},{key:'dns',label:t.dns},{key:'verification',label:t.verification}
 ].map(x=>({...x,value:t.unchecked,status:'unknown' as 'unknown'|'ok'|'issue'|'checked'}));
 function set(key:string,value:string,status:'ok'|'issue'|'checked'){
  const r=rows.find(x=>x.key===key);if(r){r.value=value;r.status=status;}
 }
 if(c?.state.graphVersion!=='1.0.0')return rows;
 for(const id of c.state.history?.edges??[]){
  switch(id){
   case 101:set('scope',t.one,'checked');break;
   case 102:set('scope',t.many,'checked');break;
   case 201:set('wifi',t.disconnected,'issue');break;
   case 202:set('wifi',t.connected,'ok');break;
   case 301:set('operator',t.incidentFound,'issue');break;
   case 302:set('operator',t.noIncident,'ok');set('router',t.offline,'issue');break;
   case 303:set('operator',t.noIncident,'ok');set('router',t.online,'ok');break;
   case 401:set('dns',t.failed,'issue');break;
   case 402:set('dns',t.passed,'ok');break;
   case 501:set('verification',t.passed,'ok');break;
   case 502:case 503:case 504:set('verification',t.failed,'issue');break;
  }
 }
 return rows;
}
export function transcript(c:CaseView,graph:GraphView|null,lang:Locale){
 const nodes=c.state.history?.nodes??[],edges=c.state.history?.edges??[];
 return edges.map((id,i)=>{
  const from=nodes[i],to=nodes[i+1];
  const g=graph?.edges.find(e=>e.id===id&&e.fromNode===from&&e.toNode===to);
  return {id,from,to,label:g&&graph?edgeLabel(graph,id,lang)??'#'+id:'#'+id};
 });
}
