---
title: "Proteger tu integración"
description: "Restringe lo que entra en una sesión, mantén los secretos fuera de los grafos y elige cómo ejecutar código personalizado."
---

Utilizando el [grafo de entrega](../getting-started/first-graph.md), restringiremos las elecciones y el contexto que acepta una integración y después veremos las credenciales y los límites de ejecución.

Empieza por la frontera más importante: **el motor no sabe quién es tu usuario.** Evalúa un grafo frente al estado que le proporcionas. Tu aplicación decide quién puede abrir una sesión, qué grafo recibe y qué datos sobre esa persona son ciertos. Permitir una clave de contexto llamada `delivery_available` no indica si quien llama tiene derecho a establecerla.

## Restringir la sesión

Una `FlowSecurityPolicy` añade restricciones que el motor hace cumplir en cada operación. Aquí solo se admite una clave de contexto y la entrega a domicilio (arista `20`) se deshabilita para esta integración. Guarda [delivery-security.php](https://docs.execkernel.org/examples/production/delivery-security.php) junto a `vendor/` y conserva `graphs/delivery-options.json`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Security\FlowSecurityPolicy;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\ContextValidationPolicy;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$engine = (new ExecKernelFactory())->build(
    securityPolicy: new FlowSecurityPolicy(
        forbiddenEdges: [20],
        maxDepth: 20,
        maxSessionStateSize: 8192,
        contextPolicy: new ContextValidationPolicy(keyWhitelist: ['delivery_available']),
    ),
);
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');

$start = $engine->start($graph, 'en', new Context(['delivery_available' => true]));
foreach ($start->payload['edges'] as $edge) {
    echo $edge['id'], ' ', $edge['availability'], PHP_EOL;
}

try {
    $engine->start($graph, 'en', new Context(['unexpected_key' => 'example']));
} catch (ExecKernelException $e) {
    echo $e->ekCode, PHP_EOL;
}
```

Ejecuta `php delivery-security.php`. La salida es:

```text
10 available
20 blocked
EK-SEC-CTX-001
```

Sin una política no se aplica ninguna de estas restricciones adicionales; la validación normal del grafo y del contexto sigue aplicándose.

| Parámetro | Qué restringe |
| --- | --- |
| `allowedLangs` | Idiomas solicitados, además de la lista del propio grafo |
| `forbiddenEdges` | Una lista fija de aristas. No es una consulta por usuario |
| `maxDepth` | Máximo de transiciones aceptadas en una sesión; no recorta el historial |
| `maxSessionStateSize` | Tamaño en bytes del estado serializado |
| `transitionRateLimit` | Separación mínima entre transiciones: `TransitionRateLimit(5, 60)` significa al menos 12 segundos entre ellas |
| `contextPolicy` | Claves permitidas, patrón de claves, arrays y profundidad |

Si alguien pudiera modificar las sesiones almacenadas, firma su estado como se describe en [Almacenar sesiones](../guides/session-storage.md).

## Mantener los secretos fuera de los grafos y del contexto

Los grafos se exportan y el contexto se registra, se pone en colas y se envía a webhooks, así que ninguno de los dos es un lugar para credenciales. Resuélvelas en tu aplicación con un proveedor de credenciales. Guarda [resolve-signing-key.php](https://docs.execkernel.org/examples/production/resolve-signing-key.php) junto a `vendor/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Infrastructure\Security\EnvCredentialProvider;
use ExecKernel\Infrastructure\Security\HmacSessionIntegrity;

$credentials = new EnvCredentialProvider();
$integrity = new HmacSessionIntegrity($credentials->get('APP_SESSION_SIGNING_KEY'));

echo get_class($integrity), PHP_EOL;
```

Establece `APP_SESSION_SIGNING_KEY` en un secreto gestionado por tu aplicación antes de ejecutar `php resolve-signing-key.php`. Por ejemplo, utiliza una clave de firma aleatoria generada de forma segura por tu gestor de secretos. `APP_SESSION_SIGNING_KEY` es un nombre elegido por la aplicación. Si falta o está vacío, `get()` lanza `CredentialNotFoundException`. El proveedor solo devuelve la cadena: pasarla al componente correcto y no registrarla es responsabilidad tuya. Hay una única clave de firma, sin recurrir automáticamente a una anterior después de la rotación.

Hay algo fácil de pasar por alto: el `secret` de una suscripción a un webhook es un **valor literal**. ExecKernel no expande referencias a variables de entorno, así que un grafo que lo contiene es en sí mismo secreto. Para evitarlo, envuelve tu dispatcher y añade el secreto justo antes de enviar, seleccionándolo a partir de una lista de URL de destino aprobadas. El [adaptador completo](https://docs.execkernel.org/examples/production/security-webhook-signing.php) proporciona una correspondencia entre destinos aprobados y credenciales. Establece `APP_WEBHOOK_SECRET` a partir de la configuración de tu aplicación y ejecuta el ejemplo; su transporte de inspección local comprueba la firma sin enviar una petición HTTP. Es código de aplicación, no un mecanismo integrado de resolución de referencias a secretos.

## Escapar lo que muestras

Una implementación de `PayloadSanitizerInterface`, pasada como `payloadSanitizer`, puede transformar títulos, subtítulos, descripciones y etiquetas de aristas. La predeterminada no cambia nada. **No** recibe salidas terminales, extras de nodos, contexto, registros ni exportaciones, así que trátala como un hook de presentación y no como una política de ocultación de datos.

Escapa o valida la salida real para su destino. Para un ejemplo concreto de sanitización y política de seguridad con un grafo independiente de revisión de documentos, consulta [security-policy.php](https://docs.execkernel.org/examples/production/security-policy.php) (requiere la misma variable de entorno de clave de firma). La firma no cifra los datos ni garantiza la persistencia atómica del estado y su firma.

## Elegir cómo ejecutar código personalizado

Solo es relevante si utilizas [reglas personalizadas](../guides/custom-rules.md). El controlador decide dónde se ejecuta el PHP del handler:

| Controlador | Se ejecuta en | Cuando se supera el tiempo límite |
| --- | --- | --- |
| `FiberTimeoutDriver` | Tu proceso PHP | Se detecta después de que el código termina; no puede interrumpirlo |
| `PHPDisabledFunctionsDriver` | Un subproceso PHP supervisado con restricciones de funciones, memoria y sistema de archivos | El proceso padre puede terminar al hijo |
| `DockerIsolatedDriver` | El comando o callable proporcionado por tu aplicación | Un comando supervisado o una comprobación después de retornar el callable; la clase por sí sola no proporciona aislamiento |

Las comprobaciones de tokens de los controladores incluidos limitan lo que puede contener un handler, pero no garantizan la protección frente a código hostil. Registra únicamente código de confianza.

El motor tiene límites opcionales de tiempo transcurrido independientes, deshabilitados por defecto. Un timeout del controlador no es lo mismo que un límite del motor; el arranque del proceso se incluye en la duración medida de la regla. Configura los límites adecuados para tu entorno como se explica en [Límites y circuit breakers](../guides/limits.md). Para comparar realmente un handler de confianza bajo Fiber y el controlador de subprocesos PHP, descarga [sandbox-engine.php](https://docs.execkernel.org/examples/production/sandbox-engine.php) y ejecútalo con `fiber` o `php` como argumento.

Para conocer las opciones exactas, consulta [Configuración, valores predeterminados y límites](https://docs.execkernel.org/es/reference/configuration-defaults-limits/).
