---
title: "Políticas de seguridad y gestión de credenciales"
description: "Configura las políticas reales de entrada y navegación del motor, resuelve los secretos en tu aplicación y controla los datos que salen de la integración."
---

ExecKernel permite a tu aplicación restringir las entradas y la navegación de una sesión, firmar su estado y elegir cómo se preparan los datos de presentación. Cada control actúa en un punto distinto. Una política de contexto puede rechazar un campo inesperado antes de que lo vea una regla; un proveedor de credenciales entrega un secreto a un componente del servidor; un sanitizador de presentación transforma determinados campos del payload antes de que tu aplicación los muestre.

Para configurar estos controles, primero hay que decidir qué componente se encarga de cada decisión. Tu aplicación sigue identificando a la persona que hace una petición y decidiendo a qué sesiones, grafos y acciones puede acceder. Retomamos aquí la frontera explicada en [Responsabilidades de tu aplicación](https://docs.execkernel.org/es/concepts/application-responsibilities/): el motor evalúa un grafo con el estado recibido; tu aplicación aporta entradas fiables y controla el acceso a la operación resultante.

## Sitúa cada control en la frontera que protege

| Frontera | Qué aporta ExecKernel | Qué debe decidir tu aplicación |
| --- | --- | --- |
| Petición → operación de sesión | Validación del grafo y del contexto, y políticas de ejecución para idiomas, aristas, profundidad del historial, tamaño del estado y separación entre transiciones. | Qué grafo y sesión puede utilizar quien hace la petición, y qué valores de contexto puede aportar. |
| Motor → código personalizado | Un handler registrado de `custom_rule` puede ejecutarse mediante un driver de sandbox. El loader puede restringir los nombres de handler admitidos. | Qué código y plugins son de confianza, y qué driver corresponde utilizar. La implementación de una regla propia de un plugin no queda envuelta automáticamente por ese driver. |
| Motor → respuesta o exportación | Un punto de extensión para sanear la presentación y contratos separados de serialización. | Qué campos deben aparecer en una respuesta pública, un registro guardado, una definición exportada o una entrada de diagnóstico. |
| Aplicación → servicio externo | Contratos de envío y firma de webhooks e interfaces de proveedores de credenciales. | Los destinos permitidos, la credencial de cada componente y cómo llegan los secretos al proceso que los utiliza. |

Son controles separados. Por ejemplo, admitir una clave de contexto llamada `approved` no demuestra que quien hace la petición tenga permiso para aprobar algo. Tu aplicación debe obtener ese valor de una fuente fiable o autorizarlo antes de entregarlo al motor.

## Configura la política de ejecución

`FlowSecurityPolicy` reúne restricciones opcionales que aplica el motor. Si no aportas una política, su configuración abierta no añade ninguna de estas restricciones; siguen aplicándose las validaciones normales del grafo, del contexto y de la ejecución.

| Ajuste | Efecto y consecuencia práctica |
| --- | --- |
| `allowedLangs` | Restringe los idiomas solicitados junto con la lista del propio grafo. Ambas listas deben permitir la petición. Una lista vacía en la política no añade restricciones de idioma. |
| `forbiddenEdges` | Rechaza los identificadores de arista indicados y los presenta como bloqueados en la vista. Es una lista fija en esa configuración del motor, no una consulta de roles de usuario. |
| `maxDepth` | Detiene la navegación cuando el número de aristas conservadas en el historial alcanza el límite. No limita el tamaño de una petición ni cuenta todas las transiciones realizadas desde el inicio si el historial se ha compactado. |
| `maxSessionStateSize` | Limita los bytes del estado de sesión serializado, incluidos contexto e historial. Es independiente del presupuesto de tamaño del payload de presentación. |
| `transitionRateLimit` | Exige separación respecto a `lastTransitionAt`. `TransitionRateLimit(5, 60)` exige al menos 12 segundos entre transiciones; no cuenta cinco peticiones en una ventana deslizante compartida. |
| `contextPolicy` | Aplica una `ContextValidationPolicy` al contexto de sesión y a las actualizaciones candidatas: claves admitidas, patrón opcional para las claves, aceptación de arrays y profundidad. No define la validación de negocio de cada valor. |

Como ejemplo, una aplicación de revisión de documentos acepta una referencia de documento y ofrece dos rutas. La arista `101` abre una vista previa en el terminal `20`; la `102` publica directamente en el terminal `30`. La aplicación desactiva la publicación directa en esta integración.

La siguiente política solo admite `documentRef` en el contexto, mantiene la presentación en inglés y español y limita el historial conservado y el estado serializado. `ContextValidationPolicy` rechaza arrays de forma predeterminada; la referencia es una cadena.

```php
use ExecKernel\Domain\Security\FlowSecurityPolicy;
use ExecKernel\Domain\Session\ContextValidationPolicy;

$policy = new FlowSecurityPolicy(
    allowedLangs: ['en', 'es'],
    forbiddenEdges: [102],
    maxDepth: 20,
    maxSessionStateSize: 8192,
    contextPolicy: new ContextValidationPolicy(
        keyWhitelist: ['documentRef'],
    ),
);
```

Pasa este objeto como `securityPolicy` al componer el motor con `ExecKernelFactory`. El motor vuelve a validar el estado y los valores candidatos pertinentes en los puntos de entrada de sus operaciones; haber creado antes un `Context` sin esta política no permite eludir las restricciones configuradas en el motor.

En el ejemplo completo que encontrarás más abajo, una actualización que contiene `accessToken` se rechaza con `EK-SEC-CTX-001`. La sesión conserva su contexto anterior. El motor también marca la arista `102` como `blocked`, de modo que tu aplicación puede explicar que esa ruta no está disponible antes de que la persona intente utilizarla.

## Resuelve las credenciales en la configuración de tu aplicación

Un proveedor de credenciales recupera una cadena mediante una clave lógica. `EnvCredentialProvider` utiliza esa clave como nombre de una variable de entorno. `InMemoryCredentialProvider` conserva una copia de los pares nombre/valor configurados; resulta útil cuando la configuración o el servicio de secretos que ya utiliza tu aplicación ha obtenido esos valores.

Ninguno de los dos proveedores configura automáticamente clientes HTTP, webhooks ni el despliegue de la API. Tu aplicación llama a `get()` y entrega el resultado al componente que lo necesita.

| Credencial | Componente que la utiliza | Ubicación y conexión adecuadas |
| --- | --- | --- |
| Token de acceso al despliegue de la API | `DeploymentAccessMiddleware` comprueba el token Bearer entrante; el cliente de API de tu backend lo envía. | El despliegue lee el archivo indicado por `EXECKERNEL_API_TOKEN_FILE`, que por defecto es `/run/secrets/api_token`. Guarda la credencial correspondiente del cliente en la configuración del backend. |
| Secreto de firma del webhook | El dispatcher HTTP firma el cuerpo exacto; la aplicación receptora lo verifica. | Resuélvelo en el servidor para un destino permitido. Mantenlo separado del cuerpo de la notificación y de las definiciones públicas del grafo. |
| Credencial de un servicio externo | El cliente de ese servicio o un adaptador de confianza de tu aplicación. | Inyéctala en ese cliente desde la configuración de tu aplicación. No la copies al contexto de sesión para que una regla haga una petición remota. |
| Clave de integridad de sesión | `HmacSessionIntegrity` o el firmante del almacén de sesiones. | Entrégala a los componentes que firman y verifican. Mantén la clave fuera de los datos de sesión, los snapshots exportados y las respuestas públicas. |

El token del despliegue permite acceder al servicio de API; no identifica a una persona ni comprueba a quién pertenece una sesión. [Configuración, acceso y límites de peticiones de la API](https://docs.execkernel.org/es/production/api-config-access-rate-limits/) desarrolla esa frontera del servicio.

Esta es la parte de credenciales de la integración de revisión de documentos:

```php
use ExecKernel\Infrastructure\Security\EnvCredentialProvider;
use ExecKernel\Infrastructure\Security\HmacSessionIntegrity;

$credentials = new EnvCredentialProvider();
$integrity = new HmacSessionIntegrity(
    $credentials->get('APP_SESSION_SIGNING_KEY'),
);
```

`APP_SESSION_SIGNING_KEY` es un nombre de variable de entorno elegido por esta aplicación. No es un nuevo ajuste incorporado en ExecKernel. Su valor procede del entorno del proceso y nunca se coloca en el grafo ni en el contexto.

Si el valor no existe o está vacío, el proveedor lanza `CredentialNotFoundException` con el mensaje genérico `Credential unavailable.`. Trátalo como un fallo de configuración, en lugar de continuar con una credencial vacía. El proveedor en memoria oculta sus valores en la representación habitual de depuración y rechaza la serialización, pero `get()` devuelve el secreto deliberadamente: el código que lo recibe todavía puede registrarlo o exponerlo.

El mecanismo de firma es el presentado en [Serialización e integridad de sesiones](https://docs.execkernel.org/es/state/serialization-integrity/): un verificador comprueba que el estado firmado no haya cambiado. La firma no cifra ese estado. Los procesos que verifican los mismos registros necesitan la clave adecuada; sustituir la única clave configurada no aporta verificación automática con una clave anterior.

## Mantén los secretos de webhook fuera de las definiciones públicas

Retomamos el papel del dispatcher de [Configurar webhooks](https://docs.execkernel.org/es/extending/configure-webhooks/): el listener de ejecución prepara un evento y entrega una suscripción junto con su payload a un `WebhookDispatcherInterface`. La suscripción identifica la configuración de entrega; el payload contiene los datos del evento.

El campo opcional `secret` de la suscripción contiene un **valor de secreto literal**. ExecKernel no expande referencias al entorno ni resuelve un campo `secret_ref` en ese punto. Si tu aplicación inyecta un valor antes de cargar el grafo, el grafo cargado contiene el secreto. Esa configuración debe seguir siendo privada, incluidas las exportaciones o los registros de cola que la conserven.

Otra opción es añadir el valor en el momento de la entrega. El siguiente método `dispatch()` pertenece al adaptador de aplicación `SigningWebhookDispatcher` del ejemplo descargable. Su constructor recibe un dispatcher real al que delegar, un `CredentialProviderInterface` y un mapa de confianza que asocia las URL exactas de destino con nombres de credencial.

```php
public function dispatch(array $webhookConfig, array $payload): void
{
    $url = $webhookConfig['url'] ?? null;
    $key = is_string($url) ? ($this->credentialKeysByUrl[$url] ?? null) : null;
    if ($key === null) {
        throw new WebhookDispatchException('Webhook destination is not configured.');
    }

    $webhookConfig['secret'] = $this->credentials->get($key);
    $this->next->dispatch($webhookConfig, $payload);
}
```

El adaptador comprueba primero el destino, después resuelve la credencial y delega con una copia privada de la configuración. El payload no cambia. El grafo no aporta un valor secreto ni el nombre de una variable de entorno arbitraria que se deba leer.

Para un receptor permitido, tu aplicación compone el adaptador así. `$httpDispatcher` es el `ResilientWebhookDispatcher` configurado en [Entrega de webhooks, reintentos y colas](https://docs.execkernel.org/es/extending/webhook-delivery/), que se encarga de la petición HTTP.

```php
$dispatcher = new SigningWebhookDispatcher(
    $httpDispatcher,
    $credentials,
    ['https://receiver.example.test/events' => 'APP_WEBHOOK_SECRET'],
);
```

Este mapa de URL exactas es código de tu aplicación, no una política de red incorporada. ExecKernel valida la estructura de la URL del webhook, incluido el esquema HTTP/HTTPS y la ausencia de información de usuario y de fragmentos; esa validación no es una lista de destinos permitidos. Tu aplicación controla el mapa y la política de red del proceso que realiza la entrega.

[security-webhook-signing.php](https://docs.execkernel.org/examples/production/security-webhook-signing.php) contiene el adaptador y la composición completa del dispatcher. Su transporte de inspección no hace ninguna petición HTTP: verifica localmente la firma generada y muestra este resumen para un evento sintético. El segundo envío utiliza una URL que no está configurada.

```text
{
    "destination": "https://receiver.example.test/events",
    "signature_valid": true,
    "body_fields": [
        "event",
        "context",
        "event_id",
        "delivery_id"
    ],
    "credential_in_body": false
}
{"destination_rejected":true}
```

El resultado muestra que este envío ha firmado el cuerpo sin incluir en él la clave de firma. No convierte en privados los datos arbitrarios de un evento. En concreto, los payloads de webhook del runtime incluyen contexto de sesión o candidato: mantén las credenciales fuera de ese contexto desde el principio. Si colocas este adaptador de credenciales antes de un adaptador de cola, la configuración encolada también contendrá secretos; resuelve las credenciales en el emisor final cuando necesites que el registro de la cola no contenga valores secretos.

## Prepara la presentación para su destino real

`PayloadSanitizerInterface` permite a tu aplicación transformar títulos, subtítulos, descripciones y arrays de etiquetas de aristas mientras `PayloadBuilder` construye el payload de presentación. El `NoopPayloadSanitizer` predeterminado los devuelve sin cambios.

El ejemplo de revisión de documentos aporta una clase de aplicación llamada `HtmlTextSanitizer`. Codifica las cadenas de presentación para utilizarlas como texto HTML. Su método para el título es:

```php
public function title(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
```

Los métodos de subtítulo y descripción, que admiten `null`, aplican la misma transformación; `labels()` la aplica al texto y a la descripción de cada etiqueta. La implementación completa está en la descarga que aparece más abajo. Esta elección corresponde al destino de texto HTML indicado; si tu vista ya utiliza una plantilla con escape automático o `textContent`, sitúa la responsabilidad de codificar en un solo punto para evitar que las entidades escapadas se muestren literalmente.

La factory conecta la política, el firmante de integridad y el adaptador de presentación:

```php
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;

$engine = (new ExecKernelFactory())->build(
    securityPolicy: $policy,
    sessionIntegrity: $integrity,
    payloadSanitizer: new HtmlTextSanitizer(),
);
```

Este punto de extensión no recibe los `extras` del nodo, las URL ni el contenido de las salidas terminales, el contexto de sesión, los logs ni las exportaciones del grafo. El array de etiquetas sí incluye los extras de cada etiqueta, por lo que una implementación propia de `labels()` puede examinarlos; el ejemplo los conserva. Ni este punto de extensión ni la codificación HTML constituyen una política general para eliminar secretos. Tu aplicación debe seleccionar por separado los campos públicos y validar los destinos de las salidas.

## Comprueba el comportamiento configurado

[security-policy.php](https://docs.execkernel.org/examples/production/security-policy.php) contiene el grafo de revisión completo, el proveedor, la política, el firmante, el adaptador de presentación y el ejemplo de actualización rechazada. Ambas descargas suponen que el `vendor/autoload.php` de tu aplicación existente está junto al archivo PHP. Proporciona `APP_SESSION_SIGNING_KEY` o `APP_WEBHOOK_SECRET` mediante tu configuración local, según el ejemplo que ejecutes.

```sh
php security-policy.php es
php security-webhook-signing.php
```

El ejemplo de política produce:

```json
{
    "title": "Revisar &lt;borrador&gt; y aprobar",
    "label": "Abrir &lt;vista previa&gt;",
    "extras": {
        "category": "report"
    },
    "blocked_edge": {
        "id": 102,
        "availability": "blocked"
    },
    "rejected_input": "EK-SEC-CTX-001",
    "state_changed": false
}
```

Tu aplicación puede mostrar el título y la etiqueta preparados, explicar por qué no está disponible la publicación directa y conservar el estado anterior tras la actualización inválida. Los `extras` sin cambios también muestran el alcance del adaptador de presentación: los datos que quedan fuera de sus métodos necesitan una decisión explícita de tu aplicación antes de exponerlos.

Aplica esa misma decisión en los puntos de diagnóstico y exportación. Devuelve los campos necesarios para la pantalla, registra los identificadores necesarios para investigar una operación y mantén fuera de esos registros la configuración que contiene secretos. [Logs y registros de auditoría](https://docs.execkernel.org/es/production/logging-audit/) y [Trazas y telemetría de errores](https://docs.execkernel.org/es/production/tracing-error-telemetry/) describen sus propios mecanismos de selección y saneamiento de datos. [Sandboxing de reglas y límites de aislamiento](https://docs.execkernel.org/es/production/rule-sandboxing/) explica qué controles de ejecución protegen a un handler personalizado.
