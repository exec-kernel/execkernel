# Webhook Lab

[English](README.md) · [API](API.es.md)

Pequeño recorrido de expedición. Confirma producto y cantidad en el nodo 10, almacén de destino y prioridad en el nodo 20, y alcanza el terminal 90. Su única suscripción a `execkernel.node.terminal` emite el payload webhook real de ExecKernel con el contexto confirmado. No declara output terminal ni reglas del grafo.

La aplicación PHP persiste el estado SDK antes de publicar el lote diferido de eventos. El dispatcher, serializador y transporte cURL reales del SDK hacen un único POST HTTP a través de un listener Nginx exclusivo de la red PHP hacia un receptor Node fijo. El receptor lee los bytes JSON originales, valida el evento acotado y devuelve esos bytes con HTTP 200. PHP conserva el acuse exacto verificado ligado a la ejecución. El receptor es stateless; no constituye un servicio duradero de entrega ni un outbox.

Completar el grafo y confirmar la entrega son hechos distintos. Los fallos o incertidumbre de entrega no deshacen el terminal ni se reenvían al leer o repetir una escritura obsoleta. Un fallo de proceso entre commit y acuse puede dejar entrega sin confirmar; no se promete exactly-once. Sin destinos arbitrarios, datos personales, envío externo ni contenedor adicional. El session_id del webhook es el handle público de ejecución (no credencial). No se transmite el token privado de API.

La interfaz bilingüe muestra el resultado del backend real, el acuse verificado, los visores de fuentes y la actividad confirmada. La demo se ejecuta en el entorno compartido de cuatro contenedores del Showcase con el SDK PHP fijado.
