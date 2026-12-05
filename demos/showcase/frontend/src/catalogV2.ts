import type {Locale} from '../shared/ui/locale';
import {getDemo,type AppId} from '../shared/ui/catalog';

type LocalText=Record<Locale,string>;
export type CatalogEntry={id:string;title:LocalText;description:LocalText;path:string};
const entry=(id:string,en:string,es:string,enDesc:string,esDesc:string,path:string):CatalogEntry=>({id,title:{en,es},description:{en:enDesc,es:esDesc},path});
export const basic=[
 entry('B01','Graph basics','Conceptos básicos del grafo','Start at the root, follow edges and reach a terminal.','Empieza en la raíz, recorre aristas y alcanza un terminal.','/graph-basics/'),
 entry('B02','Labels and metadata','Etiquetas y metadatos','Separate presentation from graph structure.','Distingue la presentación de la estructura del grafo.','/labels-metadata/'),
 entry('B03','Terminal outputs','Salidas terminales','Explore the built-in terminal output types.','Explora los tipos de salida terminal predefinidos.','/terminal-outputs/'),
 entry('B04','Context and conditions','Contexto y condiciones','See how data determines available transitions.','Observa cómo los datos determinan las transiciones disponibles.','/context-conditions/')
] as const;
export const advanced=[
 entry('A01','Custom rules','Reglas personalizadas','Extend the engine with a real custom rule.','Amplía el motor con una regla personalizada real.','/custom-rules/'),
 entry('A02','Plugins · Chart Lab','Plugins · Chart Lab','Compare the same graph with and without a chart plugin.','Compara el mismo grafo con y sin un plugin de gráficas.','/chart-lab/'),
 entry('A03','Webhooks · Webhook Lab','Webhooks · Webhook Lab','Confirm dispatch details and inspect the real HTTP JSON received at a terminal.','Confirma los datos de expedición y examina el JSON HTTP real recibido al alcanzar un terminal.','/webhook-lab/'),
 entry('A04','Custom outputs · QR Pass','Outputs personalizados · QR Pass','Create a personalized QR pass using a registered terminal output type.','Crea una acreditación QR personalizada mediante un tipo de output terminal registrado.','/qr-pass/')
] as const;
export const confirmedApps=(['technical-support','returns-center','booking-assistant','product-configurator'] satisfies AppId[]).map(getDemo);
export const portalCopy={
 en:{title:'Explore ExecKernel',description:'Learn how the graph engine works, explore its extension points and see it integrated into applications.',tag:'SHOWCASE',cta:'Explore the demos',basic:'Basic demos',basicDesc:'Learn the fundamentals, one concept at a time.',advanced:'Advanced demos',advancedDesc:'Extend the engine and compare real behaviour.',app:'App demos',appDesc:'See the engine at work in complete applications.',pilot:'Pilot · available',available:'Available',open:'Explore demo',phase:'3 sections · 4 slots each'},
 es:{title:'Explora ExecKernel',description:'Descubre cómo funciona el motor de grafos, explora sus puntos de extensión y observa su integración en aplicaciones.',tag:'SHOWCASE',cta:'Explorar las demos',basic:'Demos básicas',basicDesc:'Aprende los fundamentos, un concepto cada vez.',advanced:'Demos avanzadas',advancedDesc:'Amplía el motor y compara su comportamiento real.',app:'Demos de aplicaciones',appDesc:'Observa el motor integrado en aplicaciones completas.',pilot:'Piloto · disponible',available:'Disponible',open:'Explorar demo',phase:'3 secciones · 4 plazas cada una'}
} as const;
