---
title: "Esquema del manifiesto de plantillas"
description: "Identidad de plantilla, formatos declarados, estructura del paquete y archivos que copia scaffold export."
---

El manifiesto de una plantilla describe un paquete de grafo reutilizable del catálogo incluido. La CLI de scaffolding lo utiliza para listar la plantilla, comprobar sus archivos y localizar el grafo que copiará al proyecto de tu aplicación. Declarar un formato soportado equivale, por tanto, a señalar un archivo de ese paquete.

El schema está en `resources/schemas/execkernel_template_manifest_schema.json`. El cargador del catálogo añade comprobaciones de identidad, estructura y grafo a las restricciones de campos del schema. [Plantillas de grafos y scaffolding](https://docs.execkernel.org/es/graphs/templates-scaffolding/) desarrolla el proceso de selección y exportación.

## Campos del manifiesto

La raíz debe ser un objeto JSON con exactamente estas seis propiedades obligatorias. Se rechazan propiedades adicionales.

| Propiedad | Tipo | Valor admitido |
| --- | --- | --- |
| `templateCode` | string | `{family}_{use_case}_{version}`; por ejemplo, `wizard_onboarding_v1.1`. El caso de uso contiene letras minúsculas y dígitos, con segmentos separados por guiones bajos. |
| `version` | string | `v` seguida de uno, dos o tres componentes numéricos: `v1`, `v1.2` o `v1.2.3`. |
| `family` | string | `wizard`, `decision_tree`, `eligibility` o `funnel`. |
| `status` | string | `pending` o `published`. |
| `supportedFormats` | array de strings | Array no vacío de valores únicos entre `json`, `dsl` y `mermaid`. El cargador del catálogo exige además `json`. |
| `description` | string | Descripción funcional no vacía. El cargador rechaza strings en blanco o con UTF-8 inválido. |

`templateCode` debe contener la misma familia y versión que los otros campos. Los componentes numéricos de versión deben ser enteros no negativos representables en PHP, sin ceros iniciales salvo `0`. Esta sintaxis no incluye sufijos de prerelease ni metadatos de build.

Todos los campos string obligatorios deben contener texto UTF-8 que no esté en blanco. La carga del catálogo rechaza claves duplicadas en objetos JSON.

## Un manifiesto publicado

Este es el manifiesto del wizard de onboarding incluido en el catálogo. Su descripción está en inglés y el grafo admite inglés y español:

```json
{
  "templateCode": "wizard_onboarding_v1.1",
  "version": "v1.1",
  "family": "wizard",
  "status": "published",
  "supportedFormats": ["json"],
  "description": "A basic bilingual onboarding wizard with an initial step and a terminal result."
}
```

La identidad selecciona `wizard/wizard_onboarding_v1.1/v1.1`. `published` permite exportar después de validar el catálogo. `["json"]` indica que el paquete contiene un grafo JSON; no solicita convertir otra representación.

Puedes descargar el [manifiesto](https://docs.execkernel.org/examples/reference/template-onboarding-manifest.json) y el [schema](https://docs.execkernel.org/examples/reference/template-manifest.schema.json). Un validador genérico comprueba las propiedades del schema; la comprobación de catálogo de la CLI verifica además las relaciones del paquete que se describen a continuación.

## Estructura del paquete y rutas de formato

La raíz del catálogo es `resources/templates` dentro del paquete core. Cada versión tiene esta estructura literal de archivos:

```text
resources/templates/
  wizard/
    wizard_onboarding_v1.1/
      v1.1/
        json/graph.json
        meta/manifest.json
        meta/README.md
```

| Formato declarado | Archivo fuente obligatorio | Nombre del grafo exportado |
| --- | --- | --- |
| `json` | `json/graph.json` | `graph.json` |
| `dsl` | `dsl/graph.dsl` | `graph.dsl` |
| `mermaid` | `mermaid/graph.mmd` | `graph.mmd` |

`meta/manifest.json` debe encontrarse bajo la familia, código y versión exactos declarados en su contenido. `meta/README.md` y cada recurso de grafo declarado deben ser archivos regulares, legibles y no vacíos. Se rechazan enlaces simbólicos en el catálogo, tanto en su raíz como en las entradas que contiene. Cada directorio de versión debe tener manifiesto, y la pareja código/versión debe ser única.

El grafo JSON debe declarar el código de la plantilla. Si aparecen varios alias admitidos del código de grafo, todos deben coincidir. Para una plantilla `published`, los recursos JSON y DSL se cargan además con validación estricta del grafo y deben resolver a ese código. Un recurso Mermaid se comprueba como archivo existente y no vacío; este paso del catálogo no lo parsea como grafo ejecutable.

`pending` permite un grafo en borrador, pero sigue exigiendo coherencia de identidad y estructura física. No permite archivos ausentes ni un código incorrecto en el grafo JSON.

## Comportamiento de validación y exportación

Desde un checkout del core con las dependencias Composer instaladas:

```sh
php bin/execkernel scaffold list --status=published --json
```

El comando carga y valida el catálogo incluido antes de filtrar los resultados. Una entrada incorrecta de otra parte del catálogo puede hacer fallar el comando aunque un filtro de familia o estado la excluyera. Esta interfaz no ofrece un argumento para indicar una raíz de catálogo externa arbitraria.

Con el manifiesto anterior, este comando copia el grafo seleccionado y su README:

```sh
php bin/execkernel scaffold export \
  --template=wizard_onboarding_v1.1 \
  --version=v1.1 \
  --format=json \
  --output=./exported-onboarding
```

La salida contiene `graph.json` y `README.md`. La exportación copia sus bytes: no sustituye parámetros, cambia la identidad, genera otro formato ni copia el manifiesto. Los archivos de destino no deben existir. Las rutas de salida de scaffold rechazan navegación hacia directorios superiores, URLs de streams y recorrido mediante enlaces simbólicos.

La plantilla debe estar `published` y el formato solicitado debe figurar en `supportedFormats`. El catálogo contiene ocho plantillas iniciales repartidas entre las cuatro familias, cada una disponible en dos revisiones publicadas (16 paquetes en total). Elige v1.1 para disponer de inglés como idioma predeterminado y español; los paquetes originales v1 siguen disponibles sin cambios en español. Todos los paquetes ofrecen únicamente JSON. Las opciones DSL y Mermaid del schema describen formatos que un paquete puede aportar; no afirman que los paquetes actuales contengan esos recursos.

Los manifiestos incorrectos, las identidades o estructuras incoherentes, los archivos declarados ausentes, la exportación de una plantilla pendiente y los formatos no soportados producen fallos de validación de grafo, habitualmente `EK-VALID-001`. Los errores generales de escritura utilizan el tratamiento de fallos de la CLI. [Comandos, opciones y códigos de salida de la CLI](https://docs.execkernel.org/es/reference/cli-commands/) detalla sus envelopes y estados de salida.
