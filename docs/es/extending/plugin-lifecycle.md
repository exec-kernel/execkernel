---
title: "Arquitectura y ciclo de vida de los plugins"
description: "Empaqueta un listener como plugin y comprende el registro, el manifiesto, la inicialización, la compatibilidad y el sellado."
---

Un plugin agrupa extensiones que tu aplicación registra al preparar ExecKernel: reglas, listeners, validadores, loaders o cambios de presentación. Su código declara qué aporta y un manifiesto describe esas aportaciones y su compatibilidad con el motor. Así puedes reutilizar el mismo conjunto de extensiones en distintas configuraciones de tu aplicación.

La aplicación sigue siendo quien carga las clases, construye el plugin y decide qué registro entrega al motor. Un plugin se activa en las instancias que utilizan ese registro. Para ver el proceso completo, empaquetaremos una extensión pequeña y compararemos el resultado con y sin ella.

## Partir de una extensión que ya funciona

En [Eventos y listeners de runtime](https://docs.execkernel.org/es/extending/events-listeners/) construimos `ActivitySummaryListener`. Escucha el inicio y las elecciones del grafo `learning-path`, y conserva por sesión el nodo actual, el tipo de payload y la última operación observada. En ese grafo, elegir la guía mediante la arista `101` lleva del nodo `10` al terminal `20`.

Retomaremos la misma clase. El plugin se encargará de registrarla al construir el motor, de modo que la aplicación pueda activar esta función mediante una sola configuración.

Los archivos del ejemplo se organizan así. `vendor/autoload.php` pertenece a tu instalación existente de ExecKernel; las demás piezas se pueden descargar desde esta página y la anterior.

```text
activity-demo/
  vendor/autoload.php
  learning-path.json
  ActivitySummaryListener.php
  ActivitySummaryPlugin.php
  activity-plugin.json
  plugin-lifecycle.php
```

## Declarar el código del plugin

`PluginInterface` tiene dos métodos. En `register()` añades las extensiones al registro. En `boot()` completas la inicialización del propio plugin después de validar lo registrado. Este listener no necesita inicialización adicional, por lo que su `boot()` queda vacío.

```php
<?php
declare(strict_types=1);

namespace App\Extensions;

use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;

final class ActivitySummaryPlugin implements PluginInterface
{
    public function __construct(
        private readonly ActivitySummaryListener $activity,
    ) {}

    public function register(PluginRegistry $registry): void
    {
        $registry->addListener(
            ActivitySummaryListener::class,
            fn (): ActivitySummaryListener => $this->activity,
        );
    }

    public function boot(): void
    {
        // This plugin needs no additional initialization.
    }
}
```

`addListener()` recibe la clase y una factoría que construye o proporciona su instancia. Aquí la factoría devuelve el objeto que ya posee la aplicación. Esto permite leer el resumen desde el mismo objeto cuando termine una operación.

El registro no resuelve automáticamente las dependencias del constructor. Si una extensión necesita un repositorio o un servicio de tu aplicación, pásalo al construirla y entrega una factoría como esta. Si no proporcionas factoría, la clase debe poder instanciarse sin argumentos.

## Describir lo que aporta el plugin

El archivo `activity-plugin.json` contiene este manifiesto:

```json
{
  "name": "application-activity",
  "version": "1.0.0",
  "requires": {
    "execkernel": "0.2.0"
  },
  "provides": {
    "listeners": [
      "App\\Extensions\\ActivitySummaryListener"
    ]
  }
}
```

`name` identifica el plugin dentro del registro y `version` identifica la versión del propio plugin. `requires.execkernel` expresa la compatibilidad con la versión del motor configurada en el registro. En este ejemplo exigimos exactamente `0.2.0`.

`provides.listeners` enumera las clases que `register()` añadirá. El registro compara lo declarado con lo añadido: declarar una clase y no registrarla, o registrar una capacidad que no figura en el manifiesto, hace fallar el registro. No basta con escribir el nombre en el JSON para cargar o ejecutar una clase.

## Registrar antes de construir el motor

Una vez disponibles las clases, la aplicación crea el listener, el registro y la instancia del plugin:

```php
use App\Extensions\ActivitySummaryListener;
use App\Extensions\ActivitySummaryPlugin;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;

$activity = new ActivitySummaryListener('learning-path');
$registry = new PluginRegistry(
    engineVersion: '0.2.0',
    compatibilityMode: CompatibilityMode::STRICT,
);

$registry->registerPluginFromManifest(
    __DIR__ . '/activity-plugin.json',
    new ActivitySummaryPlugin($activity),
);

$engine = (new ExecKernelFactory())->build(pluginRegistry: $registry);
```

`registerPluginFromManifest()` lee el archivo, valida su estructura y compatibilidad, llama a `register()`, comprueba las capacidades y llama a `boot()`. El plugin queda registrado si todo termina correctamente.

El ejemplo configura explícitamente `engineVersion: '0.2.0'` y `CompatibilityMode::STRICT` en **PluginRegistry**. Esa versión la aporta la aplicación; el registro no la descubre desde Composer. En este modo, una incompatibilidad del manifiesto impide cargar el plugin. Es una comprobación de compatibilidad de plugins, independiente de la política con que cargues y versiones los grafos.

Cuando `ExecKernelFactory` recibe el registro, el motor obtiene las extensiones que necesita y conecta los listeners con su dispatcher. Consumir el registro lo **sella**: a partir de ahí, no se pueden añadir más extensiones. Por eso debes registrar todos los plugins antes de construir el motor o de usar un loader que consuma ese registro.

![Registro del plugin desde la instancia y el manifiesto hasta el motor; un fallo de registro impide instalarlo.](../../assets/extending/cards-05/plugin-lifecycle-es.svg)

`boot()` pertenece al registro del plugin, no al inicio de cada sesión. Tampoco es un segundo lugar para llamar a `addListener()`: el registro bloquea nuevas altas durante esa fase.

## Comparar el mismo recorrido

La [ejecución completa](../../examples/extending/plugin-lifecycle.php) construye dos motores con registros separados. En uno deja el registro vacío; en el otro registra `ActivitySummaryPlugin`. Ambos inician `learning-path` y eligen la arista `101`.

| Resultado después de elegir | Sin el plugin | Con el plugin |
| --- | --- | --- |
| Nodo actual | `20` | `20` |
| Tipo de payload | `terminal` | `terminal` |
| Resumen de actividad | `null` | Nodo `20`, tipo `terminal`, operación `choose`. |

El efecto añadido es el resumen. La navegación sigue utilizando el mismo grafo. En esta comparación el objeto del listener existe en ambos casos, pero solo el motor que utiliza el plugin le entrega eventos.

Puedes descargar [ActivitySummaryPlugin.php](../../examples/extending/ActivitySummaryPlugin.php), [activity-plugin.json](../../examples/extending/activity-plugin.json) y [plugin-lifecycle.php](../../examples/extending/plugin-lifecycle.php). Completa el directorio con [ActivitySummaryListener.php](../../examples/extending/ActivitySummaryListener.php) y [learning-path.json](../../examples/graphs/learning-path.json). El script carga las clases explícitamente; en tu aplicación puedes incorporarlas al autoload habitual.

## Resolver fallos antes de ejecutar sesiones

Los nombres de plugin y las capacidades registradas deben ser únicos dentro del registro. Un duplicado, una clase que no implementa el contrato esperado o una discrepancia con `provides` impide completar la carga. Si `register()` o `boot()` fallan, se restauran las capacidades, factorías y manifiestos que había antes de intentar registrar ese plugin.

Esa restauración afecta al registro. Si el código del plugin ya ha escrito en una base de datos o llamado a un servicio, esas acciones no se deshacen. Mantén la preparación de extensiones centrada en construir y conectar sus dependencias, y gestiona las operaciones externas desde el flujo apropiado de tu aplicación.

El manifiesto admite requisitos de versión del motor; no resuelve dependencias entre plugins ni instala paquetes PHP. Tu aplicación organiza la carga del código y el orden de registro. Cuando una configuración ya está sellada, prepara un registro nuevo para una configuración distinta.

## Elegir qué ampliar

El empaquetado es común, pero cada extensión tiene una responsabilidad diferente:

| Lo que necesita tu aplicación | Punto de extensión |
| --- | --- |
| Una decisión propia sobre una condición | [Regla](https://docs.execkernel.org/es/extending/custom-rules/). |
| Comprobar requisitos adicionales del grafo | [Validador](https://docs.execkernel.org/es/extending/custom-validators-loaders/). |
| Obtener grafos desde un origen propio | [Loader](https://docs.execkernel.org/es/extending/custom-validators-loaders/). |
| Reaccionar a eventos publicados | [Listener](https://docs.execkernel.org/es/extending/events-listeners/). |
| Añadir datos de presentación al payload | [Hook de salida](https://docs.execkernel.org/es/extending/payload-output-hooks/). |
| Entregar notificaciones HTTP con una implementación propia | [Dispatcher de webhooks](https://docs.execkernel.org/es/extending/configure-webhooks/). |
| Reconocer y validar otra clase de salida terminal | [Tipo de salida terminal](https://docs.execkernel.org/es/extending/custom-terminal-outputs/). |

[Chart Lab](https://showcase.execkernel.org/chart-lab/) muestra otra aplicación de este mecanismo: `ChartPlugin` registra `ChartPayloadHook`, que añade datos de gráficos al payload, y la interfaz de la demo los dibuja. Es un complemento para observar una extensión de presentación; el motor entrega sus datos y el frontend utiliza su propio renderizador.

La [referencia de manifiestos y contratos de extensión](https://docs.execkernel.org/es/reference/plugin-extension-contracts/) desarrolla los campos admitidos, las siete capacidades y sus firmas.
