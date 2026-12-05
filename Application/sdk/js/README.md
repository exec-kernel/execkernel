# ExecKernel JavaScript SDK

HTTP client for ExecKernel, with CommonJS and TypeScript declarations.

Install the SDK in your JavaScript or TypeScript application:

```bash
npm install @execkernel/sdk
```

The package includes TypeScript declarations and has no runtime npm dependencies. Use a JavaScript runtime with `fetch`, such as Node.js 22, or supply a compatible implementation through `fetchImpl`. Graph execution takes place in a running [ExecKernel API](https://github.com/exec-kernel/execkernel-api).

The [JavaScript and TypeScript Quick Start](https://docs.execkernel.org/getting-started/javascript-typescript-quickstart/) explains how to start a session, select an edge and resume the execution. The [SDK guide](https://docs.execkernel.org/integration/javascript-typescript-sdk/) covers application integration and error handling.

Keep the API's service token in your backend configuration rather than a public browser bundle. See [ExecKernel](https://github.com/exec-kernel/execkernel) for the engine and PHP integrations.

[MIT License](LICENSE)
