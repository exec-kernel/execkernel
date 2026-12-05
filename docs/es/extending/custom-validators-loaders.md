---
title: "Validadores y cargadores personalizados"
description: "Lee un grafo desde el repositorio de tu aplicación y exige un requisito de presentación mediante los contratos de carga y validación adecuados."
---

Un cargador personalizado conecta ExecKernel con una fuente de definiciones de grafos que tu aplicación ya utiliza. Un validador personalizado comprueba un requisito que esas definiciones deben cumplir antes de que tu aplicación las ponga a disposición de las personas. Ambos trabajan con grafos antes de la navegación, pero resuelven problemas distintos: obtener una definición y decidir si se acepta.

Esta página contiene dos recetas independientes. La primera carga un grafo de solicitudes de ayuda mediante un repositorio de la aplicación. La segunda exige un título en español para cada nodo de un grafo utilizado por una aplicación bilingüe. Cada receta tiene su propia descarga completa y parte de que el autoloader de Composer de ExecKernel ya está disponible.

## Elige el contrato que corresponde a la tarea

Una definición contiene datos: arrays de nodos, aristas, metadatos y registros relacionados. Un `Graph` es el objeto construido que utiliza el motor. Un repositorio devuelve la definición; un cargador la valida y construye el grafo; un validador acepta la definición o lanza un error.

| Contrato | Entrada y resultado | Dónde se conecta |
| --- | --- | --- |
| `GraphRepositoryInterface` | `fetch(string\|int $graphCode): array` devuelve una definición normalizada completa. | Tu cargador recibe el repositorio como dependencia. |
| `GraphLoaderInterface` | `load(string\|int $graphCode): Graph` devuelve un grafo ejecutable. | `PluginRegistry::addLoader()`, seguido de `PluginLoaderFactory`, o construcción directa por tu aplicación. |
| `GraphValidatorInterface` | `validate(array $graphDefinition): void`. | `PluginRegistry::addValidator()`; el cargador entrega los validadores registrados a la cadena de validación predeterminada. |
| `GraphValidationRuleInterface` | `validate(RawGraphData $data): void`. | Una regla de `GraphValidationPipeline`; no es la interfaz que acepta `addValidator()`. |

`RawGraphData` agrupa la definición normalizada y ofrece métodos como `nodes()`, `metadata()` y `toArray()`. La clase incorporada `PluginGraphValidatorRule` adapta un validador de plugin al contrato de esa cadena llamando a su método `validate()` con `$data->toArray()`. No necesitas implementar esa conversión cuando utilizas la integración de plugins del cargador.

