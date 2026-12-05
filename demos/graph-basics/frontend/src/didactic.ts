import type {Definition,Run} from './api';
import type {Locale} from '../shared/ui/locale';
export type ActivityEntry={kind:'root'|'node'|'edge'|'terminal';id:number;title:string;detail:string;ordinal:number};
const ids=(numbers:number[])=>numbers.map(n=>'#'+n).join(', ');
export function activity(d:Definition,r:Run,lang:Locale):ActivityEntry[]{
 const es=lang==='es',entries:ActivityEntry[]=[];
 const h=r.state.history;
 function node(id:number,current:boolean){
  const n=d.graph.nodes.find(n=>n.id===id);
  if(!n)return;
  const root=id===d.rootNodeId;
  const kind=root?'root':n.isTerminal?'terminal':'node';
  const title=root?(es?'Nodo raíz #'+id+' visitado':'Root node #'+id+' visited')
   :n.isTerminal?(es?'Terminal #'+id+' alcanzado':'Terminal #'+id+' reached')
   :(es?'Nodo #'+id+' visitado':'Node #'+id+' visited');
  let detail:string;
  if(n.isTerminal)detail=es?'El recorrido ha terminado: el terminal no ofrece nuevas transiciones.':'The path is complete: the terminal offers no further transitions.';
  else{
   const start=root?(es?'La ejecución comienza aquí porque es la raíz definida del grafo.':'Execution starts here because this is the defined graph root.'):
    (es?'El motor sitúa la ejecución en este nodo.':'The engine places the execution at this node.');
   const outgoing=current?r.edges.map(e=>e.id):d.graph.edges.filter(e=>e.fromNode===id).map(e=>e.id);
   const suffix=current?(es?' El motor informa como disponibles '+ids(outgoing)+'.':' The engine reports '+ids(outgoing)+' as available.'):
    (es?' En la definición salen de él '+ids(outgoing)+'.':' In the definition, '+ids(outgoing)+' leave this node.');
   detail=start+(outgoing.length?suffix:'');
  }
  entries.push({kind,id,title,detail,ordinal:entries.length+1});
 }
 node(h.nodes[0]!,h.nodes.length===1);
 for(let i=0;i<h.edges.length;i++){
  const id=h.edges[i]!,from=h.nodes[i]!,to=h.nodes[i+1]!;
  entries.push({kind:'edge',id,title:es?'Arista #'+id+' recorrida':'Edge #'+id+' traversed',
   detail:es?'El motor ha desplazado el estado del nodo #'+from+' al nodo #'+to+'.':'The engine moved the state from node #'+from+' to node #'+to+'.',
   ordinal:entries.length+1});
  node(to,i===h.edges.length-1);
 }
 return entries.reverse();
}
export const teaching={
 en:{tryTitle:'What you can try',tryText:'Choose a transition below. Compare the current node and highlighted edges in the graph, then try another path with Reset.',conceptTitle:'What the elements mean',concepts:[
  ['Graph','The complete directed structure: all nodes and the edges connecting them.'],
  ['Root','The designated starting node (#10).'],
  ['Node','A state in the graph. Node #20 can lead to either terminal.'],
  ['Edge','A directed transition, identified by its own number.'],
  ['Terminal','An end node (#90 or #91). No further transition is possible.']
 ],noConditions:'This example has no conditions: the engine reports the outgoing edges of the current non-terminal node.',latest:'Most recent first',origin:'Reconstructed from the confirmed execution history and graph definition, not a timestamped event log.',unavailable:'Activity appears once the execution has been verified.',complete:(n:number,path:string,edges:number)=>'You reached terminal #'+n+' via '+path+'. The engine followed '+edges+(edges===1?' directed edge':' directed edges')+' from its root and finished without an output.'},
 es:{tryTitle:'Qué puedes probar',tryText:'Elige una transición. Compara el nodo actual y las aristas resaltadas en el grafo; después prueba otro recorrido con Reiniciar.',conceptTitle:'Qué significa cada elemento',concepts:[
  ['Grafo','La estructura dirigida completa: todos los nodos y las aristas que los conectan.'],
  ['Raíz','El nodo de inicio designado (#10).'],
  ['Nodo','Un estado del grafo. El nodo #20 puede llevar a cualquiera de los terminales.'],
  ['Arista','Una transición dirigida, identificada por su propio número.'],
  ['Terminal','Un nodo final (#90 o #91). No admite más transiciones.']
 ],noConditions:'Este ejemplo no tiene condiciones: el motor informa de las aristas salientes del nodo actual no terminal.',latest:'Más reciente primero',origin:'Reconstruido a partir del historial confirmado y de la definición del grafo, no de un registro de eventos con tiempos.',unavailable:'La actividad aparece cuando se ha verificado la ejecución.',complete:(n:number,path:string,edges:number)=>'Has alcanzado el terminal #'+n+' mediante '+path+'. El motor ha recorrido '+edges+(edges===1?' arista dirigida':' aristas dirigidas')+' desde la raíz y ha finalizado sin output.'}
} as const;
