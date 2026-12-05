import type {GraphPresentation} from '../shared/inspector/GraphView';
import type {InspectorModel} from '../shared/contracts/inspection';
import type {Locale} from '../shared/ui/locale';
import type {Definition,Run,Preview} from './api';
const pt=(x:number,y:number)=>({x,y});
const landscape:NonNullable<GraphPresentation['layout']>={
 nodes:{10:pt(186,0),90:pt(0,200),91:pt(186,200),92:pt(372,200)},
 edges:{
  101:{from:10,to:90,points:[pt(216,72),pt(216,112),pt(82,112),pt(82,200)],label:pt(82,156)},
  102:{from:10,to:91,points:[pt(268,72),pt(268,200)],label:pt(268,139)},
  103:{from:10,to:92,points:[pt(320,72),pt(320,112),pt(454,112),pt(454,200)],label:pt(454,156)}
 }
};
const portrait:NonNullable<GraphPresentation['layout']>={
 nodes:{10:pt(0,120),90:pt(220,0),91:pt(220,120),92:pt(220,240)},
 edges:{
  101:{from:10,to:90,points:[pt(164,132),pt(180,132),pt(180,36),pt(220,36)],label:pt(198,36)},
  102:{from:10,to:91,points:[pt(164,156),pt(220,156)],label:pt(192,156)},
  103:{from:10,to:92,points:[pt(164,180),pt(180,180),pt(180,276),pt(220,276)],label:pt(198,276)}
 }
};
export function presentation(d:Definition,lang:Locale,narrow=false):GraphPresentation{
 return {compactLabels:true,layout:narrow?portrait:landscape,didactic:{rootNodeId:d.rootNodeId,localized:{lang,edgeIdsOnly:true,nodeWidth:164,nodeHeight:72,nodeTitles:Object.fromEntries(d.graph.nodes.map(n=>[n.id,n.id===d.rootNodeId?d.metadata.find(m=>m.nodeId===n.id&&m.lang===lang)!.title:d.labels.find(l=>l.edgeId===n.id+11&&l.lang===lang)!.text]))}}};
}
export function liveGraph(d:Definition,r?:Run,p?:Preview):InspectorModel{
 return {mode:'local',graphCode:d.graphCode,graph:d.graph,provenance:r?'active-session':'sdk-inspect',
 // State and history are confirmed; edge observations are exclusively the
 // explicitly identified candidate preview. No preview means unknown edges.
 session:r?{nodeId:r.state.nodeId,isTerminal:r.state.isTerminal,title:r.metadata.title,history:r.state.history,context:r.state.context,
 edges:p?.edges.map(({id,availability,enabled,reason})=>({id,availability,enabled,disabledReason:reason??undefined}))??[]}:undefined};
}
export function edgeObservation(r:Run|undefined,p:Preview|undefined,id:number):{availability:"available"|"blocked"|"pending"|"unknown";traversed:boolean}{
 return {availability:p?.edges.find(e=>e.id===id)?.availability??'unknown',traversed:r?.state.history.edges.includes(id)??false};
}
