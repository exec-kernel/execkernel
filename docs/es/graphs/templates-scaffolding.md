---
title: "Plantillas de grafos y scaffolding"
description: "Exporta una plantilla publicada, adapta su JSON de forma explícita y valida el grafo que utilizará tu aplicación."
---

Una plantilla de grafo proporciona una definición inicial que puedes adaptar a tu aplicación. El catálogo asocia un paquete identificado por nombre y versión con los archivos de grafo que ofrece y un README que explica el punto de partida. Exportar una plantilla publicada copia esos recursos a tu carpeta de trabajo; después editas la definición para describir el proceso de tu aplicación.

Esta guía utiliza el paquete publicado `wizard_onboarding_v1.1`, en su versión `v1.1`. Es un grafo lineal pequeño: un paso inicial, una opción y un resultado terminal. Su sencillez permite apreciar los cambios sin necesitar una aplicación de onboarding para entenderlos.

## Elegir una versión publicada y un formato

El catálogo organiza las plantillas en las familias `wizard`, `decision_tree`, `eligibility` y `funnel`. Filtra por la familia y el formato que necesites:

```bash
vendor/bin/execkernel scaffold list --family=wizard --status=published --format=json
```

Estas son las entradas relevantes:

```text
Templates: 4
  - wizard_onboarding_v1 (v1) [wizard] published formats=json
  - wizard_onboarding_v1.1 (v1.1) [wizard] published formats=json
  - wizard_product_setup_v1 (v1) [wizard] published formats=json
  - wizard_product_setup_v1.1 (v1.1) [wizard] published formats=json
```

Cada entrada identifica el código de la plantilla, la versión del paquete, su estado de publicación y los formatos que suministra. Elegimos `wizard_onboarding_v1.1`, `v1.1`, `json`. Un paquete con estado `pending` no se puede exportar, y seleccionar un formato no crea una representación que el paquete no haya declarado.

El README de esta plantilla describe un flujo base sin condiciones: la persona selecciona la única opción y recibe contenido terminal. Úsala cuando esa estructura inicial resulte útil y añade después los pasos y decisiones que necesite tu aplicación.

## Exportar el grafo y sus instrucciones

Elige una carpeta de trabajo para la copia:

```bash
vendor/bin/execkernel scaffold export --template=wizard_onboarding_v1.1 --version=v1.1 --format=json --output=./onboarding
```

`--template` y `--version` identifican el paquete elegido. `--format=json` selecciona su recurso JSON existente y `--output` indica la carpeta de destino. El resultado contiene estos archivos:

```text
onboarding/
  graph.json
  README.md
```

`graph.json` contiene la definición que vas a editar. `README.md` explica la finalidad de la plantilla, sus reglas y un ejemplo de entrada y salida. Al exportarlos, ambos archivos conservan los datos del catálogo sin cambios. La exportación no renombra el grafo, traduce sus textos ni sustituye parámetros de tu aplicación.

Abre `graph.json`. Estos son sus valores iniciales de identidad e idioma:

```json
{
  "graphCode": "wizard_onboarding_v1.1",
  "rootNodeId": 1,
  "defaultLang": "en",
  "allowedLangs": ["en", "es"]
}
```

Es un extracto, no el archivo completo. La plantilla utiliza estos nombres de campos en camelCase. Define el nodo `1` como paso inicial, el nodo `2` como terminal y la arista `1` entre ambos. El inglés es el idioma predeterminado: la opción es `Continue` y el contenido terminal dice `You have completed the onboarding flow.` También se ofrece español, con `Continuar` y `Has completado el flujo de onboarding.` El paquete anterior `v1`, solo en español, no cambia.

