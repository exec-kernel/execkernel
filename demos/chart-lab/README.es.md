# Chart Lab (Plugins)

Encuesta fija de producción: cuatro cantidades por departamento y terminal de informe. El mismo grafo estricto se ejecuta en modo base o con ChartPlugin registrado realmente en ExecKernel. El plugin usa PayloadOutputHookInterface para aportar series y estadísticas; conserva topología, aristas, metadatos y ejecución confirmada. Sin condiciones ni outputs terminales declarados.

Metadatos localizados extras.inputs declaran el input de aplicación, no un control nativo del motor. Cada transición acepta exclusivamente la cantidad entera 0–1000 del departamento actual. Contexto inicial dataset=production; las claves se incorporan al confirmar cada navegación. Dato ausente no equivale a cero.

Hook puro añade extras.chart: esquema chart-lab.v1, unit units, series ordenada (department A–D, quantity, sharePercent), statistics (count, total, average, max) y complete. Media y máximo nulos sin observaciones, porcentajes nulos si total cero. Media y porcentajes redondeados a dos decimales (las participaciones redondeadas pueden no sumar exactamente 100). Sin IO ni efectos, ni nueva regla/validador/tipo output ni modificación del estado. Se devuelve el payload real del SDK. Modo inmutable por ejecución; reset explícito crea otra ejecución y permite cambiar configuración.

La interfaz acepta una cantidad por departamento y representa el payload del plugin con Chartist. No recalcula las estadísticas del plugin en JavaScript. La actividad y los visores explican la extensión; el terminal ofrece una descarga SVG explícita con etiquetas y estilos. Ver [API.es.md](API.es.md) y [UI.es.md](UI.es.md).
