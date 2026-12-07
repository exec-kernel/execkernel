---
title: "Validación y herramientas"
description: "Comprueba, inspecciona, exporta y crea grafos a partir de plantillas desde la línea de comandos."
---

Un grafo incorrecto es mucho más fácil de arreglar mientras lo editas que cuando un usuario está a mitad del proceso. La herramienta de línea de comandos te permite comprobar las definiciones antes de que lleguen a tu aplicación y encaja de forma natural en un paso de integración continua.

Ejecuta estos comandos desde el proyecto PHP preparado en [Instalación](../getting-started/installation.md), utilizando el archivo `graphs/delivery-options.json` de [Tu primer grafo](../getting-started/first-graph.md).

## Validar

```bash
vendor/bin/execkernel validate graphs/delivery-options.json --json
```

Termina con código de salida `0` si se acepta el grafo y `1` si no. Si haces que la arista `20` apunte a un nodo inexistente, el informe proporciona el `ek_code` `EK-SEC-LOD-001`, el `validation_ek_code` subyacente `EK-GRAPH-010` y la arista afectada. Utiliza el código de diagnóstico y su contexto para localizar la referencia inválida, no el texto de su mensaje.

La validación se detiene en el primer problema, así que vuelve a ejecutarla después de cada corrección. No puede determinar si tus reglas expresan lo que pretendías, por lo que debes probar también contextos reales.

## Inspeccionar

```bash
vendor/bin/execkernel lint graphs/delivery-options.json
vendor/bin/execkernel explain graphs/delivery-options.json --lang=en
```

`lint` informa de advertencias adicionales. `explain` describe los nodos, destinos y condiciones, lo que resulta útil cuando un grafo válido no se comporta como esperabas.

## Exportar

```bash
vendor/bin/execkernel graph export graphs/delivery-options.json --format=yaml --out=graphs/delivery-options.yaml
vendor/bin/execkernel graph export graphs/delivery-options.json --format=mermaid --lang=en --out=delivery.mmd
```

Las exportaciones JSON y YAML conservan la definición. El formato `mermaid` sirve para la inspección visual: omite los detalles de las reglas, las salidas y los demás idiomas. Para conservar la información necesaria para exportar y volver a importar el grafo, utiliza el formato enriquecido:

```bash
vendor/bin/execkernel graph export graphs/delivery-options.json --format=mermaid-rich --lang=en --out=delivery.rich.mmd
```

El ejemplo [import-mermaid.php](https://docs.execkernel.org/examples/guides/import-mermaid.php) carga esa exportación enriquecida mediante `MermaidImporter`, valida el grafo resultante y escribe JSON. Ejecuta `php import-mermaid.php delivery.rich.mmd delivery.recovered.json` junto a `vendor/`. El diagrama simple no es una definición sin pérdida de información.

Ten cuidado al compartir exportaciones de grafos con webhooks, ya que pueden contener secretos. Mermaid enriquecido se niega a incluirlos a menos que pases `--include-webhooks`.

## Empezar desde una plantilla

```bash
vendor/bin/execkernel scaffold list --family=wizard --status=published --format=json
vendor/bin/execkernel scaffold export --template=wizard_onboarding_v1.1 --version=v1.1 --format=json --output=./onboarding
```

Obtienes un archivo `graph.json` y un README. Esta revisión es bilingüe (inglés por defecto, español disponible); se conserva la `v1` original. Dale a tu copia su propio código de grafo, adapta los textos y las reglas y valida después `onboarding/graph.json`. La exportación no cambia la identidad de la plantilla ni la traduce automáticamente.

## Manifiestos de plantillas

Si creas tus propios paquetes de plantillas, cada paquete declara seis campos en su manifiesto:

```json
{
  "templateCode": "wizard_onboarding_v1.1",
  "version": "v1.1",
  "family": "wizard",
  "status": "published",
  "supportedFormats": ["json"],
  "description": "A basic bilingual onboarding wizard."
}
```

El [esquema del manifiesto](https://docs.execkernel.org/examples/guides/template-manifest.schema.json) define los campos exactos y sus valores permitidos. La estructura del paquete es `<family>/<templateCode>/<version>/meta/manifest.json`, con `meta/README.md` y los archivos de grafo declarados, como `json/graph.json`, dentro del paquete. Solo se pueden exportar paquetes publicados y sus formatos existentes. Utiliza `vendor/bin/execkernel scaffold init --help` para ver las opciones de creación; la inicialización es una simulación por defecto, sin escribir archivos. Consulta la [referencia de la CLI](https://docs.execkernel.org/es/reference/cli-commands/) para conocer los argumentos y códigos de salida.
