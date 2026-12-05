---
title: "Tipos de salida terminal personalizados"
description: "Define un contrato de salida terminal, valídalo y regístralo, e implementa la acción que muestra tu aplicación."
---

Un **tipo de salida terminal personalizado** da a un resultado un significado que tu aplicación entiende. ExecKernel reconoce el tipo mediante un validador registrado y devuelve sus datos cuando la sesión llega al terminal. Tu aplicación interpreta ese tipo e implementa la vista o la acción correspondiente.

Las [salidas terminales incorporadas](https://docs.execkernel.org/es/graphs/terminal-outputs/) cubren contenido, enlaces, destinos de navegación y la combinación de contenido con una URL. Utiliza esos tipos cuando expresen el resultado que necesitas. Un tipo propio resulta útil cuando tu aplicación necesita un contrato más específico, como un código de referencia que ofrece copiar.

Este tutorial define `copy-code`. Un grafo pequeño comienza en el nodo `10` y sigue la arista `101` hasta el terminal `20`, donde devuelve la referencia de demostración `REF-2026-A7`. Tu aplicación muestra ese código con un botón para copiarlo. El tipo identifica ese comportamiento; el botón y la operación del portapapeles son código de la aplicación.

## Define los datos y su significado

Utiliza los campos existentes de las salidas terminales para describir tu resultado. Para este tipo elegimos el siguiente contrato:

| Campo | Contrato de `copy-code` |
| --- | --- |
| `type` | Exactamente `"copy-code"`. |
| `content` | El código: entre 4 y 32 letras ASCII mayúsculas, dígitos o guiones. |
| `label` | Texto no vacío para el botón, con un máximo de 80 bytes. |
| `lang` | `"en"` o `"es"`, que identifica la salida localizada. |
| `url` y `open_behavior` | Omitidos o con valor `null`; esta acción no abre un destino. |

Estas restricciones pertenecen al tipo de este ejemplo. Permiten que el código que produce el resultado y la vista compartan el significado de los datos.

Registrar un tipo no añade campos al objeto `TerminalOutput`. Una salida del grafo utiliza `type`, `url`, `label`, `open_behavior`, `lang` y `content`, mientras que `node_id` asocia su declaración con un terminal. Las propiedades nuevas que se añadan al JSON del grafo no se convierten en propiedades de la salida recibida. Para aportar otra estructura de presentación, utiliza [un hook de salida](https://docs.execkernel.org/es/extending/payload-output-hooks/) que añada datos de tu aplicación al payload.

## Implementa un validador y un productor

El registro llama a un validador con un array de salida y sólo la acepta cuando el callback devuelve `true`. Elige ese callback a partir de `type`. Un tipo ausente o sin registrar no es válido.

`CopyCodeType::validate()` implementa el contrato anterior. El método auxiliar `output()` permite que el código PHP produzca cómodamente una declaración con ese mismo contrato:

```php
final class CopyCodeType
{
    public const TYPE = 'copy-code';

    public static function validate(array $output): bool
    {
        $allowed = array_fill_keys(
            ['node_id', 'type', 'url', 'label', 'open_behavior', 'lang', 'content'],
            true,
        );

        return array_diff_key($output, $allowed) === []
            && ($output['type'] ?? null) === self::TYPE
            && is_string($output['content'] ?? null)
            && preg_match('/\A[A-Z0-9-]{4,32}\z/D', $output['content']) === 1
            && is_string($output['label'] ?? null)
            && trim($output['label']) !== ''
            && strlen($output['label']) <= 80
            && in_array($output['lang'] ?? null, ['en', 'es'], true)
            && ($output['url'] ?? null) === null
            && ($output['open_behavior'] ?? null) === null;
    }

    public static function output(int $nodeId, string $code, string $label, string $lang): array
    {
        $output = [
            'node_id' => $nodeId,
            'type' => self::TYPE,
            'lang' => $lang,
            'content' => $code,
            'label' => $label,
        ];
        if (!self::validate($output)) {
            throw new \InvalidArgumentException('Invalid copy-code output.');
        }

        return $output;
    }
}
```

El validador acepta tanto una declaración que incluye `node_id` como una salida devuelta sin ese campo. La carga del grafo comprueba a qué terminal pertenece la declaración. Los campos estándar opcionales pueden faltar en la declaración y aparecer como `null` en el payload; por eso el validador admite ambas representaciones.

Por ejemplo, una aplicación que construya la definición del grafo en PHP puede producir su salida en español con:

```php
$output = CopyCodeType::output(20, 'REF-2026-A7', 'Copiar código', 'es');
```

El método devuelve un array; no navega por el grafo ni copia nada. La declaración JSON del siguiente apartado produce los mismos datos sin llamar a ese método.

## Declara el resultado en el grafo

El [grafo bilingüe completo](../../examples/extending/custom-output-copy-code.json) contiene los dos nodos, la arista `101`, sus textos y estas declaraciones de salida:

```json
{
  "outputs": [
    {
      "node_id": 20,
      "type": "copy-code",
      "lang": "en",
      "content": "REF-2026-A7",
      "label": "Copy code"
    },
    {
      "node_id": 20,
      "type": "copy-code",
      "lang": "es",
      "content": "REF-2026-A7",
      "label": "Copiar código"
    }
  ]
}
```

Ambos registros pertenecen al terminal `20`. El código se mantiene, mientras que `lang` y `label` aportan las dos presentaciones. Una petición en inglés selecciona el registro inglés; una petición en español selecciona el español. La selección de idioma funciona igual que en los tipos de salida incorporados.

En esta vía, el JSON produce el resultado: declara los datos que se devolverán. El validador registrado comprueba su forma y sus valores cuando tu aplicación carga el grafo.

## Registra el tipo antes de cargar el grafo

`PluginRegistry::addTerminalOutputType()` añade un nombre y un callback al registro de tipos terminales. Un plugin pequeño mantiene ese registro junto a su manifiesto. Aquí `provides.terminal_outputs` contiene el nombre del tipo; es distinto de `provides.outputs`, que declara clases de hooks de payload.

```php
use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Versioning\CompatibilityMode;

final class CopyCodePlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addTerminalOutputType(CopyCodeType::TYPE, [CopyCodeType::class, 'validate']);
    }

    public function boot(): void {}
}

$plugins = new PluginRegistry(
    engineVersion: '0.2.0',
    compatibilityMode: CompatibilityMode::STRICT,
);
$plugins->registerPlugin(new CopyCodePlugin(), [
    'name' => 'copy-code-output',
    'version' => '1.0.0',
    'requires' => ['execkernel' => '0.2.0'],
    'provides' => ['terminal_outputs' => [CopyCodeType::TYPE]],
]);
```

`engineVersion: '0.2.0'` aporta explícitamente el valor de compatibilidad del plugin, y el manifiesto exige ese valor exacto. `STRICT` hace que una discrepancia impida el registro. La versión propia del plugin, `1.0.0`, identifica la versión de esta extensión de ejemplo. [Arquitectura y ciclo de vida de los plugins](https://docs.execkernel.org/es/extending/plugin-lifecycle/) explica esas funciones por separado.

El loader debe recibir el registro para conocer `copy-code` al comprobar la declaración. Utiliza el mismo registro al construir el motor para mantener una configuración coherente de las extensiones:

```php
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;

$definition = json_decode(
    file_get_contents(__DIR__ . '/custom-output-copy-code.json'),
    true,
    512,
    JSON_THROW_ON_ERROR,
);
$graph = (new ArrayGraphLoader(
    $definition,
    pluginRegistry: $plugins,
    engineVersion: '0.2.0',
))->load('welcome-code');

$engine = (new ExecKernelFactory())->build(pluginRegistry: $plugins);
$started = $engine->start($graph, 'es');
$finished = $engine->choose($graph, $started->state, 101, 'es');
```

La carga valida las salidas declaradas antes de utilizar el grafo. La elección aceptada llega al terminal `20` y el payload incluye la salida seleccionada. Estos son los campos relevantes para la vista:

```json
{
  "type": "terminal",
  "node_id": 20,
  "title": "Tu referencia",
  "outputs": [
    {
      "type": "copy-code",
      "url": null,
      "label": "Copiar código",
      "open_behavior": null,
      "lang": "es",
      "content": "REF-2026-A7"
    }
  ]
}
```

El `node_id` del payload identifica el terminal `20`; el registro de salida ya no necesita incluirlo. Los campos estándar que no se utilizan aparecen como `null`. El código, la etiqueta y el tipo son datos que tu aplicación interpreta.

## Convierte la salida en una acción visible

Tu vista de resultados puede mostrar `payload.title` como encabezado y reservar un contenedor para las salidas personalizadas:

```html
<div id="copy-code-results"></div>
```

La función siguiente trata los registros `copy-code`. Crea un código de texto, un botón y un mensaje de estado. El manejador del clic pide al navegador que copie el código e informa del éxito sólo cuando termina esa operación. Si el portapapeles no está disponible o la petición falla, el código sigue visible para copiarlo manualmente.

```javascript
export function renderCopyCodes(payload, target, clipboard = globalThis.navigator?.clipboard) {
  target.replaceChildren();
  if (payload.type !== "terminal") return;

  for (const output of payload.outputs) {
    if (output.type !== "copy-code") continue;

    const section = document.createElement("section");
    const code = document.createElement("code");
    code.textContent = output.content;
    const button = document.createElement("button");
    button.type = "button";
    button.textContent = output.label;
    const status = document.createElement("p");
    status.setAttribute("role", "status");

    button.addEventListener("click", async () => {
      try {
        if (!clipboard?.writeText) throw new Error("Clipboard unavailable");
        await clipboard.writeText(output.content);
        status.textContent = output.lang === "es" ? "Código copiado." : "Code copied.";
      } catch {
        status.textContent = output.lang === "es"
          ? "No se pudo copiar. Selecciona y copia el código manualmente."
          : "Copying failed. Select and copy the code manually.";
      }
    });

    section.append(code, button, status);
    target.append(section);
  }
}
```

```javascript
renderCopyCodes(payload, document.getElementById("copy-code-results"));
```

La función utiliza `textContent` porque los campos de salida son texto. La disponibilidad del portapapeles depende del contexto de la página y de los permisos del navegador, así que el tratamiento del fallo forma parte de la vista. Los demás tipos de salida pueden tener sus propios manejadores en tu aplicación; esta función deja su tratamiento a esos manejadores.

La siguiente ilustración muestra los datos devueltos por ExecKernel y una vista posible de la aplicación después de un clic completado correctamente:

![Salida personalizada ilustrativa. ExecKernel devuelve el tipo copy-code con contenido REF-2026-A7 y etiqueta Copiar código. La aplicación muestra la referencia y un botón Copiar código; después de que su manejador del portapapeles termine correctamente, muestra Código copiado.](../../assets/extending/cards-05/custom-output-view-es.svg)

## Comprueba los dos extremos de la integración

Registrar un nombre no hace válido cualquier valor, y una salida válida no crea su propia interfaz.

| Situación | Consecuencia |
| --- | --- |
| El grafo contiene `copy-code` pero el loader no tiene ese tipo registrado. | La carga del grafo rechaza el tipo desconocido. |
| El código contiene minúsculas, la etiqueta está vacía o falla otra comprobación del contrato. | El validador devuelve `false` y la carga rechaza la declaración. |
| Un plugin intenta añadir un nombre de tipo existente. | El registro rechaza el duplicado. |
| Se intenta registrar una extensión después de utilizar y sellar el registro. | El registro rechaza el cambio; completa primero el registro de extensiones. |
| La aplicación no tiene un manejador de `copy-code`. | Recibe los datos, pero no ha implementado la acción de copiar. |

Cuando hay hooks de salida configurados, ExecKernel también valida las salidas terminales finales después de ejecutar esos hooks. Así, un hook puede producir una salida personalizada dinámica y utilizar el mismo contrato de tipo registrado. Un hook que cambia datos de presentación y un tipo terminal personalizado resuelven partes distintas de esa integración.

## Sigue la misma idea en QR Pass

[QR Pass](https://showcase.execkernel.org/qr-pass/) es una aplicación real del Showcase que combina ambos puntos de extensión. Introduce un nombre ficticio y completa su paso; después observa el nombre, la URL y el tipo de salida en la vista resultante.

Su `QrPassPayloadHook` lee el nombre confirmado y utiliza `QrPassType::output()` para crear una salida `qr-pass` en el terminal. `QrPassPlugin` registra tanto el hook como el validador del tipo. A continuación, la aplicación utiliza su componente `PassCard` y `QRCodeSVG` para codificar la URL recibida como un QR y mostrar el enlace asociado. Esos componentes de presentación pertenecen a la aplicación.

Abre **Source code** en la demo para examinar juntos el manifiesto, el validador, el productor, el hook y el registro. La misma [respuesta de fuentes](https://showcase.execkernel.org/qr-pass/api/source) expone esos archivos de backend y la definición del grafo. A diferencia de la declaración estática `copy-code` de esta página, el grafo de QR Pass no tiene una salida terminal declarada: el hook la produce a partir del contexto confirmado de la sesión. Su acreditación es una página de bienvenida de demostración, no una credencial de acceso.

La [receta PHP completa](../../examples/extending/custom-output-copy-code.php), el [grafo bilingüe](../../examples/extending/custom-output-copy-code.json) y la [vista JavaScript](../../examples/extending/custom-output-view.js) proporcionan el ejemplo más pequeño de esta página. El archivo PHP utiliza el autoloader de Composer de tu proyecto y espera el grafo a su lado; sus argumentos opcionales seleccionan `en` o `es` y otra ruta del grafo. Mantén alineados el validador, la declaración del grafo y el manejador de tu aplicación cuando adaptes el tipo.
