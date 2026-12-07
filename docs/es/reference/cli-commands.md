---
title: "Comandos CLI, opciones y códigos de salida"
description: "Entradas exactas, valores predeterminados, formatos de salida y estados de salida de la CLI principal y las herramientas del checkout."
---

Sintaxis de comandos, opciones, formatos de salida y estados de salida. Flujos de trabajo: [Validación y herramientas](https://docs.execkernel.org/es/guides/graph-tools/), [Rendimiento y análisis de grafos](https://docs.execkernel.org/es/production/performance/).

## Ejecutables y gramática de argumentos

| Contexto de instalación | Invocación |
| --- | --- |
| Aplicación con el paquete Composer instalado | `vendor/bin/execkernel <command>` |
| Checkout del código fuente del núcleo con sus dependencias Composer instaladas | `php bin/execkernel <command>` |
| Herramientas auxiliares de ese checkout | `php bin/ek-debug condition …`; `php bin/ek-validate-graph …` |

Composer solo declara `bin/execkernel` como binario del paquete. Los dos scripts auxiliares tienen sus propias opciones y códigos de salida. La ausencia del autoloader de Composer termina con `5` antes de ejecutar un comando.

La CLI principal acepta `--help` o `-h` solos, o directamente después de un nombre de comando o subcomando reconocido; imprime la ayuda y termina con `0`. Invocarla sin comando termina con `4`. No hay un flag general `--version`. El campo `version` de los envoltorios JSON de comandos es la constante del contrato CLI `1.0.0`, no el número de versión del paquete.

Las opciones admiten `--name=value` o `--name value`. Las opciones booleanas aceptan un flag sin valor o `1/true/yes/on` y `0/false/no/off`, sin distinguir mayúsculas de minúsculas. Las opciones desconocidas y repetidas fallan; solo los comandos de grafo permiten repetir `--allow-custom-handler`. El parser de grafo también admite `--` antes de una entrada posicional literal. Las opciones de scaffold, migración, optimizador y benchmark no admiten argumentos posicionales arbitrarios.

Los nombres en mayúsculas representan rutas o valores de entrada.

## Envoltorios de salida y códigos de salida

Con `--json`, el éxito ordinario de grafo, scaffold y migración contiene `ok`, `command`, `version`, `timestamp`, `summary` y `data`. Un fallo contiene `ok: false` y `error` con `ek_code`, `severity`, `message`, `context`, `timestamp` y `hint` opcional. Los timestamps son cadenas ISO 8601. La exportación de grafos, el optimizador y bench utilizan las salidas especificadas anteriormente.

| Salida | Correspondencia común de la CLI principal |
| --- | --- |
| `0` | Comando completado correctamente. |
| `1` | `EK-VALID-*`, `EK-VALIDATION-*`, `EK-GRAPH-*`, `EK-META-*`, `EK-OUTPUT-*`; también `EK-SEC-LOD-001` y `EK-IMPORT-001/002/004`. |
| `2` | `EK-RULE-*` y `EK-IMPORT-003`. |
| `3` | `EK-SESSION-*`, `EK-STATE-*`, `EK-SELECT-*`, `EK-CYCLE-*` y `EK-RUN-*`. |
| `4` | Uso; `EK-LOADER-*`, `EK-API-*` y `EK-IMPORT-005`. |
| `5` | Fallos internos, `EK-SYS-*`, `EK-INT-*` y familias sin correspondencia. |

El optimizador, bench y las herramientas auxiliares tienen los significados específicos de modo descritos aquí. No interpretes cada `2` como un fallo de regla.

## Comandos de grafo

| Comando después de `execkernel` | Resultado |
| --- | --- |
| `validate INPUT [--json]` | Validación estricta del grafo; resumen y advertencias. |
| `lint INPUT [--json]` | Validación del grafo más hallazgos de lint. |
| `explain INPUT [--lang=LANG] [--json]` | Nodos, transiciones y texto visible para el idioma resuelto. |
| `graph stats INPUT [--json]` | Identidad de grafo, campos de versión e idioma y recuentos estructurales. |
| `graph export INPUT --format=FORMAT [--out=PATH]` | Representación codificada del grafo en stdout o en un archivo nuevo. |

Estos comandos admiten un archivo de grafo, JSON/YAML en línea o `-` para stdin. Los archivos existentes `.dsl`/`.flowdsl` utilizan el importador FlowDSL; `.json`, `.yaml` y `.yml` seleccionan sus parsers correspondientes. Otra entrada se detecta como JSON cuando su primer carácter no blanco es `{` o `[`, y como YAML en caso contrario. Esta detección no selecciona un documento FlowDSL en línea.

| Opción | Comandos | Valor predeterminado y restricción |
| --- | --- | --- |
| `--json` | `validate`, `lint`, `explain`, `graph stats` | `false`; emite el envoltorio del comando. No admitido por `graph export`. |
| `--lang=LANG` | `explain`; exportaciones Mermaid | Omitido: utiliza la resolución de idioma disponible o predeterminado. `explain` rechaza un idioma vacío. |
| `--allow-custom-handler=NAME` | Los cinco comandos | Entrada repetible de la lista de permitidos; los nombres vacíos fallan. |
| `--allowed-custom-handlers=A,B` | Los cinco comandos | Entradas separadas por comas, fusionadas con entradas repetidas y deduplicadas. La omisión pasa `null`; una lista explícitamente vacía pasa `[]`. |
| `--format=FORMAT` | `graph export` | Requerido: `json`, `yaml`/`yml`, `mermaid` o `mermaid-rich`. |
| `--out=PATH` | `graph export` | Omitido: stdout. El archivo de destino debe ser nuevo y su directorio padre debe existir. |
| `--orientation=TD\|LR` | Exportaciones Mermaid | `TD`. |
| `--include-webhooks` | `mermaid-rich` | `false`. Requerido cuando una exportación enriquecida contiene configuración de webhooks. |

`--lang`, `--orientation` y `--include-webhooks` se rechazan para exportaciones JSON/YAML. Una exportación visual Mermaid no admite `--include-webhooks`. Mermaid enriquecido incorpora una representación sin pérdida, que puede incluir credenciales de webhooks cuando se solicita explícitamente; elige en consecuencia el destino del artefacto.

La exportación escribe las advertencias en stderr para que no corrompan el grafo en stdout. Otros comandos de grafo colocan las advertencias en `data.warnings` con `--json`. Una advertencia por sí sola no hace que un comando lint satisfactorio termine con un código distinto de cero.

### Resultado concreto de validación

Ejemplo: valida el fixture onboarding v1.1 incluido desde un checkout del código fuente.

```sh
php bin/execkernel validate \
  resources/templates/wizard/wizard_onboarding_v1.1/v1.1/json/graph.json \
  --json
```

Termina con `0`. Los campos relevantes del resultado son:

```json
{
  "ok": true,
  "command": "validate",
  "summary": {
    "nodes": 2,
    "edges": 1,
    "terminal_nodes": 1,
    "warnings": 0
  },
  "data": {"warnings": []}
}
```

El extracto omite la versión del envoltorio y el timestamp. Flag desconocido: salida 4, `EK-LOADER-004`, `context.reason: unknown_option`.

## Comandos de plantillas

Los tres comandos admiten `--json`, con valor predeterminado `false`.

| Comando | Opciones requeridas | Opciones opcionales y valores predeterminados | Salida |
| --- | --- | --- | --- |
| `scaffold list` | Ninguna | `--family`, `--format`, `--status`: sin filtro | Entradas de catálogo validadas, ordenadas por código y versión. |
| `scaffold init` | `--template`, `--version`, `--family` | `--output=./templates`; `--dry-run=true` | Rutas propuestas y un manifiesto pendiente; solo escribe con `--dry-run=false`. |
| `scaffold export` | `--template`, `--version`, `--format`, `--output` | Ninguna aparte de `--json` | Archivo de grafo seleccionado y `README.md` copiados al directorio de salida. |

Las familias son `wizard`, `decision_tree`, `eligibility` y `funnel`. El estado es `pending` o `published`. El formato es `json`, `dsl` o `mermaid`, pero la exportación también requiere que la plantilla publicada lo declare y contenga realmente. Las plantillas incluidas actualmente proporcionan JSON.

`init` no registra el directorio resultante como otro catálogo de la CLI. Su simulación predeterminada comprueba los destinos sin escribir. Scaffold puede crear directorios de salida ausentes, rechaza archivos de destino existentes y no permite atravesar enlaces simbólicos ni componentes `..`. Consulta [Esquema de manifiesto de plantilla](https://docs.execkernel.org/es/guides/graph-tools/) para la identidad y la estructura.

## Comandos de migración

Los snapshots de grafo son archivos JSON. Los planes utilizan el [formato de plan de migración](https://docs.execkernel.org/es/reference/migration-plan/), incluidas sus reglas de análisis JSON/YAML y `.femig`. Cada comando admite `--json`, con valor predeterminado `false`.

| Comando | Opciones requeridas | Opciones opcionales | Resultado |
| --- | --- | --- | --- |
| `migrate diff` | `--before`, `--after`, `--version` | `--author`, `--description`, `--output` | Plan propuesto en `data.plan`. |
| `migrate validate` | `--plan`, `--graph` | `--mode` | Valida el candidato materializado sin escribirlo. |
| `migrate apply` | `--plan`, `--graph` | `--mode`, `--output` | `data.graph_snapshot` resultante. |
| `migrate rollback` | `--plan`, `--graph-before`, `--graph-after`, `--rollback-version` | `--mode`, `--author`, `--description`, `--output` | `rollback_plan` y `graph_snapshot` resultante. |
| `migrate list` | `--dir` | `--output` | Nombres de archivo ordenados inmediatamente dentro del directorio: `.json`, `.yaml`, `.yml` o `.femig`. |
| `migrate inspect` | `--plan` | `--output` | Plan analizado en `data.plan`. |

`--mode` tiene como valor predeterminado `strict` y admite `strict` o `loose`. Autor y descripción están ausentes por defecto. `--output` está ausente por defecto; cuando se proporciona, escribe el artefacto de resultado como JSON en un archivo nuevo de un directorio padre existente. `--json` controla de forma independiente el envoltorio del comando en stdout.

Los comandos de migración producen artefactos, no cambios en el repositorio en ejecución ni en sesiones. La reversión requiere snapshots anteriores y posteriores.

## Optimizador

```text
execkernel optimize --graph=JSON \
  [--mode=strict|permissive] \
  [--block-warnings | --max-warnings=N] \
  [--max-paths=N] [--max-work=N]
```

| Opción | Valor predeterminado | Valor admitido |
| --- | --- | --- |
| `--graph` | Requerido | Origen de grafo JSON admitido por `JsonGraphLoader`. |
| `--mode` | `strict` | `strict` o `permissive`. |
| `--block-warnings` | Las advertencias no provocan fallo | Booleano; `true` falla ante cualquier advertencia en modo estricto. |
| `--max-warnings` | Sin umbral de advertencias | Entero no negativo; mutuamente excluyente con `--block-warnings`. |
| `--max-paths` | `1000` | Entero `1–1,000,000`. |
| `--max-work` | `100000` | Entero `1–1,000,000`. |

Salida: solo JSON en stdout; sin opción `--json`, ruta de salida o reescritura de grafo. Interpreta por separado los hallazgos estructurales o semánticos y la cobertura limitada de la simulación.

Para un informe producido, los hallazgos fatales terminan con `2`. El modo estricto termina con `1` ante errores o advertencias por encima del umbral elegido; en caso contrario, `0`. El modo permisivo termina con `0` salvo que exista un hallazgo fatal. Los fallos de uso o carga tienen su propio manejo, incluido `4` o `5`. [Análisis y optimización de grafos](https://docs.execkernel.org/es/production/performance/) explica qué establece el informe.

## Informes de benchmark y comparación

```text
execkernel bench --report --measurement=MEASURED.json \
  --output=REPORT.md [--output-json=REFERENCE.json]

execkernel bench --report \
  [--phpbench=FILE] [--k6=FILE] [--locust=FILE] [--metrics=FILE] \
  --output=REPORT.md [--output-json=REPORT.json] [--template=FILE]

execkernel bench --compare --baseline=BASELINE.json --report=CURRENT.json
```

| Modo | Entradas y valores predeterminados | Comportamiento de salida |
| --- | --- | --- |
| Informe medido | `--measurement` y `--output` requeridos; `--output-json` opcional. No puede mezclar orígenes en formato de dependencias ni `--template`. | `0` generado; `2` fallo de procesamiento o escritura. |
| Informe combinado | Al menos uno de `--phpbench`, `--k6`, `--locust`, `--metrics`; `--output` requerido. Salida JSON y plantilla Markdown personalizada opcionales; si se omite la plantilla, utiliza la plantilla de informe incluida. | `0` generado; `5` fallo de procesamiento o escritura. |
| Comparar | `--baseline` más exactamente una ruta de informe: `--report=PATH` o `--report-path=PATH`. Se rechazan las opciones de generación de informes. | `0` dentro de la referencia; `1` regresión; `2` datos ausentes o incompatibles, o fallo de lectura o análisis. |

Combinaciones no válidas: salida 4. Los archivos de salida deben ser nuevos. `bench` consume mediciones compatibles; no genera carga. Un archivo histórico de objetivos no es una referencia medida. Consulta [Rendimiento](https://docs.execkernel.org/es/production/performance/).

## Herramientas auxiliares del checkout

```text
php bin/ek-validate-graph \
  [--allowed-custom-handlers=A,B] [--allow-custom-handler=NAME] INPUT

php bin/ek-debug condition --graph=INPUT --state=STATE.json --edge=ID \
  [--timestamp=UNIX] [--session-id=ID] [--include-context]
```

`ek-validate-graph` utiliza el parser de grafo y la validación estricta. El éxito es JSON con `status: "ok"`, `graph_code` y `warnings`, salida `0`. El uso, incluido `--help`/`-h`, termina con `1`; el fallo de validación o procesamiento termina con `2`.

`ek-debug condition` admite entrada de grafo mediante el parser de grafo y un estado de sesión JSON. Solo uno de grafo o estado puede utilizar stdin. La arista y el timestamp utilizan enteros con signo canónicos. El timestamp tiene como valor predeterminado `state.updated_at`; `session-id` es correlación opcional. `--include-context` es un flag sin valor, ausente por defecto.

Salida de solo lectura: `availability`, `allowed`, detalles de condición, `navigation` separado, `timestamp_source`, `effects_executed: false`. Sin plugins de aplicación, registro, almacén ni sandbox. Una observación válida termina con 0 (incluso bloqueada o pendiente), uso 1, fallo de observación 2. Consulta [Resolución de problemas](https://docs.execkernel.org/es/production/troubleshooting/).
