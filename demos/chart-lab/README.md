# Chart Lab (Plugins)

A fixed production survey records four departmental quantities and reaches a report terminal. The same strictly loaded graph runs either in base mode or with the actual RC2 ChartPlugin registered. The plugin supplies chart data and statistics by implementing PayloadOutputHookInterface. It preserves graph structure, edges, metadata and confirmed execution. The graph has no conditions and no declared terminal outputs.

Inputs are declared in localized node metadata extras.inputs; the application is responsible for rendering/validating them. Only the current department's integer quantity (0–1000) is accepted per transition. The context starts with dataset=production, then acquires each quantity upon successful navigation. Missing quantities are absent, not zero. Zero is a valid observation.

The pure hook adds extras.chart: schema chart-lab.v1, unit units, ordered series (department A–D, quantity, sharePercent), statistics (count, total, average, max) and complete. Average/max are null for no observations; percentages null if total is zero. Average and percentages round to two decimals; individually rounded shares need not total exactly 100. No IO, side effects, new rule/validator/output type or state writes. The SDK returns the actual enriched payload. Mode is immutable for a run; an explicit reset can select a different configuration and creates a fresh run.

The interface accepts one quantity per department and renders the plugin payload with Chartist. It does not recompute the plugin statistics in JavaScript. Activity and source viewers explain the extension; the terminal offers an explicit SVG download with labels and styles. See [API.md](API.md) and [UI.md](UI.md).
