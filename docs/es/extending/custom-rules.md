---
title: "Creación de reglas personalizadas"
description: "Implementa una regla PHP de aforo reutilizable, regístrala mediante un plugin y utiliza su resultado cuando tu aplicación elige una arista."
---

Una regla personalizada permite que tu aplicación exprese una decisión que las condiciones incorporadas no cubren. La regla implementa una comprobación reutilizable; cada condición aporta los parámetros para utilizarla en una arista. El motor pregunta a la regla si permite la elección y, según el resultado, continúa o rechaza ese intento de navegación.

Este tutorial implementa una regla PHP mediante un plugin. Comprueba si las plazas solicitadas en dos categorías caben en un aforo proporcionado por tu aplicación. La misma regla puede servir a distintos grafos leyendo las claves de contexto que indique cada condición. Necesitas una integración PHP existente con el autoloader de ExecKernel disponible; [Evaluación de condiciones y disponibilidad de aristas](https://docs.execkernel.org/es/execution/condition-evaluation/) explica cómo intervienen las condiciones en la navegación.

## Define las entradas y la decisión

En este ejemplo, una persona solicita plazas para adultos y para niños. Tu aplicación aporta tres valores de contexto:

| Clave de contexto | Significado |
| --- | --- |
| `adultPlaces` | Número de plazas solicitadas para adultos. |
| `childPlaces` | Número de plazas solicitadas para niños. |
| `availablePlaces` | Aforo con el que se compara esta solicitud. |

Los tres valores deben ser enteros no negativos. La condición permite la elección cuando `adultPlaces + childPlaces <= availablePlaces`. También acepta que la suma coincida exactamente con el aforo.

La regla se llamará `app_capacity`. Sus parámetros indican las tres claves de contexto, de modo que otro grafo puede utilizar la misma implementación con nombres de campo distintos. Los parámetros describen de dónde leer los valores; el contexto de la sesión contiene las cantidades del intento actual.

La regla comprueba el aforo que aporta tu aplicación. Si estas cantidades representan plazas que pueden reservarse, tu aplicación sigue siendo responsable de obtener un aforo actualizado y reservarlas. Superar la condición es una decisión sobre esas entradas; no reserva nada en otro sistema.

## Implementa el contrato de la regla

`RuleInterface` exige `getType()` y `evaluate()`. El tipo identifica la implementación en las condiciones. Elige un nombre propio de tu aplicación que no coincida con otra regla de plugin ni con un tipo incorporado.

El evaluador recibe cuatro entradas: los `params` de la condición, la `Edge` seleccionada, el `SessionState` candidato y el instante de evaluación. El estado candidato incluye las actualizaciones de contexto aportadas con la elección. Este ejemplo solo necesita `params` y `state->context`; los demás argumentos siguen formando parte de la interfaz.

Esta es la clase completa de la regla. Se muestran sus imports porque el tipo del resultado forma parte del contrato: devolver únicamente un booleano no implementaría `RuleInterface`.

```php
use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\Rules\RuleInterface;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidRuleFormatException;

final class CapacityRule implements RuleInterface
{
    public function getType(): string
    {
        return 'app_capacity';
    }

    public function evaluate(
        array $params,
        Edge $edge,
        SessionState $state,
        ?DateTimeImmutable $now = null,
    ): ConditionEvaluationResult {
        $values = [];
        foreach (['first', 'second', 'capacity'] as $parameter) {
            $key = $params[$parameter] ?? null;
            if (!is_string($key) || trim($key) === '') {
                throw new InvalidRuleFormatException(
                    'Capacity rule requires nonempty context keys.',
                    ['rule' => $this->getType(), 'parameter' => $parameter],
                );
            }
            $value = $state->context->get($key);
            if (!is_int($value) || $value < 0) {
                return ConditionEvaluationResult::blocked(
                    $this->getType(),
                    'capacity_input_invalid',
                    ['field' => $key],
                );
            }
            $values[$parameter] = $value;
        }

        $first = $values['first'];
        $second = $values['second'];
        $capacity = $values['capacity'];

        // Equivalent to first + second > capacity, without integer overflow.
        if ($first > $capacity || $second > $capacity - $first) {
            return ConditionEvaluationResult::blocked(
                $this->getType(),
                'capacity_exceeded',
                $values,
            );
        }

        return ConditionEvaluationResult::allowed();
    }
}
```

El primer bucle separa la configuración de los datos de entrada. Si falta un parámetro, el grafo no ha indicado qué clave de contexto debe leer la regla, por lo que la implementación lanza `InvalidRuleFormatException`. Un valor de contexto ausente, negativo o no entero produce el resultado de bloqueo normal `capacity_input_invalid`, con el campo afectado. Es la política de entradas de este ejemplo: tu aplicación debe validar y convertir el texto `"3"` de un formulario HTML antes de incorporarlo como el entero `3`.

Una vez validadas las entradas, la comparación comprueba la cantidad conjunta. Restar la primera cantidad del aforo evita el desbordamiento de enteros al sumar dos cantidades muy grandes. Si la suma cabe, `allowed()` permite esta condición. Si no cabe, `blocked()` aporta el tipo, el motivo definido por la aplicación `capacity_exceeded` y los valores del diagnóstico.

Ninguno de los dos resultados mueve la sesión. El motor los utiliza durante la evaluación de la arista y completa las demás comprobaciones de navegación. Mantén la implementación centrada en esa decisión: leer el estado recibido y devolver un resultado permite entender qué ocurrirá si se vuelve a evaluar.

## Registra la clase mediante un plugin

Un plugin incorpora la clase de la regla a un `PluginRegistry`. El método `register()` del plugin realiza el registro; su manifiesto declara esa misma clase en `provides.rules`.

```php
use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;

final class CapacityPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addRule(CapacityRule::class);
    }

    public function boot(): void
    {
    }
}

$plugins = new PluginRegistry(
    engineVersion: '0.2.0',
    compatibilityMode: CompatibilityMode::STRICT,
);
$plugins->registerPlugin(new CapacityPlugin(), [
    'name' => 'app-capacity',
    'version' => '1.0.0',
    'requires' => ['execkernel' => '0.2.0'],
    'provides' => ['rules' => [CapacityRule::class]],
]);
$engine = (new ExecKernelFactory())->build(pluginRegistry: $plugins);
```

`CapacityRule` no tiene dependencias de constructor, por lo que el registro puede instanciarla directamente. Una regla que necesite un servicio de tu aplicación puede proporcionar una factoría como segundo argumento de `addRule()`. La factoría debe devolver una instancia de la clase declarada.

Los dos nombres cumplen funciones distintas: `CapacityRule::class` identifica el código PHP en el manifiesto, mientras que `app_capacity` identifica la regla en una condición del grafo. Registra todos los plugins antes de construir el motor. La construcción de este motor consume y sella el registro, y conecta las implementaciones de sus reglas con el evaluador de condiciones.

La `version` del manifiesto pertenece al plugin; `requires.execkernel` se compara con la versión del motor que tu aplicación entrega al registro. [Arquitectura y ciclo de vida de los plugins](https://docs.execkernel.org/es/extending/plugin-lifecycle/) explica ese ciclo y las comprobaciones del registro.

## Asocia una condición a una arista en PHP

El grafo del ejemplo tiene una decisión en el nodo `10` y un terminal en el nodo `20`. La arista `101`, etiquetada **Continuar con estas plazas**, los conecta. Crea la condición con el tipo que devuelve `getType()`:

```php
use ExecKernel\Domain\Graph\Condition;

$condition = new Condition('app_capacity', [
    'first' => 'adultPlaces',
    'second' => 'childPlaces',
    'capacity' => 'availablePlaces',
]);
```

Al construir el `Graph`, asigna esta condición a la arista `101`. El siguiente extracto muestra la topología y esa asociación; el [ejemplo completo](../../examples/extending/capacity-rule.php) también incorpora las etiquetas, los títulos de nodo y el contenido terminal en ambos idiomas.

```php
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Node;

$graph = new Graph(
    graphCode: 'capacity-request',
    nodesById: [10 => new Node(10), 20 => new Node(20, isTerminal: true)],
    rootNodeId: 10,
    edgesFrom: [10 => [new Edge(101, 10, 20)]],
    conditionsByEdge: [101 => [$condition]],
);
```

Registrar una regla para evaluarla no enseña una sintaxis nueva a todos los importadores. Este tutorial utiliza expresamente `Condition` y `Graph` construidos en PHP. En particular, el `RuleFactory` del importador de esquemas reconoce su vocabulario de reglas definido; instalar este plugin no añade una rama `app_capacity` a ese parser.

## Intenta la elección y trata su resultado

Con el grafo completo de la descarga, incluidos sus textos, tu aplicación puede iniciar una solicitud de tres plazas para adultos y dos para niños frente a un aforo de seis:

```php
use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;

$start = $engine->start($graph, 'es', new Context([
    'adultPlaces' => 3,
    'childPlaces' => 2,
    'availablePlaces' => 6,
]));

try {
    $result = $engine->choose($graph, $start->state, 101, 'es');
    $message = $result->payload['title'];
} catch (ForbiddenEdgeException $error) {
    $message = match ($error->reason) {
        'capacity_exceeded' => 'Reduce el número de plazas solicitadas.',
        'capacity_input_invalid' => 'Revisa las plazas y el aforo.',
        default => 'Esta elección no está disponible.',
    };
}
```

La elección aceptada llega al nodo `20`, cuyo título es **Tu solicitud cabe en el aforo**. Si la regla rechaza la elección, `choose()` lanza `ForbiddenEdgeException`; tu aplicación puede convertir el motivo en una indicación útil y conservar el estado original en el nodo `10`. La excepción tiene `ekCode: EK-SEC-NAV-002` y, para estos resultados de bloqueo, `blockedEkCode: EK-RULE-003`. Sus `details` contienen los valores o el campo aportados por la regla.

Una consulta previa normal no llama a `evaluate()` de una regla externa. Por eso, la opción de este grafo aparece como `pending`, con `enabled: true`, antes de los cuatro intentos siguientes:

| `adultPlaces` | `childPlaces` | `availablePlaces` | Resultado al elegir la arista `101` |
| --- | --- | --- | --- |
| `3` | `2` | `6` | Aceptada: caben cinco plazas; el nodo actual pasa a ser `20`. |
| `4` | `2` | `6` | Aceptada: coincide con el aforo; el nodo actual pasa a ser `20`. |
| `5` | `2` | `6` | Rechazada: `capacity_exceeded`; el nodo original sigue siendo `10`. |
| `"3"` | `2` | `6` | Rechazada: `capacity_input_invalid`, campo `adultPlaces`. |

`pending` permite que tu aplicación ofrezca un intento; no es una decisión anticipada de que las plazas caben. [Evaluación de condiciones y disponibilidad de aristas](https://docs.execkernel.org/es/execution/condition-evaluation/) desarrolla el modelo completo de disponibilidad.

La descarga [capacity-rule.php](../../examples/extending/capacity-rule.php) contiene la clase, el plugin, el grafo y los cuatro intentos. Con ese archivo junto al directorio `vendor/` de tu proyecto, `php capacity-rule.php es` imprime los resultados anteriores; `php capacity-rule.php en` utiliza la presentación y los mensajes en inglés. La aplicación del ejemplo decide los mensajes que se imprimen.

## Cuándo elegir `custom_rule`

Una regla de plugin resulta útil cuando tu aplicación PHP mantiene una implementación reutilizable, su contrato de parámetros y sus dependencias. Se ejecuta como código PHP normal en el proceso de la aplicación. El driver de sandbox utilizado por `custom_rule` no la envuelve automáticamente.

La otra vía utiliza el tipo incorporado `custom_rule` para seleccionar código fuente PHP registrado mediante un nombre de handler. Es el mecanismo presentado en [Evaluación de reglas personalizadas](https://docs.execkernel.org/es/execution/custom-rule-evaluation/): su ejemplo de **cajas completas** acepta una cantidad solo cuando llena cajas de seis sin sobrantes. Retomando ese ejemplo, el registro esencial es:

```php
$engine = (new ExecKernelFactory())->build(
    customRules: ['full_boxes' => $source],
    sandboxDriver: $driver,
);
```

Aquí, `$source` es el texto del código PHP de confianza instalado para `full_boxes`; `$driver` es la implementación de `SandboxDriverInterface` que has configurado. Una condición del grafo selecciona `rule: "custom_rule"` y `params.handler: "full_boxes"`. Si el loader utiliza una lista de handlers permitidos, incluye el nombre en `allowedCustomHandlers`. Permitir un nombre, registrar su código y configurar el driver son acciones distintas.

| Elige una regla de plugin cuando… | Elige `custom_rule` cuando… |
| --- | --- |
| Necesites una clase PHP que implemente `RuleInterface`, con un tipo como `app_capacity`. | Necesites un handler de código PHP identificado por su nombre y evaluado mediante el driver configurado. |
| La implementación deba devolver `ConditionEvaluationResult`, con tu propio motivo y detalles de rechazo. | El handler deba devolver un booleano que la regla incorporada convierte en un resultado de condición. |
| Tu aplicación gestione la clase y sus dependencias. | Tu aplicación gestione el registro del código, la lista de handlers permitidos cuando se utilice y el driver. |

El [Showcase Custom rules](https://showcase.execkernel.org/custom-rules/) demuestra la vía del handler y permite consultar su código fijo mediante **Source code**. Continúa con [Evaluación de reglas personalizadas](https://docs.execkernel.org/es/execution/custom-rule-evaluation/) para conocer sus datos y fallos, y con [Sandbox de reglas y límites de aislamiento](https://docs.execkernel.org/es/production/rule-sandboxing/) para elegir un driver. El nombre de un driver, por sí solo, no demuestra que aísle código no confiable.
