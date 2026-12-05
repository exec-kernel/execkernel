# Conceptos básicos del grafo

Esta demo muestra un grafo dirigido y acíclico con raíz 10, nodo ordinario 20 y terminales 90 y 91, sin outputs. La interfaz presenta la ejecución actual, el grafo, la actividad confirmada y los visores de fuentes.

| Arista | Origen | Destino |
|---|---:|---:|
| 101 | 10 (raíz) | 20 |
| 102 | 10 | 91 (terminal) |
| 201 | 20 | 90 (terminal) |
| 202 | 20 | 91 (terminal) |

Tres recorridos completos: 10 → 91, 10 → 20 → 90 y 10 → 20 → 91. El loader RC2 fijado valida el grafo y el SDK PHP local instalado ejecuta las transiciones, sin API remota ni evaluador duplicado en cliente. Labels y metadata bilingües mínimos; sin condiciones, contexto editable, ciclos, outputs, plugins ni replay.

## Entrada y reinicio

La UI obtiene el workspace e invoca start automáticamente al entrar, sin botón de inicio. Un visitante nuevo parte de la raíz 10; una recarga recupera la misma ejecución. Reiniciar sustituye atómicamente la ejecución por una nueva en la raíz, dentro del mismo workspace. Cookie y almacenamiento separados de las demás demos.

Consultar [API.es.md](API.es.md) para la interfaz de ejecución y [UI.es.md](UI.es.md) para los detalles de presentación.
