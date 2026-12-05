# Interfaz QR Pass

[English](UI.md)

Input según metadata del grafo verificado. El borrador no se confirma hasta enviar; formulario exige 1–30 letras Unicode (code points), muestra valores inválidos rechazados, sin trim, truncado o normalización de la aplicación. Backend autoritativo. Usar nombre ficticio. No QR ni enlace antes de terminal verificado.

Output real registrado del payload SDK contrastado con definición, extensionChecksum, origen configurado, contexto confirmado, nodo, locale y contrato exacto de URL canónica. La cadena original output.url es única fuente del QR y del hipervínculo visible. Para sufijo alfanumérico suficientemente largo se pasan a QRCodeSVG dos subcadenas exactas cuya concatenación es idéntica, reduciendo densidad del símbolo. El SVG ajusta el tamaño a un número entero de píxeles por módulo. No se reconstruye la URL. qrcode.react 4.2.0 genera SVG local negro/blanco, margen de silencio de cuatro módulos, corrección media, sin logotipo ni llamada de red. Enlace abre pestaña nueva sólo por acción humana, noopener/noreferrer; bienvenida stateless, sin autoridad de acceso. Aviso loopback: móvil requiere origen alcanzable configurado por operador. Nombre visible en QR/URL/historial.

Journal antes de mutar, ligado a procedencia de definición/extensión/origen. Leer ante respuesta ambigua, adoptar explícitamente nombre confirmado divergente, fallar cerrado si output inválido o incoherente a misma revisión. No replay al recargar, cambiar idioma o consultar. Ocultar QR/enlace durante incertidumbre y confirmación de reset. Reset sustituye sólo run propio; URL anterior sigue siendo bienvenida ficticia read-only.

Dependencia de producción fijada qrcode.react 4.2.0 (ISC), incluye QR Code Generator de Project Nayuki (MIT). Licencias exactas servidas bajo /qr-pass/licenses/. Revisión upstream f91d2bdcc39def6c5c77178743a44f935a740992, src/third-party/qrcodegen/LICENSE. Dependencias sólo test jsqr 1.4.0 (Apache-2.0) y pngjs 7.0.0 (MIT) decodifican independientemente píxeles de captura del QR renderizado y comparan bytes con output backend; no se distribuyen en UI. Sin servicio externo ni cámara. Interfaz disponible en /qr-pass/, con entrada en el catálogo y visores de código.


## Didáctica, actividad y fuentes

Actividad cronológica inversa reconstruye únicamente raíz, arista recorrida y terminal verificados. El terminal describe el output confirmado; no se infieren eventos ni fechas de escaneo, apertura o copia. Leer/cambiar idioma no añade eventos; ocultar actividad durante reconciliación. Fixture JSON y cinco fuentes fijas cotejadas con referencias exactas del build e identidad de definición/extensión (incluido checksum independiente compatible con JSON PHP). FlowDSL es la exportación exacta del servidor, comprobando identidad y código del grafo, sin parser DSL independiente en navegador. Visor del manifest (JSON) y cuatro PHP con copia exacta. Sin endpoint adicional. El catálogo incluye esta demo en la sección avanzada.
