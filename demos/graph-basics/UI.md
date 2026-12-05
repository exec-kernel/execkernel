# Interface

## Shared layout

The interface uses the Showcase identity and shared components. Separate cards contain controls, the graph, the confirmed path and explanations. The EN/ES selector keeps the chosen language across demos. Graph controls provide zoom and fit; narrow screens stack the content.

## live execution and graph

The choice buttons consume only the available edges returned by the current SDK payload. A successful result must match the run, a changed revision and the exact appended edge/node history. All writes use the A backend; no client-side eligibility evaluator. The same graph instance displays the verified execution, and the left-hand path alternates node and edge IDs. Reaching a terminal removes choices. Reset restores the root, with new run identity and empty edge history.

A small sessionStorage journal records a choose/reset intent before any write. An uncertain result disables further writes and suppresses unverified live highlighting, including after reload. Explicit GET read of the same workspace distinguishes unchanged state, expected observed state and divergence; it never claims which tab caused the result. Divergence requires explicit adoption; a lost workspace requires explicit opening of the current workspace, without confirming the old write. No automatic mutation replay; no engine ID or cookie stored in the journal. Storage failure blocks the write.

The opt-in shared didactic graph uses fixed layout coordinates checked against actual inspect topology, orthogonal separated paths, root and terminal shapes, current/visited node labels, and availability/traversal styles. B01 shows available (green), traversed (blue), and not reported (dashed grey). Missing availability does not mean blocked. An accompanying legend and textual edge status list avoid color-only communication. Existing shared zoom and fit controls remain active; node positions and edge geometry do not change with state or locale. D will supply the explanatory activity log and source viewers.

## teaching and actual source

The instructions, five concepts, and terminal explanation use the fixed B01 definition and verified execution. The activity panel reconstructs the ordered path from the confirmed SDK node/edge history, newest first: root visit, traversed edge, visited node, and terminal reach (one terminal entry). It does not generate timestamps or claim to be the engine's event log. For the current non-terminal node, availability comes from the actual payload; earlier nodes describe outgoing edges from the definition, not historical availability observations. Reload and locale changes reconstruct rather than append. An uncertain execution suppresses activity until it is verified; reset starts a new path at the root.

The Graph JSON and FlowDSL buttons open read-only dialogs. The fixed GET /graph-basics/api/source route returns the exact loaded fixture text and the canonical RC2 FlowDslExporter output, associated with graphCode, graphRevision and checksum. Arbitrary paths, graph selectors and POST are not accepted. The UI checks source identity against the inspected definition; it never regenerates/executes the source. CLI regression checks exact JSON bytes, identical checksum and canonical DSL after a real importer/exporter round trip, and a source read without execution mutation. The opt-in shared CodeViewer uses the existing Panel, preserves every character in highlighted tokens, and copies the original string. On private HTTP the Clipboard API may be unavailable: use a temporary read-only textarea inside the modal and try the browser's copy command; if neither mechanism succeeds, report failure and allow manual selection. No editing or arbitrary source execution.

EN/ES translations apply to explanation, activity, dialogs and feedback. JSON/DSL remain the same bilingual definition, not translated/generated differently for each UI language. No Source code button for an extension that B01 does not use.

## Responsive presentation

The demo is linked from the basic section of the [catalogue](../README.md).

The light shell and orthogonal graph are retained. Desktop presentation is more compact, with the latest activity directly below the graph. The activity list is keyboard-scrollable within its own bounded area and resets to the latest entry when the verified revision changes. Detailed textual edge status remains available in a native disclosure; the graph legend stays visible. At narrow widths the columns stack, the visitor can jump directly to the graph or activity and return to execution without losing the run.
