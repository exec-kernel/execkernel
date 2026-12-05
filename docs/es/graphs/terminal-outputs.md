---
title: "Salidas terminales"
description: "Declara contenido, enlaces y destinos de navegación en un terminal, y utiliza las salidas devueltas en tu aplicación."
---

Una **salida terminal** describe información que tu aplicación puede utilizar al terminar un grafo: contenido para mostrar, un enlace que ofrecer o un destino que abrir. Asocias la salida con un nodo terminal y ExecKernel la incluye en el payload cuando la sesión llega a ese nodo.

El terminal determina dónde termina la navegación. Sus salidas describen qué recibe allí la aplicación. Un terminal puede tener varias salidas o ninguna, y también puede tener su propio título y descripción mediante los [metadatos de nodo](https://docs.execkernel.org/es/graphs/labels-metadata-languages/).

Utilizaremos el grafo de elección de aprendizaje presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). La arista `101` selecciona la guía y llega al terminal `20`. La arista `102` selecciona la práctica en el navegador y llega al terminal `30` cuando `practiceEnabled` es `true`. La [definición completa](../../examples/graphs/learning-path.json) contiene ambos resultados.

## Elegir qué debe recibir la aplicación

ExecKernel incluye cuatro tipos de salida:

| Tipo | Datos de resultado obligatorios | Cómo puede utilizarlos tu aplicación |
| --- | --- | --- |
| `content` | `content` | Mostrar un mensaje u otro contenido devuelto. |
| `url` | `url` | Ofrecer un enlace que la persona pueda decidir abrir. |
| `redirect` | `url` | Navegar al destino devuelto según el flujo de la aplicación. |
| `mixed` | `content` y `url` | Presentar contenido y un destino relacionado a partir de una sola salida. |

`content` y `url` deben contener cadenas no vacías cuando el tipo los exige. El tipo indica a la aplicación cómo interpretar el resultado. Tu aplicación construye la interfaz y realiza la navegación que corresponda.

`label` puede proporcionar el texto de un enlace o una acción. Es opcional; la aplicación puede aportar su propio texto si falta. `open_behavior` es otro campo opcional que transporta una preferencia de apertura. La aplicación decide cómo aplicar esa preferencia.

## Añadir un mensaje y un enlace a la guía

El terminal de la guía declara dos salidas en español, en el orden en que las recibirá la aplicación:

```json
{
  "outputs": [
    {
      "node_id": 20,
      "type": "content",
      "lang": "es",
      "content": "Lee la guía a tu ritmo."
    },
    {
      "node_id": 20,
      "type": "url",
      "lang": "es",
      "url": "https://example.org/learning/guide",
      "label": "Abrir la guía"
    }
  ]
}
```

`node_id` vincula ambos registros con el terminal `20`. El primero proporciona la instrucción; el segundo, un destino y el texto de la acción. La URL utiliza example.org para ilustrar un destino: sustitúyela por una ruta real de tu aplicación.

Para obtener ese resultado, la aplicación solicita la arista `101`. En este fragmento, `$graph` es el ejemplo cargado, `$engine` es el motor configurado y `$state` es una sesión situada en el nodo raíz `10`:

```php
$finished = $engine->choose($graph, $state, 101, 'es');
$outputs = $finished->payload['outputs'];
```

La elección aceptada sitúa el estado devuelto en el terminal `20`. El payload contiene sus metadatos y las salidas seleccionadas. Este extracto muestra los campos pertinentes para la vista y omite los campos que no utilizamos:

```json
{
  "type": "terminal",
  "node_id": 20,
  "title": "Guía seleccionada",
  "outputs": [
    {
      "type": "content",
      "lang": "es",
      "content": "Lee la guía a tu ritmo."
    },
    {
      "type": "url",
      "lang": "es",
      "url": "https://example.org/learning/guide",
      "label": "Abrir la guía"
    }
  ]
}
```

La aplicación puede colocar el título sobre el resultado, mostrar el contenido como párrafo y convertir la URL en un enlace «Abrir la guía». Gestiona el clic de la persona mediante su código habitual de navegación.

