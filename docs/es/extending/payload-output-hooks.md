---
title: "Hooks de salida del payload"
description: "Añade datos de presentación a un payload, registra el hook y muestra el resultado en tu aplicación."
---

Un **hook de salida** es un componente PHP que ExecKernel llama después de preparar un payload. Recibe ese array y devuelve los datos de presentación que recibirá tu aplicación. Puedes utilizarlo para añadir un resumen, una ayuda contextual o un cálculo para una vista sin incorporar esos cálculos a la definición del grafo.

El payload sigue describiendo la posición actual de la sesión. Devolver una presentación diferente no selecciona una arista ni actualiza el contexto y el historial de la sesión. Tu aplicación se encarga de convertir los datos recibidos en una pantalla.

Retomamos el grafo `learning-path` de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). En el nodo `10`, la arista `101` ofrece una guía y la `102` ofrece práctica en el navegador cuando `practiceEnabled` es `true`. Aquí añadimos un mensaje de ayuda que indica a la persona cuántas opciones tiene disponibles.

Para instrucciones fijas, los [metadatos del nodo](https://docs.execkernel.org/es/graphs/labels-metadata-languages/) ya pueden aportar textos y `extras`. En este ejemplo resulta útil un hook porque el mensaje depende de la disponibilidad calculada para el payload actual.

## Observa qué añade el hook

Con `practiceEnabled: false`, la guía está disponible y la práctica está bloqueada. Antes del hook, estos campos seleccionados describen el nodo:

```json
{
  "type": "node",
  "node_id": 10,
  "extras": {
    "screen": "learning-choice"
  },
  "edges": [
    {
      "id": 101,
      "enabled": true
    },
    {
      "id": 102,
      "enabled": false
    }
  ]
}
```

El hook cuenta las opciones habilitadas y añade una propiedad dentro de `extras`. Estos son los mismos campos después del hook:

```json
{
  "type": "node",
  "node_id": 10,
  "extras": {
    "screen": "learning-choice",
    "learningHelp": {
      "availableChoices": 1,
      "text": "Hay 1 opción disponible. Elígela para continuar."
    }
  },
  "edges": [
    {
      "id": 101,
      "enabled": true
    },
    {
      "id": 102,
      "enabled": false
    }
  ]
}
```

Sólo se añade `extras.learningHelp`. Se conservan el valor de `screen`, el ID del nodo y la disponibilidad de las aristas. Cuando el payload actual tiene dos opciones habilitadas, el mensaje pasa a ser «Hay 2 opciones disponibles. Elige una para continuar.». El hook lee el resultado del motor; no vuelve a evaluar las condiciones.

## Implementa la transformación

Implementa `PayloadOutputHookInterface` y devuelve el payload completo desde `apply()`. Sus argumentos proporcionan el contexto necesario para preparar la vista:

| Argumento | Información disponible |
| --- | --- |
| `$graph` | El grafo cargado, incluida su identidad y sus definiciones de presentación. |
| `$state` | La instantánea de sesión utilizada para esta presentación: nodo actual, contexto e historial. |
| `$lang` | El idioma solicitado. El hook aporta sus propios textos traducidos. |
| `$payload` | El payload preparado por el motor o el resultado devuelto por un hook anterior. |

Este hook limita su trabajo a los nodos de decisión de `learning-path`. Cuenta sólo las entradas cuyo valor `enabled` es exactamente `true`, elige un mensaje en inglés o español y lo añade sin sustituir los demás datos extra:

```php
use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\SessionState;

final class HelpOutputHook implements PayloadOutputHookInterface
{
    public function apply(Graph $graph, SessionState $state, string $lang, array $payload): array
    {
        if ($graph->graphCode !== 'learning-path' || ($payload['type'] ?? null) !== 'node') {
            return $payload;
        }

        $count = count(array_filter(
            $payload['edges'],
            static fn (array $edge): bool => ($edge['enabled'] ?? false) === true,
        ));
        $message = $lang === 'es'
            ? match ($count) {
                0 => 'No hay opciones disponibles en este momento.',
                1 => 'Hay 1 opción disponible. Elígela para continuar.',
                default => "Hay {$count} opciones disponibles. Elige una para continuar.",
            }
            : match ($count) {
                0 => 'No options are currently available.',
                1 => '1 option is available. Choose it to continue.',
                default => "{$count} options are available. Choose one to continue.",
            };

        $payload['extras'] ??= [];
        if (!is_array($payload['extras']) || array_key_exists('learningHelp', $payload['extras'])) {
            throw new \RuntimeException('The learningHelp presentation key is already in use.');
        }
        $payload['extras']['learningHelp'] = [
            'availableChoices' => $count,
            'text' => $message,
        ];

        return $payload;
    }
}
```

Las comprobaciones del grafo y del payload hacen que el hook devuelva sin cambios los resultados ajenos a su función, incluidos los terminales de este grafo. Esto resulta útil cuando una instancia del motor presenta más de un grafo.

La propiedad `learningHelp` pertenece a esta extensión. Si otra parte de la aplicación ya la utiliza, el hook genera un error en lugar de sobrescribir esos datos sin avisar. Utiliza también una propiedad diferenciada para tu extensión.

`$state` forma parte de la interfaz aunque este cálculo sólo necesita el payload recibido. Otros hooks pueden leer el contexto para preparar un resumen. Mantén ese trabajo dentro de la presentación: el valor devuelto es un array de payload, no un estado de sesión que sustituya al anterior.

## Registra el hook antes de utilizar el motor

Un plugin conecta la clase del hook con el registro. En este código, `register()` añade la clase y `provides.outputs` declara esa misma clase en el manifiesto. El registro construye `HelpOutputHook` cuando el motor utiliza los hooks registrados; esta clase no necesita argumentos de constructor.

```php
use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Versioning\CompatibilityMode;

final class HelpOutputPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addOutputHook(HelpOutputHook::class);
    }

    public function boot(): void {}
}

$plugins = new PluginRegistry(
    engineVersion: '0.2.0',
    compatibilityMode: CompatibilityMode::STRICT,
);
$plugins->registerPlugin(new HelpOutputPlugin(), [
    'name' => 'learning-help',
    'version' => '1.0.0',
    'requires' => ['execkernel' => '0.2.0'],
    'provides' => ['outputs' => [HelpOutputHook::class]],
]);
```

Aquí `engineVersion: '0.2.0'` es el valor de compatibilidad que aporta tu aplicación, y el manifiesto exige ese valor exacto. `STRICT` hace que una discrepancia impida el registro. Completa el registro antes de construir el motor o cargar un grafo a través de él: utilizar sus extensiones lo sella. [Arquitectura y ciclo de vida de los plugins](https://docs.execkernel.org/es/extending/plugin-lifecycle/) explica ese ciclo y el registro de componentes con dependencias.

Para comparar el resultado, utiliza la misma sesión con un motor ordinario y otro que tenga el plugin. En este fragmento, `$graph` es el grafo `learning-path` ya cargado:

```php
use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;

$plainEngine = (new ExecKernelFactory())->build();
$engine = (new ExecKernelFactory())->build(pluginRegistry: $plugins);

$started = $plainEngine->start($graph, 'es', new Context(['practiceEnabled' => false]));
$before = $started->payload;
$after = $engine->getPayload($graph, $started->state, 'es');
```

`$after` contiene la ayuda añadida que se muestra arriba. `getPayload()` presenta la sesión existente; mantiene el estado en el nodo `10` con el mismo contexto e historial. Si la persona elige después una arista disponible, tu aplicación realiza su llamada habitual a `choose()`.

## Muestra la ayuda en tu aplicación

Tu vista puede seguir mostrando el título y las opciones. Añade un lugar para el texto de ayuda:

```html
<p id="learning-help" aria-live="polite" hidden></p>
```

La siguiente función lee la propiedad nueva, la muestra como texto y borra un mensaje anterior cuando el siguiente payload ya no contiene ayuda. Llámala cada vez que tu vista reciba un payload actualizado:

```javascript
export function renderLearningHelp(payload, element) {
  const help = payload.extras?.learningHelp;
  const text = typeof help?.text === "string" ? help.text : "";
  element.textContent = text;
  element.hidden = text === "";
}
```

```javascript
renderLearningHelp(payload, document.getElementById("learning-help"));
```

La ilustración muestra una vista posible antes y después de que la aplicación utilice los datos extra. La opción de práctica continúa deshabilitada en ambas vistas.

![Vistas ilustrativas de una aplicación en el nodo 10. Antes del hook, la guía está disponible y la práctica está bloqueada. Después del hook aparecen las mismas opciones con un mensaje de ayuda que indica que hay una opción disponible.](../../assets/extending/cards-05/help-view-es.svg)

## Conserva la coherencia entre el payload y la ejecución

ExecKernel llama a los hooks registrados en orden, después de construir el payload normal y antes de añadir la información de depuración y comprobar el tamaño final. Cada hook recibe el array devuelto por el anterior, así que asigna una responsabilidad clara a cada extensión y evita que compitan por la misma propiedad.

El motor comprueba que `type` y `node_id` sigan describiendo el nodo actual. Rechaza aristas inventadas o cambios en sus extremos, y restablece la disponibilidad de cada arista devuelta a partir de su propio cálculo. Un payload terminal no puede contener aristas de salida; las salidas terminales deben cumplir el validador de su tipo registrado. Los datos devueltos también deben poder representarse como valores declarativos simples y caber en el presupuesto del payload.

Estas comprobaciones conservan el contrato de ejecución, pero tu aplicación sigue definiendo el significado y la presentación de sus campos extra. Mantén este hook centrado en aportar texto útil. Un mensaje de ayuda no es una autorización, y ocultar una opción en la vista no cambia las condiciones del grafo.

## Ejemplo completo y un hook de presentación más amplio

El [ejemplo PHP completo](../../examples/extending/help-output-hook.php) incluye el hook, el plugin, el manifiesto, la carga del grafo y los payloads antes y después. Utiliza el autoloader de Composer de tu proyecto y espera el archivo [learning-path.json](../../examples/graphs/learning-path.json) a su lado; sus argumentos opcionales seleccionan `en` o `es` y una ruta alternativa del grafo. La pequeña [función de vista](../../examples/extending/help-view.js) puede incluirse en un módulo JavaScript de tu aplicación. Puedes comprender el resultado mostrado sin ejecutar estos archivos.

Para ver un ejemplo más amplio, abre [Chart Lab](https://showcase.execkernel.org/chart-lab/). Su `ChartPayloadHook` calcula series y estadísticas dentro de `extras.chart`; el componente de gráficos de la aplicación representa esos datos. El visor **Source code** de la demo muestra el hook y su registro mediante un plugin. El gráfico aparece porque la aplicación implementa esa vista.

Para dar a un resultado terminal su propio tipo e interpretación, continúa con [Tipos de salida terminal personalizados](https://docs.execkernel.org/es/extending/custom-terminal-outputs/).
