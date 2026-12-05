---
title: "Manifiestos de plugins y contratos de extensión"
description: "Campos del manifiesto, límites de versión, reglas de registro y los siete contratos de extensión de plugins."
---

Un plugin incorpora código de tu aplicación mediante un `PluginRegistry`. Su manifiesto declara las capacidades que registrará; el registro contrasta esa declaración con las llamadas que hace el plugin. Tu aplicación proporciona tanto el manifiesto como un objeto que implemente `PluginInterface`. Leer un manifiesto no descubre ni instancia un plugin automáticamente.

Esta referencia recoge el manifiesto y las firmas de extensión. [Arquitectura de plugins y ciclo de vida](https://docs.execkernel.org/es/extending/plugin-lifecycle/) explica cómo integrarlos en una aplicación.

## Campos del manifiesto

`registerPlugin(PluginInterface $plugin, array $manifest): void` acepta el manifiesto decodificado. `registerPluginFromManifest(string $manifestPath, PluginInterface $plugin): void` lee un objeto JSON desde un archivo y rechaza JSON mal formado, una raíz que no sea un objeto y claves de objeto duplicadas.

| Campo | Tipo y presencia | Contrato |
|---|---|---|
| `name` | String obligatorio | No vacío, sin espacios alrededor. Único dentro del registro. También se rechaza registrar otra vez el mismo objeto plugin. |
| `version` | String obligatorio | Tres componentes numéricos, `X.Y.Z`, aceptados por `VersionNumber::semver()`. Es la versión del plugin. |
| `requires` | Objeto opcional o `null` | Sólo admite la clave `execkernel`. Declara un rango del motor, no dependencias de otros plugins o paquetes Composer. |
| `requires.execkernel` | String cuando `requires` no es null | Tokens separados por espacios: versión exacta, `>=X.Y.Z` o `<=X.Y.Z`. Como máximo un límite inferior y uno superior. Una versión exacta establece ambos. |
| `engine_min_version` | String o `null`, opcional | Límite inferior inclusivo, con tres componentes numéricos. |
| `engine_max_version` | String o `null`, opcional | Límite superior inclusivo. No puede ser menor que el mínimo. |
| `provides` | Objeto obligatorio | Sólo contiene las siete secciones de la tabla siguiente. Cada sección presente es una lista de strings distintos, no vacíos y sin espacios alrededor. Las secciones omitidas pasan a ser listas vacías. |

Debe resultar al menos un límite del motor a partir de `requires` o de los campos explícitos. Cuando ambas formas especifican el mismo límite, sus strings deben coincidir. Los operadores `^`, `~`, `>`, `<`, los comodines, las disyunciones y las versiones prerelease no forman parte de esta gramática.

El constructor del registro acepta `engineVersion` y `compatibilityMode`. Sus valores por defecto son `'1.0.0'` y `CompatibilityMode::LOOSE`; no se deducen de la versión del paquete instalado. Si el motor queda fuera del rango, el modo loose añade el warning `EK-WARN-033` y el modo strict lanza `InvalidArgumentException`. Una estructura de manifiesto inválida se rechaza en ambos modos.

## Las siete secciones de capacidades

Los nombres de clase deben identificar clases existentes, usar su escritura canónica en PHP e implementar la interfaz indicada. Cada clase sólo puede registrarse una vez en su sección. Cada método de registro de clase acepta además `?callable $factory = null` y devuelve `void`; la tabla conserva el nombre de su parámetro de clase.

| Sección de `provides` | Método de registro | Contrato de extensión |
|---|---|---|
| `rules` | `addRule(string $ruleClass, ?callable $factory = null): void` | `ExecKernel\Domain\Engine\Rules\RuleInterface`: `getType(): string` y `evaluate(array $params, Edge $edge, SessionState $state, ?DateTimeImmutable $now = null): ConditionEvaluationResult`. |
| `validators` | `addValidator(string $validatorClass, ?callable $factory = null): void` | `ExecKernel\Domain\Engine\GraphValidatorInterface`: `validate(array $graphDefinition): void`. Lanza una excepción para rechazar la definición. |
| `listeners` | `addListener(string $listenerClass, ?callable $factory = null): void` | `ExecKernel\Domain\Engine\RuntimeEventListenerInterface`: `subscribe(FlowEventsDispatcher $dispatcher): void`. Registra callbacks en el dispatcher. |
| `loaders` | `addLoader(string $loaderClass, ?callable $factory = null): void` | `ExecKernel\Domain\Graph\GraphLoaderInterface`: `load(string\|int $graphCode): Graph`. Devuelve un grafo completo. |
| `outputs` | `addOutputHook(string $hookClass, ?callable $factory = null): void` | `ExecKernel\Domain\Engine\PayloadOutputHookInterface`: `apply(Graph $graph, SessionState $state, string $lang, array $payload): array`. Devuelve el payload de presentación. |
| `webhooks` | `addWebhookDispatcher(string $dispatcherClass, ?callable $factory = null): void` | `ExecKernel\Domain\Engine\WebhookDispatcherInterface`: `dispatch(array $webhookConfig, array $payload): void`. La configuración y los datos del evento son argumentos separados. |
| `terminal_outputs` | `addTerminalOutputType(string $type, callable $validator): void` | Nombres de tipo, en lugar de nombres de clase. El callable recibe una declaración de output y debe devolver el booleano `true` para que sea válida. |

El validador del plugin recibe un array. `GraphValidationRuleInterface::validate(RawGraphData $data): void`, del pipeline de importación, es otra interfaz: `PluginGraphValidatorRule` la adapta pasando `$data->toArray()` al validador del plugin.

Un output hook modifica el payload construido para un nodo o terminal existente. Un validador de output terminal declara la validez de un tipo como `receipt`; no lo representa en pantalla ni ejecuta su efecto. Las guías de [output hooks del payload](https://docs.execkernel.org/es/extending/payload-output-hooks/) y [outputs terminales personalizados](https://docs.execkernel.org/es/extending/custom-terminal-outputs/) desarrollan las integraciones correspondientes.

## Manifiesto mínimo y registro correspondiente

Este ejemplo añade un output `receipt` que contiene la referencia de un recibo de tu aplicación. El manifiesto declara un nombre de tipo porque esta capacidad no necesita construir una clase de componente.

```json
{
  "name": "reference-receipt",
  "version": "1.0.0",
  "requires": {"execkernel": ">=0.2.0 <=0.2.0"},
  "provides": {"terminal_outputs": ["receipt"]}
}
```

Descarga [plugin-extension-manifest.json](../../examples/reference/plugin-extension-manifest.json). Si `$manifest` contiene ese documento decodificado, el registro correspondiente es:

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
                is_string($output['reference'] ?? null)
                && $output['reference'] !== '',
        );
    }

    public function boot(): void {}
};

