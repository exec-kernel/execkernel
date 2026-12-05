---
title: "Technical Support · Caso de estudio"
description: "Sigue dos diagnósticos de Technical Support para entender cómo los datos del backend condicionan el recorrido, cómo se recupera el caso y qué presenta la aplicación."
---

Un asistente de diagnóstico combina observaciones con preguntas y acciones que ayudan a decidir el siguiente paso. ExecKernel puede representar ese recorrido y comprobar qué elecciones permiten los datos disponibles. Tu aplicación obtiene las observaciones, presenta las instrucciones y conserva la relación entre la persona y su caso.

[Technical Support](https://showcase.execkernel.org/support/) aplica ese diseño a una conexión de internet. Su interfaz parece una conversación con un servicio técnico: eliges una incidencia, confirmas pasos y recibes un resultado. Las observaciones proceden de escenarios preparados en el backend. Las comprobaciones, la reconexión y la derivación son acciones simuladas.

## Compara dos diagnósticos con el mismo comienzo

Abre la demo y elige **Portátil sin Wi-Fi**. Sigue estas opciones:

1. **Solo falla un dispositivo**.
2. **El Wi-Fi está desconectado**.
3. **Reconectar y comprobar**.
4. **La prueba de conexión es correcta**.

La aplicación termina con **Conexión restablecida**. El recorrido confirmado contiene las aristas `101`, `201`, `211` y `501`.

Inicia un **Nuevo diagnóstico** y elige **Incidencia persistente de dispositivo**. Repite los tres primeros pasos. Ahora la prueba correcta está bloqueada y puedes elegir **La conexión sigue fallando; derivar**, arista `504`. El resultado es **Derivado a soporte técnico**.

Los dos escenarios tienen las mismas observaciones salvo el resultado de la comprobación final:

| Dato del contexto | Portátil sin Wi-Fi | Incidencia persistente |
| --- | --- | --- |
| `scope` | `"device"` | `"device"` |
| `wifi_connected` | `false` | `false` |
| `connection_restored` | `true` | `false` |

Aquí retomamos el concepto de [contexto de sesión](https://docs.execkernel.org/es/concepts/context-state-history/): son los valores que el motor utiliza para evaluar las elecciones. En esta demo ya están preparados al iniciar el caso. Pulsar «Reconectar y comprobar» avanza hasta el paso que utiliza `connection_restored`; no ejecuta una prueba de red ni modifica ese valor.

![Subgrafo de Technical Support: los dos casos comparten los nodos 10, 20, 21 y 50. En 50, connection_restored true permite la arista 501 hasta el terminal 90; false permite la 504 hasta el terminal 93.](../../assets/examples/cards-10/support-diagnosis-es.svg)

El dibujo selecciona las dos salidas que estamos comparando. El [grafo completo](https://docs.execkernel.org/examples/showcase/support-graph.json) también permite derivar antes o intentar repetir un diagnóstico. Puedes consultar los [datos de los siete escenarios](https://docs.execkernel.org/examples/showcase/support-scenarios.json) para comprobar qué observaciones aporta cada uno.

### Lee el resultado junto al recorrido

La conversación muestra las elecciones confirmadas y, al final, el título y el contenido del terminal. El panel lateral presenta observaciones deducidas de las aristas ya recorridas. Por eso una comprobación todavía no visitada aparece como «Sin comprobar», aunque el escenario contenga su dato desde el principio.

![Captura real del caso Portátil sin Wi-Fi: cuatro elecciones confirmadas, conectividad correcta y resultado Conexión restablecida. Wi-Fi conserva la observación Desconectado del paso en que se comprobó.](../../assets/examples/cards-10/support-wifi-reconnect-es.png)

El estado de Wi-Fi sigue mostrando «Desconectado» porque describe aquella observación del recorrido. La comprobación de conectividad posterior aparece por separado. La aplicación está explicando un diagnóstico, no mostrando telemetría actualizada de un dispositivo.

![Captura real del caso Incidencia persistente de dispositivo: los mismos tres primeros pasos llevan a una prueba fallida y al resultado Derivado a soporte técnico.](../../assets/examples/cards-10/support-device-persistent-es.png)

## Del dato del backend a una opción disponible

El navegador inicia el caso enviando el identificador de escenario y el idioma. El backend Node.js busca ese escenario en sus datos y entrega sus observaciones al SDK:

```typescript
const session = await this.engine(lang).startSession({
  ...scenario.facts,
  scenario_id: scenario.id,
});
```

Este fragmento pertenece a `CaseService.start()`, en `demos/technical-support/backend/src/case-service.ts`. `scenario` es el escenario que el backend acaba de validar. `this.engine(lang)` construye un cliente del SDK JavaScript configurado para el grafo `technical-support` y para la API remota.

Retomamos la integración del [SDK JavaScript y TypeScript](https://docs.execkernel.org/es/integration/javascript-typescript-sdk/): el SDK envía operaciones HTTP y la API ejecuta el motor. La credencial de servicio permanece en el backend. El navegador no envía un contexto libre ni decide si el router está conectado.

En el nodo de verificación, las condiciones del grafo relacionan cada salida con una observación concreta. Este es el fragmento correspondiente a las dos aristas comparadas:

```json
[
  {
    "edge_id": 501,
    "rule": "context_value",
    "params": {
      "key": "connection_restored",
      "operator": "==",
      "value": true
    }
  },
  {
    "edge_id": 504,
    "rule": "context_value",
    "params": {
      "key": "connection_restored",
      "operator": "==",
      "value": false
    }
  }
]
```

El motor evalúa esas condiciones y devuelve la disponibilidad de las opciones dentro del **payload**, los datos con los que tu aplicación presenta el paso actual. Retomamos así la separación entre datos de presentación e interfaz explicada en [Payloads y presentación](https://docs.execkernel.org/es/concepts/payloads-presentation/). La aplicación utiliza ese resultado para activar sus controles. Su función `selectable()`, en `frontend/src/api.ts`, admite una opción cuando está disponible y no aparece desactivada:

```typescript
export const selectable = (e: Edge) =>
  e.availability === 'available' && e.enabled !== false;
```

La función interpreta el payload; no vuelve a implementar las condiciones del diagnóstico. Al pulsar una opción, el backend solicita la elección al motor, que vuelve a comprobarla. Esta separación permite que los botones, el recorrido y el resultado respondan a la misma decisión.

## Conservar el caso cuando el motor está en otro servicio

La aplicación coordina tres piezas:

| Pieza | Qué conserva o hace |
| --- | --- |
| Navegador | Presenta el caso recibido y envía `caseId`, `revision`, `edgeId` e idioma al backend. |
| Backend Node.js y su SQLite | Comprueban a qué visitante pertenece el caso, relacionan su identificador con la sesión remota y registran operaciones cuyo resultado debe verificarse. |
| API de ExecKernel | Ejecuta el grafo y conserva la sesión del motor, con su contexto y recorrido. |

`caseId` es la referencia de la aplicación. La sesión remota tiene otro identificador, guardado en la asociación del backend y no expuesto por la vista del caso. La `revision` identifica el estado que estaba viendo la interfaz; si otra operación lo ha cambiado, el backend rechaza una elección basada en la revisión anterior.

Para continuar un caso conocido, el backend restaura primero su sesión. Este fragmento resume el camino de una elección correcta dentro de `CaseService`, después de comprobar pertenencia, revisión y estado de recuperación:

```typescript
const session = await this.engine(lang).restoreSession(row.engine_id);
await session.selectEdge(edgeId);
const actual = await this.engine(lang).restoreSession(row.engine_id);
```

`row` es la asociación persistida del caso; `edgeId` identifica la opción seleccionada. La última lectura obtiene el estado confirmado y su presentación en el idioma solicitado. Con ese resultado, el backend prepara la vista que sustituye a la anterior.

Puedes observar la recuperación sin provocar ningún fallo: termina uno de los diagnósticos y recarga la página. Mientras siga vigente el espacio del visitante, la aplicación lee la asociación guardada, recupera la sesión remota y vuelve a mostrar el mismo resultado y recorrido.

Una respuesta perdida necesita más cuidado. La aplicación registra que había una elección en curso y consulta el estado remoto. Si puede confirmar el avance, actualiza la pantalla. Si encuentra la misma revisión, conserva la incertidumbre y bloquea nuevas elecciones: esa lectura no demuestra que la petición anterior haya fallado. Tampoco crea automáticamente otra sesión cuando un inicio quedó sin identificador confirmado. [Errores de cliente, transporte y diagnóstico](https://docs.execkernel.org/es/integration/client-errors-transport-diagnostics/) desarrolla esa diferencia entre un rechazo y un resultado desconocido.

## Convertir el terminal en un resultado comprensible

El payload de un terminal aporta un título y salidas que tu aplicación puede mostrar o interpretar. En Technical Support, el componente de conversación presenta el título y recorre las salidas:

```tsx
<h3>{current.payload.title}</h3>
{current.payload.outputs.map((output, index) => (
  <p key={index}>
    {output.content ?? output.label ?? output.type}
  </p>
))}
```

Es un fragmento reducido de la presentación en `frontend/src/main.tsx`; `current` contiene la vista del caso enviada por el backend. La apariencia del mensaje y del panel de diagnóstico pertenece a la aplicación. Los resultados del grafo son estos:

| Terminal | Resultado que presenta la demo |
| --- | --- |
| `90` | Conexión restablecida tras una comprobación simulada correcta. |
| `92` | Incidencia del operador identificada. Puedes alcanzarla con **Incidencia del operador**, seguido de las aristas `102`, `301` y `311`. |
| `93` | Derivación simulada a soporte para continuar la investigación. |

La salida del terminal describe lo ocurrido en la simulación. No configura un dispositivo ni abre un ticket. En tu aplicación, obtendrías las observaciones de tus comprobaciones y servicios, y coordinarías cualquier actuación real como una operación de negocio explícita.

El diseño permite cambiar el origen de esas observaciones conservando la separación: tu backend aporta datos comprobados, el grafo determina las elecciones permitidas y tu interfaz explica el progreso y el resultado.