La guía [Cargadores y repositorios de grafos](https://docs.execkernel.org/es/graphs/loaders-repositories/) explica las fuentes incorporadas. Utiliza la primera receta cuando tu propia fuente necesite un adaptador; utiliza la segunda cuando la fuente ya funcione y el requisito adicional afecte a su contenido.

## Receta: carga desde el repositorio de tu aplicación

Supongamos que tu aplicación almacena una definición llamada `support-request`. Tiene un nodo de revisión `10`, un terminal `20` y la arista `101` entre ambos. El repositorio debe devolver una instantánea completa en el formato de array normalizado que entiende `ArrayGraphLoader`, incluidos `graph_code`, `root_node_id`, `nodes` y `edges`.

Tu repositorio implementa `ExecKernel\Infrastructure\Repository\GraphRepositoryInterface`. Su operación `fetch('support-request')` lee esa definición de tu almacenamiento; no inicia una sesión. El [ejemplo completo repository-loader.php](../../examples/extending/repository-loader.php) aporta un `ApplicationGraphRepository` basado en un mapa en memoria para que la integración pueda ejecutarse sin base de datos. Sustituye la búsqueda de esa clase por tu lectura de almacenamiento, conservando el contrato de definición completa.

### Delega la construcción del grafo en el cargador existente

El cargador personalizado es pequeño porque solo añade la búsqueda en la fuente. Entrega los datos obtenidos a `ArrayGraphLoader`, que realiza las comprobaciones estructurales y de consistencia habituales y construye el `Graph`.

```php
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Repository\GraphRepositoryInterface;

final class RepositoryGraphLoader implements GraphLoaderInterface
{
    public function __construct(
        private readonly GraphRepositoryInterface $repository,
        private readonly PluginRegistry $plugins,
    ) {
    }

    public function load(string|int $graphCode): Graph
    {
        $definition = $this->repository->fetch($graphCode);

        return (new ArrayGraphLoader(
            $definition,
            pluginRegistry: $this->plugins,
            engineVersion: '0.2.0',
        ))->load($graphCode);
    }
}
```

Entregar `$graphCode` al `load()` interior conserva la comprobación de identidad. Si el repositorio devuelve otra definición por error, tu aplicación no debe ejecutarla bajo el nombre solicitado. El repositorio de este ejemplo exige un código de texto no vacío y rechaza las solicitudes con enteros; la interfaz más amplia también admite adaptadores que soporten identidades enteras.

El mismo registro se entrega a `ArrayGraphLoader` para que sus validadores, tipos de regla y tipos de salida terminal puedan intervenir en la carga. Si tu aplicación añade después un validador de presentación, este cargador podrá utilizarlo sin reescribir la búsqueda en la fuente.

### Registra el cargador y su dependencia

El cargador necesita el repositorio y el registro en su constructor. Proporciona una factoría que cree la clase de cargador declarada con esas dependencias:

```php
use ExecKernel\Domain\Engine\PluginInterface;

final class RepositoryLoaderPlugin implements PluginInterface
{
    public function __construct(
        private readonly GraphRepositoryInterface $repository,
    ) {
    }

    public function register(PluginRegistry $registry): void
    {
        $repository = $this->repository;
        $registry->addLoader(
            RepositoryGraphLoader::class,
            static fn (): RepositoryGraphLoader =>
                new RepositoryGraphLoader($repository, $registry),
        );
    }

    public function boot(): void
    {
    }
}
```

La factoría crea el cargador cuando se solicita; registrarla no obtiene ningún grafo. En la siguiente configuración de la aplicación, `$repository` es tu objeto `GraphRepositoryInterface` ya inicializado:

```php
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Loader\PluginLoaderFactory;

$plugins = new PluginRegistry(
    engineVersion: '0.2.0',
    compatibilityMode: CompatibilityMode::STRICT,
);
$plugins->registerPlugin(new RepositoryLoaderPlugin($repository), [
    'name' => 'app-repository-loader',
    'version' => '1.0.0',
    'requires' => ['execkernel' => '0.2.0'],
    'provides' => ['loaders' => [RepositoryGraphLoader::class]],
]);

$factory = new PluginLoaderFactory($plugins, [
    'application' => RepositoryGraphLoader::class,
]);
$loader = $factory->create('application');
$graph = $loader->load('support-request');
```

El alias `application` selecciona un cargador registrado; `support-request` selecciona un grafo de su repositorio. Son identificadores distintos. También puedes llamar a `create(RepositoryGraphLoader::class)` sin alias. Un alias no permite utilizar una clase que no esté registrada.

Registra todos los plugins antes de llamar a `create()`: instanciar el cargador sella el registro. Aquí, la compatibilidad estricta de `PluginRegistry` comprueba el requisito de versión del motor declarado por el plugin. La definición de la descarga utiliza, por separado, `strict_validation: true` para la validación estructural.

### Utiliza el grafo obtenido

Cuando la carga termina correctamente, tu aplicación puede iniciar el grafo de la forma habitual:

```php
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;

$engine = (new ExecKernelFactory())->build(pluginRegistry: $plugins);
$result = $engine->start($graph, 'es');

$title = $result->payload['title'];
$option = $result->payload['edges'][0]['labels'][0]['text'];
```

El ejemplo completo devuelve estos valores:

```json
{
  "graph_code": "support-request",
  "root_node_id": 10,
  "nodes": 2,
  "title": "Revisa tu solicitud de ayuda",
  "option": "Continuar"
}
```

Tu aplicación puede presentar el título y utilizar el texto de la opción en un botón, conservando el ID de arista `101` para la elección. La fuente del repositorio no ha cambiado cómo funciona la navegación.

Trata una lectura fallida del repositorio como un problema de la fuente. En este ejemplo, un código inexistente provoca una `RuntimeException` de la aplicación; una identidad distinta o una definición mal formada son rechazadas por el cargador interior. Ninguno de los dos casos devuelve un grafo. El cargador no proporciona una definición de sustitución ni restaura el progreso de una sesión.

## Receta: exige un registro de presentación

Un grafo puede ser estructuralmente válido y carecer de una traducción que tu aplicación necesita. Para una aplicación bilingüe, supongamos que cada nodo debe tener su propio título en español antes de publicar la definición. Las comprobaciones del idioma predeterminado del motor no expresan ese requisito adicional: un grafo cuyo idioma predeterminado sea el inglés puede tener todos sus títulos en inglés y seguir careciendo de un registro en español.

Esta receta utiliza otro grafo, `account-help`. El nodo `1` ofrece una guía de la cuenta y la arista `11` conduce al terminal `2`. Ambos nodos tienen metadatos en inglés, pero inicialmente solo el nodo `1` tiene metadatos en español.

Un registro de metadatos asocia un título y otros campos opcionales de presentación con un nodo y un idioma. Son los datos de presentación descritos en [Payloads, metadatos y presentación](https://docs.execkernel.org/es/concepts/payloads-presentation/). El siguiente validador comprueba la presencia del registro requerido; tu aplicación sigue decidiendo cómo mostrar su título.

### Implementa el validador del plugin

Implementa `GraphValidatorInterface` porque este validador se registrará mediante un plugin. Primero indexa los nodos que tienen un título no vacío en el idioma requerido y después informa del primer nodo que carece de él.

```php
use ExecKernel\Domain\Engine\GraphValidatorInterface;
use ExecKernel\Exception\GraphValidationException;

final class RequiredTitleValidator implements GraphValidatorInterface
{
    public function __construct(private readonly string $language)
    {
    }

    public function validate(array $graphDefinition): void
    {
        $translated = [];
        foreach ($graphDefinition['metadata'] ?? [] as $entry) {
            if (($entry['lang'] ?? null) === $this->language
                && is_int($entry['node_id'] ?? null)
                && is_string($entry['title'] ?? null)
                && trim($entry['title']) !== '') {
                $translated[$entry['node_id']] = true;
            }
        }

        foreach ($graphDefinition['nodes'] as $node) {
            if (!isset($translated[$node['id']])) {
                throw new GraphValidationException(
                    sprintf('Node %d requires a title in %s.', $node['id'], $this->language),
                    [
                        'graph_code' => $graphDefinition['graph_code'],
                        'node_id' => $node['id'],
                        'lang' => $this->language,
                        'field' => 'metadata',
                        'requirement' => 'translated_title',
                    ],
                );
            }
        }
    }
}
```

El método termina normalmente cuando se cumple el requisito. Lanza `GraphValidationException` cuando debe rechazarse la definición. El contexto identifica el grafo, el nodo, el idioma y la colección donde falta el registro, de modo que un editor puede llevar a la persona directamente al lugar que necesita atención.

Esta clase comprueba una definición, no los valores de la sesión de la persona que está utilizando la aplicación. Una condición que decide si alguien puede elegir una arista corresponde a una regla de ejecución, como las de [Creación de reglas personalizadas](https://docs.execkernel.org/es/extending/custom-rules/).

### Conecta la validación con la carga

El plugin fija el idioma requerido en `es` mediante una factoría:

```php
use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;

final class PresentationPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addValidator(
            RequiredTitleValidator::class,
            static fn (): RequiredTitleValidator => new RequiredTitleValidator('es'),
        );
    }

    public function boot(): void
    {
    }
}

$plugins = new PluginRegistry(
    engineVersion: '0.2.0',
    compatibilityMode: CompatibilityMode::STRICT,
);
$plugins->registerPlugin(new PresentationPlugin(), [
    'name' => 'app-presentation',
    'version' => '1.0.0',
    'requires' => ['execkernel' => '0.2.0'],
    'provides' => ['validators' => [RequiredTitleValidator::class]],
]);
```

Ahora entrega este registro al cargador. Aquí, `$definition` es el array completo de `account-help` de [presentation-validator.php](../../examples/extending/presentation-validator.php), con `strict_validation: true`.

```php
$loader = new ArrayGraphLoader(
    $definition,
    pluginRegistry: $plugins,
    engineVersion: '0.2.0',
);
$graph = $loader->load('account-help');
```

Durante `load()`, el cargador normaliza la definición, obtiene los validadores de los plugins y ejecuta su cadena de validación. La cadena predeterminada realiza las comprobaciones incorporadas antes que las de los plugins. Registrar la clase, por sí solo, no la añade a un cargador ajeno a ese registro: el argumento `pluginRegistry` establece la conexión.

### Devuelve un diagnóstico útil y corrige la definición

La primera carga falla porque el nodo `2` carece de un registro de metadatos en español. `ArrayGraphLoader` envuelve el error del validador en `InvalidGraphStructureException`. Este es el diagnóstico relevante:

```json
{
  "ek_code": "EK-SEC-LOD-001",
  "message": "Node 2 requires a title in es.",
  "context": {
    "graph_code": "account-help",
    "node_id": 2,
    "lang": "es",
    "field": "metadata",
    "requirement": "translated_title",
    "validation_ek_code": "EK-VALID-001"
  }
}
```

`EK-SEC-LOD-001` identifica la operación de carga rechazada. `validation_ek_code` conserva el código original del validador. El campo `requirement`, propio de la aplicación, junto con el nodo y el idioma indica a tu editor qué debe corregir. Tu aplicación puede mostrar **Añade un título en español al nodo 2 antes de publicar este grafo**, conservando el diagnóstico original para investigar problemas.

Añade el registro que falta:

```php
$definition['metadata'][] = [
    'node_id' => 2,
    'lang' => 'es',
    'title' => 'Guía de tu cuenta preparada',
];
```

Construye un nuevo `ArrayGraphLoader` con el array corregido y el mismo registro, y vuelve a cargar. Un cargador conserva el array que recibió en su constructor; cambiar la variable independiente `$definition` no actualiza un cargador existente.

La descarga realiza esa corrección, carga el grafo correctamente y elige la arista `11`. En español, el terminal presenta ahora **Guía de tu cuenta preparada**. La carga aceptada tiene cero advertencias, que pueden consultarse mediante `$loader->validationResult()?->warnings()`. Otros grafos pueden producir advertencias aunque la carga se complete; [Validación de grafos y diagnósticos](https://docs.execkernel.org/es/graphs/validation-diagnostics/) explica cómo utilizarlas.

La excepción del validador rechaza esta definición. Su contrato de plugin con retorno `void` no tiene un canal de retorno para advertencias; devolver un array de diagnóstico no comunicaría una advertencia a través del adaptador. Una regla de la cadena que produce advertencias utiliza el contrato separado `GraphValidationWarningRuleInterface`.

## Cuando ya tienes una regla de la cadena de validación

Si tu integración trabaja directamente con `RawGraphData`, utiliza `GraphValidationRuleInterface` para una regla de esa cadena. Para reutilizar allí el validador del plugin basta con el adaptador existente:

```php
use ExecKernel\Infrastructure\Validation\Rules\PluginGraphValidatorRule;

// $rawData is the normalized RawGraphData used by your validation pipeline.
$rule = new PluginGraphValidatorRule(new RequiredTitleValidator('es'));
$rule->validate($rawData);
```

Esa llamada realiza únicamente la comprobación añadida de los títulos; conserva las demás comprobaciones estructurales en tu cadena. `GraphValidationPipeline::default(validators: ...)` crea esos adaptadores para las instancias de `GraphValidatorInterface` recibidas, que es la vía que ya utiliza `ArrayGraphLoader`.

Una clase existente que solo implemente `GraphValidationRuleInterface` no puede entregarse a `addValidator()`. Puedes mantenerla en la cadena para la que se escribió o aportar un adaptador `GraphValidatorInterface` con la entrada de array que exige el registro de plugins. Los nombres parecidos de las interfaces describen contratos distintos.

## Ejemplos completos

[repository-loader.php](../../examples/extending/repository-loader.php) incluye el repositorio, la definición normalizada, el cargador, el plugin y el resultado para la aplicación. [presentation-validator.php](../../examples/extending/presentation-validator.php) incluye el validador, su plugin, la definición incompleta, el diagnóstico y la carga corregida.

Cada descarga es independiente. Con el archivo elegido junto al directorio `vendor/` de tu proyecto, ejecuta `php repository-loader.php es` o `php presentation-validator.php es`; utiliza `en` para los textos de la aplicación en inglés. Los ejemplos muestran la integración en un proyecto existente y no requieren modificar los cargadores incorporados de ExecKernel.

Para el ciclo de registro y las dependencias, consulta [Arquitectura y ciclo de vida de los plugins](https://docs.execkernel.org/es/extending/plugin-lifecycle/). El catálogo completo de interfaces corresponde a [Interfaces PHP](https://docs.execkernel.org/es/reference/core-php-interfaces/) y [Contratos de extensión de plugins](https://docs.execkernel.org/es/reference/plugin-extension-contracts/).