$registry = new PluginRegistry(
    engineVersion: '0.2.0',
    compatibilityMode: CompatibilityMode::STRICT,
);
$registry->registerPlugin($plugin, $manifest);
```

El rango declarado coincide con la versión del motor suministrada explícitamente a este registro. El tipo acepta `{"type":"receipt","reference":"R-42"}` y rechaza una `reference` numérica. El registro exige que el conjunto de capacidades añadido por `register()` coincida con el declarado en el manifiesto: declarar `receipt` sin añadirlo, o añadir otro tipo en su lugar, hace fallar el registro.

## Factorías y ciclo de vida

Un componente con argumentos obligatorios de constructor necesita una factoría explícita. La factoría puede requerir cero argumentos, o uno que recibirá el registro. Los parámetros opcionales no se suministran automáticamente. El objeto devuelto debe ser una instancia de la clase de componente declarada.

| Operación | Efecto y restricción |
|---|---|
| `PluginInterface::register(PluginRegistry $registry): void` | Añade las capacidades declaradas. Se rechazan el registro anidado de plugins y el uso de un registro todavía incompleto. |
| Comparación de capacidades | Se ejecuta después de `register()` y antes de `boot()`. Deben existir todas las incorporaciones declaradas, sin incorporaciones adicionales. |
| `PluginInterface::boot(): void` | Se ejecuta de forma síncrona durante el registro. No permite modificar el registro desde `boot()`. |
| Registro correcto | Conserva el objeto plugin y su manifiesto normalizado. |
| Excepción en registro o boot | Restaura las capacidades, factorías, tipos terminales y warnings anteriores, y vuelve a lanzar la excepción. Esta restauración afecta al registro; tu aplicación sigue siendo responsable del trabajo externo que haya realizado. |
| `seal(): void` | Impide permanentemente registrar más capacidades. `isSealed(): bool` indica ese estado. |
| Instanciar componentes o utilizar tipos terminales | Sella el registro. Incluye `applyRules()`, `attachListeners()`, `ruleTypes()`, `instantiateValidators()`, `instantiateOutputHooks()`, `instantiateWebhookDispatchers()`, `instantiateLoader()` y `terminalOutputRegistry()`. |
| Conexión repetida | Las reglas se aplican una vez por evaluador y los listeners una vez por dispatcher. Los accesores de colecciones del registro no instancian componentes. |

No se puede sustituir una factoría por otro callable para la misma clase. Una factoría no puede instanciar recursivamente su propio componente ni modificar el registro durante la construcción. Una clase sin factoría debe poder instanciarse sin argumentos obligatorios de constructor.

`terminalOutputRegistry()` devuelve un clon de la colección de tipos terminales. Modificar ese clon no reabre ni modifica el registro de plugins sellado.

## Nombres reservados, aliases de loaders y fallos

| Límite | Condición rechazada |
|---|---|
| Tipo de regla devuelto por `getType()` | Nombre vacío o con espacios alrededor; tipo ya aportado por otro plugin; cualquier tipo reservado de `RuleParameterContract::TYPES`. La [referencia de reglas integradas](https://docs.execkernel.org/es/reference/rules-condition-parameters/) identifica ese contrato. |
| Construcción repetida de reglas | La factoría cambia el tipo que había devuelto anteriormente. |
| Tipo de output terminal | Nombre vacío, con espacios alrededor o duplicado. Los nombres predeterminados `redirect`, `url`, `content` y `mixed` ya están registrados. |
| Declaración de capacidades | Sección desconocida en `provides`, entrada repetida, registro no declarado o capacidad declarada que no se registra. |
| Factoría | Más de un argumento obligatorio; componente devuelto incorrecto; sustitución de una factoría existente. |
| Ciclo de vida | Registro después del sellado, modificación durante boot o construcción, registro anidado o uso del registro incompleto. |

Los fallos de manifiesto, capacidad, clase y nombre normalmente lanzan `InvalidArgumentException`; los de ciclo de vida y construcción recursiva lanzan `LogicException`. Las excepciones del código del plugin se propagan.

`PluginLoaderFactory` acepta el registro y un mapa opcional de aliases a clases de loaders registradas. `create(string $identifier): GraphLoaderInterface` resuelve un nombre exacto de clase registrada o un alias explícito. El alias debe ser no vacío, sin espacios alrededor y único, y no puede ocultar un nombre de clase registrado. Un alias no registra un loader, y `create()` no examina archivos ni metadatos de Composer.

Para los datos que reciben los listeners y los adaptadores webhook, consulta el [catálogo de eventos](https://docs.execkernel.org/es/reference/events-catalogue/) y los [contratos webhook](https://docs.execkernel.org/es/reference/webhook-contracts-signatures/).
