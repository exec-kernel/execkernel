import type {Definition,Run} from './api';
import {keys} from './api';
import type {Locale} from '../shared/ui/locale';

export const teaching={
 en:{
  tryTitle:'Try it',tryText:'Confirm 120, 280, 190 and 260 units. Then repeat in base mode: the path and context are the same, but the chart disappears. Click “Source code” to inspect the plugin and its output hook.',
  conceptsTitle:'How the extension works',
  concepts:[
   ['Metadata','Each input is declared in the graph metadata. The application renders the input and sends its value on navigation; the engine does not render forms.'],
   ['Manifest','chart-plugin.json declares the extension identity, compatible contract version and output hook capability.'],
   ['Plugin registry','The application chooses the registry before starting a run. ChartPlugin registers its output hook; base mode does not register it.'],
   ['Output hook','ChartPayloadHook reads the confirmed context and enriches the real SDK payload with extras.chart. It does not choose edges or write context.'],
   ['Chartist','The browser draws the PHP series as SVG, and presents the original statistics. It does not implement a second engine or statistics calculator.'],
   ['Terminal and export','The terminal declares no output. Downloading the chart is a local application action, not an engine terminal output or a transition.']
  ],
  latest:'Most recent first',activity:'Activity',origin:'Reconstructed from verified SDK history and confirmed context. No plugin callback trace is inferred.',
  unavailable:'Activity appears once the execution has been verified.',activityJump:'Go to activity',
  download:'Download chart (SVG)',downloadNote:'One standalone SVG with the displayed charts, labels and confirmed statistics. No external resources.',
  downloadError:'Could not prepare the SVG from the displayed chart. Retry when the chart is visible.',
  downloadPrepared:'SVG prepared for download.',exportTitle:'Production report · Chart Lab',
  exportNote:'Confirmed production quantities · extras.chart · ExecKernel',
  exportLicense:'Charts rendered with Chartist 2.4.0 (MIT).'
 },
 es:{
  tryTitle:'Qué puedes probar',tryText:'Confirma 120, 280, 190 y 260 unidades. Repite en modo base: el recorrido y el contexto son iguales, pero desaparece la gráfica. Pulsa «Source code» para ver el código del plugin y su output hook.',
  conceptsTitle:'Cómo funciona la extensión',
  concepts:[
   ['Metadatos','Cada input se declara en los metadatos del grafo. La aplicación dibuja el input y envía el valor al navegar; el motor no dibuja formularios.'],
   ['Manifest','chart-plugin.json declara la identidad, la versión compatible del contrato y la capacidad de output hook.'],
   ['Registro de plugins','La aplicación elige el registro antes de iniciar la ejecución. ChartPlugin registra su output hook; el modo base no lo registra.'],
   ['Output hook','ChartPayloadHook lee el contexto confirmado y enriquece el payload real del SDK con extras.chart. No elige aristas ni escribe contexto.'],
   ['Chartist','El navegador dibuja las series PHP como SVG y presenta las estadísticas originales. No implementa un segundo motor ni calculador estadístico.'],
   ['Terminal y exportación','El terminal no declara output. Descargar la gráfica es una acción local de la aplicación, no una salida terminal ni una transición del motor.']
  ],
  latest:'Más reciente primero',activity:'Actividad',origin:'Reconstruido desde historial verificado del SDK y contexto confirmado. No se infieren trazas de callbacks del plugin.',
  unavailable:'La actividad aparece cuando se ha verificado la ejecución.',activityJump:'Ir a la actividad',
  download:'Descargar gráfica (SVG)',downloadNote:'Un SVG autónomo con las gráficas mostradas, sus etiquetas y estadísticas confirmadas. Sin recursos externos.',
  downloadError:'No se ha podido preparar el SVG de la gráfica mostrada. Reintenta cuando sea visible.',
  downloadPrepared:'SVG preparado para descargar.',exportTitle:'Informe de producción · Chart Lab',
  exportNote:'Cantidades de producción confirmadas · extras.chart · ExecKernel',
  exportLicense:'Gráficas dibujadas con Chartist 2.4.0 (MIT).'
 }
} as const;

export type ActivityEntry={kind:'root'|'node'|'edge'|'terminal';id:number;ordinal:number;title:string;detail:string};
export function activity(d:Definition,r:Run,lang:Locale):ActivityEntry[]{
 const es=lang==='es',h=r.state.history,fmt=new Intl.NumberFormat(lang);
 const result:ActivityEntry[]=[];
 h.nodes.forEach((id,i)=>{
  if(i){
   const edgeId=h.edges[i-1]!,from=h.nodes[i-1]!,key=keys[i-1]!;
   const label=d.graph.labels.find(l=>l.edgeId===edgeId&&l.lang===lang)!.text;
   const quantity=r.state.context[key]!;
   result.push({kind:'edge',id:edgeId,ordinal:result.length+1,title:es?'Arista #'+edgeId+' recorrida':'Edge #'+edgeId+' traversed',
    detail:(es?'De #'+from+' a #'+id+'. «'+label+'». Contexto confirmado: ':'From #'+from+' to #'+id+'. “'+label+'”. Confirmed context: ')+key+' = '+fmt.format(quantity)+'.'});
  }
  const terminal=d.graph.nodes.find(n=>n.id===id)!.isTerminal;
  const title=d.metadata.find(m=>m.nodeId===id&&m.lang===lang)!.title;
  const kind=terminal?'terminal':i?'node':'root';
  const detail=terminal?(es?'Informe completado. Sin output terminal declarado.':'Report complete. No declared terminal output.'):
   id===r.state.nodeId?(es?'El SDK informa de '+r.edges.length+' arista disponible.':'The SDK reports '+r.edges.length+' available edge.'):
   (es?'Nodo visitado según el historial confirmado.':'Visited node according to confirmed history.');
  result.push({kind,id,ordinal:result.length+1,title:(es?(terminal?'Terminal':i?'Nodo':'Nodo raíz'):(terminal?'Terminal':i?'Node':'Root node'))+' #'+id+' · '+title,detail});
 });
 return result.reverse();
}
