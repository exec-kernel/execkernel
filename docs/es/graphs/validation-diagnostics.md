---
title: "Validación y diagnóstico de grafos"
description: "Localiza una referencia incorrecta, corrige la definición y valídala antes de que tu aplicación la utilice."
---

La validación comprueba que una definición permita construir un grafo utilizable: que exista su raíz, que las referencias conecten los registros correspondientes y que los nodos, las condiciones y las salidas cumplan los contratos admitidos. Conviene validarla cada vez que cambia, antes de que tu aplicación ponga esa versión a disposición de las personas. En ese momento resulta más sencillo corregir una definición rechazada que cuando alguien ya está intentando recorrerla.

Los loaders validan la definición mientras construyen un `Graph`. La CLI permite comprobarla antes, durante su edición o publicación, y obtener un diagnóstico sin iniciar una sesión.

## Localizar el destino inexistente

Retomamos el grafo de elección de aprendizaje presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). El nodo `10` pregunta cómo quiere aprender la persona. La arista `101` lleva a la guía, en el terminal `20`; la arista `102` lleva a la práctica, en el terminal `30`, cuando `practiceEnabled` vale `true`.

En esta [copia con un error introducido a propósito](../../examples/graphs/learning-path-invalid.json), la segunda arista apunta a `300`:

```json
{
  "id": 102,
  "from": 10,
  "to": 300
}
```

Es un extracto de `edges`, no una definición completa. Los registros de nodos siguen conteniendo únicamente `10`, `20` y `30`. JSON puede representar ese número sin problema, pero el motor no puede navegar a un nodo que el grafo no define.

Desde la carpeta de tu proyecto, comprueba el archivo descargado con la CLI instalada:

```bash
vendor/bin/execkernel validate learning-path-invalid.json --json
```

`validate` solicita una validación estricta de la definición. `--json` devuelve información estructurada que puede leer un editor o un paso de publicación. El comando termina con código de salida `1`. Estos son los campos relevantes de su respuesta:

```json
{
  "ok": false,
  "error": {
    "ek_code": "EK-SEC-LOD-001",
    "severity": "fatal",
    "message": "Edge con referencias inválidas.",
    "context": {
      "edge_id": 102,
      "from": 10,
      "to": 300,
      "validation_ek_code": "EK-GRAPH-010"
    }
  }
}
```

El mensaje indica que una arista tiene referencias incorrectas. En este camino de carga, `EK-SEC-LOD-001` comunica el rechazo de la estructura del grafo; `validation_ek_code` conserva el código de la comprobación de referencias que lo originó, `EK-GRAPH-010`. Guarda ambos al registrar el diagnóstico. El contexto permite localizar el cambio necesario: busca la arista `102` y compara sus extremos con los identificadores de los nodos.

En este caso, `from: 10` es válido y `to: 300` no lo es. Cambiar una etiqueta solo modificaría lo que muestra tu aplicación; el destino seguiría siendo incorrecto.

## Corregir la referencia y volver a comprobar

El destino previsto ya existe como terminal `30`. Sustituye el registro de la arista por este:

```json
{
  "id": 102,
  "from": 10,
  "to": 30
}
```

La arista conserva su identidad, por lo que su etiqueta y su condición siguen asociadas a la arista `102`. Solo cambia el destino.

Después de guardar la corrección, ejecuta de nuevo el mismo comando:

```bash
vendor/bin/execkernel validate learning-path-invalid.json --json
```

Ahora termina con código de salida `0`. Estos campos de la respuesta muestran qué se ha aceptado:

```json
{
  "ok": true,
  "summary": {
    "nodes": 3,
    "edges": 2,
    "terminal_nodes": 2,
    "warnings": 0
  },
  "data": {
    "warnings": []
  }
}
```

También puedes consultar la [definición completa corregida](../../examples/graphs/learning-path.json). En tu paso de publicación, un código de salida distinto de cero debería impedir que se utilice la definición modificada y devolver el diagnóstico a quien la esté editando. Tras una comprobación correcta, tu aplicación puede cargar la definición aceptada mediante su [loader o repositorio de grafos](https://docs.execkernel.org/es/graphs/loaders-repositories/).

La validación se detiene cuando una regla rechaza la definición. Corrige el problema indicado y repite la comprobación: la siguiente ejecución puede mostrar otro error al que la primera no llegó.

## Elegir el diagnóstico según lo que necesitas comprobar

Las referencias válidas son una parte de una definición coherente. Las comprobaciones también abarcan, por ejemplo, los identificadores duplicados, la ausencia de raíz, los registros de presentación asociados a elementos inexistentes, los parámetros de reglas incorrectos y las estructuras que no ofrecen un recorrido utilizable hasta un terminal.

Elige la operación de la CLI según la pregunta que quieras resolver:

| Operación | Qué permite comprobar |
| --- | --- |
| `validate graph.json --json` | Si la definición supera la validación estricta antes de ponerla en uso. |
| `lint graph.json --json` | Qué advertencias estáticas adicionales merecen atención durante la edición. Una respuesta correcta puede contener advertencias. |
| `explain graph.json --lang=es --json` | Si los nodos, destinos, etiquetas y condiciones cargados describen el grafo que querías escribir. |

En el ejemplo corregido, `explain` sitúa la arista `102` bajo el nodo `10`, con destino `30` y la condición sobre `practiceEnabled`. Esto ayuda cuando el archivo es válido, pero una opción parece llevar a un lugar equivocado. La operación describe la definición; no evalúa esa condición para la sesión de una persona concreta.

Lee `data.warnings` además de `ok`. Las advertencias incluyen un mensaje y pueden aportar una regla y un contexto. La política de publicación de tu aplicación puede exigir que quien edita el grafo las resuelva o revise, aunque el comando termine correctamente. Mantén `validate` como comprobación de aceptación; una respuesta de `lint` o `explain` que parezca correcta no la sustituye.

## Lo que sigue decidiendo tu aplicación

La validación puede comprobar que la arista `102` tiene un destino existente y una condición admitida. No puede decidir si una persona debe tener acceso a la práctica, si la guía contiene el material adecuado o si la pantalla final de tu aplicación responde al proceso previsto.

Comprueba esos requisitos con contextos representativos de tu aplicación y con las opciones y salidas terminales que se obtengan. En este ejemplo, eso incluye revisar la experiencia con `practiceEnabled` tanto a `true` como a `false`. La validación estructural proporciona una definición coherente sobre la que realizar esa comprobación en la aplicación.
