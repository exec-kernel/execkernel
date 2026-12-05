import type {Definition,Run} from './api';
import type {Locale} from '../shared/ui/locale';
export type ActivityEntry={kind:'root'|'edge'|'terminal';id:number;title:string;detail:string;ordinal:number};
export const teaching={
 en:{
  tryTitle:'What you can try',tryText:'Try 5, 6, 10 and 12 units. Test #103 before choosing it. Click “Source code” to inspect the custom rule and its registration.',
  conceptTitle:'What the elements mean',concepts:[
   ['Custom rule','The built-in custom_rule condition delegates to a registered developer handler. The engine is not modified.'],
   ['Handler','full_boxes is fixed PHP code that returns a boolean. The loader allowlists its name and the runtime registers its actual source.'],
   ['Context','quantity is the candidate input associated with the execution. Only successful navigation commits it.'],
   ['Arguments','box_size is the fixed integer 6 declared in the graph, not an editable context value.'],
   ['Deferred evaluation','The read-only preview does not execute custom code. Pending means that a navigation-time check is deferred, even when enabled=true.'],
   ['Isolated trial','An explicit SDK navigation on a disposable in-memory copy. It can observe acceptance or rejection but does not update the saved execution or the preview.']
  ],shortCircuitTitle:'Short-circuit and independent navigation',shortCircuit:'Below six units the preceding built-in condition blocks #103 and the handler is not evaluated. Otherwise the preview remains pending. The demo requires an accepted trial for the current candidate before choosing #103; the real navigation evaluates the rule independently.',
  initialNote:'Box counts are an arithmetic illustration, never an engine decision. FiberTimeoutDriver runs fixed trusted code cooperatively; it is not strong isolation for untrusted code. The actual handler and registration are available under Source code.',
  latest:'Most recent first',origin:'Reconstructed from verified history and confirmed context. Preview and isolated trial observations are separate; no past rule trace is invented.',
  unavailable:'Activity appears once the execution has been verified.',
  complete:'This terminal belongs to the confirmed execution. The quantity above was committed by successful SDK navigation, not by an isolated trial.',
  completionNote:'Reset starts a new execution with the initial quantity.',
  completionCustom:'The successful real navigation evaluated the registered handler again; a trial is not authorization.',
  activityJump:'Go to activity',previewNote:'Preview and trial do not add history entries.'
 },
 es:{
  tryTitle:'Qué puedes probar',tryText:'Prueba 5, 6, 10 y 12 unidades. Evalúa #103 antes de elegirla. Pulsa «Source code» para ver el código de la regla personalizada y su registro.',
  conceptTitle:'Qué significa cada elemento',concepts:[
   ['Regla personalizada','La condición predefinida custom_rule delega en un handler registrado por el desarrollador. No se modifica el motor.'],
   ['Handler','full_boxes es código PHP fijo que devuelve un booleano. El loader autoriza su nombre y el runtime registra su fuente real.'],
   ['Contexto','quantity es el dato candidato asociado a la ejecución. Solo se confirma al navegar correctamente.'],
   ['Argumentos','box_size es el entero fijo 6 declarado en el grafo, no un valor editable del contexto.'],
   ['Evaluación diferida','El preview de lectura no ejecuta código custom. Pendiente significa que se difiere la evaluación hasta navegar, incluso con enabled=true.'],
   ['Prueba aislada','Navegación SDK explícita sobre una copia desechable en memoria. Observa aceptación o rechazo sin actualizar la ejecución guardada ni el preview.']
  ],shortCircuitTitle:'Cortocircuito y navegación independiente',shortCircuit:'Por debajo de seis unidades, la condición predefinida anterior bloquea #103 y no se evalúa el handler. En otro caso el preview sigue pendiente. La demo exige una prueba aceptada del candidato vigente antes de elegir #103; la navegación real reevalúa la regla independientemente.',
  initialNote:'El recuento de cajas es una ilustración aritmética, no una decisión del motor. FiberTimeoutDriver ejecuta código fijo de confianza cooperativamente; no es aislamiento fuerte para código no confiable. El handler y el registro reales están en Source code.',
  latest:'Más reciente primero',origin:'Reconstruido desde historial verificado y contexto confirmado. Preview y prueba aislada son observaciones separadas; no se inventan trazas pasadas.',
  unavailable:'La actividad aparece cuando se ha verificado la ejecución.',
  complete:'Este terminal pertenece a la ejecución confirmada. La cantidad anterior se ha consolidado mediante una navegación SDK correcta, no mediante una prueba aislada.',
  completionNote:'Reiniciar crea una ejecución nueva con la cantidad inicial.',
  completionCustom:'La navegación real correcta ha vuelto a evaluar el handler registrado; una prueba no es autorización.',
  activityJump:'Ir a la actividad',previewNote:'Preview y prueba no añaden entradas al historial.'
 }
} as const;
export function activity(d:Definition,r:Run,lang:Locale):ActivityEntry[]{
 const es=lang==='es',root=d.rootNodeId,h=r.state.history,quantity=r.state.context.quantity;
 const available=r.edges.filter(e=>e.availability==='available').length;
 const rootEntry:ActivityEntry={kind:'root',id:root,ordinal:1,title:es?'Nodo raíz #'+root+' visitado':'Root node #'+root+' visited',
 detail:r.state.nodeId===root?(es?'El SDK informa de '+available+(available===1?' arista disponible':' aristas disponibles')+' con el contexto confirmado.':'The SDK reports '+available+(available===1?' available edge':' available edges')+' with the confirmed context.'):
 (es?'La definición del grafo establece este nodo como raíz.':'The graph definition designates this node as the root.')};
 if(!r.state.isTerminal)return [rootEntry];
 const edgeId=h.edges[0]!,nodeId=r.state.nodeId,label=d.labels.find(l=>l.edgeId===edgeId&&l.lang===lang)!;
 return [
 {kind:'terminal',id:nodeId,ordinal:3,title:es?'Terminal #'+nodeId+' alcanzado':'Terminal #'+nodeId+' reached',
 detail:(es?'Contexto confirmado: ':'Confirmed context: ')+'quantity='+quantity+'. '+(es?'Sin output terminal.':'No terminal output.')},
 {kind:'edge',id:edgeId,ordinal:2,title:es?'Arista #'+edgeId+' recorrida':'Edge #'+edgeId+' traversed',
 detail:es?'El motor ha desplazado el estado de #'+root+' a #'+nodeId+'. Label de la definición: «'+label.text+'».':
 'The engine moved the state from #'+root+' to #'+nodeId+'. Definition label: “'+label.text+'”.'},
 rootEntry];
}
