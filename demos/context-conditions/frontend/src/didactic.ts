import type {Definition,Run} from './api';
import type {Locale} from '../shared/ui/locale';
export type ActivityEntry={kind:'root'|'edge'|'terminal';id:number;title:string;detail:string;ordinal:number};
export const teaching={
 en:{
  tryTitle:'What you can try',tryText:'Change score or bonus, inspect the preview, then choose an available route. Only successful navigation commits the candidate.',
  conceptTitle:'What the elements mean',concepts:[
   ['Context','Data associated with an execution. The confirmed values belong to the saved run; the candidate is provisional.'],
   ['Condition','A declared restriction on an edge. In this example, context_value compares a context value with a typed operand.'],
   ['Availability','The engine’s evaluation of the edge. More than one route can be available. The visitor chooses the route.'],
   ['Preview','Evaluation of a candidate without moving the node or committing its context.'],
   ['Navigation','A real transition that re-evaluates the submitted candidate and commits it on success.']
  ],shortCircuitTitle:'Short-circuit evaluation',shortCircuit:'A condition failure can stop evaluation of the remaining conditions on that edge. Not evaluated is different from failed. The displayed traces come from the engine, not a browser evaluator.',
  initialNote:'Initial context is supplied when the application starts the run; it is not an extra graph rule.',
  latest:'Most recent first',origin:'Reconstructed from verified execution history and confirmed context. A preview is not a transition; past evaluation traces are not recorded here.',
  unavailable:'Activity appears once the execution has been verified.',
  complete:'The terminal was reached by a successful navigation. The context above is the confirmed context of the saved execution, not a pending candidate.',
  completionNote:'The engine re-evaluated the submitted candidate before committing the transition. Reset starts a new execution with the initial values.',
  activityJump:'Go to activity',previewNote:'Preview only · no new history entry.'
 },
 es:{
  tryTitle:'Qué puedes probar',tryText:'Cambia score o bonus, observa el preview y elige una ruta disponible. Solo la navegación correcta confirma el candidato.',
  conceptTitle:'Qué significa cada elemento',concepts:[
   ['Contexto','Datos asociados a la ejecución. Los valores confirmados pertenecen al run guardado; el candidato es provisional.'],
   ['Condición','Restricción declarada sobre una arista. Aquí context_value compara un valor del contexto con un operando tipado.'],
   ['Disponibilidad','Resultado de evaluación del motor. Puede haber varias rutas disponibles; el visitante elige cuál recorrer.'],
   ['Preview','Evaluación de un candidato sin avanzar ni consolidar el contexto.'],
   ['Navegación','Transición real que reevalúa el candidato enviado y lo confirma si tiene éxito.']
  ],shortCircuitTitle:'Cortocircuito de condiciones',shortCircuit:'Un fallo puede detener la evaluación de las demás condiciones de esa arista. No evaluada no significa incumplida. Las trazas mostradas proceden del motor, no de un evaluador del navegador.',
  initialNote:'El contexto inicial es un parámetro de inicio de la aplicación, no una regla adicional del grafo.',
  latest:'Más reciente primero',origin:'Reconstruido desde el historial verificado y el contexto confirmado. Un preview no es una transición; aquí no se registran trazas de evaluación pasadas.',
  unavailable:'La actividad aparece cuando se ha verificado la ejecución.',
  complete:'El terminal se ha alcanzado mediante una navegación correcta. El contexto anterior es el confirmado de la ejecución guardada, no un candidato pendiente.',
  completionNote:'El motor ha reevaluado el candidato enviado antes de consolidar la transición. Reiniciar crea una ejecución nueva con los valores iniciales.',
  activityJump:'Ir a la actividad',previewNote:'Solo preview · no se añade una entrada al historial.'
 }
} as const;
export function activity(d:Definition,r:Run,lang:Locale):ActivityEntry[]{
 const es=lang==='es',root=d.rootNodeId,context=r.state.context,h=r.state.history;
 const count=r.edges.filter(e=>e.availability==='available').length;
 const rootEntry:ActivityEntry={kind:'root',id:root,ordinal:1,title:es?'Nodo raíz #'+root+' visitado':'Root node #'+root+' visited',
 detail:r.state.nodeId===root?(es?'El SDK informa de '+count+(count===1?' arista disponible':' aristas disponibles')+' con el contexto confirmado.':'The SDK reports '+count+(count===1?' available edge':' available edges')+' with the confirmed context.'):
 (es?'La definición del grafo establece este nodo como raíz.':'The graph definition designates this node as the root.')};
 if(!r.state.isTerminal)return [rootEntry];
 const edgeId=h.edges[0]!,nodeId=r.state.nodeId,label=d.labels.find(l=>l.edgeId===edgeId&&l.lang===lang)!;
 return [
 {kind:'terminal',id:nodeId,ordinal:3,title:es?'Terminal #'+nodeId+' alcanzado':'Terminal #'+nodeId+' reached',
 detail:(es?'Contexto confirmado: ':'Confirmed context: ')+'score='+context.score+', bonus='+String(context.bonus)+'. '+(es?'El SDK no devuelve output terminal.':'The SDK returns no terminal output.')},
 {kind:'edge',id:edgeId,ordinal:2,title:es?'Arista #'+edgeId+' recorrida':'Edge #'+edgeId+' traversed',
 detail:es?'El motor ha desplazado el estado de #'+root+' a #'+nodeId+'. Label de la definición: «'+label.text+'».':
 'The engine moved the state from #'+root+' to #'+nodeId+'. Definition label: “'+label.text+'”.'},
 rootEntry];
}
