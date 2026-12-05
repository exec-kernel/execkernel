# QR Pass

[Español](README.es.md) · [API](API.md)

A small visitor demonstration: confirm a fictional first name at root 10, traverse edge 101 and reach terminal 90. The registered qr-pass terminal output type and pure SDK output hook return a personalized URL and name in the real outputs array. The graph itself has no declared output. This distinguishes the extension contract and the runtime payload from the later UI renderer.

The operator configures SHOWCASE_QR_ORIGIN as an absolute HTTP(S) origin (no trailing slash, path, userinfo, query or fragment). By default Compose uses http://127.0.0.1 plus its published SHOWCASE_PORT (4330). Set the origin explicitly to the real reachable address for a deployment, including a phone on the permitted network. Never infer the QR target from request Host or forwarding headers. Invalid/missing configuration fails closed; changes are bound to persisted run provenance.

Names consist of 1–30 Unicode letters (category L, at most 120 UTF-8 bytes). Precomposed accented letters, non-Latin letters and supplementary-plane letters are supported. Whitespace, combining marks, punctuation, digits, invalid UTF-8 and emoji are rejected, without silent trim, normalization or truncation. The destination path contains the canonically percent-encoded name. A read-only, bilingual welcome page validates the raw path; it requires no session and grants no actual access. No external calls, real credential, authentication, QR delivery or automatic navigation. Use fictional names: the name is visible in the URL, output, context and browser history.

The interface renders the returned URL as a local QR code and offers the read-only destination page. Bilingual activity and verified source viewers explain the custom output. See [UI](UI.md). It runs in the shared four-container Showcase environment.
