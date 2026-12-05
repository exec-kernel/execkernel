import type {GraphPresentation} from '../shared/inspector/GraphView';
import type {InspectorModel} from '../shared/contracts/inspection';
import type {Locale} from '../shared/ui/locale';
import {nodes,edgeIds,type Definition,type Run} from './api';

export function presentation(d:Definition,lang:Locale,narrow:boolean):GraphPresentation{
 const width=narrow?174:160,height=82,hgap=60,vgap=narrow?44:62;
 const pt=(x:number,y:number)=>({x,y});
 const at=(i:number)=>narrow?pt(0,i*(height+vgap)):pt(([0,1,2,2,1][i]!)*(width+hgap),i<3?0:height+vgap);
 return {compactLabels:true,didactic:{rootNodeId:d.rootNodeId,localized:{lang,edgeIdsOnly:true,nodeWidth:width,nodeHeight:height,nodeTitles:Object.fromEntries(d.metadata.filter(m=>m.lang===lang).map(m=>[m.nodeId,m.title]))}},layout:{
  nodes:Object.fromEntries(nodes.map((n,i)=>[n,at(i)])),
  edges:Object.fromEntries(edgeIds.map((id,i)=>{
   const a=at(i),b=at(i+1);
   const vertical=a.x===b.x;
   const right=b.x>a.x;
   const from=vertical?pt(a.x+width/2,a.y+height):pt(right?a.x+width:a.x,a.y+height/2);
   const to=vertical?pt(b.x+width/2,b.y):pt(right?b.x:b.x+width,b.y+height/2);
   const label=vertical?pt(from.x+28,(from.y+to.y)/2):pt((from.x+to.x)/2,from.y-14);
   return [id,{from:nodes[i]!,to:nodes[i+1]!,points:[from,to],label}];
  }))
 }};
}
export function liveGraph(d:Definition,r?:Run):InspectorModel{
 return {mode:'local',graphCode:d.graphCode,graph:d.graph,provenance:r?'active-session':'sdk-inspect',
 session:r?{nodeId:r.state.nodeId,isTerminal:r.state.isTerminal,title:r.metadata.title,history:r.state.history,context:r.state.context,edges:r.edges}:undefined};
}
