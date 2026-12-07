---
title: "Manifiestos de plugins y contratos de extensión"
description: "Campos del manifiesto, límites de versión, reglas de registro y los siete contratos de extensión mediante plugins."
---

Un plugin proporciona un objeto `PluginInterface` y un manifiesto a `PluginRegistry`. El registro valida las capacidades declaradas frente al registro efectivo. La carga del manifiesto no descubre ni instancia código de plugins. Consulta [Crear paquetes de plugins](https://docs.execkernel.org/es/extending/plugins/).

## Campos del manifiesto

`registerPlugin(PluginInterface $plugin, array $manifest): void` admite un manifiesto decodificado. `registerPluginFromManifest(string $manifestPath, PluginInterface $plugin): void` lee un objeto JSON de un archivo y rechaza JSON mal formado, una raíz que no sea un objeto y claves de objeto duplicadas.

| Campo | Tipo y obligatoriedad | Contrato |
|---|---|---|
| `name` | Cadena obligatoria | No vacía, sin espacios en los extremos. Única dentro del registro. También se rechaza registrar de nuevo el mismo objeto plugin. |
| `version` | Cadena obligatoria | Tres componentes numéricos, `X.Y.Z`, aceptados por `VersionNumber::semver()`. Es la versión del plugin. |
| `requires` | Objeto opcional o `null` | Solo se admite la clave `execkernel`. Declara un rango de motor, no dependencias de otros plugins o paquetes Composer. |
| `requires.execkernel` | Cadena cuando `requires` no es null | Tokens de versión exacta, `>=X.Y.Z` o `<=X.Y.Z` separados por espacios. Como máximo un límite inferior y uno superior. Una versión exacta establece ambos. |
| `engine_min_version` | Cadena opcional o `null` | Límite inferior inclusivo, con tres componentes numéricos. |
| `engine_max_version` | Cadena opcional o `null` | Límite superior inclusivo. No debe ser inferior al mínimo. |
| `provides` | Objeto obligatorio | Contiene únicamente las siete secciones enumeradas más abajo. Cada sección proporcionada es una lista de cadenas no vacías, distintas y sin espacios en los extremos. Las secciones omitidas se convierten en listas vacías. |

Debe resultar al menos un límite de motor de `requires` o de los campos explícitos. Cuando ambas formas especifican el mismo límite, sus cadenas deben coincidir. Los operadores como `^`, `~`, `>`, `<`, los comodines, las disyunciones y las versiones preliminares no forman parte de esta gramática.

`PluginRegistry(engineVersion: "1.0.0", compatibilityMode: CompatibilityMode::LOOSE)`: valor explícito de comparación, no detectado a partir de la distribución instalada. Una versión fuera de rango produce `EK-WARN-033` en LOOSE o `InvalidArgumentException` en STRICT. Los manifiestos no válidos fallan en ambos modos.

## Siete secciones de capacidades

Los nombres de clase deben identificar clases existentes, utilizar su escritura canónica de PHP e implementar la interfaz indicada. Cada clase solo puede registrarse una vez en su sección. Cada método de registro de clase admite también `?callable $factory = null` y devuelve `void`; la tabla conserva el nombre de su parámetro de clase.

| Sección de `provides` | Método de registro | Contrato de extensión |
|---|---|---|
| `rules` | `addRule(string $ruleClass, ?callable $factory = null): void` | `ExecKernel\Domain\Engine\Rules\RuleInterface`: `getType(): string` y `evaluate(array $params, Edge $edge, SessionState $state, ?DateTimeImmutable $now = null): ConditionEvaluationResult`. |
| `validators` | `addValidator(string $validatorClass, ?callable $factory = null): void` | `ExecKernel\Domain\Engine\GraphValidatorInterface`: `validate(array $graphDefinition): void`. Lanza una excepción para rechazar la definición. |
| `listeners` | `addListener(string $listenerClass, ?callable $factory = null): void` | `ExecKernel\Domain\Engine\RuntimeEventListenerInterface`: `subscribe(FlowEventsDispatcher $dispatcher): void`. Registra callbacks en el dispatcher. |
| `loaders` | `addLoader(string $loaderClass, ?callable $factory = null): void` | `ExecKernel\Domain\Graph\GraphLoaderInterface`: `load(string\|int $graphCode): Graph`. Devuelve un grafo completo. |
| `outputs` | `addOutputHook(string $hookClass, ?callable $factory = null): void` | `ExecKernel\Domain\Engine\PayloadOutputHookInterface`: `apply(Graph $graph, SessionState $state, string $lang, array $payload): array`. Devuelve el payload de presentación. |
| `webhooks` | `addWebhookDispatcher(string $dispatcherClass, ?callable $factory = null): void` | `ExecKernel\Domain\Engine\WebhookDispatcherInterface`: `dispatch(array $webhookConfig, array $payload): void`. La configuración y los datos de evento son argumentos independientes. |
| `terminal_outputs` | `addTerminalOutputType(string $type, callable $validator): void` | Nombres de tipo, en lugar de nombres de clase. El callable recibe una declaración de salida y debe devolver el booleano `true` para que esa declaración sea válida. |

El validador del plugin recibe un array. `GraphValidationRuleInterface::validate(RawGraphData $data): void` del pipeline de importación es una interfaz distinta: `PluginGraphValidatorRule` la adapta pasando `$data->toArray()` al validador del plugin.

Un hook de salida cambia el payload construido para un nodo o terminal existente. Un validador de salidas terminales declara la validez de un tipo de salida como `receipt`; no muestra esa salida ni ejecuta su efecto. Consulta [hooks de salida de payload](https://docs.execkernel.org/es/extending/payloads-and-outputs/) y [salidas terminales personalizadas](https://docs.execkernel.org/es/extending/payloads-and-outputs/) para los procedimientos de integración correspondientes.

## Factories y ciclo de vida

Un componente con argumentos de constructor obligatorios necesita un factory explícito. El factory puede requerir cero argumentos o uno que recibe el registro. Los parámetros opcionales no se proporcionan automáticamente. El objeto devuelto debe ser una instancia de la clase de componente declarada.

| Operación | Efecto y restricción |
|---|---|
| `PluginInterface::register(PluginRegistry $registry): void` | Añade las capacidades declaradas. Se rechazan el registro anidado de plugins y el uso del registro incompleto. |
| Comparación de capacidades | Se ejecuta después de `register()` y antes de `boot()`. Cada adición declarada debe estar presente, sin adiciones extra. |
| `PluginInterface::boot(): void` | Se ejecuta de forma síncrona durante el registro. No se puede modificar el registro desde `boot()`. |
| Registro correcto | Conserva el objeto plugin y su manifiesto normalizado. |
| El registro o boot lanza una excepción | Restablece las capacidades, factories, tipos terminales y advertencias del registro a su estado anterior y vuelve a lanzar la excepción. Esta restauración afecta al estado del registro; el código de aplicación sigue siendo responsable de cualquier trabajo externo que haya realizado. |
| `seal(): void` | Impide permanentemente registrar más capacidades. `isSealed(): bool` informa del estado. |
| Instanciar componentes o utilizar tipos terminales | Sella el registro. Esto incluye `applyRules()`, `attachListeners()`, `ruleTypes()`, `instantiateValidators()`, `instantiateOutputHooks()`, `instantiateWebhookDispatchers()`, `instantiateLoader()` y `terminalOutputRegistry()`. |
| Conexión repetida | Las reglas se aplican una vez por evaluador y los listeners una vez por dispatcher. Los accesores de colecciones del registro no instancian componentes. |

Los factories no pueden sustituirse por otro callable para la misma clase. Un factory no puede instanciar recursivamente su propio componente ni modificar el registro mientras la construcción está en curso. Una clase sin factory debe poder instanciarse sin argumentos de constructor obligatorios.

`terminalOutputRegistry()` devuelve un clon de la colección de tipos terminales del registro. Cambiar ese clon no vuelve a abrir ni modifica el registro de plugins sellado.

## Nombres reservados, alias de cargadores y fallos

| Límite | Condición rechazada |
|---|---|
| Tipo de regla devuelto por `getType()` | Nombre vacío o con espacios en los extremos; un tipo ya proporcionado por otro plugin; cualquier tipo reservado en `RuleParameterContract::TYPES`. La [referencia de reglas integradas](https://docs.execkernel.org/es/reference/rules-condition-parameters/) identifica el contrato integrado. |
| Construcción repetida de regla | Un factory cambia el tipo de regla que había devuelto anteriormente. |
| Tipo de salida terminal | Nombre vacío o con espacios en los extremos, o un duplicado. Los nombres predeterminados `redirect`, `url`, `content` y `mixed` ya están registrados. |
| Declaración de capacidades | Sección `provides` desconocida, entrada repetida, registro no declarado o registro declarado ausente. |
| Factory | Más de un argumento obligatorio; componente devuelto incorrecto; sustitución de un factory existente. |
| Ciclo de vida | Registro después del sellado, modificación durante boot o construcción, registro anidado o uso de un registro incompleto. |

Los fallos de manifiesto, capacidad, clase y nombre normalmente provocan `InvalidArgumentException`; los fallos de ciclo de vida y construcción recursiva provocan `LogicException`. Las excepciones lanzadas por el código del plugin se propagan.

`PluginLoaderFactory` admite el registro y un mapa opcional de alias a clases de cargador registradas. `create(string $identifier): GraphLoaderInterface` resuelve un nombre de clase registrado exacto o un alias explícito. Un alias debe ser no vacío, sin espacios en los extremos y único, y no puede ocultar un nombre de clase registrado. Un alias no registra un cargador y `create()` no escanea archivos ni metadatos de Composer.

Contratos relacionados: [Eventos](https://docs.execkernel.org/es/reference/events-catalogue/), [Webhooks](https://docs.execkernel.org/es/reference/webhook-contracts-signatures/), [Payloads](https://docs.execkernel.org/es/reference/node-terminal-payloads/).

## Manifiesto mínimo y registro correspondiente

Este ejemplo añade una salida `receipt` que contiene una referencia de recibo de una aplicación. El manifiesto declara un nombre de tipo porque no es necesario construir una clase de componente para esta capacidad.

```json
{
  "name": "reference-receipt",
  "version": "1.0.0",
  "requires": {"execkernel": ">={{CORE_VERSION}} <={{CORE_VERSION}}"},
  "provides": {"terminal_outputs": ["receipt"]}
}
```

Descarga [plugin-extension-manifest.json](https://docs.execkernel.org/examples/reference/plugin-extension-manifest.json). Con `$manifest` que contiene ese documento decodificado, el registro correspondiente es:

```php
use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Versioning\CompatibilityMode;

$plugin = new class implements PluginInterface {
    public function register(PluginRegistry $registry): void
    {
        $registry->addTerminalOutputType(
            'receipt',
            static fn(array $output): bool =>
                is_string($output['content'] ?? null)
                && trim($output['content']) !== '',
        );
    }

    public function boot(): void {}
};

$registry = new PluginRegistry(
    engineVersion: '{{CORE_VERSION}}',
    compatibilityMode: CompatibilityMode::STRICT,
);
$registry->registerPlugin($plugin, $manifest);
```

El manifiesto y el registro deben declarar las mismas capacidades. El validador de recibo admite `content` de tipo cadena no vacía; el contenido ausente o numérico se rechaza. Este ejemplo utiliza un campo estándar de salida terminal, no una nueva propiedad de almacenamiento.
