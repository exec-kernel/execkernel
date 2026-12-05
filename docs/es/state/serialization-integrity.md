---
title: "Serialización e integridad del estado"
description: "Conserva una representación fiel de la sesión, comprueba su integridad y distingue hashes, firmas y cifrado."
---

Guardar una sesión requiere una representación que permita reconstruirla sin cambiar su significado. Un número, un valor de contexto o una visita perdida puede alterar una decisión posterior del motor. Por eso tu aplicación debe conservar el estado completo y recuperar sus tipos y valores de forma fiel.

Además de reconstruirlo, puede necesitar comprobar que ese estado no ha sido modificado por alguien que desconoce su secreto de firma. La serialización y esa comprobación resuelven necesidades distintas: la primera permite recuperar datos válidos; la segunda añade un sello que permite detectar alteraciones.

## Representa el estado completo

`SessionStatePersistenceSerializer` convierte un `SessionState` en un array apto para persistencia, lo codifica como JSON y lo reconstruye. Comprueba que la representación conserva el estado y rechaza datos incompletos o que no pueden recuperarse fielmente.

Para ver qué guarda, retomamos el grafo de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). Su nodo `10` ofrece una guía y una práctica; `practiceEnabled` habilita esta última. El estado siguiente permanece en esa elección. Añadimos `quantity` y `ratio` como valores de contexto para mostrar que el entero `1` y el decimal `1.0` mantienen sus tipos.

```json
{
  "graph_code": "learning-path",
  "flow_id": null,
  "current_node": 10,
  "context": {
    "practiceEnabled": true,
    "quantity": 1,
    "ratio": 1.0
  },
  "history": {
    "edges": [],
    "nodes": [10],
    "overflow_policy": "preserve"
  },
  "created_at": 1700000000,
  "updated_at": 1700000000,
  "last_transition_at": 1700000000,
  "graph_version": null,
  "dsl_version": null,
  "engine_version": null,
  "time_snapshot": null
}
```

Cada grupo cumple una función al recuperar la sesión:

| Parte | Qué permite recuperar |
| --- | --- |
| `graph_code`, `graph_version`, `dsl_version` | La identidad y las versiones que la sesión espera. En este grafo de ejemplo no se declaran versiones. |
| `current_node` y `context` | La posición y los datos con los que continuará evaluándose. |
| `history` | Las visitas y elecciones anteriores, junto con su política de crecimiento. |
| Las tres marcas temporales | El inicio, la actividad y la última transición utilizados por las comprobaciones temporales. |
| `flow_id` | Una correlación opcional del adaptador; la identidad del grafo la aporta `graph_code`. |
| `engine_version` y `time_snapshot` | Metadatos opcionales de la representación. Permanecen en `null` cuando no se suministran al serializador. |

La definición del grafo se conserva aparte. También se administra aparte la clave de sesión con la que tu aplicación busca este estado en el almacén.

## Serializa y reconstruye sin cambiar los datos

Con `$state` recibido del motor, la ida y vuelta tiene cuatro operaciones:

```php
use ExecKernel\SessionStore\SessionStatePersistenceSerializer;

$codec = new SessionStatePersistenceSerializer();

$representation = $codec->serialize($state);
$json = $codec->encode($representation);

// En una lectura posterior de los mismos bytes:
$decoded = $codec->decode($json);
$restored = $codec->deserialize($decoded);
```

`serialize()` prepara y valida la representación. `encode()` genera el JSON conservando, por ejemplo, el decimal `1.0`. `decode()` comprueba la estructura del JSON antes de interpretarlo; `deserialize()` reconstruye los objetos del dominio y aplica sus validaciones.

En el estado del ejemplo, `$restored->toArray() === $state->toArray()` es `true`, y `ratio` sigue siendo un `float`. Esta fidelidad importa porque algunas reglas comparan valores de forma estricta. Reordenar arrays, convertir tipos o completar campos ausentes con valores supuestos puede cambiar lo que evalúa el motor.

El serializador rechaza, entre otros casos, un historial sin sus listas, marcas temporales inválidas, números que no pueden representarse sin pérdida y JSON con claves duplicadas. Tu aplicación debe tratar ese rechazo como un problema al recuperar el registro y conservar el dato original para diagnosticarlo. Crear silenciosamente un estado nuevo ocultaría que la sesión guardada no pudo restaurarse.

Los almacenes incorporados de memoria y archivos ya utilizan este serializador. Úsalo directamente cuando tu aplicación implemente una representación o un almacén propio. Después de reconstruir el estado, el motor seguirá comprobando que corresponde al grafo y a la operación solicitada.

## Elige la comprobación que necesitas

Un estado puede estar bien formado y haber sido alterado. Por ejemplo, cambiar `practiceEnabled` de `true` a `false` sigue siendo un contexto válido. Para distinguir igualdad, autenticidad con un secreto compartido y confidencialidad, utiliza el mecanismo correspondiente:

| Mecanismo | Pregunta que responde | Alcance |
| --- | --- | --- |
| `HashStateVersioning` | ¿Es el mismo estado que se leyó antes? | Produce un hash de comparación. Sirve como precondición junto a una escritura condicional; quien pueda cambiar los datos también puede recalcular un hash sin secreto. |
| `HmacSessionIntegrity` | ¿Coincide el estado con el sello calculado usando nuestro secreto? | Calcula y verifica un HMAC. La variante ligada a sesión incluye también su identificador. |
| Cifrado gestionado por tu aplicación o almacenamiento | ¿Puede leer los datos quien no tiene la clave de descifrado? | Protege la confidencialidad según el sistema elegido. La firma HMAC no cifra el JSON. |

