# Interfaz Webhook Lab

[English](UI.md)

El SDK PHP local es fuente del grafo, metadatos de entrada traducidos, payload, contexto confirmado y observación de entrega. Los dos formularios usan las opciones y rango entero declarados, con borradores vacíos hasta confirmación expresa. El grafo compartido representa sólo estado y aristas verificadas. El terminal confirma los datos de expedición, no necesariamente la entrega.

El panel receptor muestra endpoint privado fijo, evento terminal, recuento de intentos observados y estado HTTP. Sólo un acuse HTTP 200 verificado con cuerpo idéntico se etiqueta recibido. El JSON legible por defecto es una proyección de formato del acuse original; la vista Original y Copiar JSON original conservan el cuerpo exacto. Una petición observada rechazada o sin confirmar se etiqueta como petición, nunca recepción. El navegador no contacta el receptor; consulta la API de aplicación. Consultar recepción sólo lee, no reenvía. Un placeholder durable sin confirmar puede adquirir una observación registrada en la misma revisión de estado.

Mutaciones ligadas a revisión y registradas en sessionStorage antes de enviar. Resultados ambiguos requieren lectura explícita; mismo nodo con otros valores requiere adopción expresa y evidencia incoherente a misma revisión falla cerrado. Reset confirmado borra sólo esta ejecución y su acuse, sin deshacer entrega. Lecturas, cambio de idioma y reload nunca reenvían mutaciones. Sin destino arbitrario, efectos externos ni nuevas dependencias. La demo está disponible en /webhook-lab/ y en el catálogo avanzado.


## Actividad didáctica y fuentes

Actividad cronológica inversa reconstruida desde nodos/aristas del SDK verificados y contexto confirmado, con observación de entrega separada solo si consta un intento. No se inventan callbacks ni fechas de visita/recepción. Un terminal sin intento observado tiene cinco entradas de recorrido, no un envío ficticio. Rechazo o intento sin acuse se etiquetan como tales. Cambiar idioma y leer no añade eventos. Ocultar actividad mientras no se reconcilia la ejecución.

Graph JSON devuelve fixture exacto cotejado con la referencia del build y definición verificada. FlowDSL procede del exportador RC2; se contrasta identidad del sobre y grafo/suscripción conocidos, sin regenerar ni parsear independientemente en el navegador. Visor de implementación incluye los tres archivos revisados fijos usados en el build (Delivery.php, WebhookLabService.php y receive.cjs). Sin endpoint de fuentes nuevo ni acceso arbitrario a archivos. Resaltado JavaScript/PHP/JSON/FlowDSL y copia exacta. El catálogo avanzado identifica esta demo como Webhooks · Webhook Lab.
