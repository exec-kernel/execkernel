import type {GraphPresentation} from '../shared/inspector/GraphView';
import type {InspectorModel} from '../shared/contracts/inspection';
import type {Locale} from '../shared/ui/locale';
import type {Definition,Run} from './api';
const pt=(x:number,y:number)=>({x,y});
// Four branches in the approved star, with disjoint orthogonal routes.
const landscape:NonNullable<GraphPresentation['layout']>={
 nodes:{10:pt(255,0),90:pt(0,218),91:pt(170,218),92:pt(340,218),93:pt(510,218)},
 edges:{
  101:{from:10,to:90,points:[pt(270,72),pt(270,102),pt(75,102),pt(75,218)],label:pt(75,161)},
  102:{from:10,to:91,points:[pt(310,72),pt(310,154),pt(245,154),pt(245,218)],label:pt(245,190)},
  103:{from:10,to:92,points:[pt(350,72),pt(350,154),pt(415,154),pt(415,218)],label:pt(415,190)},
  104:{from:10,to:93,points:[pt(390,72),pt(390,102),pt(585,102),pt(585,218)],label:pt(585,161)}
 }
};
// Narrow view: root on the left, four terminals in a single vertical column.
// Fan-out lanes leave the root's right side in vertical order. No crossings.
const portrait:NonNullable<GraphPresentation['layout']>={
 nodes:{10:pt(0,194),90:pt(242,0),91:pt(242,128),92:pt(242,256),93:pt(242,384)},
 edges:{
  101:{from:10,to:90,points:[pt(150,205),pt(168,205),pt(168,36),pt(242,36)],label:pt(205,36)},
  102:{from:10,to:91,points:[pt(150,221),pt(187,221),pt(187,164),pt(242,164)],label:pt(214,164)},
  103:{from:10,to:92,points:[pt(150,239),pt(187,239),pt(187,292),pt(242,292)],label:pt(214,292)},
  104:{from:10,to:93,points:[pt(150,255),pt(168,255),pt(168,420),pt(242,420)],label:pt(205,420)}
 }
};
export function presentation(d:Definition,lang:Locale,narrow=false):GraphPresentation{
 // Edge IDs remain concise, while terminal type names identify the four outputs.
 // Full localized SDK labels remain in the textual edge details and action buttons.
 return {compactLabels:true,layout:narrow?portrait:landscape,didactic:{rootNodeId:d.rootNodeId,localized:{lang,edgeIdsOnly:true,nodeWidth:150,nodeHeight:72,nodeTitles:Object.fromEntries(d.graph.nodes.map(n=>[n.id,n.id===d.rootNodeId?d.metadata.find(m=>m.nodeId===n.id&&m.lang===lang)!.title:d.outputDefinitions.find(o=>o.nodeId===n.id)!.type]))}}};
}
export function liveGraph(d:Definition,r?:Run):InspectorModel{
 return {mode:'local',graphCode:d.graphCode,graph:d.graph,provenance:r?'active-session':'sdk-inspect',
 session:r?{nodeId:r.state.nodeId,isTerminal:r.state.isTerminal,title:r.metadata.title,history:r.state.history,edges:r.edges.map(({id,availability,enabled})=>({id,availability,enabled}))}:undefined};
}
export function edgeObservation(r:Run|undefined,id:number){
 return {availability:r?.edges.find(e=>e.id===id)?.availability??'unknown',traversed:r?.state.history.edges.includes(id)??false};
}
