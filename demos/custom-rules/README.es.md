# Reglas personalizadas

Laboratorio de cajas completas que compara una condición predefinida y una custom_rule fija del desarrollador sobre el mismo contexto candidato.

| Arista | Terminal | Condiciones |
|---|---|---|
| 101 | 90 — Por unidades | Ninguna |
| 102 | 91 — Ruta base | quantity >= 6 |
| 103 | 92 — Cajas completas | quantity >= 6 AND custom_rule handler full_boxes, args.box_size = 6 |

Contexto confirmado inicial quantity=1. Candidato con exactamente quantity entero 1..24. Grafo sin outputs terminales. Fuente del handler instalada junto al backend, registrada por RuleRegistration y autorizada por el loader estricto. Devuelve booleano con argumento fijo y contexto tipado. Sin código, nombres de handlers, reglas ni args aportados por visitantes.

ExecKernel no ejecuta código custom durante su preview de lectura. Por debajo de seis, la condición predefinida bloquea #103 antes de la custom. En caso contrario, traza custom y disponibilidad son pendientes, no resultado de evaluación. Una prueba explícita navega #103 sobre snapshot SDK desechable y separado en memoria; informa de aceptación o rechazo reales, nunca consolida candidato ni modifica historial guardado y no sustituye la observación de preview. Choose real reejecuta navegación SDK y consolida candidato exacto sólo si tiene éxito.

FiberTimeoutDriver exclusivamente para código propio fijo y de confianza; cooperativo/en proceso, no aislamiento preemptivo de código no confiable. Timeout del driver activo; el umbral temporal adicional del motor es configurable. Sin nuevos servicios, registro mutable en runtime ni código arbitrario.

La interfaz distingue los controles del candidato, la representación de las cajas, el preview pendiente y la prueba explícita. La actividad bilingüe y los visores explican el handler y su registro. Ver [API.es.md](API.es.md) y [UI.es.md](UI.es.md).

Las dependencias fijas del driver se cargan al configurar el runtime, antes de evaluar. No se ejecutan ni cachean resultados del handler y no se modifica cronómetro/presupuesto.

El comando PHP-FPM del Showcase fija pcre.jit=0 para evitar el coste frío de compilación JIT de las expresiones regulares. PCRE y todas las validaciones del driver siguen activos. Es una configuración del runtime de las demos, no un cambio de la librería, CLI, PHP global ni del presupuesto real.
