---
title: "Tu primer grafo"
description: "Aprende a definir un grafo en JSON, añadir una condición y preparar su ejecución en local o mediante la API."
---

En ExecKernel, un grafo es la definición de un proceso: sus pasos, las transiciones entre ellos y las condiciones que permiten avanzar. Una sesión guarda el progreso de una ejecución concreta de ese proceso. En esta página aprenderás a construir esa definición en JSON y a añadir los textos y resultados que podrá utilizar tu aplicación.

Para hacerlo, retomaremos el ejemplo de elección de entrega presentado en [¿Qué es ExecKernel?](overview.md): una tienda ofrece recogida o entrega a domicilio, y esta última depende de que haya cobertura para la dirección indicada. Usaremos esa decisión para aprender a representar caminos alternativos y una condición. El grafo resultante podrá ejecutarse con cualquiera de las integraciones que explican los siguientes inicios rápidos.

Puedes seguir la explicación sin tener ningún servicio en marcha. Si ya has completado [Instalación y requisitos](installation.md), también podrás validar el archivo terminado con la herramienta de línea de comandos del paquete PHP.

## Define los caminos posibles

El grafo tiene tres nodos: una pregunta inicial y dos resultados posibles. Un nodo representa una posición dentro del proceso. Una arista conecta una posición con la siguiente e identifica una transición que la aplicación puede solicitar.

![La raíz es el nodo 1. La arista 10 lleva a la recogida, en el nodo terminal 2. La arista 20 lleva a la entrega a domicilio, en el nodo terminal 3, y exige que delivery_available sea true. Los identificadores de arista representan las elecciones; los de nodo, sus destinos.](../../assets/getting-started/first-graph-es.svg)

Para comunicar una elección, la aplicación envía el **identificador de la arista**. Por ejemplo, elegir la arista `10` lleva la sesión del nodo `1` al nodo `2`. El nodo `2` es el destino, no el valor que hay que enviar como elección.

Podemos expresar esta estructura en JSON:

```json
{
  "graph_code": "delivery-options",
  "graph_id": 1001,
  "root_node_id": 1,
  "nodes": [
    {"id": 1, "is_terminal": false},
    {"id": 2, "is_terminal": true},
    {"id": 3, "is_terminal": true}
  ],
  "edges": [
    {"id": 10, "from": 1, "to": 2},
    {"id": 20, "from": 1, "to": 3}
  ]
}
```

El campo `graph_code` es el nombre con el que tu aplicación solicitará este grafo. El identificador numérico adicional, `graph_id`, permite registrar la misma definición en el catálogo de la API HTTP. Ninguno de los dos identifica a un cliente ni a una sesión.

El campo `root_node_id` indica expresamente dónde empieza la ejecución. Los nodos `2` y `3` llevan `is_terminal: true` porque la navegación termina en ellos; no tienen aristas de salida. Los números son identificadores que eliges tú: son las conexiones de `edges` las que determinan el recorrido.

## Añade los textos que mostrará la aplicación

La estructura indica al motor por dónde puede avanzar, pero todavía no explica al cliente qué significa cada opción. ExecKernel guarda el texto de una elección en una **etiqueta** de arista, y los textos asociados a un nodo en sus **metadatos**.

Los siguientes campos se añaden al mismo objeto JSON, junto a `nodes` y `edges`. Estos fragmentos muestran los textos en español; el archivo completo que encontrarás más abajo incluye también los textos en inglés.

```json
"default_lang": "en",
"allowed_langs": ["en", "es"],
"labels": [
  {"edge_id": 10, "lang": "es", "text": "Recoger en tienda"},
  {"edge_id": 20, "lang": "es", "text": "Entrega a domicilio"}
],
"metadata": [
  {"node_id": 1, "lang": "es", "title": "¿Cómo quieres recibir tu pedido?"},
  {"node_id": 2, "lang": "es", "title": "Recogida seleccionada"},
  {"node_id": 3, "lang": "es", "title": "Entrega a domicilio seleccionada"}
]
```

El grafo declara el inglés como idioma predeterminado mediante `default_lang` e incluye inglés y español en `allowed_langs`. La definición completa contiene textos para ambos.

Fíjate en el identificador de cada entrada. La etiqueta pertenece a una arista porque describe una elección; el título pertenece a un nodo porque describe el paso o el resultado actual. El motor incluye en su respuesta los textos del idioma solicitado. Tu aplicación decide cómo presentarlos: mediante botones, un selector u otra interfaz.

## Condiciona la entrega a los datos del pedido

No hace falta crear un grafo distinto para cada dirección. La aplicación proporciona los datos de cada ejecución mediante el **contexto**, al iniciar una sesión o al avanzar por ella. En este caso, el contexto incluye un booleano llamado `delivery_available`, calculado por la propia aplicación al comprobar la zona de reparto.

Añade esta condición a la arista `20`:

```json
"conditions": [
  {
    "edge_id": 20,
    "rule": "context_value",
    "params": {
      "key": "delivery_available",
      "operator": "==",
      "value": true
    }
  }
]
```

