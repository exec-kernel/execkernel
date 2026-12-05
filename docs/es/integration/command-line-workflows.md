---
title: "Flujos de trabajo con la línea de comandos"
description: "Comprueba una definición de grafo, interpreta un fallo de validación y exporta los archivos que necesita tu aplicación o tu proceso de revisión."
---

La CLI de ExecKernel trabaja con definiciones de grafos y los archivos que se generan a partir de ellas. Puedes utilizarla mientras editas un grafo, antes de aceptar un cambio en CI o cuando necesitas una definición portable o un diagrama para revisarlo. Un flujo útil comprueba primero la entrada, te permite inspeccionarla y genera el archivo necesario después de superar esas comprobaciones.

Los comandos siguientes se ejecutan desde un proyecto Composer que ya dispone de `vendor/bin/execkernel`. Si todavía no tienes ese ejecutable, consulta [Instalación y requisitos](https://docs.execkernel.org/es/getting-started/installation/).

## Elige el resultado que necesitas

| Tarea | Comando | Cómo utiliza el resultado tu aplicación o tu equipo |
|---|---|---|
| Comprobar que una definición se acepta con validación estricta | `validate` | Detener una compilación o rechazar un grafo propuesto cuando la definición falla. |
| Encontrar problemas de presentación o de redacción del grafo | `lint` | Revisar avisos sobre textos, etiquetas o salidas terminales que faltan. |
| Leer nodos, etiquetas, conexiones y condiciones declaradas | `explain` | Inspeccionar qué describe la definición en un idioma concreto. |
| Resumir la estructura del grafo | `graph stats` | Conservar recuentos e información estructural junto a una revisión. |
| Obtener otra representación | `graph export` | Escribir JSON/YAML para otras herramientas o Mermaid para un diagrama. |

Estos comandos cargan una definición. No inician una sesión de tu aplicación ni deciden qué elección está habilitada para el contexto de una persona. Por ejemplo, `explain` muestra una condición asociada a una arista; el motor la evalúa al trabajar con una sesión real.

## Localiza y corrige una conexión incorrecta

Retomamos el ejemplo de selección de aprendizaje de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). El nodo `10` ofrece una guía mediante la arista `101`, que llega al terminal `20`, y una práctica mediante la `102`, que llega al terminal `30`. La práctica requiere `practiceEnabled: true`.

