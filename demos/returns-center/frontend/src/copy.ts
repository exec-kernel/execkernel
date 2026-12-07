import releaseVersions from '../shared/ui/release-versions.json';
import type {Edge} from './api';
import type {Locale} from '../shared/ui/locale';
const en={
 title:'Returns Center', shop:'Evergreen / Customer care', subtitle:'A little more peace of mind after your purchase.',
 simulation:'Fictional shop · Simulation date', simulated:'Simulation only', steps:['Order','Reason','Resolution','Result'],
 orderTitle:'Which item would you like to return?', orderIntro:'Choose an item from a sample order to explore its return options.',
 delivered:'Delivered', item:'Item', quantity:'Qty', order:'Order', start:'Start request', selectItem:'Choose an item to continue.',
 summary:'Your order', total:'Item price', policy:'Sample shop policy', policyText:'Ordinary returns: 30 days. Defect reports: 90 days. Product restrictions and exceptions apply.',
 reasonTitle:'Tell us why', reasonIntro:'Select a reason. ExecKernel previews the eligible transition before you confirm.',
 ordinary:'I changed my mind', ordinaryText:'The item is not right for me or I no longer need it.',
 defective:'There is a problem', defectiveText:'The item is defective or not working as expected.',
 preview:'Checking your reason…', previewReady:'Preview · Not yet saved', previewPrompt:'Select a reason to check the next step.', previewError:'Could not preview this reason.',
 reasonConfirm:'Confirm reason', eligibility:'Eligibility check', eligibleIntro:'The engine has evaluated this request against the fictional policy. Continue with the available path.',
 resolutionTitle:'Choose a resolution', resolutionIntro:'Select an available option. Unavailable options remain visible.',
 next:'Continue', submit:'Confirm resolution', blocked:'Unavailable', available:'Available', pending:'Not yet available',
 blockedReason:'Blocked by the engine', missingReason:'Choose an available option.', saved:'Request restored from saved state.',
 reset:'Start a new request', resetTitle:'Start a new simulation?', resetBody:'This clears only your current request and its saved progress. You can then choose another item.',
 cancel:'Keep request', resetConfirm:'Clear and start again', receipt:'Simulation result', reference:'Request reference', finished:'Request completed',
 nonReal:'No real refund, shipment, inventory reservation or repair is performed.',
 busy:'Saving…', loading:'Loading your orders…', reload:'Refresh saved state', retry:'Retry', error:'Could not complete this operation.',
 refreshed:'Saved state refreshed. No mutation was retried.', uncertain:'Could not verify the saved state. Refresh before continuing.',
 expired:'Your workspace has expired. Refresh to open a new workspace.', stale:'This request changed in another tab or operation.',
 rejected:'The engine rejected the transition. Your saved request was not changed.', caseExists:'You already have a saved request.',
 inspector:'Technical inspector', inspectorDesc:'Read-only view of the real committed graph and session. Candidate preview is separate.',
 previewStatus:'Candidate transition', noCandidate:'No available transition for this candidate.', inspectionError:'Could not load inspection.',
 graphOnly:'Read-only graph · no case started', footer:`Powered by ExecKernel · PHP SDK · v${releaseVersions.core}`,
 back:'Back to Showcase', selected:'Selected', allItems:'Sample orders', choose:'Choose', recover:'Check saved request',
 reasonSaved:'Reason confirmed', checked:'Checked by ExecKernel', noAmount:'No actual payment', resultNote:'This receipt records a simulated outcome.',
} as const;
type Copy={ [K in keyof typeof en]: K extends 'steps'?readonly string[]:string };
const es:Copy={
 title:'Centro de devoluciones',shop:'Evergreen / Atención al cliente',subtitle:'Un poco más de tranquilidad después de tu compra.',
 simulation:'Comercio ficticio · Fecha simulada',simulated:'Solo simulación',steps:['Pedido','Motivo','Resolución','Resultado'],
 orderTitle:'¿Qué artículo quieres devolver?',orderIntro:'Elige un artículo de un pedido de ejemplo para explorar sus opciones de devolución.',
 delivered:'Entregado',item:'Artículo',quantity:'Ud.',order:'Pedido',start:'Iniciar solicitud',selectItem:'Elige un artículo para continuar.',
 summary:'Tu pedido',total:'Precio del artículo',policy:'Política de ejemplo',policyText:'Devolución ordinaria: 30 días. Incidencias: 90 días. Se aplican restricciones y excepciones de producto.',
 reasonTitle:'Cuéntanos el motivo',reasonIntro:'Selecciona un motivo. ExecKernel evalúa la transición disponible antes de que confirmes.',
 ordinary:'He cambiado de opinión',ordinaryText:'El artículo no me encaja o ya no lo necesito.',
 defective:'Hay un problema',defectiveText:'El artículo está defectuoso o no funciona como esperaba.',
 preview:'Comprobando el motivo…',previewReady:'Vista previa · Aún no guardada',previewPrompt:'Selecciona un motivo para consultar el siguiente paso.',previewError:'No se ha podido evaluar este motivo.',
 reasonConfirm:'Confirmar motivo',eligibility:'Comprobación de elegibilidad',eligibleIntro:'El motor ha evaluado la solicitud según la política ficticia. Continúa por la opción disponible.',
 resolutionTitle:'Elige una solución',resolutionIntro:'Selecciona una opción disponible. Las opciones no disponibles permanecen visibles.',
 next:'Continuar',submit:'Confirmar solución',blocked:'No disponible',available:'Disponible',pending:'Aún no disponible',
 blockedReason:'Bloqueada por el motor',missingReason:'Selecciona una opción disponible.',saved:'Solicitud recuperada del estado guardado.',
 reset:'Iniciar nueva solicitud',resetTitle:'¿Iniciar una nueva simulación?',resetBody:'Se eliminará únicamente tu solicitud actual y su progreso guardado. Después podrás elegir otro artículo.',
 cancel:'Conservar solicitud',resetConfirm:'Borrar y empezar de nuevo',receipt:'Resultado de la simulación',reference:'Referencia de solicitud',finished:'Solicitud completada',
 nonReal:'No se realiza ningún reembolso, envío, reserva de inventario ni reparación real.',
 busy:'Guardando…',loading:'Cargando tus pedidos…',reload:'Actualizar estado guardado',retry:'Reintentar',error:'No se ha podido completar la operación.',
 refreshed:'Estado guardado actualizado. No se ha repetido ninguna operación.',uncertain:'No se ha podido verificar el estado guardado. Actualízalo antes de continuar.',
 expired:'Tu espacio de trabajo ha caducado. Actualiza para abrir otro.',stale:'Esta solicitud ha cambiado en otra pestaña u operación.',
 rejected:'El motor ha rechazado la transición. Tu solicitud guardada no ha cambiado.',caseExists:'Ya tienes una solicitud guardada.',
 inspector:'Inspector técnico',inspectorDesc:'Vista de lectura del grafo real y la sesión consolidada. La vista previa del candidato está separada.',
 previewStatus:'Transición candidata',noCandidate:'No hay transición disponible para este candidato.',inspectionError:'No se ha podido cargar la inspección.',
 graphOnly:'Grafo en lectura · sin solicitud iniciada',footer:`Powered by ExecKernel · SDK PHP · v${releaseVersions.core}`,
 back:'Volver al Showcase',selected:'Seleccionado',allItems:'Pedidos de ejemplo',choose:'Elegir',recover:'Consultar solicitud guardada',
 reasonSaved:'Motivo confirmado',checked:'Evaluado por ExecKernel',noAmount:'Sin pago real',resultNote:'Este comprobante registra un resultado simulado.',
};
export const copy=(lang:Locale):Copy=>lang==='es'?es:en;
export type ReturnsCopy=Copy;
export function formatDate(value:string,lang:Locale){return new Intl.DateTimeFormat(lang==='es'?'es-ES':'en-GB',{dateStyle:'medium',timeZone:'UTC'}).format(new Date(value));}
export function formatClock(value:string,lang:Locale){return formatDate(value,lang)+' · '+new Intl.DateTimeFormat(lang==='es'?'es-ES':'en-GB',{hour:'2-digit',minute:'2-digit',hourCycle:'h23',timeZone:'UTC'}).format(new Date(value))+' UTC';}
export function money(value:number,currency:string,lang:Locale){return new Intl.NumberFormat(lang==='es'?'es-ES':'en-GB',{style:'currency',currency}).format(value/100);}

// Explain a reported reason, never infer eligibility from fixture facts or age.
// Edge-specific wording is limited to revision 1's single-condition options.
export function blockedExplanation(edge:Edge,lang:Locale,graphVersion?:string):string|undefined{
 if(edge.availability!=='blocked')return undefined;
 const es=lang==='es';
 const generic=es?'Esta opción no está disponible para esta solicitud.':'This option is not available for this request.';
 if(edge.disabledReason==='time_window_blocked'||edge.disabledReason==='time_condition_failed'||edge.disabledReason==='time_condition_blocked'){
   return es?'El plazo de esta opción no se cumple.':'The time requirement for this option is not met.';
 }
 if(edge.disabledReason==='context_value_failed'&&graphVersion==='1.0.0'){
   switch(edge.id){
     case 402:case 601:return es?'No hay sustitución disponible para este artículo.':'A replacement is not available for this item.';
     case 602:return es?'Este artículo no admite reparación en la simulación.':'Repair is not supported for this item in the simulation.';
     case 501:return es?'Esta solicitud no admite revisión de excepción.':'Exception review is not available for this request.';
     case 502:return es?'La opción de revisión de excepción está prevista en este caso.':'Exception review is the applicable route in this case.';
   }
 }
 return generic;
}
