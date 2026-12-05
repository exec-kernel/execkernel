# Salidas terminales

Grafo estrella mínimo para demostrar los cuatro tipos de output predefinidos RC2 con el SDK PHP local real. Nodo 10 raíz; aristas 101–104 alcanzan directamente terminales 90–93.

| Arista | Terminal | Tipo | Datos |
| --- | --- | --- | --- |
| 101 | 90 | redirect | Destino local, label localizado, same_tab |
| 102 | 91 | url | Destino local, sin label, new_tab, neutro de idioma |
| 103 | 92 | content | Texto plano localizado |
| 104 | 93 | mixed | Texto y label localizados, destino local, new_tab |

Un único output efectivo por terminal. Siete declaraciones: dos variantes lingüísticas para redirect/content/mixed y una URL neutra. Raíz sin output. Metadata terminal y output son independientes. Un terminal sin output es válido en el motor y está demostrado en B01/B02; no se añade una rama aquí.

El motor valida y devuelve datos; no abre pestañas ni navega el navegador. Destino relativo fijo /terminal-outputs/destination/. La aplicación implementa esa página local y su enlace de vuelta, una redirección explícita en la misma pestaña y enlaces URL/mixed activados por el usuario en pestaña nueva. Label ausente con fallback de aplicación identificado. Sin URLs arbitrarias, HTML ejecutable, condiciones, custom outputs ni contexto editable.

La interfaz muestra el output devuelto por separado de los metadatos del nodo y permite abrir sus enlaces mediante una acción explícita. Ver [API.es.md](API.es.md) y [UI.es.md](UI.es.md).
