import type {Definition,Run,Output} from './api';
import type {Locale} from '../shared/ui/locale';
export type ActivityEntry={kind:'root'|'edge'|'terminal';id:number;title:string;detail:string;ordinal:number};

export const teaching={
 en:{
  tryTitle:'What you can try',tryText:'Choose an output, compare the result with the SDK payload and switch EN/ES. Try another type with Reset. Navigation occurs only if you choose to open the destination.',
  conceptTitle:'What the output types mean',concepts:[
   ['redirect','A destination for the application to redirect to. The engine does not navigate the browser.'],
   ['url','A URL that an application can present as an optional link.'],
   ['content','Content returned to the application. This demo renders it as plain text.'],
   ['mixed','One output containing both content and a URL.']
  ],fieldsTitle:'Optional fields',fields:[
   ['label','Suggested action text; when absent, the application may supply its own label.'],
   ['open_behavior','Opening preference returned as data. The application decides how to apply it.'],
   ['lang','Language of the declaration; null means language-neutral in this example.']
  ],note:'A terminal can also finish without an output (see B01 and B02). This example has one effective output per terminal.',
  latest:'Most recent first',origin:'Reconstructed from verified execution history and the current SDK payload. Browser navigation is not a graph event.',
  unavailable:'Activity appears once the execution has been verified.',
  complete:'The execution has finished. The result above is the effective output returned by the SDK, separate from the metadata of the terminal.',
  consumption:'Opening a destination or displaying content is an application decision, not an additional transition.',
  activityJump:'Go to activity',
  outputMeaning:{
   redirect:'A redirect destination and its opening preference are returned. The application can navigate when explicitly requested.',
   url:'A language-neutral URL without a label is returned. The application supplies the link text.',
   content:'Content is returned without a URL. The application renders the text.',
   mixed:'Content and a URL are returned together in a single output.'
  }
 },
 es:{
  tryTitle:'Qué puedes probar',tryText:'Elige un output, compara el resultado con el payload del SDK y cambia EN/ES. Prueba otro tipo con Reiniciar. Solo se navega si decides abrir el destino.',
  conceptTitle:'Qué significa cada tipo de output',concepts:[
   ['redirect','Un destino al que la aplicación puede redirigir. El motor no navega el navegador.'],
   ['url','Una URL que la aplicación puede presentar como enlace opcional.'],
   ['content','Contenido devuelto a la aplicación. Esta demo lo presenta como texto plano.'],
   ['mixed','Un único output que contiene contenido y una URL.']
  ],fieldsTitle:'Campos opcionales',fields:[
   ['label','Texto sugerido para la acción; si falta, la aplicación puede aportar su propio label.'],
   ['open_behavior','Preferencia de apertura devuelta como dato. La aplicación decide cómo aplicarla.'],
   ['lang','Idioma de la declaración; null significa neutro de idioma en este ejemplo.']
  ],note:'Un terminal también puede finalizar sin output (véanse B01 y B02). Este ejemplo tiene un único output efectivo por terminal.',
  latest:'Más reciente primero',origin:'Reconstruido desde el historial verificado y el payload actual del SDK. La navegación del navegador no es un evento del grafo.',
  unavailable:'La actividad aparece cuando se ha verificado la ejecución.',
  complete:'La ejecución ha finalizado. El resultado anterior es el output efectivo devuelto por el SDK, independiente de la metadata del terminal.',
  consumption:'Abrir un destino o mostrar contenido es una decisión de la aplicación, no una transición adicional.',
  activityJump:'Ir a la actividad',
  outputMeaning:{
   redirect:'Devuelve un destino de redirección y su preferencia de apertura. La aplicación puede navegar cuando se solicita expresamente.',
   url:'Devuelve una URL neutra de idioma y sin label. La aplicación proporciona el texto del enlace.',
   content:'Devuelve contenido sin URL. La aplicación presenta el texto.',
   mixed:'Devuelve contenido y URL juntos en un único output.'
  }
 }
} as const;

export function outputExplanation(o:Output,lang:Locale){return teaching[lang].outputMeaning[o.type];}
export function activity(d:Definition,r:Run,lang:Locale):ActivityEntry[]{
 const es=lang==='es',h=r.state.history,root=d.rootNodeId;
 const rootEntry:ActivityEntry={kind:'root',id:root,ordinal:1,title:es?'Nodo raíz #'+root+' visitado':'Root node #'+root+' visited',
  detail:r.state.nodeId===root?(es?'El SDK informa de '+r.edges.length+' aristas disponibles y ningún output terminal.':'The SDK reports '+r.edges.length+' available edges and no terminal output.'):
   (es?'La definición del grafo establece este nodo como raíz.':'The graph definition designates this node as the root.')};
 if(!r.state.isTerminal)return [rootEntry];
 const edgeId=h.edges[0]!,nodeId=r.state.nodeId,o=r.outputs[0]!;
 const label=d.labels.find(l=>l.edgeId===edgeId&&l.lang===lang)!;
 return [
  {kind:'terminal',id:nodeId,ordinal:3,title:es?'Terminal #'+nodeId+' alcanzado':'Terminal #'+nodeId+' reached',
   detail:(es?'El SDK devuelve un output de tipo ':'The SDK returns an output of type ')+o.type+'. '+outputExplanation(o,lang)},
  {kind:'edge',id:edgeId,ordinal:2,title:es?'Arista #'+edgeId+' recorrida':'Edge #'+edgeId+' traversed',
   detail:es?'El motor ha desplazado el estado de #'+root+' a #'+nodeId+'. Label de la definición: «'+label.text+'».':
    'The engine moved the state from #'+root+' to #'+nodeId+'. Definition label: “'+label.text+'”.'},
  rootEntry
 ];
}