El paquete solo ofrece JSON. Si después necesitas YAML, FlowDSL o un diagrama, carga el grafo adaptado y utiliza los [caminos de importación y exportación de grafos](https://docs.execkernel.org/es/graphs/import-export-mermaid/).

## Adaptar la definición a tu aplicación

Supongamos que tu aplicación utilizará este flujo inicial para presentar un espacio de trabajo. Dale al grafo una identidad propia, cambia el encabezado del paso inicial y sustituye el mensaje terminal. Son tres grupos de cambios en `graph.json`; conserva los demás campos y registros.

Primero, sustituye el código del grafo:

```diff
-  "graphCode": "wizard_onboarding_v1.1",
+  "graphCode": "workspace_onboarding",
```

El grafo de tu copia de trabajo pasa a tener la identidad `workspace_onboarding`; el paquete de plantilla mantiene su código original. El archivo sigue siendo `onboarding/graph.json`. [Cargadores y repositorios de grafos](https://docs.execkernel.org/es/graphs/loaders-repositories/) explica cómo cargar una definición mediante su ruta de archivo o configurar la búsqueda por código.

En los registros de metadatos de `nodeId: 1`, cambia los títulos en inglés y español:

```diff
-      "title": "Getting started",
+      "title": "Set up your workspace",
-      "title": "Onboarding inicial",
+      "title": "Prepara tu espacio",
```

Edita cada título en el registro del idioma correspondiente. El nodo sigue siendo `1`, de modo que la arista existente continúa saliendo del mismo punto.

Por último, cambia los valores localizados de `content` en los registros de salida de `nodeId: 2`:

```diff
-      "content": "You have completed the onboarding flow.",
+      "content": "Your workspace is ready to use.",
-      "content": "Has completado el flujo de onboarding.",
+      "content": "Tu espacio está listo para trabajar.",
```

Cuando la persona llegue al terminal `2`, tu aplicación recibirá el contenido del idioma seleccionado. El inglés sigue siendo el predeterminado. Mantén los registros localizados alineados al adaptar la plantilla, como se explica en [Etiquetas, metadatos e idiomas](https://docs.execkernel.org/es/graphs/labels-metadata-languages/).

El [JSON adaptado completo](../../examples/graphs/onboarding-adapted.json) incluye estos cambios. Esta adaptación modifica la identidad y la presentación del grafo. Tu aplicación sigue siendo quien realiza la preparación del espacio de trabajo que el mensaje final deba confirmar.

## Validar el grafo adaptado

Comprueba el archivo que realmente va a cargar tu aplicación:

```bash
vendor/bin/execkernel validate onboarding/graph.json --json
```

Con los cambios anteriores, el comando termina con código de salida `0` y devuelve estos campos de resumen:

```json
{
  "nodes": 2,
  "edges": 1,
  "terminal_nodes": 1,
  "warnings": 0
}
```

La definición modificada sigue siendo coherente: el nodo inicial, la opción y el terminal continúan conectados, y los registros de presentación siguen apuntando a los elementos correctos. Si añades o eliminas pasos durante la adaptación, vuelve a validar antes de poner esa versión en uso. [Validación y diagnóstico de grafos](https://docs.execkernel.org/es/graphs/validation-diagnostics/) muestra cómo convertir un rechazo en una corrección concreta.

## Crear un paquete nuevo con scaffold init

Utiliza `scaffold init` cuando quieras crear un paquete de plantilla propio. Es una tarea distinta de utilizar la plantilla publicada de los apartados anteriores.

Por ejemplo, este comando crea un paquete llamado `wizard_workspace_v1`:

```bash
vendor/bin/execkernel scaffold init --template=wizard_workspace_v1 --family=wizard --version=v1 --output=./templates --dry-run=false
```

El código de la plantilla incluye su familia y versión; los valores de `--family` y `--version` deben coincidir con él. De forma predeterminada, `init` realiza una simulación que describe los archivos previstos. `--dry-run=false` hace que los escriba.

El paquete generado tiene esta estructura:

```text
templates/
  wizard/
    wizard_workspace_v1/
      v1/
        json/
          graph.json
        meta/
          manifest.json
          README.md
```

Su JSON comienza con dos nodos y una transición sin condiciones, con textos en inglés y español e inglés como idioma predeterminado. El manifiesto declara el formato JSON y el estado `pending`, y el README sirve de base para redactar las instrucciones del paquete. Edita estos recursos como parte de su creación. Escribirlos en `./templates` no incorpora el paquete al catálogo incluido ni lo publica.
