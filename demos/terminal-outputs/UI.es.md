# presentación del output terminal

## Interacción

Se reutilizan ShowcaseShell claro, DemoHero, DemoSplit, DemoToolbar, locale, renderer, leyenda y zoom/ajuste. Las cuatro elecciones utilizan IDs y labels reales de las aristas. Al alcanzar un terminal se separan la metadata del nodo y el output efectivo. La tarjeta muestra como JSON los seis campos del output, incluyendo nulos, sin sustituir el payload por fallbacks de presentación. Redirect ofrece botón explícito que navega en la misma pestaña al destino local fijo. URL/mixed usan enlace explícito a ese destino con target=_blank y rel=noopener noreferrer. En URL neutro con label nulo, la UI aporta texto alternativo localizado e identifica su procedencia. Content/mixed presentan contenido como texto plano, no HTML arbitrario. El motor devuelve datos; navegar pertenece a la aplicación.

La frontera DTO propia de B03 valida topología fija, declaraciones, workspace, identidad/revisión, idioma efectivo, disponibilidad real, contexto/historial y fila exacta del output respecto de la definición. Admite cuatro tipos del fixture, campos nulos esperados, destino relativo exacto /terminal-outputs/destination/ y open_behavior permitido correspondiente. Si hay un output desconocido o discordante se oculta el consumo hasta recuperación explícita verificada. Sin destinos ni tipos arbitrarios. Alcanzar terminal, cambiar idioma, recargar o recuperar ejecución no consume outputs automáticamente. Journal previo a escrituras independiente de B01/B02, sin replay de mutación incierta. Cambio de ejecución detectado durante lectura de idioma o visibilidad exige adopción; no se atribuye a traducción.

El destino local es una vista frontend de lectura: no realiza peticiones API ni crea workspace y tiene enlace fijo de retorno. Al volver se recupera el terminal guardado si sigue válido el workspace. Nginx sirve demo, destino, API fija y assets existentes; rutas arbitrarias dan 404. Navegación en misma pestaña y nueva pestaña comprobada con Chromium, sin opener. Entrada directa al destino no inicia ejecución.

Grafo estrella escritorio, raíz sobre cuatro terminales, rutas ortogonales separadas e IDs de arista. Hasta 540px raíz a la izquierda y cuatro terminales en columna vertical. Nodos muestran tipos reales declarados, ID y rol/estado; labels completos localizados en opciones y detalle textual. Geometría estable por estado/idioma dentro de cada layout, sólo cambia al cruzar el breakpoint. Renderer compartido añade opción opt-in edgeIdsOnly; B01/B02 y modos históricos no cambian.

La demo está disponible en /terminal-outputs/ y enlazada desde el catálogo. La interfaz incluye reinicio, visores de fuentes y actividad confirmada.

## Presentación didáctica

Instrucciones y conceptos de los cuatro tipos predefinidos, campos opcionales label/open_behavior/lang y terminal sin output válido, ya ilustrado por B01/B02. Se mantiene la separación metadata/output y el payload efectivo completo visible. La explicación final distingue recibir un output de consumirlo en la aplicación. Sin navegación automática.

Actividad reconstruida sólo desde el recorrido verificado, más reciente primero: visita a raíz, arista recorrida y terminal alcanzado con su tipo de output efectivo real. Label histórico leído de la definición en idioma elegido. No inventa payload pasado de la raíz. Cambiar idioma actualiza explicaciones sin añadir evento. Visitar destino, retornar o abrir/cerrar pestañas no añade eventos del motor. Incertidumbre oculta resultado y actividad hasta lectura verificada, sin replay.

Graph JSON y FlowDSL reutilizan CodeViewer y endpoint source fijo. Frontend verifica identidad, topología, metadata, labels y siete declaraciones de outputs del JSON respecto de definición inspeccionada; normaliza campos opcionales ausentes a null únicamente para comparar. Vista/copia conserva cadenas exactas del backend, no exporta ni ejecuta código en navegador. Roundtrip FlowDSL canónico probado en ExecKernel. Fallback de clipboard y fallo explícito conservados.

Escritorio compacto con actividad reciente inmediatamente debajo del grafo; móvil conserva estrella vertical y saltos a grafo/actividad. Payload no plegado.
