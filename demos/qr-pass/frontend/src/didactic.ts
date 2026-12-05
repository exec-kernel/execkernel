import type {Definition,Run} from './api';
import type {Locale} from '../shared/ui/locale';

export const teaching={
 en:{
  tryTitle:'What you can try',tryText:'Enter a fictional first name, then confirm. The terminal returns a personalized custom output. Scan the QR or follow its exact URL below it. Reset to try a different name; neither opening the link nor scanning it changes the execution. Click “Source code” to inspect the custom output type, its validator and output hook.',
  conceptsTitle:'How custom outputs work',concepts:[
   ['Metadata and context','The form uses the root node metadata. The application validates the name and submits it when you confirm. Only the committed name becomes part of the SDK context.'],
   ['Registered type','The plugin registers qr-pass through addTerminalOutputType. Its validator checks the output fields, name, trusted origin and exact encoded path. An unknown type or an invalid output is rejected by the SDK.'],
   ['Output hook','The graph has no declared terminal output. QrPassPayloadHook builds a new outputs[] entry from the confirmed name only at terminal #90. The registry validates that entry before the result is accepted.'],
   ['Output contract','The real output carries its type, URL, localized label, new_tab behavior and name. The URL is formed on the server from the configured origin, not from a visitor-supplied host.'],
   ['Application rendering','The application verifies the SDK result and uses its URL for both the local QR and the link. The engine does not draw QR codes or open browsers. This is different from adding data to extras.'],
   ['Consumption is independent','Opening or scanning the pass is not another engine transition. The welcome page is stateless and is not an access credential. The phone must reach the configured origin; the name is visible in the URL.']
  ],
  activity:'Activity',latest:'Most recent first',activityJump:'Go to activity',
  origin:'Reconstructed from the verified SDK history, committed context and terminal output. No scan, link visit or callback trace is inferred.',
  unavailable:'Activity appears once the execution has been verified.',
  sourceTitle:'Custom output implementation',sourceDescription:'Exact manifest, validator, payload hook, plugin and registration files from the local PHP application, verified against this build. No credentials or arbitrary files.'
 },
 es:{
  tryTitle:'Qué puedes probar',tryText:'Introduce un nombre ficticio y confirma. El terminal devuelve un output personalizado. Escanea el QR o abre su URL exacta debajo. Reinicia para probar otro nombre; ni abrir el enlace ni escanearlo cambia la ejecución. Pulsa «Source code» para ver el código del tipo de output personalizado, su validador y su output hook.',
  conceptsTitle:'Cómo funcionan los outputs personalizados',concepts:[
   ['Metadatos y contexto','El formulario usa los metadatos de la raíz. La aplicación valida el nombre y lo envía al confirmar. Solo el nombre confirmado pasa al contexto del SDK.'],
   ['Tipo registrado','El plugin registra qr-pass mediante addTerminalOutputType. Su validador comprueba los campos del output, el nombre, el origen confiable y la ruta codificada exacta. El SDK rechaza un tipo desconocido o un output inválido.'],
   ['Output hook','El grafo no declara ningún output terminal. QrPassPayloadHook construye una entrada en outputs[] a partir del nombre confirmado solo en el terminal #90. El registro valida la entrada antes de aceptar el resultado.'],
   ['Contrato de salida','El output real contiene tipo, URL, etiqueta traducida, comportamiento new_tab y nombre. La URL se forma en el servidor a partir del origen configurado, no de un host facilitado por el visitante.'],
   ['Representación en la app','La aplicación verifica el resultado del SDK y usa su URL para el QR local y el enlace. El motor no dibuja códigos QR ni abre navegadores. Es distinto de añadir datos a extras.'],
   ['Consumo independiente','Abrir o escanear la acreditación no es otra transición del motor. La bienvenida no tiene estado ni es una credencial de acceso. El teléfono debe alcanzar el origen configurado; el nombre es visible en la URL.']
  ],
  activity:'Actividad',latest:'Más reciente primero',activityJump:'Ir a la actividad',
  origin:'Reconstruido desde el historial verificado del SDK, el contexto confirmado y el output terminal. No se infieren escaneos, visitas al enlace ni trazas de callbacks.',
  unavailable:'La actividad aparece cuando se ha verificado la ejecución.',
  sourceTitle:'Implementación del output personalizado',sourceDescription:'Manifest, validador, payload hook, plugin y registro exactos de la aplicación PHP local, verificados con este build. Sin credenciales ni archivos arbitrarios.'
 }
} as const;

export type ActivityEntry={kind:'root'|'edge'|'terminal';id:number;ordinal:number;title:string;detail:string};
/** Terminal output is evidence in the terminal entry, not a fictional second
 * transition or an observation of QR/link consumption. */
export function activity(d:Definition,r:Run,lang:Locale):ActivityEntry[]{
 const es=lang==='es',h=r.state.history,result:ActivityEntry[]=[];
 const add=(e:Omit<ActivityEntry,'ordinal'>)=>result.push({...e,ordinal:result.length+1});
 h.nodes.forEach((id,i)=>{
  if(i){
   const edgeId=h.edges[i-1]!,from=h.nodes[i-1]!;
   const label=d.graph.labels.find(l=>l.edgeId===edgeId&&l.lang===lang)!.text;
   add({kind:'edge',id:edgeId,title:es?'Arista #'+edgeId+' recorrida':'Edge #'+edgeId+' traversed',
    detail:(es?'De #'+from+' a #'+id+'. «'+label+'». Contexto confirmado: ':'From #'+from+' to #'+id+'. “'+label+'”. Confirmed context: ')+'name = '+r.state.context.name+'.'});
  }
  const terminal=d.graph.nodes.find(n=>n.id===id)!.isTerminal;
  const title=d.metadata.find(m=>m.nodeId===id&&m.lang===lang)!.title;
  const detail=terminal&&r.output?(es?'Output '+r.output.type+' verificado: '+r.output.content+'. La aplicación representa la URL de ese output; no consta un escaneo.':'Verified '+r.output.type+' output: '+r.output.content+'. The application renders its URL; no scan is recorded.'):
   id===r.state.nodeId?(es?'El SDK informa de '+r.edges.length+' arista disponible.':'The SDK reports '+r.edges.length+' available edge.'):
   (es?'Nodo visitado según el historial confirmado.':'Visited node according to confirmed history.');
  add({kind:terminal?'terminal':'root',id,title:(es?(terminal?'Terminal':'Nodo raíz'):(terminal?'Terminal':'Root node'))+' #'+id+' · '+title,detail});
 });
 return result.reverse();
}
