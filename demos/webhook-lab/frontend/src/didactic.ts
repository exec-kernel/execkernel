import {keys,type Definition,type Run} from './api';
import type {Locale} from '../shared/ui/locale';

export const teaching={
 en:{
  tryTitle:'What you can try',tryText:'Select a product and quantity, confirm, then choose the warehouse and priority. The first step updates context only. After the second, inspect the actual receiver status and copy the original JSON. Reset to try a different dispatch. Click “Source code” to inspect the webhook delivery and receiver implementation.',
  conceptsTitle:'How the webhook works',concepts:[
   ['Metadata','The two forms use the input metadata of the current node. The application validates and submits the draft when you confirm a transition.'],
   ['Confirmed context','The SDK accumulates the submitted values during navigation. A draft is not part of the committed context or webhook.'],
   ['Terminal subscription','Only node #90 subscribes to execkernel.node.terminal. This is a runtime event, not a declared terminal output.'],
   ['Commit and dispatch','The application saves the terminal state before publishing the deferred event batch. The real SDK dispatcher sends one HTTP POST with the resulting context and event identifiers.'],
   ['Receiver and acknowledgement','The private Node receiver checks the JSON and echoes the exact bytes. Only HTTP 200 with a matching body is recorded as received.'],
   ['Delivery is independent','Reaching the terminal does not guarantee delivery. A rejected or unconfirmed receipt does not undo the transition. Reading the execution, changing language or copying JSON never resends it. This demo has no durable outbox or automatic retry.']
  ],
  activity:'Activity',latest:'Most recent first',activityJump:'Go to activity',
  origin:'Reconstructed from the verified SDK history, committed context and persisted delivery observation. No callback trace or arrival timestamp is inferred.',
  unavailable:'Activity appears once the execution has been verified.',
  sourceTitle:'Webhook implementation',sourceDescription:'Exact reviewed application files bundled with this build: dispatcher/transport observation, persistence and deferred publication, private receiver. The installed graph fixture is verified before viewing. No credentials or arbitrary files.'
 },
 es:{
  tryTitle:'Qué puedes probar',tryText:'Selecciona producto y cantidad, confirma y después elige almacén y prioridad. El primer paso solo actualiza el contexto. Al confirmar el segundo, examina el estado real del receptor y copia el JSON original. Reinicia para probar otra expedición. Pulsa «Source code» para ver el código del envío y del receptor del webhook.',
  conceptsTitle:'Cómo funciona el webhook',concepts:[
   ['Metadatos','Los dos formularios usan los metadatos de entrada del nodo actual. La aplicación valida y envía el borrador al confirmar una transición.'],
   ['Contexto confirmado','El SDK acumula los valores enviados durante la navegación. Un borrador no forma parte del contexto guardado ni del webhook.'],
   ['Suscripción terminal','Solo el nodo #90 se suscribe a execkernel.node.terminal. Es un evento de ejecución, no una salida terminal declarada.'],
   ['Commit y envío','La aplicación guarda el estado terminal antes de publicar el lote diferido de eventos. El dispatcher real del SDK envía un POST HTTP con el contexto resultante y los identificadores del evento.'],
   ['Receptor y acuse','El receptor Node privado comprueba el JSON y devuelve los bytes exactos. Solo un HTTP 200 con cuerpo coincidente se registra como recibido.'],
   ['Entrega independiente','Alcanzar el terminal no garantiza la entrega. Un acuse rechazado o sin confirmar no deshace la transición. Leer la ejecución, cambiar de idioma o copiar el JSON no lo reenvía. La demo no tiene outbox duradero ni reintentos automáticos.']
  ],
  activity:'Actividad',latest:'Más reciente primero',activityJump:'Ir a la actividad',
  origin:'Reconstruido desde el historial verificado del SDK, el contexto confirmado y la observación de entrega guardada. No se infieren trazas de callbacks ni horas de recepción.',
  unavailable:'La actividad aparece cuando se ha verificado la ejecución.',
  sourceTitle:'Implementación del webhook',sourceDescription:'Archivos de aplicación exactos y revisados incluidos en este build: dispatcher/observación del transporte, persistencia y publicación diferida, receptor privado. Se verifica el fixture instalado antes de mostrarlos. Sin credenciales ni archivos arbitrarios.'
 }
} as const;

export type ActivityEntry={kind:'root'|'node'|'edge'|'terminal'|'delivery';id:number;ordinal:number;title:string;detail:string;deliveryStatus?:'received'|'rejected'|'unconfirmed'};
/** Only confirmed path/context plus the persisted transport observation.
 * A terminal without an observed attempt is not evidence that a POST occurred. */
export function activity(d:Definition,r:Run,lang:Locale):ActivityEntry[]{
 const es=lang==='es',h=r.state.history,result:ActivityEntry[]=[];
 const add=(e:Omit<ActivityEntry,'ordinal'>)=>result.push({...e,ordinal:result.length+1});
 h.nodes.forEach((id,i)=>{
  if(i){
   const edgeId=h.edges[i-1]!,from=h.nodes[i-1]!;
   const label=d.graph.labels.find(l=>l.edgeId===edgeId&&l.lang===lang)!.text;
   const values=keys.slice((i-1)*2,i*2).map(key=>key+' = '+String(r.state.context[key])).join(' · ');
   add({kind:'edge',id:edgeId,title:es?'Arista #'+edgeId+' recorrida':'Edge #'+edgeId+' traversed',
    detail:(es?'De #'+from+' a #'+id+'. «'+label+'». Contexto confirmado: ':'From #'+from+' to #'+id+'. “'+label+'”. Confirmed context: ')+values+'.'});
  }
  const terminal=d.graph.nodes.find(n=>n.id===id)!.isTerminal;
  const title=d.metadata.find(m=>m.nodeId===id&&m.lang===lang)!.title;
  const detail=terminal?(es?'Expedición confirmada. Suscripción terminal; sin output declarado. El resultado de entrega es independiente.':'Dispatch confirmed. Terminal subscription; no declared output. Delivery is a separate outcome.'):
   id===r.state.nodeId?(es?'El SDK informa de '+r.edges.length+' arista disponible.':'The SDK reports '+r.edges.length+' available edge.'):
   (es?'Nodo visitado según el historial confirmado.':'Visited node according to confirmed history.');
  add({kind:terminal?'terminal':i?'node':'root',id,title:(es?(terminal?'Terminal':i?'Nodo':'Nodo raíz'):(terminal?'Terminal':i?'Node':'Root node'))+' #'+id+' · '+title,detail});
 });
 const receipt=r.delivery;
 if(receipt.attemptsObserved===1){
  const n=new TextEncoder().encode(receipt.request.body).length;
  const received=receipt.status==='received',rejected=receipt.status==='rejected';
  const status=receipt.httpStatus===null?(es?'sin estado HTTP registrado':'no recorded HTTP status'):'HTTP '+receipt.httpStatus;
  add({kind:'delivery',id:d.webhook.nodeId,deliveryStatus:receipt.status,
   title:received?(es?'JSON recibido · HTTP 200':'JSON received · HTTP 200'):rejected?(es?'Entrega rechazada · '+status:'Delivery rejected · '+status):(es?'POST observado · entrega sin confirmar':'POST observed · delivery unconfirmed'),
   detail:received?(es?'Un intento observado; '+n+' bytes recibidos coinciden con el cuerpo enviado.':'One observed attempt; '+n+' received bytes match the request body.'):
    (es?'Un intento observado; '+status+'. No consta un acuse coincidente.':'One observed attempt; '+status+'. No matching acknowledgement is recorded.')});
 }
 return result.reverse();
}
