import type {Definition,Run} from './api';
import type {Locale} from '../shared/ui/locale';

export type ActivityEntry={kind:'root'|'node'|'edge'|'terminal';id:number;title:string;detail:string;ordinal:number};
export const teaching={
 en:{
  tryTitle:'What you can try',tryText:'Switch EN/ES and watch the titles, descriptions and actions update without changing the current node or path. Then choose an action and see what data the engine returns for the next node.',
  conceptTitle:'What the elements mean',concepts:[
   ['Node metadata','Information attached to a node that the application can use to build a screen.'],
   ['Edge labels','Information attached to an edge that lets the application present an action to the user.'],
   ['Extras','Additional data defined by the developer and interpreted by the application.'],
   ['Localization','Different language representations of the same graph elements.']
  ],latest:'Most recent first',origin:'Reconstructed from verified history. Earlier labels and metadata are read from the definition in the selected language, not from recorded past payloads.',
  unavailable:'Activity appears once the execution has been verified.',
  complete:'You completed the path using an interface built from the graph’s labels and metadata. The presentation can change without changing its structure or execution logic.',
  noOutput:'This terminal has its own metadata but returns no terminal output.',
  mobileGraph:'Use zoom or expand Edge states to read the full localized labels.',
  activityJump:'Go to activity'
 },
 es:{
  tryTitle:'Qué puedes probar',tryText:'Cambia el idioma y observa cómo se actualizan los títulos, las descripciones y las acciones sin cambiar el nodo actual ni el recorrido. Después, elige una acción y observa los datos que devuelve el motor para el siguiente nodo.',
  conceptTitle:'Qué significa cada elemento',concepts:[
   ['Metadata de nodo','Información asociada a un nodo que la aplicación puede utilizar para construir una pantalla.'],
   ['Labels de arista','Información asociada a una arista que permite presentar una acción al usuario.'],
   ['Extras','Datos adicionales definidos por el desarrollador e interpretados por la aplicación.'],
   ['Localización','Diferentes representaciones lingüísticas de los mismos elementos del grafo.']
  ],latest:'Más reciente primero',origin:'Reconstruido desde el historial verificado. Los labels y la metadata anteriores se consultan en la definición en el idioma elegido, no en un registro de payloads pasados.',
  unavailable:'La actividad aparece cuando se ha verificado la ejecución.',
  complete:'Has completado el recorrido utilizando una interfaz construida a partir de los labels y la metadata del grafo. La presentación puede cambiar sin modificar su estructura ni su lógica de ejecución.',
  noOutput:'Este terminal tiene metadata propia, pero no devuelve ningún output terminal.',
  mobileGraph:'Usa el zoom o despliega Estado de las aristas para leer los labels localizados completos.',
  activityJump:'Ir a la actividad'
 }
} as const;

export function activity(d:Definition,r:Run,lang:Locale):ActivityEntry[]{
 // Never append a synthetic event on a locale read. Derive exactly one entry
 // per visited node and traversed edge from the already validated run.
 const es=lang==='es',entries:ActivityEntry[]=[],h=r.state.history;
 const push=(kind:ActivityEntry['kind'],id:number,title:string,detail:string)=>entries.push({kind,id,title,detail,ordinal:entries.length+1});
 const metadata=(id:number)=>d.metadata.find(m=>m.nodeId===id&&m.lang===lang)!;
 function node(id:number,current:boolean){
  const root=id===d.rootNodeId,terminal=d.graph.nodes.find(n=>n.id===id)!.isTerminal;
  const m=current?r.metadata:metadata(id);
  const title=root?(es?'Nodo raíz #'+id+' visitado':'Root node #'+id+' visited'):
   terminal?(es?'Terminal #'+id+' alcanzado':'Terminal #'+id+' reached'):(es?'Nodo #'+id+' visitado':'Node #'+id+' visited');
  let detail:string;
  if(current){
   detail=es?'El SDK devuelve «'+m.title+'» con su subtítulo, descripción y extras ('+m.extras.icon+', '+m.extras.tone+').':
    'The SDK returns “'+m.title+'” with its subtitle, description and extras ('+m.extras.icon+', '+m.extras.tone+').';
   if(terminal)detail+=es?' Es metadata del terminal, no un output.':' This is terminal metadata, not an output.';
   else if(r.edges.length)detail+=es?' Las acciones muestran los labels de '+r.edges.map(e=>'#'+e.id).join(', ')+'.':' The actions display the labels of '+r.edges.map(e=>'#'+e.id).join(', ')+'.';
  }else{
   detail=es?'En la definición, este nodo tiene la metadata «'+m.title+'» ('+lang.toUpperCase()+').':
    'In the definition, this node has the metadata “'+m.title+'” ('+lang.toUpperCase()+').';
  }
  push(root?'root':terminal?'terminal':'node',id,title,detail);
 }
 node(h.nodes[0]!,h.nodes.length===1);
 for(let i=0;i<h.edges.length;i++){
  const id=h.edges[i]!,from=h.nodes[i]!,to=h.nodes[i+1]!,label=d.labels.find(l=>l.edgeId===id&&l.lang===lang)!;
  push('edge',id,es?'Arista #'+id+' recorrida':'Edge #'+id+' traversed',
   es?'El motor ha desplazado el estado de #'+from+' a #'+to+'. Su label en la definición es «'+label.text+'» ('+lang.toUpperCase()+').':
   'The engine moved the state from #'+from+' to #'+to+'. Its label in the definition is “'+label.text+'” ('+lang.toUpperCase()+').');
  node(to,i===h.edges.length-1);
 }
 return entries.reverse();
}
