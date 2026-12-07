import releaseVersions from './release-versions.json';
import { useEffect, useState, type ReactNode } from 'react';
import { createInstance } from 'i18next';
import { I18nextProvider, useTranslation } from 'react-i18next';

export type Locale = 'en' | 'es';
const storageKey = 'execkernel-showcase-language';
export function initialLocale(): Locale {
  try {
    const requested = new URLSearchParams(location.search).get('lang');
    if (requested === 'en' || requested === 'es') return requested;
  } catch {}
  try {
    const saved = localStorage.getItem(storageKey);
    if (saved === 'en' || saved === 'es') return saved;
  } catch {}
  return typeof navigator !== 'undefined' && navigator.language.toLowerCase().startsWith('es') ? 'es' : 'en';
}
export const dictionaries = {
  en: {
    language: 'Language', back: 'Back to Showcase', openInspector: 'Inspect execution', close: 'Close',
    inspector: 'ExecKernel Inspector', graph: 'Graph', state: 'State', context: 'Context', history: 'History',
    results: 'Results', diagnostics: 'Diagnostics', loading: 'Loading inspection…', failed: 'Inspection unavailable',
    retry: 'Retry', noData: 'Not provided by this integration.', noSession: 'No active business session.',
    preview: 'Preparation graph · real SDK inspection', sample: 'Isolated execution sample, not your session.',
    sampleBefore: 'Before selection', sampleAfter: 'After selection', node: 'Node', edge: 'Edge',
    terminal: 'Terminal', current: 'Current', visited: 'Visited', available: 'Available', blocked: 'Blocked',
    pending: 'Pending', unknown: 'Not reported', notVisited: 'Not visited', graphStructure: 'Graph structure',
    engine: 'Engine', modeLocal: 'Local PHP SDK', modeRemote: 'HTTP / JS SDK', fixture: 'Preparation fixture',
    from: 'From', to: 'To', status: 'Status', reason: 'Reason', noOutputs: 'No terminal outputs reported.',
    noRules: 'Rule evaluations, events and replay are not included in this response.',
    error: 'Error', graphCode: 'Graph code', version: 'Graph revision', provenance: 'Source',
    rootSample: 'Live SDK sample (in memory)', graphOnly: 'Read-only SDK graph inspection',
    unfinished: 'Application under construction', unfinishedBody: 'The independent application is being built. The technical preview below reads the real preparation graph, not a completed business flow.',
    previewButton: 'Open technical preview', allDemos: 'All applications', inDevelopment: 'In development', ready: 'Ready to explore',
    portalTag: 'OPEN-SOURCE ENGINE / SHOWCASE', portalTitle: 'One engine. Four complete applications.',
    portalDescription: 'Explore how deterministic, graph-driven decisions power guided support, business rules, product choices and stateful experiences.',
    explore: 'Explore application', portalNote: `v${releaseVersions.showcase} · Four complete applications using ExecKernel.`,
    local: 'Embedded PHP', remote: 'HTTP service', source: 'Source code', footer: 'ExecKernel · MIT · Deterministic graph execution',
    appSupport: 'Technical Support Assistant', appReturns: 'Returns Center', appConfigurator: 'Product Configurator',
    appBooking: 'Booking Assistant', descSupport: 'Diagnose connectivity problems with adaptive, guided troubleshooting.',
    descReturns: 'Evaluate return eligibility and choose a resolution under business rules.',
    descConfigurator: 'Build a compatible workstation and explore conditional component choices.',
    descBooking: 'Choose a service and appointment within time-aware restrictions.',
    focusSupport: 'Navigation · Cycle Breaker', focusReturns: 'Context · Time rules', focusConfigurator: 'Preview · Constraints',
    focusBooking: 'Time · Recovery', portalCaption: '4 applications / 2 integration modes', startExploring: 'Explore the showcase',
    noHistory: 'History is not included in this response.', noContext: 'No displayable context provided.'
  },
  es: {
    language: 'Idioma', back: 'Volver al Showcase', openInspector: 'Inspeccionar ejecución', close: 'Cerrar',
    inspector: 'Inspector de ExecKernel', graph: 'Grafo', state: 'Estado', context: 'Contexto', history: 'Historial',
    results: 'Resultados', diagnostics: 'Diagnóstico', loading: 'Cargando inspección…', failed: 'Inspección no disponible',
    retry: 'Reintentar', noData: 'Esta integración no proporciona esos datos.', noSession: 'No hay sesión de negocio activa.',
    preview: 'Grafo de preparación · inspección real del SDK', sample: 'Muestra de ejecución aislada, no es tu sesión.',
    sampleBefore: 'Antes de seleccionar', sampleAfter: 'Después de seleccionar', node: 'Nodo', edge: 'Arista',
    terminal: 'Terminal', current: 'Actual', visited: 'Visitado', available: 'Disponible', blocked: 'Bloqueada',
    pending: 'Pendiente', unknown: 'No informado', notVisited: 'No visitado', graphStructure: 'Estructura del grafo',
    engine: 'Motor', modeLocal: 'SDK PHP local', modeRemote: 'HTTP / SDK JS', fixture: 'Fixture de preparación',
    from: 'Origen', to: 'Destino', status: 'Estado', reason: 'Motivo', noOutputs: 'No se han informado outputs terminales.',
    noRules: 'Esta respuesta no incluye evaluaciones de reglas, eventos ni replay.',
    error: 'Error', graphCode: 'Código del grafo', version: 'Revisión del grafo', provenance: 'Procedencia',
    rootSample: 'Muestra real del SDK (en memoria)', graphOnly: 'Inspección del grafo en modo lectura',
    unfinished: 'Aplicación en construcción', unfinishedBody: 'La aplicación independiente está en desarrollo. La vista técnica consulta el grafo real de preparación, no un flujo de negocio terminado.',
    previewButton: 'Abrir vista técnica', allDemos: 'Todas las aplicaciones', inDevelopment: 'En desarrollo', ready: 'Lista para explorar',
    portalTag: 'MOTOR DE CÓDIGO ABIERTO / SHOWCASE', portalTitle: 'Un motor. Cuatro aplicaciones completas.',
    portalDescription: 'Explora cómo las decisiones deterministas sobre grafos impulsan el soporte guiado, las reglas comerciales, la configuración y los procesos con estado.',
    explore: 'Explorar aplicación', portalNote: `v${releaseVersions.showcase} · Cuatro aplicaciones completas que utilizan ExecKernel.`,
    local: 'PHP embebido', remote: 'Servicio HTTP', source: 'Código fuente', footer: 'ExecKernel · MIT · Ejecución determinista de grafos',
    appSupport: 'Asistente de soporte técnico', appReturns: 'Centro de devoluciones', appConfigurator: 'Configurador de producto',
    appBooking: 'Asistente de reservas', descSupport: 'Diagnostica problemas de conectividad mediante comprobaciones guiadas y adaptativas.',
    descReturns: 'Evalúa la elegibilidad de una devolución y elige la resolución según las reglas comerciales.',
    descConfigurator: 'Configura una estación de trabajo compatible y explora elecciones condicionadas.',
    descBooking: 'Selecciona un servicio y una cita dentro de restricciones temporales.',
    focusSupport: 'Navegación · Cycle Breaker', focusReturns: 'Contexto · Reglas temporales', focusConfigurator: 'Preview · Restricciones',
    focusBooking: 'Tiempo · Recuperación', portalCaption: '4 aplicaciones / 2 modos de integración', startExploring: 'Explorar el Showcase',
    noHistory: 'Esta respuesta no incluye historial.', noContext: 'No se proporciona contexto visible.'
  }
} as const;
export type MessageKey = keyof typeof dictionaries.en;
export function LocaleProvider({children}: {children: ReactNode}) {
  const [instance] = useState(() => {
    const i = createInstance();
    void i.init({ lng: initialLocale(), fallbackLng: 'en', resources: {
      en: {translation:dictionaries.en}, es: {translation:dictionaries.es}
    }, initAsync:false, interpolation:{escapeValue:false} });
    return i;
  });
  useEffect(() => {
    const sync = (language:string) => {
      document.documentElement.lang = language === 'es' ? 'es' : 'en';
      try { localStorage.setItem(storageKey,document.documentElement.lang); } catch {}
    };
    sync(instance.language);
    instance.on('languageChanged',sync);
    return () => { instance.off('languageChanged',sync); };
  },[instance]);
  return <I18nextProvider i18n={instance}>{children}</I18nextProvider>;
}
export function useLocale() {
  const {t,i18n} = useTranslation();
  return { t:(key:MessageKey)=>t(key), lang:(i18n.language === 'es'?'es':'en') as Locale,
    setLanguage:(lang:Locale)=>{
      try {
        const url = new URL(location.href);
        if (url.searchParams.has('lang')) {
          url.searchParams.set('lang',lang);
          history.replaceState(history.state,'',url);
        }
      } catch {}
      void i18n.changeLanguage(lang);
    } };
}
export function LanguageSwitch() {
  const {t,lang,setLanguage}=useLocale();
  return <div className="ek-language" role="group" aria-label={t('language')}>
    {(['en','es'] as const).map(l=><button key={l} type="button" aria-pressed={lang===l} onClick={()=>setLanguage(l)}>{l.toUpperCase()}</button>)}
  </div>;
}
