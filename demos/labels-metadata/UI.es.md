# Presentación

## Interacción

Se reutiliza ShowcaseShell claro, DemoHero, DemoSplit, DemoToolbar, locale y renderer compartidos. La tarjeta izquierda muestra title, subtitle, description y extras del payload actual verificado del SDK. Cada acción disponible muestra text, description e icon del label resuelto y envía el ID real de la arista. Sin evaluador cliente ni HTML, URL, CSS o código arbitrario desde extras. La UI interpreta los cuatro iconos aprobados y tonos azul/verde con lista cerrada y fallback neutro. En terminal muestra metadata, sin inventar output ni otra elección.

El desplegable opcional de procedencia muestra campos exactos de metadata y labels disponibles del payload actual, junto al idioma efectivo del SDK; su apertura se conserva durante EN/ES. No es un editor. El grafo muestra títulos/labels de la definición bilingüe validada y contrasta el payload actual con esa definición. Geometría ortogonal fija, IDs estables, estados de B01, leyenda y zoom/ajuste. Los tonos de presentación no determinan colores de ejecución. Estados textuales de aristas accesibles.

EN/ES consulta la ejecución existente en el idioma elegido. Se verifican workspace, identidad/checksum de grafo, idioma efectivo, revisión, estado/historial/contexto y disponibilidad observada de aristas. Con la misma identidad/revisión, discrepancias de hechos o metadata fallan cerrado. Si otro avance cambió run/revisión se exige adopción explícita; no se atribuye a una traducción. Feedback separado de cambio de idioma solo tras lectura con invariancia comprobada, no evento del motor ni entrada del historial. Las mutaciones emplean el patrón de journal previo de B01 con clave propia, recuperación explícita y sin replay. No resaltar estado no verificado ante lecturas/escrituras inciertas. Recuperación contrasta identidad e historial reales.

La demo está disponible en /labels-metadata/ y enlazada desde el catálogo. La interfaz incluye reinicio, visores de fuentes y actividad confirmada.

## Presentación didáctica

Instrucciones aprobadas, cuatro conceptos y explicación final localizados. La actividad explicativa alterna nodos y aristas, más reciente primero, reconstruyendo exclusivamente historial confirmado. Nodo actual usa payload localizado verificado; nodos anteriores y aristas recorridas describen su definición en el idioma elegido, no un payload pasado registrado ni el idioma que se empleó originalmente en la elección. Llegada a terminal como única entrada, sin inventar output. Confirmación de cambio de idioma separada de actividad; sin marcas de tiempo inventadas ni duplicados en recarga. Ejecución no verificada oculta actividad hasta reconciliación.

Graph JSON y FlowDSL reutilizan CodeViewer compartido y endpoint source fijo de B02. UI verifica envoltorio y JSON parseado (identidad/topología/labels/metadata completos) contra definición inspeccionada. Vista y copia conservan texto original exacto, ambos idiomas y extras; no regeneración ni ejecución en navegador. Roundtrip canónico SDK cubierto por pruebas. Fallback de copia y fallo explícito conservados.

Grafo apaisado sin cambios; disposición más vertical hasta 540px para dar espacio a labels localizados, rutas ortogonales e IDs estables. Sólo cruzar el breakpoint remonta canvas; dentro de cada layout navegación/idioma no mueven nodos ni rutas. Zoom, ajuste y detalle textual conservados. Actividad escritorio acotada y scroll por teclado, vuelve al último evento con nueva revisión verificada; móvil fluye con saltos directos.
