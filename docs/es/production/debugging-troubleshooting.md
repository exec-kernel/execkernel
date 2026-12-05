---
title: "Diagnóstico y resolución de problemas"
description: "Investiga elecciones bloqueadas, sesiones ausentes y notificaciones fallidas comprobando la capa que conserva el estado o resultado pertinente."
---

El diagnóstico empieza por un síntoma observable: una opción sigue deshabilitada, una sesión no se puede recuperar o una notificación no llega a otro servicio. El siguiente paso consiste en identificar qué parte de la integración puede explicarlo. El grafo define el recorrido y las condiciones; el motor las evalúa; un almacén o una API conserva la sesión; tu cliente presenta una vista; la entrega externa tiene su propio resultado.

Avanza desde esa evidencia hasta una corrección concreta y vuelve a comprobar el comportamiento. Una transición correcta no demuestra que un webhook haya completado su trabajo de negocio, y una vista del cliente que no cambia no demuestra que el backend haya rechazado la petición.

## Empieza por la capa que puede responder

| Síntoma | Primera comprobación útil | Siguiente acción |
| --- | --- | --- |
| El grafo no se carga. | Valida la definición exacta y conserva el código y la ubicación indicados por el loader. | Corrige la definición y vuelve a cargarla. |
| Una elección no está disponible o se rechaza. | Examina el nodo actual, la arista, las condiciones y el contexto de confianza de esa sesión. | Corrige la entrada o la definición si son erróneas; en otro caso, explica el rechazo a la persona. |
| La interfaz sigue mostrando un nodo anterior. | Recupera el ID de sesión conocido desde el backend que conserva el estado. | Reconstruye la vista con esa respuesta antes de decidir si hace falta otra operación. |
| La API no encuentra la sesión. | Comprueba ID, despliegue, almacén, caducidad e historial de eliminación. | Recupera los datos retenidos adecuados si existen o trata expresamente la ausencia de sesión. |
| Se deniega o limita una petición. | Conserva estado HTTP, cuerpo e identidad de petición; identifica la capa que respondió. | Revisa [Configuración, acceso y límites de peticiones de la API](https://docs.execkernel.org/es/production/api-config-access-rate-limits/). |
| El grafo terminó pero falta el webhook. | Sigue la publicación del evento, selección del listener, cola o envío HTTP y receptor. | Repara el paso que falla y decide si la misma entrega puede reintentarse con seguridad. |
| Una petición tarda demasiado. | Separa ejecución, persistencia, esperas de entrega y tratamiento HTTP. | Mide la operación pertinente con [Rendimiento y benchmarking](https://docs.execkernel.org/es/production/performance-benchmarking/). |

## Conserva un registro pequeño y útil de la incidencia

Recoge información suficiente para reproducir o correlacionar el problema sin convertir cada incidencia en un volcado completo del estado:

| Información | Para qué sirve |
| --- | --- |
| Operación y momento | Distingue inicio, elección, recuperación o entrega externa y los sitúa en orden. |
| ID de sesión, cuando se conoce | Identifica la sesión que debes consultar en el backend correcto. |
| Código y revisión del grafo | Identifica la definición que debería utilizar la sesión. |
| Nodo actual y arista elegida | Muestra la transición prevista y si la arista pertenece a ese nodo. |
| Código público de error y estado HTTP pertinente | Identifica el fallo comunicado en esa interfaz. |
| Identificadores de petición u operación | Ayuda a relacionar registros del cliente, la API y el motor. |
| Identidad de entrega de un webhook | Relaciona la notificación con sus intentos y los registros del receptor. |

Estos identificadores tienen funciones distintas. Conserva su relación cuando tu aplicación la conozca, en lugar de tratar el ID de sesión como identidad de todas sus peticiones. [Logs y registros de auditoría](https://docs.execkernel.org/es/production/logging-audit/) y [Trazas y telemetría de errores](https://docs.execkernel.org/es/production/tracing-error-telemetry/) explican los registros y la correlación disponibles.

Mantén las credenciales y los datos personales innecesarios fuera de los diagnósticos compartidos. Una copia privada del estado puede resultar útil en una investigación local, pero contener contexto de negocio que no debe llegar a un log general ni a un mensaje de soporte. Registra los campos necesarios para la pregunta y conserva el archivo completo sólo donde corresponda examinarlo.

## Una opción está bloqueada

Retomaremos el ejemplo de elección de aprendizaje de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). En el nodo `10`, la arista `101` selecciona una guía de lectura y llega al terminal `20`; la `102` selecciona la práctica y llega al terminal `30`. La práctica exige `practiceEnabled: true`.

Supongamos que la aplicación muestra la práctica como no disponible. Empieza por el estado que utiliza realmente: ¿el nodo actual es el `10` y el valor de contexto de confianza es falso? El comportamiento correcto para esa entrada es mantener bloqueada la práctica. Repetir la misma petición no cambiará la condición.

### Examina una copia del estado sin elegir una arista

El checkout del código fuente incluye `bin/ek-debug`, una herramienta local de diagnóstico. Lee un grafo y un `SessionState` serializado y obtiene la previsualización de una arista en un momento lógico elegido. No guarda una sesión ni envía la elección a tu API. A diferencia de `execkernel`, no figura como binario instalado por Composer; ejecútalo desde el checkout con sus dependencias disponibles.

Para este ejemplo, utiliza el [grafo de aprendizaje](https://docs.execkernel.org/examples/graphs/learning-path.json) y el [estado de demostración](https://docs.execkernel.org/examples/production/debug-learning-state.json). Ese estado se obtuvo al iniciar el grafo en el motor local con `practiceEnabled: false`. Está en el nodo `10`, con tiempo lógico `1700000000`.

Con ambos archivos en la raíz del checkout, ejecuta:

```bash
php bin/ek-debug condition \
  --graph=learning-path.json \
  --state=debug-learning-state.json \
  --edge=102 \
  --timestamp=1700000000
```

`--graph` aporta la definición exacta y `--state` el estado que vas a examinar. Para una incidencia propia, serializa con `toArray()` una copia del `SessionState` que conserva el almacén; la entrada es ese objeto de estado, no una respuesta HTTP completa ni un snapshot de presentación. Comprueba la identidad y revisión del grafo antes de interpretar el resultado.

`--edge` selecciona la elección que investigas. `--timestamp` fija el tiempo utilizado por la previsualización; si lo omites, la herramienta utiliza `updated_at` del estado. Esto importa cuando las reglas dependen del tiempo. Examinar un estado antiguo en otro momento puede responder a una pregunta distinta de la que planteó originalmente tu aplicación.

El comando devolvió estos campos:

```json
{
  "edge_id": 102,
  "allowed": false,
  "rule": "context_value",
  "reason": "context_value_failed",
  "ek_code": "EK-RULE-003",
  "availability": "blocked",
  "timestamp": 1700000000,
  "timestamp_source": "explicit",
  "scope": "isolated_read_only_preview",
  "effects_executed": false,
  "context_redacted": true
}
```

La previsualización identifica la condición de contexto que no se cumple. Conserva intactos los archivos de grafo y estado y no realiza ninguna transición. El código de salida `0` significa que se ha obtenido correctamente la observación de diagnóstico; no significa que la arista estuviera permitida.

La respuesta completa también contiene `navigation`. Léelo junto al resultado de condiciones del nivel superior. Las condiciones pueden cumplirse mientras la navegación rechaza la arista porque pertenece a otro nodo, el nodo actual es terminal o se aplica otra comprobación de navegación. La elección debe satisfacer ambas partes para aparecer disponible en la previsualización.

### Corrige la causa y comprueba la aplicación

Si `practiceEnabled: false` es correcto, conserva la opción no disponible y explica el requisito en la interfaz. Si la aplicación debería haber habilitado la práctica, investiga cómo obtuvo ese valor de confianza y corrige su origen. Aporta después el contexto adecuado mediante la operación normal de la aplicación y lee el estado resultante.

Editar un archivo de diagnóstico no repara el backend. La herramienta local examina una copia; cambiarla no actualiza la sesión guardada ni debe saltarse la decisión de tu aplicación sobre quién puede utilizar la práctica.

El debugger construye un evaluador aislado. No reproduce tu registro de reglas personalizadas, plugins, bridges de eventos, almacén ni configuración del sandbox. Que falte un handler personalizado en ese entorno no demuestra que falle el configurado en producción. Para esos casos, reproduce la operación en una instancia controlada de la integración real de tu aplicación y utiliza sus diagnósticos acotados.

Por defecto, la herramienta elimina de la salida los detalles del contexto. `--include-context` solicita información local más completa; úsalo sólo donde esos valores puedan examinarse con seguridad. Ese tratamiento de la salida no convierte el archivo de estado original en un recurso saneado.

Para el comportamiento de recuperación de tu aplicación tras una elección rechazada, continúa con [Transiciones rechazadas y recuperación de errores](https://docs.execkernel.org/es/execution/rejections-recovery/).

## Una sesión no se puede recuperar

En una integración mediante API, comprueba primero el ID de sesión guardado y el despliegue al que está llamando tu aplicación. Un snapshot en el cliente puede seguir existiendo después de que la sesión del servidor haya caducado o se haya eliminado. Reconstruir ese snapshot no comprueba el registro actual del backend.

Con la conexión existente descrita en [Integración con la API HTTP](https://docs.execkernel.org/es/integration/http-api/), consulta la sesión mediante `resume`. Aquí `EXECKERNEL_BASE_URL` y `EXECKERNEL_API_TOKEN` son tu conexión configurada, y `SESSION_ID` es el identificador que conservó tu aplicación:

```bash
curl --request POST \
  "$EXECKERNEL_BASE_URL/execkernel/session/resume" \
  --header "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  --header 'Content-Type: application/json' \
  --data "{\"session_id\":\"$SESSION_ID\"}"
```

Una respuesta correcta contiene el estado conservado por el backend y un payload reconstruido. Si la respuesta indica que falta la sesión, registra ese resultado antes de decidir qué hacer. En la API independiente, intentar recuperar una sesión eliminada produjo HTTP `400` con estos campos de error:

```json
{
  "error": {
    "code": "EK-INPUT-400",
    "message": "Session not found."
  }
}
```

Esa respuesta por sí sola no distingue un ID mal copiado, otro despliegue, la caducidad o una eliminación deliberada. Comprueba la evidencia que la rodea:

| Comprobación | Qué cambia según la respuesta |
| --- | --- |
| ¿Coincide el ID con el que devolvió el inicio? | Corrige una confusión de identidad de la aplicación antes de crear otra sesión. |
| ¿Es el mismo despliegue y ubicación de almacenamiento? | Corrige el enrutado o la configuración si la aplicación consulta otro backend. |
| ¿El registro caducó o se eliminó? | Aplica el comportamiento de retención y ausencia de sesión de la aplicación. |
| ¿El almacenamiento sobrevivió al reinicio del servicio? | Comprueba el almacén elegido y el volumen persistente. |
| ¿Existe una copia verificada con los datos necesarios? | Sigue el procedimiento de recuperación aislada antes de decidir si corresponde restaurarla. |

[Almacenes de sesión](https://docs.execkernel.org/es/state/session-stores/) explica la duración de cada almacén, y [Caducidad, historial y retención](https://docs.execkernel.org/es/state/expiration-history-retention/) desarrolla las decisiones del ciclo de vida. Para la API con Docker, utiliza [SQLite: copias de seguridad, recuperación y comprobaciones de estado](https://docs.execkernel.org/es/production/sqlite-backup-recovery-health/) y prueba la recuperación en otra instancia.

Un servicio operativo puede carecer de esa sesión concreta. Comprueba tanto su disponibilidad como la sesión que necesita tu aplicación. Si el estado existe pero se rechaza frente a otra revisión del grafo, investiga [Identidad y versionado del grafo](https://docs.execkernel.org/es/state/graph-identity-versioning/) antes de modificar datos guardados.

Si se perdió la respuesta original de `start` y tu aplicación nunca recibió un ID, esta API no ofrece una clave de idempotencia elegida por el cliente ni una ruta de búsqueda que reconstruya aquella respuesta. [Errores del cliente, transporte y diagnóstico](https://docs.execkernel.org/es/integration/client-errors-transport-diagnostics/) explica la diferencia entre recuperar una sesión conocida y gestionar un inicio de resultado incierto.

## Un webhook no llega

Retomaremos la notificación de revisión de [Configurar webhooks](https://docs.execkernel.org/es/extending/configure-webhooks/): el grafo `review-notice` alcanza el terminal `20` mediante la arista `101` y notifica a otro servicio la referencia `REQ-42`. El resultado del grafo y la entrega de esa notificación son observaciones distintas.

Sigue la notificación por la integración en este orden:

1. **Comprueba el resultado del grafo y la publicación del evento.** Confirma qué transición terminó y si tu integración de persistencia publicó sus eventos diferidos después del guardado. Un estado aceptado cuyos eventos todavía no se han publicado no permite afirmar que el listener haya realizado la entrega.
2. **Comprueba la suscripción y el listener.** Verifica que la aplicación adjuntó el listener de webhooks y que evento, grafo y configuración del destinatario seleccionan el destino previsto.
3. **Comprueba el dispatcher elegido.** Un dispatcher directo intenta la entrega HTTP antes de volver. `AsyncWebhookDispatcher` llama a `enqueue()` de la cola configurada; otra parte de tu aplicación debe procesar ese trabajo.
4. **Comprueba la observación final de entrega.** El `failureObserver` opcional del listener informa de un envío fallido con `delivery_id`, `event` y `exception`. Utiliza esa identidad para examinar los registros pertinentes del receptor o procesador.
5. **Comprueba la aceptación del receptor y el trabajo de negocio.** Un HTTP `2xx` acredita la aceptación HTTP según el contrato del dispatcher. La aplicación receptora sigue determinando cuándo ha terminado su operación de negocio.

El [receptor controlado de la guía de entrega](https://docs.execkernel.org/es/extending/webhook-delivery/) demuestra un primer `503` seguido de `200`. Ambas peticiones llevan la misma identidad de entrega. Con un único intento permitido, ese receptor deja el grafo en el terminal `20` mientras el listener informa del fallo de entrega. Tu aplicación puede así distinguir «revisión completada» de «notificación aceptada».

El observador de fallos se llama cuando termina el envío con error, no en cada reintento intermedio. Su ausencia no constituye un historial completo de intentos. Con un dispatcher de cola, aceptar la inserción tampoco confirma que se haya enviado la petición HTTP. Comprueba el procesador y el comportamiento real de persistencia y confirmación de la cola.

Si la petición agotó el tiempo de espera, el servicio receptor puede haberla procesado ya. Antes de reenviar, consulta su evidencia o reintenta la misma entrega guardada mediante un receptor que gestione identidades duplicadas. Construir otra notificación puede crear una identidad de entrega nueva. La guía de [entrega, reintentos y colas](https://docs.execkernel.org/es/extending/webhook-delivery/) desarrolla esa decisión de recuperación.

## Verifica la corrección con el mismo alcance que el síntoma

Después de corregir la configuración o el origen de datos pertinente, repite la operación que permite demostrarlo y examina el resultado. Para una elección bloqueada, comprueba la transición aceptada o el rechazo deliberado y la vista resultante. Para un servicio recuperado, consulta una sesión conocida. Para una notificación, verifica el nivel de confirmación que necesita tu aplicación.

Conserva juntos el síntoma inicial, la evidencia utilizada, el cambio y el resultado observado. Si el síntoma permanece, continúa por la siguiente capa sin resolver en lugar de ampliar el cambio sin una razón nueva. Utiliza [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/) como referencia cuando hayas identificado la interfaz que está fallando.