La [página de concurrencia](https://docs.execkernel.org/es/state/concurrency-revisions/) desarrolla la precondición y el guardado condicional. Aquí utilizaremos un **sello HMAC**, también llamado firma en las interfaces del core: un resumen calculado con un secreto compartido. Verificarlo permite detectar cambios que no fueron acompañados de un sello válido.

## Liga la firma al identificador de sesión

`SignedSessionStore` combina un almacén de estados, otro de firmas y un verificador. Al guardar, calcula el sello para el identificador y el estado. Al cargar, recupera ambos y verifica que siguen correspondiéndose.

En este fragmento, `$sessionSigningKey` es un secreto no vacío suministrado por la configuración de tu aplicación. Debe estar disponible cuando vuelvas a verificar las sesiones firmadas:

```php
use ExecKernel\Infrastructure\Security\HmacSessionIntegrity;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\SessionStore\InMemorySessionSignatureStore;
use ExecKernel\SessionStore\SignedSessionStore;

$integrity = new HmacSessionIntegrity($sessionSigningKey);
$states = new InMemorySessionStore();
$seals = new InMemorySessionSignatureStore();

$signed = new SignedSessionStore($states, $seals, $integrity);
$saved = $signed->save('learning-session', $restored);
$verified = $signed->load('learning-session');
```

Los dos almacenes del ejemplo son de memoria y sirven para mostrar el mecanismo dentro de un proceso. Para recuperarlo después de un reinicio, tu aplicación necesita almacenamiento persistente tanto para el estado como para el sello. El core ofrece `SessionSignatureStoreInterface` para aportar ese segundo almacén; el almacén de firmas incorporado que usamos aquí conserva las firmas en memoria.

El sello ligado a sesión incluye la clave exacta `learning-session`. Copiar el mismo estado y su sello bajo otro identificador no verifica. `SignedSessionStore` exige este contrato ligado a sesión, expresado por `SessionBoundIntegrityInterface`.

El HMAC cubre la representación de `SessionState::toArray()` y el identificador cuando se usa la variante ligada a sesión. Los metadatos adicionales que tu aplicación adjunte fuera del estado necesitan su propia protección si se utilizan para tomar decisiones. La variante `sign($state)` firma sólo el snapshot; no es intercambiable con `signForSession($id, $state)`.

### Observa una alteración

Para simular un cambio sin un sello nuevo, el ejemplo completo modifica directamente el almacén interior:

```php
use ExecKernel\Domain\Session\Context;

$changed = $restored->withContext(new Context([
    ...$restored->context->toArray(),
    'practiceEnabled' => false,
]));

$states->save('learning-session', $changed);
$verified = $signed->load('learning-session');
```

La última llamada lanza `SessionIntegrityException`, con código `EK-SEC-SES-001` y motivo `signature_invalid`. La estructura sigue siendo válida, pero el estado ya no coincide con su sello. Tu aplicación puede rechazar esa recuperación y registrar el identificador y el motivo sin exponer el secreto.

En el uso normal, tu aplicación guarda a través de `$signed` para que estado y firma se actualicen juntos según el contrato. El acceso directo al almacén interior en este fragmento sólo representa la alteración que queremos detectar.

## Conserva el significado de una confirmación parcial

El wrapper primero guarda el estado y espera su confirmación. Después guarda la firma y comprueba su lectura. Sólo devuelve una confirmación normal cuando ambas partes han sido confirmadas.

![Tras confirmar el estado, una firma confirmada permite aceptar el guardado; si falla la firma, el estado sigue escrito y la aplicación debe reconciliar los registros.](../../assets/state/cards-06/integrity-writes-es.svg)

Si falla el guardado de la firma después de confirmar el estado, se lanza `SessionIntegrityException` con motivo `signature_persist_failed` y `state_write_confirmed: true`. El estado ya se ha escrito. Tu aplicación debe conservar ese diagnóstico y reconciliar los dos registros antes de aceptar la sesión como correctamente firmada. El wrapper no promete revertir el estado ni autoriza a eliminarlo o repetir toda la operación sin comprobar qué ocurrió.

La coordinación entre escritores también debe abarcar la pareja completa. Cuando se utiliza persistencia condicional con este wrapper, el bloqueo cooperante se coloca alrededor de `SignedSessionStore`. Bloquear sólo el almacén de estados dejaría la escritura del sello fuera de esa coordinación. [Concurrencia y revisiones](https://docs.execkernel.org/es/state/concurrency-revisions/) explica el alcance que debe tener el bloqueo de tu aplicación.

### Ejemplo completo

[integrity-roundtrip.php](https://docs.execkernel.org/examples/state/integrity-roundtrip.php) crea el estado, muestra su representación, verifica la igualdad después de recuperarlo y detecta la alteración. Utiliza el [grafo learning-path.json](https://docs.execkernel.org/examples/graphs/learning-path.json). Coloca ambos en la raíz de tu proyecto, junto a `vendor/`; el programa carga `vendor/autoload.php` desde esa raíz.

El programa genera una clave efímera para la demostración en un único proceso y no la imprime. En tu aplicación, inyecta el secreto que debe servir para verificar las sesiones conservadas. Para obtener una vista de inspección o evidencia de lo ocurrido, continúa con [Exportación de estado y evidencia histórica](https://docs.execkernel.org/es/state/export-historical-evidence/): una representación recuperable del estado no contiene por sí sola todas las observaciones históricas.