La regla incorporada `context_value` compara un dato del contexto con el valor indicado en la condición. Aquí exige el booleano `true`; la cadena `"true"` es un valor diferente. Si `delivery_available` vale `false`, la entrega a domicilio queda bloqueada y la recogida sigue disponible.

La condición controla si se puede recorrer una arista; no ordena recorrerla automáticamente. Aunque las dos opciones estén disponibles, la aplicación debe solicitar la que haya elegido el cliente. ExecKernel comprueba esa petición antes de cambiar la sesión.

El grafo no consulta una dirección ni contacta con un transportista. En tu aplicación, calcula `delivery_available` a partir de datos fiables del pedido, en lugar de aceptar que el cliente declare por su cuenta que una opción restringida está disponible.

## Define qué devuelve cada terminal

Al llegar a un terminal, el motor puede devolver contenido para la aplicación. En este ejemplo, cada terminal incluye una instrucción breve:

```json
"outputs": [
  {
    "node_id": 2,
    "type": "content",
    "lang": "es",
    "content": "Trae el número de pedido cuando vengas a recogerlo."
  },
  {
    "node_id": 3,
    "type": "content",
    "lang": "es",
    "content": "Confirma la dirección de entrega de tu pedido."
  }
]
```

Una salida de tipo `content` contiene una cadena de contenido. Aquí utilizamos texto plano para que la aplicación pueda mostrar el mensaje debajo del título del terminal. La salida no reserva existencias, organiza el envío ni actualiza el pedido por sí misma: esas operaciones corresponden a tu aplicación.

El título y la salida cumplen funciones distintas. «Recogida seleccionada» identifica el resultado; la salida explica al cliente qué debe hacer después.

## Utiliza la definición completa

Guarda el [grafo bilingüe completo](../../examples/getting-started/delivery-options.json) como `graphs/delivery-options.json` dentro de tu proyecto. El archivo contiene ambos idiomas, por lo que cambiar el idioma solicitado no requiere otro grafo.

<details>
<summary>Archivo delivery-options.json completo</summary>

```json
{
  "graph_code": "delivery-options",
  "graph_id": 1001,
  "root_node_id": 1,
  "default_lang": "en",
  "allowed_langs": ["en","es"],
  "nodes": [
    {"id":1,"is_terminal":false},
    {"id":2,"is_terminal":true},
    {"id":3,"is_terminal":true}
  ],
  "edges": [
    {"id":10,"from":1,"to":2},
    {"id":20,"from":1,"to":3}
  ],
  "labels": [
    {"edge_id":10,"lang":"en","text":"Collect from store"},
    {"edge_id":10,"lang":"es","text":"Recoger en tienda"},
    {"edge_id":20,"lang":"en","text":"Home delivery"},
    {"edge_id":20,"lang":"es","text":"Entrega a domicilio"}
  ],
  "metadata": [
    {"node_id":1,"lang":"en","title":"How would you like to receive your order?"},
    {"node_id":1,"lang":"es","title":"¿Cómo quieres recibir tu pedido?"},
    {"node_id":2,"lang":"en","title":"Collection selected"},
    {"node_id":2,"lang":"es","title":"Recogida seleccionada"},
    {"node_id":3,"lang":"en","title":"Home delivery selected"},
    {"node_id":3,"lang":"es","title":"Entrega a domicilio seleccionada"}
  ],
  "conditions": [
    {"edge_id":20,"rule":"context_value","params":{"key":"delivery_available","operator":"==","value":true}}
  ],
  "outputs": [
    {"node_id":2,"type":"content","lang":"en","content":"Bring your order number when you collect your order."},
    {"node_id":2,"type":"content","lang":"es","content":"Trae el número de pedido cuando vengas a recogerlo."},
    {"node_id":3,"type":"content","lang":"en","content":"Confirm the delivery address for your order."},
    {"node_id":3,"type":"content","lang":"es","content":"Confirma la dirección de entrega de tu pedido."}
  ]
}
```

</details>

Si has instalado el paquete PHP, ejecuta este comando desde el directorio de tu proyecto:

```bash
vendor/bin/execkernel validate graphs/delivery-options.json
```

Para esta definición, el resumen indica tres nodos, dos aristas, dos nodos terminales y ninguna advertencia. La validación comprueba la definición; no inicia una sesión ni elige una forma de entrega.

Ya tienes una definición lista para utilizar. Continúa con [Inicio rápido con PHP local](local-php-quickstart.md) para ejecutarla dentro de una aplicación PHP, o con [Inicio rápido con la API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/) para ofrecerla como servicio.

Si quieres explorar la idea de forma interactiva, abre [Context and conditions en el Showcase](https://showcase.execkernel.org/context-conditions/). Cambia los valores de contexto y observa cómo varían las opciones disponibles sin que cambien las conexiones del grafo. La demo utiliza su propio ejemplo y complementa la definición que acabas de construir.
