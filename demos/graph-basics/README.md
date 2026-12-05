# Graph basics

This demo shows a minimal directed acyclic graph with a designated root, one ordinary node and two terminals. Both terminals intentionally have no output. The interface displays the current execution, the graph, confirmed activity and source viewers.

| Edge | From | To |
|---|---:|---:|
| 101 | 10 (root) | 20 |
| 102 | 10 | 91 (terminal) |
| 201 | 20 | 90 (terminal) |
| 202 | 20 | 91 (terminal) |

The three possible complete paths are 10 → 91, 10 → 20 → 90 and 10 → 20 → 91. The graph is validated by the pinned RC2 loader and executed with the installed PHP local SDK, not the remote API. The runtime payload and history determine the UI; no client-side transition evaluator is needed. Labels and metadata are minimal and bilingual; no conditions, editable context, cycles, output types, plugins or replay.

## Entry and reset contract

The UI obtains its workspace and automatically calls start on entry (no Start button). A new visitor starts at root 10; reload resumes the same run. Reset atomically replaces the current run with a new root run in the same workspace. The current run is private to the visitor, with separate storage and cookie scope from every other demo.

See [API.md](API.md) for the execution interface, [UI.md](UI.md) for presentation details and [README.es.md](README.es.md) for Spanish.
