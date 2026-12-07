# Contexto y condiciones

Laboratorio de decisiones mínimo que demuestra la regla predefinida context_value y la diferencia entre contexto confirmado y candidato. Grafo fijo con carga estricta, raíz 10 y tres terminales:

| Arista | Terminal | Condiciones |
|---|---|---|
| 101 | 90 — Básica | Ninguna |
| 102 | 91 — Avanzada | score >= 10 |
| 103 | 92 — Bonus | score >= 20 AND bonus == true, en ese orden |

Contexto inicial score=0, bonus=false. Candidato como pareja completa: score entero de 0 a 30 y bonus booleano. Las rutas no son excluyentes; el motor determina disponibilidad, no elige por el visitante. Tres condiciones mediante context_value real de ExecKernel, sin reglas custom, temporales o externas. Sin output terminal.

Preview candidato mediante proyección real de lectura con contextUpdates. Evalúa sin mover nodo, cambiar revisión/historial ni persistir candidato. Un fallo puede cortocircuitar la evaluación; una traza posterior omitida no es una condición incumplida. El diagnóstico procede del motor, no de un evaluador duplicado.

Al elegir arista, se envía al SDK el candidato completo validado y revisión vigente. La navegación real vuelve a evaluar y consolida atómicamente contexto y nodo únicamente al tener éxito. Una transición rechazada o fallida deja intacto el snapshot guardado. Reiniciar crea una ejecución nueva con valores iniciales.

La interfaz ofrece controles del candidato, comparación con el contexto confirmado, diagnóstico del motor, grafo vivo y actividad explicativa. Los visores muestran el grafo fijo y el código utilizado por la demo. Ver [API.es.md](API.es.md) y [UI.es.md](UI.es.md).
