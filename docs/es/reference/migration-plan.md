---
title: "Formato de planes de migración"
description: "Identidad de migración, vínculo al origen, campos de acciones, restricciones de publicación y artefactos de compensación verificada."
---

Un plan de migración es una lista ordenada de cambios sobre un snapshot de grafo. El parser reconoce el documento y sus nombres de acción; el validador comprueba las acciones contra un origen concreto; el aplicador produce otro snapshot. El pipeline de publicación añade requisitos antes de tratarlo como una revisión ejecutable del grafo.

Utiliza esta referencia para consultar una acción o identificar qué superficie puede aplicarla. [Migraciones y rollback](https://docs.execkernel.org/es/state/migrations-rollback/) y el [pipeline de actualización y publicación](https://docs.execkernel.org/es/state/upgrade-publication-pipeline/) explican los procedimientos completos.

## Documento del plan

El parser acepta JSON o YAML. Las extensiones `.json`, `.yaml` y `.yml` seleccionan el formato; sin formato explícito, el contenido que empieza por `{` o `[` se intenta leer como JSON y el resto como YAML. YAML requiere un parser compatible disponible.

| Campo | Tipo y presencia | Contrato |
|---|---|---|
| `version` | String obligatorio | Identidad de migración con formato `X.Y.Z-mig.N`. Debe avanzar el registro de migraciones del snapshot de origen. |
| `author` | String o `null`, opcional | Autoría, sin efecto en la ejecución. |
| `description` | String o `null`, opcional | Descripción, sin efecto en la ejecución. |
| `actions` | Lista obligatoria y no vacía de objetos | Se aplica en el orden de la lista. Cada objeto contiene un `type` reconocido. |
| `source_snapshot_hash` | String o `null`, opcional | Exactamente 64 caracteres hexadecimales en minúsculas. Si existe, debe coincidir con `MigrationSnapshot::hash($sourceSnapshot)`. |

Se rechazan las claves JSON duplicadas, un objeto en lugar de la lista `actions`, los nombres de acción desconocidos y una lista de acciones vacía. El parseo no demuestra que existan el nodo o la arista referenciados; eso se comprueba contra el snapshot durante la validación.

Los componentes numéricos de `version` deben caber en el rango de enteros admitido. `applied_migrations` es una lista de versiones de migración en orden numérico estrictamente creciente. Contadores con distinto relleno de ceros, como `mig.1` y `mig.001`, identifican la misma posición numérica y no pueden aplicarse dos veces.

### Versión de migración, hash de origen y versión del grafo

| Valor | Significado |
|---|---|
| `version` del plan | Registra qué migración se aplicó. |
| `source_snapshot_hash` del plan | Vincula el plan al snapshot de origen exacto, incluidos registro de migraciones, orden de colecciones y tipos de valores. Utiliza `MigrationSnapshot::hash()` en lugar de calcular el hash de un JSON con formato. |
| `graph_version` del snapshot | Identifica la revisión del grafo representada por el snapshot. |
| `UpgradeExportRequest::targetGraphVersion` | Revisión de destino explícita suministrada al pipeline. Debe ser SemVer válida y estrictamente posterior a la revisión de origen. |

`MigrationApplier::apply()` no deduce la versión de destino del nombre de migración ni cambia `graph_version` automáticamente. El pipeline materializa las acciones y después asigna la versión de destino solicitada por separado.

## Plan mínimo vinculado al origen

Este plan cambia el título inglés del nodo `10` de `Review` a `Review request`. Conserva el ID del nodo y la topología. Su hash lo vincula al [snapshot de origen](../../examples/reference/migration-plan-source.json) que acompaña al ejemplo.

```json
{
  "version": "1.0.0-mig.1",
  "source_snapshot_hash": "a23cb1f12e8ca983df20e75779e9f63ac810e0139bdf9dd12e65cf8d9d64343a",
  "actions": [
    {
      "type": "RENAME_NODE",
      "nodeId": 10,
      "lang": "en",
      "title": "Review request"
    }
  ]
}
```

Descarga [migration-plan-example.json](../../examples/reference/migration-plan-example.json), que también incluye los campos opcionales de autoría y descripción. Aplicado a ese origen en `CompatibilityMode::LOOSE`, cambia el título, añade `1.0.0-mig.1` al registro y conserva la versión de grafo `1.0.0`. Una solicitud al pipeline puede elegir por separado una revisión posterior.

## Acciones de nodo y presentación

Los IDs siguientes son enteros reales. No se convierten strings como `"10"`. «Pipeline» indica que la acción supera la comprobación de acciones admitidas para publicación; todavía deben cumplirse validación del grafo, vínculo al origen y demás etapas.

| Acción | Campos obligatorios además de `type` | Campos opcionales y efecto | Pipeline |
|---|---|---|---|
| `ADD_NODE` | `nodeId: int`, `metadata: array` | `is_terminal: bool` o alias `isTerminal`. Añade el nodo y sus metadatos. La acción admite metadatos vacíos, sujetos a la validación del grafo resultante. | Sí |
| `REMOVE_NODE` | `nodeId: int` | El nodo debe existir y no tener aristas incidentes en ese punto del plan. Elimina también sus metadatos y outputs. Strict rechaza un nodo activo. | Sí |
| `UPDATE_NODE_METADATA` | `nodeId: int`, `metadata: array` | Sustituye todas las filas de metadatos del nodo. | Sí |
| `RENAME_NODE` | `nodeId: int`, `title: string` | Aliases del título: `name`, `value`, `text`. Puede omitirse `lang` si el snapshot contiene `default_lang`. Cambia un título localizado, nunca el ID. | Sí |
| `MARK_AS_TERMINAL` | `nodeId: int` | Establece el estado terminal a `true`. Strict rechaza cambiar un nodo activo. | Sí |
| `SET_NODE_TERMINAL` | `nodeId: int`, `is_terminal: bool` | `isTerminal` es un alias. Establece cualquiera de los dos estados; strict rechaza un cambio sobre un nodo activo. | Sí |
| `SET_TITLE` | `nodeId: int`, `lang: string`, `value: string` | Aliases del valor: `title` o `text`. Actualiza ese campo en la fila del idioma. | Sí |
| `SET_SUBTITLE` | `nodeId: int`, `lang: string`, `value: string` | Aliases del valor: `subtitle` o `text`. | Sí |
| `SET_DESCRIPTION` | `nodeId: int`, `lang: string`, `value: string` | Aliases del valor: `description` o `text`. | Sí |
| `ADD_TRANSLATION` | `nodeId: int`, `lang: string` y al menos un string no nulo entre `title`/`subtitle`/`description` | Inserta o actualiza la fila del idioma. Los campos de presentación no especificados pasan a `null`. | Sí |
| `REMOVE_TRANSLATION` | `nodeId: int`, `lang: string` | Elimina la fila de metadatos del idioma si existe. | Sí |

Salvo `ADD_NODE`, estas acciones requieren un nodo existente. Un título/valor obligatorio de una acción de asignación debe ser un string no vacío. Si aparecen varios aliases, sus valores deben ser estrictamente iguales.

`metadata` acepta una lista de filas por idioma o mapas de idioma a valor bajo `title`, `subtitle` y `description`. Estos dos payloads, por ejemplo, expresan el mismo título:

```json
[
  {"lang": "en", "title": "Review request"}
]
```

```json
{"title": {"en": "Review request"}}
```

Las filas utilizan idiomas como strings no vacíos; título, subtítulo y descripción son strings o `null`. Los campos de presentación omitidos se normalizan a `null`. Una acción de sustitución reemplaza toda la colección de metadatos del nodo: incluye los idiomas que quieras conservar.

## Acciones de arista y regla

| Acción | Campos obligatorios además de `type` | Efecto y restricciones | Pipeline |
|---|---|---|---|
| `ADD_EDGE` | `edgeId: int`, `from: int`, `to: int` | Ambos nodos deben existir. Los campos opcionales `labels: array` y `rules: array` añaden declaraciones para la arista. | Sí |
| `REMOVE_EDGE` | `edgeId: int` | Elimina la arista, sus etiquetas y sus condiciones. Strict rechaza una arista activa. | Sí |
| `UPDATE_EDGE_RULES` | `edgeId: int`, `rules: array` | Sustituye todas las condiciones de la arista. Strict rechaza una arista activa. | Sí |
| `UPDATE_EDGE_LABELS` | `edgeId: int`, `labels: array` | Sustituye todas sus etiquetas. | Sí |
| `REMAP_EDGE_TARGET` | `edgeId: int`, `newTo: int` | El destino debe existir. Strict rechaza una arista activa. | Sí |
| `ADD_RULE` | `edgeId: int`, `rule: array` | Añade una condición. Strict rechaza un duplicado o una arista activa. | Sí |
| `REMOVE_RULE` | `edgeId: int`, `rule: array` | Requiere una sola coincidencia por familia, parámetros exactos y versión, si se aporta. Strict rechaza una arista activa. | Sí |
| `PATCH_RULE` | `edgeId: int`, `rule: array` | Requiere una única condición existente de esa familia. Sustituye sus parámetros en su posición; una versión opcional actualiza ese campo. Strict rechaza una arista activa. | Sí |
| `DISABLE_EDGE` | `edgeId: int` | Añade el ID existente a los datos administrativos `disabled_edges` del snapshot. Strict rechaza una arista activa. | **No** |
| `ENABLE_EDGE` | `edgeId: int` | Retira el ID existente de `disabled_edges`. | **No** |

Toda acción de arista salvo `ADD_EDGE` requiere que la arista exista. Una arista añadida antes en el plan puede ser referenciada por una acción posterior.

`labels` acepta un mapa de idioma/texto, como `{"en":"Continue"}`, o una lista, como `[{"lang":"en","text":"Continue"}]`. Idioma y texto deben ser strings no vacíos. `UPDATE_EDGE_LABELS` con lista vacía elimina todas las etiquetas de esa arista.

El payload anidado `rule` identifica su familia con `rule` o el alias `type`. Los parámetros pueden ir bajo `params` o junto al nombre de familia. Combinar el envoltorio `params` con campos adicionales de parámetros es ambiguo y se rechaza. Si aparece `edge_id`, debe coincidir con el `edgeId` exterior; la `version` opcional se conserva.

Este fragmento de acción sustituye los parámetros de la única condición `context_value` de la arista `101`:

```json
{
  "type": "PATCH_RULE",
  "edgeId": 101,
  "rule": {
    "rule": "context_value",
    "params": {"key": "reviewed", "operator": "==", "value": true}
  }
}
```

Si la arista tiene dos condiciones `context_value`, se rechaza la acción; no tiene un selector por índice de ocurrencia. `PATCH_RULE` no combina las claves individuales de parámetros. La [referencia de parámetros de reglas](https://docs.execkernel.org/es/reference/rules-condition-parameters/) define los requisitos de la condición resultante.

En modo loose, añadir un nodo, una arista o una regla idéntica existente puede no producir cambios sólo si la declaración solicitada coincide con la existente. Loose no transforma duplicados contradictorios en actualizaciones. Una regla con la misma familia y parámetros pero una versión contradictoria se rechaza.

## Acciones del catálogo de versiones

| Acción | Campos | Efecto sobre el snapshot | Pipeline |
|---|---|---|---|
| `CREATE_FLOW_VERSION` | `value: string`, alias `version` | Añade una entrada SemVer a `flow_versions`. | **No** |
| `DEPRECATE_FLOW_VERSION` | `value: string`, alias `version` | Requiere una entrada existente y la elimina. Limpia `default_flow_version` si seleccionaba esa entrada. | **No** |
| `SET_DEFAULT_FLOW_VERSION` | `value: string`, alias `version` | Requiere una entrada existente y la selecciona como `default_flow_version`. | **No** |

El formato y el aplicador de snapshots reconocen estas acciones y `DISABLE_EDGE`/`ENABLE_EDGE`. El pipeline de publicación rechaza las cinco mediante `UpgradeGraphExport::assertRuntimeActions()` porque no tienen un efecto runtime verificable por ese camino. También rechaza un candidato con `disabled_edges` no vacío. Ese campo no desactiva la navegación en el runtime.

Las acciones del catálogo no sustituyen `targetGraphVersion` ni publican revisiones por sí mismas. Ninguna acción de este formato migra sesiones en ejecución.

## Snapshot de origen y validación

`MigrationValidator::validate(MigrationPlan $plan, array $graphSnapshot, CompatibilityMode $mode): void` valida la forma del origen, su vínculo, el orden de migraciones y la secuencia de acciones; después valida el grafo resultante.

| Datos del snapshot | Requisito |
|---|---|
| `engine_version`, `graph_code`, `graph_version`, `dsl_version`, `schema_version` | Strings no vacíos necesarios para validar el grafo. Las versiones de grafo y de modelo se interpretan mediante sus contratos respectivos. |
| `nodes` / `edges` | Listas de declaraciones con IDs enteros únicos. Las referencias estructurales deben seguir siendo válidas. |
| `metadata`, `labels`, `outputs`, `conditions` | Si existen, listas de filas de declaración. Sus valores resultantes se someten a la validación del grafo. |
| `active_nodes` / `active_edges` | Listas explícitas obligatorias en strict. Los IDs deben existir y no repetirse. Tu aplicación aporta estos datos; el validador no consulta un almacén de sesiones activo. |
| `disabled_edges` | Lista opcional de IDs de arista existentes y distintos para datos administrativos del snapshot; no es una restricción del runtime. |
| `flow_versions` | Lista opcional de strings SemVer válidos y distintos. |
| `default_flow_version` | `null` o entrada presente en `flow_versions`, opcional. |
| `applied_migrations` | Lista opcional, por defecto `[]`, que sigue las reglas de orden anteriores. |

Las acciones se validan en orden. Elimina una arista antes de eliminar el nodo que referencia y añade un nodo antes de crear una arista hacia él. El grafo final sigue necesitando contratos válidos de raíz, terminales, idiomas y reglas; no basta con que una acción sea sintácticamente válida.

`MigrationApplier::apply(MigrationPlan $plan, array $graphSnapshot, CompatibilityMode $mode): array` devuelve otro snapshot separado y añade la versión de migración. Valida antes y después de aplicar. No escribe un repositorio ni modifica el array de origen de quien llama.

## Contrato de compensación

`RollbackPlanBuilder::build(MigrationPlan $plan, array $graphSnapshot, string $rollbackVersion, ?string $author = null, ?string $description = null, CompatibilityMode $mode = CompatibilityMode::LOOSE): MigrationPlan` necesita el snapshot original, además del plan. Aplica el cambio hacia delante, construye acciones de compensación en orden inverso, vincula la compensación al hash del snapshot cambiado, la aplica y compara el contenido restaurado con el origen.

La comparación excluye expresamente `applied_migrations` y normaliza determinados campos de metadatos ausentes/vacíos. El registro sigue avanzando: compensar es otra migración, no borrar el historial. El orden de colecciones y los tipos significativos de valores siguen contando.

Descarga el [plan de compensación del ejemplo](../../examples/reference/migration-plan-compensation.json). Restaura `Review` y deja el registro con `1.0.0-mig.1` seguido de `1.0.0-mig.2`. Si el snapshot cambiado ha sufrido otras modificaciones, no supera la comprobación del hash de origen de la compensación.

Una acción sintácticamente reversible puede no disponer de una compensación automática fiel. Eliminar un nodo puede quitar outputs que el `ADD_NODE` generado no restaura; sustituir un valor predeterminado anterior que faltaba no permite recuperar un valor desconocido. El generador rechaza una compensación que no supere la comparación de contenido. Conserva la revisión original inmutable y el candidato resultante como evidencia.

Dentro del pipeline de publicación, la compensación se vuelve a vincular al candidato de destino materializado y se comprueba otra vez. Compensa contenido manteniendo la identidad de versión del candidato; producir el plan no vuelve a publicar automáticamente la revisión antigua ni restaura sesiones activas.
