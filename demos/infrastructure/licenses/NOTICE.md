# ExecKernel Showcase — third-party notices

This directory contains original license texts and notices for the frontend dependency inventory. The web image serves it at `/licenses/`. The [HTML index](index.html) links every text; [manifest.json](manifest.json) records each package, version, original tarball URL, lockfile integrity, source location and file digest.

## Inventory and deduplication

The inventory has 76 distinct package name/version pairs from the twelve catalogue demos and the Showcase portal. It is the union of entries that the frontend lockfiles do not mark as development-only. It includes direct, transitive and peer dependencies, including type packages and TypeScript. This conservative scope does not mean every listed package appears in the final JavaScript bundles.

Each exact package version appears once, with its consuming frontends listed in the manifest. Original license files remain under each package directory, even when several packages share identical text. Development-only dependencies, backend packages, test infrastructure and container base images are outside this frontend inventory.

The tarballs were verified against the integrity values in the checked-in lockfiles. For 74 packages, license and notice files are copied byte for byte from those tarballs. Two packages omit the license file:

- `react-compiler-runtime` 1.0.0: the original repository license is copied from the publication commit recorded by npm.
- `react-remove-scroll-bar` 2.3.8: the original MIT license is copied from the upstream author's license addition at commit `7301c160fda44cb8cf2b9fdfde61efad35736196`. The publication commit recorded by npm could not be retrieved from the declared repository; the manifest records the license's separate source explicitly.

## ELK source and notices

The graph inspector uses `elkjs` 0.12.2 under the Eclipse Public License 2.0 option. Its [original license](packages/elkjs@0.12.2/LICENSE.md) and [original copyright notices](packages/elkjs@0.12.2/NOTICE-embedded.txt) are included.

The source code is available under the Eclipse Public License 2.0 from these upstream repositories:

- [elkjs 0.12.2 source](https://github.com/kieler/elkjs/tree/4ef2a1def157aab8a5ba6ae0807f888c982f8f7d) and [source archive](https://github.com/kieler/elkjs/archive/4ef2a1def157aab8a5ba6ae0807f888c982f8f7d.tar.gz).
- [Eclipse Layout Kernel 0.12.2 source](https://github.com/eclipse-elk/elk/tree/cd287dc28adc79628ebaaee93d4e47b9e54f4622) and [source archive](https://github.com/eclipse-elk/elk/archive/cd287dc28adc79628ebaaee93d4e47b9e54f4622.tar.gz).

The [upstream release](https://github.com/kieler/elkjs/releases/tag/0.12.2) identifies ELK 0.12.2 as its base. ExecKernel applies no patches to ELK source; the application build bundles and minifies the npm distribution. The original ELK attribution blocks are preserved in the accompanying notice file.

## Chart and QR components

Chartist 2.4.0 is used under its MIT option; both original license alternatives from its package are retained. The existing Chart Lab notice remains in that demo's public `licenses` directory.

QR Pass retains its original qrcode.react ISC notice and the Project Nayuki QR Code generator MIT notice. The latter is also [included here](packages/qrcode.react@4.2.0/qrcodegen-MIT.txt). These notices keep their original authorship and copyright text.

## Updating dependencies

When the frontend lockfiles change, update this inventory from the exact resolved package versions, verify the tarball integrity and copy the original license and notice files. Record an immutable upstream source when a package omits its license. Keep source-availability information with any component that requires it, and include this directory in the rebuilt web image.
