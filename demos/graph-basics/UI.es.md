# Interfaz

## Estructura compartida

La interfaz utiliza la identidad y los componentes compartidos del Showcase. Separa controles, grafo, recorrido confirmado y explicación en tarjetas. El selector EN/ES conserva el idioma entre las demos. Los controles del grafo permiten acercar, alejar y ajustar la vista; en pantallas estrechas el contenido se apila.

## ejecución y grafo vivos

Las elecciones utilizan únicamente aristas disponibles informadas por el payload real. El resultado debe conservar identidad de ejecución, cambiar revisión y añadir exactamente arista/nodo al historial. Todas las escrituras usan el backend de la demo; sin evaluador de elegibilidad en cliente. El mismo grafo muestra el estado verificado y a la izquierda aparece el recorrido alternando IDs de nodos/aristas. En terminal no hay elecciones. Reiniciar vuelve a raíz con otra identidad de ejecución y sin aristas recorridas.

Un registro pequeño en sessionStorage guarda la intención de elección/reset antes de escribir. Una respuesta incierta bloquea escrituras y oculta estados vivos no verificados, incluso tras recarga. Lectura GET explícita en el mismo workspace distingue estado anterior intacto, estado esperado observado y divergencia; no atribuye la escritura a una pestaña concreta. Divergencia requiere adoptar el estado expresamente; pérdida del workspace requiere abrir el actual de forma explícita, sin confirmar la acción anterior. Sin replay automático ni cookie/ID interno en el registro. Si el almacenamiento falla no se envía la escritura.

Grafo didáctico compartido opt-in: coordenadas fijas contrastadas con la topología real de inspect, rutas ortogonales separadas, formas de raíz/terminal, etiquetas actual/visitado y estilos de disponibilidad/recorrido. B01 muestra disponible (verde), recorrida (azul), no informada (gris discontinuo). La ausencia de disponibilidad no implica bloqueo. Leyenda y listado textual de estados no dependen sólo del color. Zoom y ajuste compartidos reales; posiciones y geometría no cambian por estado o idioma. Actividad explicativa y visores de código siguen pendientes de D.

## enseñanza y código real

Instrucciones, cinco conceptos y explicación terminal basados en definición fija B01 y ejecución verificada. Actividad reconstruida desde historial real de nodos/aristas del SDK, más reciente primero: visita a raíz, arista recorrida, nodo visitado y llegada al terminal (una única entrada terminal). Sin tiempos inventados ni afirmar que es el registro de eventos del motor. Para el nodo no terminal actual se informa de disponibilidad real del payload; en nodos históricos se describen las aristas salientes de la definición, no una observación histórica de disponibilidad. Recarga/idioma reconstruyen sin duplicar entradas. Ante ejecución incierta se oculta la actividad hasta verificarla; reset inicia recorrido nuevo en raíz.

Graph JSON y FlowDSL abren diálogos de solo lectura. GET /graph-basics/api/source fijo devuelve texto exacto del fixture cargado y resultado canónico de FlowDslExporter RC2, ligados a graphCode, graphRevision y checksum. No acepta rutas arbitrarias, selección de otros grafos ni POST. La UI valida identidad con definición inspeccionada; no regenera ni ejecuta el código. Regresión CLI verifica bytes JSON exactos, mismo checksum y DSL canónico tras roundtrip real importador/exportador, y lectura sin mutación. CodeViewer compartido opt-in reutiliza Panel, conserva cada carácter al colorear tokens y copia la cadena original. En HTTP privado puede no existir Clipboard API: textarea temporal de solo lectura dentro del diálogo y comando de copia del navegador; si ambos mecanismos fallan se informa sin fingir éxito y se permite selección manual. No edición ni ejecución de código arbitrario.

EN/ES en explicaciones, actividad, diálogos y feedback. JSON/DSL mantienen la misma definición bilingüe, no se traducen ni regeneran por idioma UI. Sin botón Source code de extensiones inexistentes en B01.

## Presentación responsive

La demo está enlazada desde la sección básica del [catálogo](../README.es.md).

Se conserva plantilla clara y grafo ortogonal. Presentación de escritorio compacta, actividad reciente inmediatamente debajo del grafo. Lista de actividad acotada con scroll interno accesible por teclado y vuelta al principio ante cambio de revisión verificada. Detalle textual de aristas disponible en desplegable nativo, leyenda siempre visible. En pantallas estrechas las columnas se apilan y hay saltos directos a grafo/actividad y vuelta a ejecución sin perderla.
