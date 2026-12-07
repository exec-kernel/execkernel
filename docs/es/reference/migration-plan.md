---
title: "Formato del plan de migración"
description: "Identidad de migración, vinculación al origen, campos de acciones, restricciones de publicación y artefactos de compensación verificados."
---

Cambios ordenados sobre una instantánea del grafo, con vinculación al origen y compensación opcional. Consulta [Publicar cambios de grafos](https://docs.execkernel.org/es/production/publishing-changes/) para el procedimiento de aplicación.

## Documento del plan

El analizador admite JSON o YAML. Las extensiones de archivo `.json`, `.yaml` y `.yml` seleccionan el formato; sin un formato explícito, se intenta analizar como JSON el contenido que empieza por `{` o `[` y como YAML el resto. YAML requiere un analizador admitido disponible.

| Campo | Tipo y obligatoriedad | Contrato |
|---|---|---|
| `version` | Cadena obligatoria | Identidad de migración en formato `X.Y.Z-mig.N`. Debe avanzar el registro de migraciones de la instantánea de origen. |
| `author` | Cadena opcional o `null` | Atribución, sin efecto en la ejecución. |
| `description` | Cadena opcional o `null` | Descripción, sin efecto en la ejecución. |
| `actions` | Lista no vacía de objetos obligatoria | Se aplica en orden de lista. Cada objeto tiene un `type` reconocido. |
| `source_snapshot_hash` | Cadena opcional o `null` | Exactamente 64 caracteres hexadecimales en minúsculas. Cuando está presente, debe ser igual a `MigrationSnapshot::hash($sourceSnapshot)`. |

Se rechazan las claves JSON duplicadas, un objeto en lugar de la lista `actions`, los nombres de acción desconocidos y una lista de acciones vacía. El análisis sintáctico no establece que exista el nodo o arista al que hace referencia una acción; se comprueba frente a la instantánea durante la validación.

Los componentes numéricos de `version` deben ajustarse al rango de enteros admitido. El registro `applied_migrations` es una lista de versiones de migración en orden numérico estrictamente creciente. Los contadores con distinto relleno de ceros, como `mig.1` y `mig.001`, identifican la misma posición numérica y no se pueden aplicar dos veces.

### Versión de migración, hash de origen y versión de grafo

| Valor | Significado |
|---|---|
| `version` del plan | Registra qué migración se aplicó. |
| `source_snapshot_hash` del plan | Vincula el plan a la instantánea exacta de origen, incluido su registro, orden de colecciones y tipos de valor. Utiliza `MigrationSnapshot::hash()` en lugar de calcular el hash de un archivo JSON formateado. |
| `graph_version` de la instantánea | Identifica la revisión de grafo representada por la instantánea. |
| `UpgradeExportRequest::targetGraphVersion` | Revisión de destino explícita proporcionada al pipeline de publicación. Debe ser SemVer válida y estrictamente posterior a la revisión de grafo de origen. |

`MigrationApplier::apply()` no deriva una versión de grafo de destino a partir del nombre de migración ni cambia automáticamente `graph_version`. El pipeline materializa las acciones y después asigna la versión de destino solicitada por separado.

## Acciones de nodo y presentación

Los ID son enteros, no cadenas numéricas. «Pipeline» indica la admisión por la comprobación de acciones de publicación; las demás validaciones siguen aplicándose.

| Acción | Campos obligatorios después de `type` | Campos opcionales y efecto | Pipeline |
|---|---|---|---|
| `ADD_NODE` | `nodeId: int`, `metadata: array` | `is_terminal: bool`. Añade el nodo y sus metadatos. Se permiten metadatos vacíos en esta acción, sujetos a la validación del grafo resultante. | Sí |
| `REMOVE_NODE` | `nodeId: int` | El nodo debe existir y no tener aristas incidentes en este punto del plan. Elimina también sus metadatos y salidas. El modo estricto rechaza un nodo activo. | Sí |
| `UPDATE_NODE_METADATA` | `nodeId: int`, `metadata: array` | Sustituye todos los registros de metadatos de ese nodo. | Sí |
| `RENAME_NODE` | `nodeId: int`, `title: string` | `lang` puede omitirse si la instantánea tiene `default_lang`. Cambia un título localizado, nunca el ID. | Sí |
| `MARK_AS_TERMINAL` | `nodeId: int` | Establece el estado terminal en `true`. El modo estricto rechaza cambiar un nodo activo. | Sí |
| `SET_NODE_TERMINAL` | `nodeId: int`, `is_terminal: bool` | Establece cualquiera de los dos estados de terminal; el modo estricto rechaza un cambio en un nodo activo. | Sí |
| `SET_TITLE` | `nodeId: int`, `lang: string`, `value: string` | Actualiza este campo en el registro del idioma. | Sí |
| `SET_SUBTITLE` | `nodeId: int`, `lang: string`, `value: string` | Utiliza el valor proporcionado. | Sí |
| `SET_DESCRIPTION` | `nodeId: int`, `lang: string`, `value: string` | Utiliza el valor proporcionado. | Sí |
| `ADD_TRANSLATION` | `nodeId: int`, `lang: string`, al menos una cadena `title`/`subtitle`/`description` no nula | Inserta o actualiza el registro de idioma. Los campos de presentación no especificados se convierten en `null`. | Sí |
| `REMOVE_TRANSLATION` | `nodeId: int`, `lang: string` | Elimina el registro de metadatos del idioma coincidente, si está presente. | Sí |

Excepto `ADD_NODE`, estas acciones requieren un nodo existente. Un título/valor obligatorio de una acción de establecimiento de campo debe ser una cadena no vacía.

`metadata` admite registros de idioma o mapas por idioma de cada campo (`title/subtitle/description`). Fragmentos equivalentes:

```json
[
  {"lang": "en", "title": "Review request"}
]
```

```json
{"title": {"en": "Review request"}}
```

Los registros utilizan cadenas de idioma no vacías; los valores de título, subtítulo y descripción son cadenas o `null`. Los campos de presentación omitidos se normalizan a `null`. Una acción de sustitución reemplaza la colección completa de metadatos del nodo, así que incluye todos los idiomas que quieras conservar.

## Acciones de arista y regla

| Acción | Campos obligatorios después de `type` | Efecto y restricciones | Pipeline |
|---|---|---|---|
| `ADD_EDGE` | `edgeId: int`, `from: int`, `to: int` | Ambos nodos deben existir. `labels: array` y `rules: array` opcionales añaden declaraciones para la arista. | Sí |
| `REMOVE_EDGE` | `edgeId: int` | Elimina la arista, sus etiquetas y sus condiciones. El modo estricto rechaza una arista activa. | Sí |
| `UPDATE_EDGE_RULES` | `edgeId: int`, `rules: array` | Sustituye todas las condiciones de la arista. El modo estricto rechaza una arista activa. | Sí |
| `UPDATE_EDGE_LABELS` | `edgeId: int`, `labels: array` | Sustituye todas las etiquetas de la arista. | Sí |
| `REMAP_EDGE_TARGET` | `edgeId: int`, `newTo: int` | El nodo de destino debe existir. El modo estricto rechaza una arista activa. | Sí |
| `ADD_RULE` | `edgeId: int`, `rule: array` | Añade una condición. El modo estricto rechaza un duplicado o una arista activa. | Sí |
| `REMOVE_RULE` | `edgeId: int`, `rule: array` | Requiere exactamente una coincidencia por familia de regla, parámetros exactos y, si se proporciona, versión. El modo estricto rechaza una arista activa. | Sí |
| `PATCH_RULE` | `edgeId: int`, `rule: array` | Requiere exactamente una condición existente de esa familia de regla. Sustituye sus parámetros en su posición; una versión opcional actualiza ese campo. El modo estricto rechaza una arista activa. | Sí |
| `DISABLE_EDGE` | `edgeId: int` | Añade el ID de arista existente al registro `disabled_edges` de la instantánea. El modo estricto rechaza una arista activa. | **No** |
| `ENABLE_EDGE` | `edgeId: int` | Elimina el ID de arista existente de `disabled_edges`. | **No** |

Toda acción de arista salvo `ADD_EDGE` requiere una arista existente. Una acción posterior puede hacer referencia a una arista añadida antes en el plan.

`labels` admite un mapa idioma/texto como `{"en":"Continue"}` o una lista como `[{"lang":"en","text":"Continue"}]`. Tanto el idioma como el texto deben ser cadenas no vacías. `UPDATE_EDGE_LABELS` con una lista vacía elimina todas las etiquetas de esa arista.

Un payload `rule` anidado identifica su familia con `rule`, con los parámetros bajo `params`. Combinar un envoltorio `params` con campos de parámetros adicionales es ambiguo y se rechaza. El `edge_id` opcional debe coincidir con el `edgeId` exterior; se conserva el `version` opcional.

Sustituir los parámetros del único `context_value` de la arista 101:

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

Se rechazan varias ocurrencias de regla coincidentes; no hay selector de índice de ocurrencia. `PATCH_RULE` sustituye parámetros en lugar de combinar claves. Consulta [Parámetros de reglas](https://docs.execkernel.org/es/reference/rules-condition-parameters/).

En modo flexible, añadir un nodo, una arista o una regla idéntica que ya existe puede no producir ningún cambio solo cuando la declaración solicitada coincide con lo que ya existe. El modo flexible no convierte declaraciones duplicadas contradictorias en actualizaciones. Una regla con la misma familia y parámetros pero una versión en conflicto se rechaza.

## Acciones del catálogo de versiones

| Acción | Campos | Efecto en la instantánea | Pipeline |
|---|---|---|---|
| `CREATE_FLOW_VERSION` | `value: string` | Añade una entrada SemVer a `flow_versions`. | **No** |
| `DEPRECATE_FLOW_VERSION` | `value: string` | Requiere una entrada existente y la elimina. Borra `default_flow_version` si seleccionaba esa entrada. | **No** |
| `SET_DEFAULT_FLOW_VERSION` | `value: string` | Requiere una entrada existente y la selecciona como `default_flow_version`. | **No** |

El formato y el aplicador de instantáneas reconocen estas acciones y `DISABLE_EDGE`/`ENABLE_EDGE`. El pipeline de publicación rechaza las cinco mediante `UpgradeGraphExport::assertRuntimeActions()` porque no tienen un efecto verificable en ejecución por esta vía. También rechaza una propuesta con `disabled_edges` no vacío. Ese campo no deshabilita la navegación en ejecución.

Las acciones de catálogo no seleccionan `targetGraphVersion` ni publican revisiones. Ninguna acción migra sesiones en curso.

## Instantánea de origen y validación

`MigrationValidator::validate(MigrationPlan $plan, array $graphSnapshot, CompatibilityMode $mode): void` valida la estructura del origen, su vinculación, el orden de migraciones y la secuencia de acciones, y después valida el grafo resultante.

| Datos de instantánea | Requisito |
|---|---|
| `engine_version`, `graph_code`, `graph_version`, `dsl_version`, `schema_version` | Cadenas no vacías necesarias para la validación del grafo. Las versiones de grafo y modelo se interpretan mediante sus respectivos contratos. |
| `nodes` / `edges` | Listas de declaraciones con ID enteros únicos. Las referencias estructurales deben seguir siendo válidas. |
| `metadata`, `labels`, `outputs`, `conditions` | Cuando están presentes, listas de registros de declaración. Sus valores resultantes se someten a validación de grafo. |
| `active_nodes` / `active_edges` | Listas explícitas obligatorias en modo estricto. Los ID deben existir y no pueden repetirse. Tu aplicación proporciona estos datos; el validador no inspecciona un almacén de sesiones en vivo. |
| `disabled_edges` | Lista opcional de ID de aristas existentes y distintos para el registro de la instantánea; no es una restricción de ejecución. |
| `flow_versions` | Lista opcional de cadenas SemVer válidas y distintas. |
| `default_flow_version` | `null` opcional o una entrada presente en `flow_versions`. |
| `applied_migrations` | Lista opcional, valor predeterminado `[]`, que sigue las reglas de orden anteriores. |

Las acciones se validan secuencialmente: elimina las aristas que hacen referencia a nodos antes de los nodos; añade los nodos antes de las aristas que hacen referencia a ellos. Sigue aplicándose la validación final del grafo.

`MigrationApplier::apply(MigrationPlan $plan, array $graphSnapshot, CompatibilityMode $mode): array` devuelve una nueva instantánea independiente y añade la versión de migración. Valida antes y después de aplicar. No escribe un repositorio ni modifica el array de origen de quien realiza la llamada.

## Plan vinculado mínimo

Ejemplo vinculado: título inglés del nodo 10 `Review` → `Review request`, con [instantánea de origen](https://docs.execkernel.org/examples/reference/migration-plan-source.json).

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

El [plan completo](https://docs.execkernel.org/examples/reference/migration-plan-example.json) incluye autor/descripción opcionales. En modo LOOSE, añade `1.0.0-mig.1` y conserva la versión de grafo `1.0.0`. La revisión de destino se selecciona por separado.

## Contrato de compensación

`RollbackPlanBuilder::build(MigrationPlan $plan, array $graphSnapshot, string $rollbackVersion, ?string $author = null, ?string $description = null, CompatibilityMode $mode = CompatibilityMode::LOOSE): MigrationPlan` necesita la instantánea original, no solo el plan de avance. Aplica el cambio inicial, construye acciones de compensación en orden inverso, vincula la compensación al hash de la instantánea modificada, la aplica y compara el contenido restaurado con el origen.

La comparación excluye deliberadamente `applied_migrations` y normaliza determinados campos de metadatos ausentes/vacíos. El registro sigue avanzando: la compensación es otra migración, no un borrado del historial. El orden de colecciones y los tipos de valor significativos siguen importando.

[Plan de compensación](https://docs.execkernel.org/examples/reference/migration-plan-compensation.json): restaura `Review`, con registro `1.0.0-mig.1` y después `1.0.0-mig.2`. Las instantáneas de avance modificadas no superan la comprobación del hash.

Una acción sintácticamente reversible puede carecer de compensación automática fiel. Eliminar un nodo puede eliminar salidas que el `ADD_NODE` generado no puede restaurar; sustituir un valor predeterminado anterior ausente no puede recuperar un valor desconocido. El builder rechaza una compensación que no supere su comparación de contenido. Conserva la revisión original inmutable y la propuesta de avance como evidencia.

Dentro del pipeline de publicación, la compensación se vuelve a vincular a la propuesta de destino materializada y se comprueba otra vez. Compensa el contenido conservando la identidad de versión de grafo de la propuesta; generar el plan no vuelve a publicar automáticamente la revisión anterior ni restaura sesiones en curso.

## Alias y formas anteriores admitidos

| Acción o campo | Alternativas admitidas |
|---|---|
| `ADD_NODE`, `SET_NODE_TERMINAL`: `is_terminal` | `isTerminal` |
| `RENAME_NODE`: `title` | `name`, `value`, `text` |
| `SET_TITLE`: `value` | `title`, `text` |
| `SET_SUBTITLE`: `value` | `subtitle`, `text` |
| `SET_DESCRIPTION`: `value` | `description`, `text` |
| Acciones del catálogo de versiones: `value` | `version` |
| Familia de regla anidada: `rule` | `type` |

Los operandos de regla también pueden aparecer directamente junto al nombre de familia, sin envoltorio `params`. Combinar ambas formas se rechaza. Si hay varios alias, sus valores deben ser estrictamente iguales.
