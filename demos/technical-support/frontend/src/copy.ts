import releaseVersions from '../shared/ui/release-versions.json';
import type {Locale} from '../shared/ui/locale';
const en={
 title:'Technical Support Assistant',brandLine:'Connectivity care',back:'Showcase',sim:'Simulated support',remote:'Remote SDK · HTTP',tag:'NORTHLINE / HELP DESK',
 welcome:'What can we help you with?',intro:'Choose a sample connectivity issue. We will guide you through a reproducible diagnosis.',scenarios:'Sample incidents',
 select:'Open diagnosis',simulation:'This is a fictional operator. Checks, device changes and support handoffs are simulated; nothing is run on your network.',
 loading:'Loading support…',checking:'Checking saved state…',saving:'Confirming action…',refresh:'Check saved state',renew:'Open or refresh workspace',retry:'Retry read',
 incident:'Current incident',diagnostic:'Diagnostic status',showSignals:'Show diagnostic checks',hideSignals:'Hide diagnostic checks',lastCheck:'Last confirmed simulated observations',unchecked:'Not checked',selected:'Checked',scope:'Affected devices',wifi:'Wi-Fi',operator:'Operator',router:'Router',dns:'DNS',verification:'Connectivity',
 one:'One device',many:'Several devices',disconnected:'Disconnected',connected:'Connected',incidentFound:'Incident reported',noIncident:'No incident reported',offline:'Offline',online:'Online',failed:'Failed',passed:'Passed',
 transcript:'Guided diagnosis',support:'Northline assistant',you:'Your selection',step:'Step',confirmed:'Confirmed actions',choose:'Select an available response',blocked:'Unavailable',pending:'Pending',available:'Available',
 cycleTitle:'Repeated action prevented',cycle:'ExecKernel allows revisiting this step, but this transition has already been used in this session. Choose another available path.',
 cycleReason:'Already used in this session',unavailable:'The engine has blocked this option.',review:'Read-only technical inspector',reviewDesc:'Real remote graph, committed state and history. No live network measurements.',inspect:'Technical inspector',
 reset:'New diagnosis',resetTitle:'Start a new diagnosis?',resetBody:'This will clear your saved simulation, not any other visitor’s case.',cancel:'Keep diagnosis',confirm:'Clear and start again',
 unknownStart:'The start response was lost before the session ID was known. We cannot locate that remote session.',unknownAck:'I understand an unidentified remote session may remain.',unknownReset:'Starting again may leave an unidentified remote session. No automatic start retry is possible.',
 uncertainNext:'The last transition has not been confirmed. New actions are disabled until its outcome is known or you explicitly reset.',uncertainDelete:'Deletion has not been confirmed. You can check again or explicitly request reset to finish deletion.',
 storageUnavailable:'Session storage is unavailable. No action was sent; enable it to use the simulation.',browserUncertain:'The request outcome could not be verified. Check the saved state before taking another action; no operation has been retried.',
 stateError:'Could not read the saved diagnosis.',expired:'Your workspace has expired. Open or refresh the workspace explicitly.',stale:'The saved diagnosis changed. The latest state has been requested.',
 rejected:'The engine rejected the action and confirmed that state was unchanged.',failure:'The operation could not be completed.',recovered:'Saved state checked; no mutation was repeated.',
 cap:'The limit for unidentified starts has been reached. The private environment requires maintenance.',result:'Diagnosis result',done:'Diagnosis complete',reference:'Case reference',
 noEffect:'No real device settings were changed or support ticket submitted.',restored:'Saved diagnosis restored',historyUnavailable:'History labels unavailable; displaying confirmed edge IDs.',
 end:'End of simulated diagnosis',footer:`ExecKernel · Remote JavaScript SDK · v${releaseVersions.javascript_sdk}`,skip:'Skip to content',graphUnavailable:'Could not load the graph labels. Refresh the saved state to restore the transcript.',
} as const;
type Copy={ [K in keyof typeof en]:string };
const es:Copy={
 title:'Asistente de soporte técnico',brandLine:'Soporte de conectividad',back:'Showcase',sim:'Soporte simulado',remote:'SDK remoto · HTTP',tag:'NORTHLINE / SOPORTE',
 welcome:'¿En qué podemos ayudarte?',intro:'Elige una incidencia de conectividad de ejemplo. Te guiaremos por un diagnóstico reproducible.',scenarios:'Incidencias de ejemplo',
 select:'Abrir diagnóstico',simulation:'Operadora ficticia. Las comprobaciones, cambios de dispositivo y derivaciones son simulados; no se ejecuta nada en tu red.',
 loading:'Cargando soporte…',checking:'Consultando estado guardado…',saving:'Confirmando acción…',refresh:'Consultar estado guardado',renew:'Abrir o actualizar espacio de trabajo',retry:'Reintentar lectura',
 incident:'Incidencia actual',diagnostic:'Estado del diagnóstico',showSignals:'Ver comprobaciones',hideSignals:'Ocultar comprobaciones',lastCheck:'Últimas observaciones simuladas confirmadas',unchecked:'Sin comprobar',selected:'Comprobado',scope:'Dispositivos afectados',wifi:'Wi-Fi',operator:'Operador',router:'Router',dns:'DNS',verification:'Conectividad',
 one:'Un dispositivo',many:'Varios dispositivos',disconnected:'Desconectado',connected:'Conectado',incidentFound:'Incidencia informada',noIncident:'Sin incidencia informada',offline:'Sin conexión',online:'Conectado',failed:'Fallida',passed:'Correcta',
 transcript:'Diagnóstico guiado',support:'Asistente Northline',you:'Tu selección',step:'Paso',confirmed:'Acciones confirmadas',choose:'Elige una respuesta disponible',blocked:'No disponible',pending:'Pendiente',available:'Disponible',
 cycleTitle:'Repetición de acción impedida',cycle:'ExecKernel permite volver a este paso, pero esta transición ya se ha utilizado en la sesión. Elige otro camino disponible.',
 cycleReason:'Ya utilizada en esta sesión',unavailable:'El motor ha bloqueado esta opción.',review:'Inspector técnico de solo lectura',reviewDesc:'Grafo remoto real, estado consolidado e historial. Sin mediciones reales de red.',inspect:'Inspector técnico',
 reset:'Nuevo diagnóstico',resetTitle:'¿Iniciar otro diagnóstico?',resetBody:'Se borrará tu simulación guardada, no la de otros visitantes.',cancel:'Conservar diagnóstico',confirm:'Borrar y empezar de nuevo',
 unknownStart:'Se perdió la respuesta de inicio antes de conocer el ID. No podemos localizar esa sesión remota.',unknownAck:'Entiendo que puede quedar una sesión remota sin identificar.',unknownReset:'Empezar de nuevo puede dejar una sesión remota sin identificar. No se puede reintentar el inicio automáticamente.',
 uncertainNext:'La última transición no está confirmada. Las nuevas acciones quedan deshabilitadas hasta conocer su resultado o reiniciar explícitamente.',uncertainDelete:'El borrado no está confirmado. Puedes consultar otra vez o solicitar explícitamente el reinicio para completarlo.',
 storageUnavailable:'El almacenamiento de sesión del navegador no está disponible. No se ha enviado ninguna acción; habilítalo para usar la simulación.',browserUncertain:'No se ha podido verificar el resultado de la petición. Consulta el estado guardado antes de actuar; no se ha repetido ninguna operación.',
 stateError:'No se ha podido leer el diagnóstico guardado.',expired:'Tu espacio de trabajo ha caducado. Ábrelo o actualízalo explícitamente.',stale:'El diagnóstico guardado ha cambiado. Se ha solicitado el estado actualizado.',
 rejected:'El motor ha rechazado la acción y ha confirmado que el estado no ha cambiado.',failure:'No se ha podido completar la operación.',recovered:'Estado guardado consultado; no se ha repetido ninguna mutación.',
 cap:'Se ha alcanzado el límite de inicios sin identificar. El entorno privado requiere mantenimiento.',result:'Resultado del diagnóstico',done:'Diagnóstico completado',reference:'Referencia del caso',
 noEffect:'No se ha modificado ningún dispositivo real ni enviado ningún ticket.',restored:'Diagnóstico guardado recuperado',historyUnavailable:'Etiquetas del historial no disponibles; se muestran IDs de aristas confirmadas.',
 end:'Fin del diagnóstico simulado',footer:`ExecKernel · SDK JavaScript remoto · v${releaseVersions.javascript_sdk}`,skip:'Ir al contenido',graphUnavailable:'No se han podido cargar las etiquetas del grafo. Actualiza el estado guardado para recuperar el historial.',
};
export const copy=(lang:Locale):Copy=>lang==='es'?es:en;
export type SupportCopy=Copy;