Para este flujo, el ejemplo tiene su propio código de grafo: `learning-path-review`. El [borrador incorrecto](https://docs.execkernel.org/examples/integration/cli-learning-path-broken.json) dirige la arista `102` al nodo `99`, que no existe en la definición. La [definición corregida](https://docs.execkernel.org/examples/integration/cli-learning-path.json) la dirige al `30`.

Empieza por comprobar el borrador:

```sh
vendor/bin/execkernel validate cli-learning-path-broken.json --json
```

El comando termina con código de salida `1`. Su informe JSON incluye este error; aquí se omiten la marca de tiempo y otros campos del envoltorio:

```json
{
  "ok": false,
  "error": {
    "ek_code": "EK-SEC-LOD-001",
    "context": {
      "edge_id": 102,
      "from": 10,
      "to": 99,
      "validation_ek_code": "EK-GRAPH-010"
    }
  }
}
```

El código exterior indica que la carga se ha bloqueado. El código de validación y el contexto identifican el problema concreto: la arista `102` apunta a un nodo que no está definido. Corrige su destino conservando la elección:

```json
{ "id": 102, "from": 10, "to": 30 }
```

Comprueba ahora el archivo corregido:

```sh
vendor/bin/execkernel validate cli-learning-path.json --json
```

Esta vez el código de salida es `0`, `ok` vale `true` y el resumen contiene:

```json
{
  "nodes": 3,
  "edges": 2,
  "terminal_nodes": 2,
  "warnings": 0
}
```

Utiliza el código de salida para decidir si continúa la automatización y conserva el informe JSON para explicar un fallo. La guía de [validación y diagnóstico](https://docs.execkernel.org/es/graphs/validation-diagnostics/) desarrolla la relación entre las comprobaciones del grafo y sus diagnósticos.

## Revisa qué describe la definición aceptada

La validación responde si la definición supera sus comprobaciones. La revisión también necesita aclarar qué presentará tu aplicación y qué recorridos describe el grafo:

```sh
vendor/bin/execkernel lint cli-learning-path.json --json
vendor/bin/execkernel explain cli-learning-path.json --lang=es --json
vendor/bin/execkernel graph stats cli-learning-path.json --json
```

`explain` devuelve los títulos de los nodos y las etiquetas de las aristas en el idioma seleccionado, junto a sus conexiones y condiciones. En el nodo `10` puedes inspeccionar los destinos `20` y `30` y la condición asociada a la práctica. Cambiar `--lang=es` por `--lang=en` selecciona los textos ingleses; los identificadores numéricos del grafo permanecen iguales.

Lee `data.warnings` en el informe de lint además del código de salida. Un terminal puede carecer de salidas, por lo que un grafo así puede superar `validate`; aun así, `lint` puede emitir `lint.terminal_missing_outputs` y terminar correctamente. Tu equipo decide si ese aviso es aceptable para la aplicación. Un terminal vacío puede ser intencionado, mientras que otra aplicación necesita un mensaje o una acción en ese punto.

En este ejemplo completo, tanto la validación como lint informan de cero avisos. Una revisión correcta sigue dejando el comportamiento de los contextos y extensiones de tu aplicación a las comprobaciones de ejecución correspondientes.

## Exporta el archivo que necesita el siguiente paso

Para entregar una definición portable a otra herramienta, exporta JSON:

```sh
vendor/bin/execkernel graph export cli-learning-path.json --format=json --out=cli-reviewed.json
vendor/bin/execkernel validate cli-reviewed.json --json
```

El exportador serializa el grafo cargado en la representación de esquema. El segundo comando comprueba el archivo producido como una entrada independiente. La exportación puede normalizar la representación; no tiene por qué conservar el formato ni el orden de los bytes del archivo original.

Si necesitas un diagrama para revisar el grafo, selecciona Mermaid y el idioma de sus etiquetas:

```sh
vendor/bin/execkernel graph export cli-learning-path.json --format=mermaid --lang=es --out=cli-reviewed.mmd
```

El archivo `.mmd` describe los tres nodos, ambas conexiones y la marca de regla en la elección de práctica. Ábrelo en un visor de Mermaid para ver el grafo. Utiliza `--format=mermaid-rich` cuando necesites la representación ampliada admitida, o `--format=yaml` para exportar el esquema en YAML. [Importación, exportación y Mermaid](https://docs.execkernel.org/es/graphs/import-export-mermaid/) explica estas representaciones.

Con `--out`, la CLI crea un archivo nuevo y rechaza una ruta de salida existente. En este flujo, una segunda exportación a `cli-reviewed.json` termina con código `5` y conserva el archivo. Elige otro nombre o gestiona deliberadamente el archivo anterior antes de volver a exportar.

Sin `--out`, el archivo se escribe en la salida estándar. Los avisos de exportación utilizan la salida de error estándar, de modo que no se mezclan con su contenido. Una redirección como `> existing.json` la realiza el shell y puede sobrescribir el archivo antes de ejecutar la CLI; utiliza `--out` cuando quieras que la CLI compruebe si ya existe.

## Haz reproducible la revisión

El flujo completo [cli-review.sh](https://docs.execkernel.org/examples/integration/cli-review.sh) recibe un archivo de entrada y un directorio de salida nuevo. Conserva el informe de validación cuando la entrada falla y se detiene antes de exportar. Esta parte transmite al shell el resultado de la validación:

```sh
if vendor/bin/execkernel validate "$graph" --json > "$out/validation.json"; then
    :
else
    code=$?
    echo "Validation failed; read $out/validation.json" >&2
    exit "$code"
fi
```

Capturar `$?` inmediatamente conserva el código de fallo de la CLI. Después de una validación correcta, el script recoge los informes de lint y explicación, exporta JSON, valida esa exportación y crea el archivo Mermaid.

Coloca el script descargado y el grafo en tu proyecto existente y ejecuta:

```sh
sh cli-review.sh cli-learning-path.json review-output
```

El directorio nuevo contiene:

| Archivo | Utilidad |
|---|---|
| `validation.json` | Resultado de validar el archivo de origen. |
| `lint.json` | Avisos de definición y presentación para revisar. |
| `explanation.json` | Nodos, etiquetas y condiciones en inglés. |
| `graph.json` | Representación de esquema exportada. |
| `export-validation.json` | Resultado de validar la definición exportada. |
| `graph.mmd` | Código del diagrama para un visor de Mermaid. |

El script termina con `0` para la entrada corregida. Con el borrador incorrecto y otro directorio nuevo, termina con `1` y deja únicamente `validation.json`. El paso de lint registra los avisos, pero no impone una política sobre ellos; añade una comprobación explícita de ese informe si tu CI debe rechazar determinados avisos.

## Amplía el flujo cuando cambie la tarea

Utiliza [plantillas y scaffolding](https://docs.execkernel.org/es/graphs/templates-scaffolding/) cuando partas de una plantilla reutilizable. Recurre a [migraciones de grafos y rollback](https://docs.execkernel.org/es/state/migrations-rollback/) cuando el cambio deba expresarse mediante un plan vinculado a una definición existente. Las familias de comandos `scaffold` y `migrate` cubren esas tareas.

`optimize` analiza un grafo con las comprobaciones y los límites de trabajo seleccionados. `bench` compara o presenta evidencia de rendimiento que le proporcionas; un comando de informe necesita mediciones recogidas previamente. Consulta [Rendimiento y benchmarking](https://docs.execkernel.org/es/production/performance-benchmarking/) para ese flujo y [Comandos, opciones y códigos de salida de la CLI](https://docs.execkernel.org/es/reference/cli-commands/) para la referencia completa.
