import type {GraphPresentation} from '../shared/inspector/GraphView';
import type {InspectorModel} from '../shared/contracts/inspection';
import type {Locale} from '../shared/ui/locale';
import {nodes,edgeIds,type Definition,type Run} from './api';

export function presentation(d:Definition,lang:Locale,narrow:boolean):GraphPresentation{
 const width=narrow?174:150,height=76,gap=narrow?42:48;
 const at=(i:number)=>narrow?{x:0,y:i*(height+gap)}:{x:i*(width+gap),y:0};
 return {compactLabels:true,didactic:{rootNodeId:d.rootNodeId,localized:{lang,edgeIdsOnly:true,nodeWidth:width,nodeHeight:height,nodeTitles:Object.fromEntries(d.metadata.filter(m=>m.lang===lang).map(m=>[m.nodeId,m.title]))}},layout:{
  nodes:Object.fromEntries(nodes.map((n,i)=>[n,at(i)])),
  edges:Object.fromEntries(edgeIds.map((id,i)=>{
   const a=at(i),b=at(i+1);
   const from=narrow?{x:a.x+width/2,y:a.y+height}:{x:a.x+width,y:a.y+height/2};
   const to=narrow?{x:b.x+width/2,y:b.y}:{x:b.x,y:b.y+height/2};
   return [id,{from:nodes[i]!,to:nodes[i+1]!,points:[from,to],label:narrow?{x:from.x+28,y:(from.y+to.y)/2}:{x:(from.x+to.x)/2,y:from.y-14}}];
  }))
 }};
}
export function liveGraph(d:Definition,r?:Run):InspectorModel{
 return {mode:'local',graphCode:d.graphCode,graph:d.graph,provenance:r?'active-session':'sdk-inspect',
 session:r?{nodeId:r.state.nodeId,isTerminal:r.state.isTerminal,title:r.metadata.title,history:r.state.history,context:r.state.context,edges:r.edges}:undefined};
}
