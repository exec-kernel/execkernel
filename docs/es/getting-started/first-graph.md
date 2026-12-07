---
title: "Tu primer grafo"
description: "Define el ejemplo de entrega utilizado en todos los inicios rápidos."
---

Vamos a definir el proceso de entrega presentado en [¿Qué es ExecKernel?](overview.md). Una tienda ofrece recogida en tienda o entrega a domicilio, y esta última solo es posible en las direcciones a las que presta servicio. Todos los inicios rápidos utilizan este mismo grafo: una pregunta, dos resultados y una regla.

![El nodo raíz 1 se bifurca a través de la arista 10 hacia la recogida (terminal 2) o de la arista 20 hacia la entrega a domicilio (terminal 3). La segunda arista requiere que delivery_available sea true.](https://docs.execkernel.org/docs-assets/getting-started/first-graph-es.svg)

Cuando un cliente elige una opción, tu aplicación envía el identificador de la **arista**. El motor determina el destino.

## La definición

Guarda esta definición como `graphs/delivery-options.json` o [descarga el archivo JSON](https://docs.execkernel.org/examples/getting-started/delivery-options.json).

```json
{
  "graph_code": "delivery-options",
  "graph_id": 1001,
  "root_node_id": 1,
  "default_lang": "en",
  "allowed_langs": ["en"],
  "nodes": [
    {"id": 1, "is_terminal": false},
    {"id": 2, "is_terminal": true},
    {"id": 3, "is_terminal": true}
  ],
  "edges": [
    {"id": 10, "from": 1, "to": 2},
    {"id": 20, "from": 1, "to": 3}
  ],
  "labels": [
    {"edge_id": 10, "lang": "en", "text": "Collect from store"},
    {"edge_id": 20, "lang": "en", "text": "Home delivery"}
  ],
  "metadata": [
    {"node_id": 1, "lang": "en", "title": "How would you like to receive your order?"},
    {"node_id": 2, "lang": "en", "title": "Collection selected"},
    {"node_id": 3, "lang": "en", "title": "Home delivery selected"}
  ],
  "conditions": [
    {"edge_id": 20, "rule": "context_value", "params": {"key": "delivery_available", "operator": "==", "value": true}}
  ],
  "outputs": [
    {"node_id": 2, "type": "content", "lang": "en", "content": "Bring your order number when you collect your order."},
    {"node_id": 3, "type": "content", "lang": "en", "content": "Confirm the delivery address for your order."}
  ]
}
```

Las primeras claves identifican el grafo: tu aplicación puede seleccionarlo por `graph_code` o, en la API HTTP, por su `graph_id` numérico. `nodes` y `edges` describen la estructura.

El texto se mantiene separado de la estructura. `labels` da nombre a cada opción, `metadata` proporciona un título a cada paso y `outputs` contiene lo que se devuelve al llegar a un nodo terminal. Para añadir un idioma, inclúyelo en `allowed_langs` y añade sus entradas a esas tres listas.

Por último, `conditions` vincula la regla de entrega a la arista `20`. La comparación es estricta respecto a los tipos, por lo que la cadena `"true"` no cumplirá la condición. Tu servidor debe calcular este valor a partir de datos de confianza.

## Validar el grafo

Con el paquete PHP de [Instalación](installation.md) disponible, utiliza la herramienta de línea de comandos para comprobarlo:

```bash
vendor/bin/execkernel validate graphs/delivery-options.json
```

```text
VALIDATE summary:
  nodes: 3
  edges: 2
  terminal_nodes: 2
  warnings: 0
Warnings: 0
```

La validación solo inspecciona la definición; no se crea ninguna sesión. A continuación, [ejecuta el grafo en PHP](local-php-quickstart.md) o arranca la [API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/) si quieres utilizar otro lenguaje.
