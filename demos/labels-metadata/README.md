# Labels and metadata

This guided tour demonstrates presentation data independently of graph execution. The PHP SDK runs the pinned RC2 engine locally. It has three nodes, three directed edges and two complete paths:

- 10 → 90 (edge 102).
- 10 → 20 → 90 (edges 101, 201).

Node 10 is the root; node 20 is ordinary; node 90 is terminal, with localized metadata but no output. There are no conditions, editable context, extensions or replay. The exact bilingual JSON fixture is loaded strictly. The canonical RC2 FlowDSL exporter preserves all label/metadata fields and extras on import/export roundtrip.

Node metadata: title, subtitle, description, extras. Edge labels: text, description, extras. The application convention for extras is a bounded icon name and, for nodes, a tone (blue/green). These values are presentation data, not instructions executed by the engine.

The UI starts automatically and uses EN/ES to read the existing run in the selected language. State, history, availability, run identity, revision and stored snapshot remain unchanged. Changing language is not a transition.

The interface displays the current node metadata, edge labels and live graph. Bilingual activity and source viewers explain where those presentation values come from. See [API.md](API.md) and [UI.md](UI.md).
