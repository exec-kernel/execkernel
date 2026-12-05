import type {GraphPresentation} from '../shared/inspector/GraphView';
import type {InspectorModel} from '../shared/contracts/inspection';
import type {Locale} from '../shared/ui/locale';
import type {Definition,Run} from './api';
const pt=(x:number,y:number)=>({x,y});
const layout:NonNullable<GraphPresentation['layout']>={
 nodes:{10:pt(0,0),20:pt(0,160),90:pt(370,160)},
 edges:{
  101:{from:10,to:20,points:[pt(95,72),pt(95,160)],label:pt(95,116)},
  102:{from:10,to:90,points:[pt(190,36),pt(465,36),pt(465,160)],label:pt(329,36)},
  201:{from:20,to:90,points:[pt(190,196),pt(370,196)],label:pt(280,196)}
 }
};
// A more vertical layout on small screens, still with full labels and no crossing routes.
const portrait:NonNullable<GraphPresentation['layout']>={
 nodes:{10:pt(0,0),20:pt(0,160),90:pt(138,310)},
 edges:{
  101:{from:10,to:20,points:[pt(90,72),pt(90,160)],label:pt(90,127)},
  102:{from:10,to:90,points:[pt(180,36),pt(280,36),pt(280,310)],label:pt(232,94)},
  201:{from:20,to:90,points:[pt(90,232),pt(90,269),pt(228,269),pt(228,310)],label:pt(160,269)}
 }
};
export function presentation(d:Definition,lang:Locale,narrow=false):GraphPresentation{
 return {compactLabels:true,layout:narrow?portrait:layout,didactic:{rootNodeId:d.rootNodeId,localized:{lang,nodeWidth:narrow?180:190,nodeHeight:72,nodeTitles:Object.fromEntries(d.metadata.filter(m=>m.lang===lang).map(m=>[m.nodeId,m.title]))}}};
}
export function liveGraph(d:Definition,r?:Run):InspectorModel{
 return {mode:'local',graphCode:d.graphCode,graph:d.graph,provenance:r?'active-session':'sdk-inspect',
 session:r?{nodeId:r.state.nodeId,isTerminal:r.state.isTerminal,title:r.metadata.title,history:r.state.history,edges:r.edges.map(({id,availability,enabled})=>({id,availability,enabled}))}:undefined};
}
export function edgeObservation(r:Run|undefined,id:number){
 return {availability:r?.edges.find(e=>e.id===id)?.availability??'unknown',traversed:r?.state.history.edges.includes(id)??false};
}
