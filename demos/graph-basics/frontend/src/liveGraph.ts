import type {InspectorModel} from '../shared/contracts/inspection';
import type {Definition,Run} from './api';
export function liveGraph(d:Definition,r?:Run):InspectorModel{
 return {mode:'local',graphCode:d.graphCode,graph:d.graph,provenance:r?'active-session':'sdk-inspect',
  session:r?{nodeId:r.state.nodeId,isTerminal:r.state.isTerminal,title:r.title,history:r.state.history,
    edges:r.edges.map(({id,availability,enabled})=>({id,availability,enabled}))}:undefined};
}
export function edgeObservation(r:Run|undefined,id:number){
 const available=r?.edges.find(e=>e.id===id)?.availability;
 const traversed=r?.state.history.edges.includes(id)??false;
 return {availability:available??'unknown',traversed};
}
