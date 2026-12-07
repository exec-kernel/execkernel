# Etiquetas y metadatos

Esta visita guiada demuestra la separación entre presentación y ejecución. El SDK PHP ejecuta ExecKernel localmente. Tres nodos, tres aristas dirigidas y dos recorridos completos:

- 10 → 90 (arista 102).
- 10 → 20 → 90 (aristas 101 y 201).

10 es raíz, 20 ordinario y 90 terminal con metadata localizada pero sin output. Sin condiciones, contexto editable, extensiones ni replay. Se carga estrictamente el JSON bilingüe exacto. El exportador FlowDSL canónico conserva labels, metadata y extras al importar/exportar.

Metadata de nodo: title, subtitle, description, extras. Label de arista: text, description, extras. La UI interpreta una convención acotada de iconos y, en nodos, tono azul/verde. Son datos de presentación, no instrucciones ejecutadas por el motor.

La UI inicia automáticamente y relee la ejecución existente en EN/ES. Estado, historial, disponibilidad, identidad, revisión y snapshot persistido permanecen iguales. Cambiar de idioma no es recorrer una arista.

La interfaz muestra los metadatos del nodo actual, las etiquetas de las aristas y el grafo vivo. La actividad bilingüe y los visores explican de dónde proceden esos datos de presentación. Ver [API.es.md](API.es.md) y [UI.es.md](UI.es.md).
