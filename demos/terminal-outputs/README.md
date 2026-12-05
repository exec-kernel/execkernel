# Terminal outputs

A minimal star graph demonstrates the four built-in RC2 terminal output types, using the real local PHP SDK. Node 10 is the root; edges 101–104 reach terminal nodes 90–93 directly.

| Edge | Terminal | Output type | Data |
| --- | --- | --- | --- |
| 101 | 90 | redirect | Local destination, localized label, same_tab |
| 102 | 91 | url | Local destination, no label, new_tab, language-neutral |
| 103 | 92 | content | Localized plain text |
| 104 | 93 | mixed | Localized text and label, local destination, new_tab |

Each terminal returns exactly one effective output. The definition has seven output declarations: two locale variants for redirect/content/mixed and one neutral URL. Root has no output. Terminal metadata and terminal output are separate. A terminal without output is valid in the engine and demonstrated in B01/B02, but is not an additional branch of this example.

The engine validates and returns data. It does not open tabs or navigate the browser. The destination is the fixed relative path /terminal-outputs/destination/. The application implements that local destination and a return link, provides an explicit same-tab redirect action, and offers user-initiated URL/mixed links in a new tab. A missing output label uses an identified application fallback. No arbitrary URLs, HTML rendering, conditions, custom output types or editable context.

The interface shows the returned output separately from node metadata and lets the visitor explicitly consume supported links. See [API.md](API.md) and [UI.md](UI.md).
