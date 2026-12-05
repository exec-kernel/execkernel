# QR Pass

[English](README.md) · [API](API.es.md)

Pequeña demostración de visitante: confirma un nombre ficticio en raíz 10, recorre arista 101 y alcanza terminal 90. El tipo terminal qr-pass registrado y un hook puro del SDK devuelven URL personalizada y nombre en el array outputs real. El grafo no declara output. Se distingue el contrato de extensión y el payload runtime de la representación UI posterior.

El operador configura SHOWCASE_QR_ORIGIN como origen HTTP(S) absoluto (sin slash final, ruta, usuario, query ni fragmento). Compose usa por defecto http://127.0.0.1 y el SHOWCASE_PORT publicado (4330). Configurar explícitamente la dirección real accesible en despliegue, incluido el teléfono en la red autorizada. No derivar el destino de Host o cabeceras reenviadas. Configuración ausente/inválida falla cerrado; los cambios quedan ligados a procedencia del run persistido.

Nombres de 1–30 letras Unicode (categoría L, máximo 120 bytes UTF-8). Admite letras acentuadas precompuestas, alfabetos no latinos y letras suplementarias. Rechaza espacios, marcas combinantes, puntuación, números, UTF-8 inválido y emoji, sin trim, normalización ni truncado silencioso. La URL contiene el nombre codificado de forma canónica. Página de bienvenida bilingüe de solo lectura valida la ruta cruda; no necesita sesión ni concede acceso real. Sin llamadas externas, credencial, autenticación, envío QR ni navegación automática. Usar nombres ficticios: el nombre queda visible en URL, output, contexto e historial del navegador.

La interfaz representa la URL devuelta como un QR local y ofrece su página de destino de solo lectura. La actividad bilingüe y los visores verificados explican el output personalizado. Véase [UI](UI.es.md). Se ejecuta en el entorno compartido de cuatro contenedores del Showcase.