## Devolver un destino de navegación

El terminal `30` declara una salida `redirect`:

```json
{
  "outputs": [
    {
      "node_id": 30,
      "type": "redirect",
      "url": "https://example.org/learning/practice"
    }
  ]
}
```

Después de que la aplicación solicite correctamente la arista `102`, el payload resultante contiene ese destino. La aplicación puede utilizarlo para pasar a su pantalla de práctica. ExecKernel devuelve la instrucción como datos; la navegación se produce cuando el código de la aplicación actúa sobre ellos.

Este registro omite `lang`, por lo que su salida es independiente del idioma. El payload devuelve `lang: null` y el mismo destino puede acompañar al título del terminal en inglés o en español.

Las vistas siguientes ilustran la diferencia entre ofrecer un enlace y utilizar un destino de navegación:

![Comportamiento ilustrativo de la aplicación. En el terminal 20, content aporta un párrafo y url aporta un enlace Abrir la guía. En el terminal 30, redirect aporta el destino de práctica y la aplicación realiza la navegación.](../../assets/graphs/cards-03/terminal-use-es.svg)

## Combinar contenido y destino

Si un mensaje y una URL pertenecen a un mismo resultado, `mixed` reúne ambos en un solo registro. Por ejemplo, este registro puede sustituir las dos salidas en español del terminal `20`:

```json
{
  "node_id": 20,
  "type": "mixed",
  "lang": "es",
  "content": "Lee la guía a tu ritmo.",
  "url": "https://example.org/learning/guide",
  "label": "Abrir la guía"
}
```

El payload del terminal contiene entonces una salida con `type: "mixed"` y esos campos de contenido y URL. La aplicación puede presentarlos juntos en una tarjeta de resultado. Los registros `content` y `url` separados también son válidos cuando la aplicación deba tratarlos de forma independiente.

## Orden y selección de idioma

Dentro de un terminal, las salidas seleccionadas conservan el orden de declaración. En el ejemplo completo, solicitar inglés en el terminal `20` devuelve su contenido en inglés seguido de su URL en inglés; solicitar español devuelve «Lee la guía a tu ritmo.» seguido de «Abrir la guía».

La selección de idioma se aplica al **grupo de salidas traducidas** del terminal. ExecKernel utiliza el idioma solicitado si existe ese grupo; en caso contrario, el idioma predeterminado del grafo si está presente; y, por último, el primer idioma disponible. Las salidas sin idioma se incluyen junto al grupo seleccionado, en sus posiciones originales.

Esto tiene una consecuencia práctica para las traducciones incompletas. Si declaras el contenido en español del terminal `20` pero omites su URL en español, una petición en español devuelve únicamente ese contenido. No añade la URL inglesa para completar el grupo. Declara las salidas necesarias para cada idioma que ofrece tu aplicación. [Etiquetas, metadatos e idiomas](https://docs.execkernel.org/es/graphs/labels-metadata-languages/) explica la comprobación independiente de que el idioma solicitado esté permitido.

## Terminar sin una salida

Si eliminas las salidas de la guía, la arista `101` sigue terminando en el nodo `20`. Su payload tiene `type: "terminal"` y `outputs: []`; los metadatos del nodo pueden seguir describiendo el resultado.

Tu aplicación debe reconocer la finalización por el tipo terminal. Puede presentar esos metadatos o su propia vista de finalización aunque no tenga ninguna salida que procesar.

En [Terminal outputs](https://showcase.execkernel.org/terminal-outputs/), elige un tipo de salida y compara el resultado con el payload del SDK. Utiliza **Reset** (**Reiniciar** en español) para probar otro tipo y **EN/ES** para observar la presentación por idioma. La demo mantiene la navegación bajo tu control: solo abre un destino cuando decides hacerlo.

Para consultar la estructura devuelta completa, utiliza [Payloads de nodo y terminal](https://docs.execkernel.org/es/reference/node-terminal-payloads/). Si necesitas introducir un tipo propio de tu aplicación, continúa con [Tipos de salida terminal personalizados](https://docs.execkernel.org/es/extending/custom-terminal-outputs/).
