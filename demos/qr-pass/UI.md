# QR Pass interface

[Español](UI.es.md)

The name input is taken from the verified graph metadata. Drafts are not committed; the form accepts only 1–30 Unicode letters (code points), with invalid values visibly rejected, without app-level trimming, truncation or normalization. The backend remains authoritative. Use a fictional name. No QR or pass link before a verified terminal result.

The actual registered output in the SDK payload is validated against the fixed definition, extension checksum, configured origin, confirmed context, node, locale and exact canonical URL contract. The original output.url string is the sole source for the QR and visible hyperlink. For a sufficiently long alphanumeric suffix, QRCodeSVG receives two exact substrings whose concatenation is unchanged; this reduces symbol density. Integer module pitch fits the SVG to its available width. No client-side URL reconstruction. qrcode.react 4.2.0 generates a local black-on-white SVG with a four-module quiet zone and medium error correction, no image overlay or network call. The link opens a new tab only by user action, with noopener/noreferrer; the welcome destination is stateless and has no access authority. The loopback warning explains why a phone requires a reachable operator-configured origin. A name appears in the QR/URL/browser history.

Mutations are journaled before sending, including definition/extension/origin provenance. Read after ambiguous responses, explicitly adopt a divergent confirmed name, fail closed on invalid/same-revision inconsistent outputs. Never replay a mutation on reload, language switch or read. Hide QR/link during uncertainty and reset confirmation. Reset replaces this owned run; old welcome URL remains a fictional read-only page.

Production QR dependency pinned: qrcode.react 4.2.0 (ISC), bundles Project Nayuki QR Code Generator (MIT). Exact license files served at /qr-pass/licenses/. Upstream revision f91d2bdcc39def6c5c77178743a44f935a740992, src/third-party/qrcodegen/LICENSE. Test-only dependencies jsqr 1.4.0 (Apache-2.0) and pngjs 7.0.0 (MIT) independently decode actual rendered QR screenshot pixels and compare the bytes to the backend output; they are not shipped in the UI. No external service or camera. The interface is available at /qr-pass/, with a catalogue entry and code viewers.


## Didactic activity and source

Reverse chronological activity reconstructs only the verified root, traversed edge and terminal. The terminal entry describes the confirmed custom output; no event or timestamp is inferred for scanning, opening or copying. Locale and reads never add events; hide activity during reconciliation. The JSON fixture and five fixed source files are checked against exact build references and definition/extension identity (including the independently computed PHP-compatible extension checksum). FlowDSL is the exact server export, with envelope identity and graph code checked; there is no independent DSL parser in the browser. The implementation viewer shows the manifest (JSON) and four PHP files, with exact copy. No new source endpoint. The catalogue includes this demo in the advanced section.
