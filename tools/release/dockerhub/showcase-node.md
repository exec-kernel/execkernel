![ExecKernel](https://execkernel.org/favicon.svg)

# ExecKernel Showcase Node

**The Node.js runtime for Showcase applications using the HTTP SDK.**

This image runs the Technical Support and Booking Assistant example backends. They use the JavaScript/TypeScript SDK to communicate with a separate ExecKernel API. It also hosts the Webhook Lab receiver used by the Showcase.

Unlike the PHP demos that embed the engine directly, these applications use the HTTP service to start sessions, request transitions and recover execution state. Their backends retain application-specific business data and manage how the user interacts with the workflow.

## Use it in the Showcase stack

Release: `{{SHOWCASE_VERSION}}` · JavaScript SDK: `{{JS_SDK_VERSION}}` · API: `{{API_VERSION}}` · Platform: `linux/amd64`.

```bash
docker pull execkernel/showcase-node:{{SHOWCASE_VERSION}}
```

Run it as the `showcase-node` service in the [complete four-service deployment](https://hub.docker.com/r/execkernel/showcase-web). The matching gateway routes browser requests; the API is reached through the gateway's private HTTP listener using the shared service credential. The Node service's port 8080 stays internal.

The tagged [Compose file](https://github.com/exec-kernel/execkernel/blob/v{{CORE_VERSION}}/demos/compose.yaml) includes the private networks, token mount and separate state volumes for both applications. See the [Showcase Web overview](https://hub.docker.com/r/execkernel/showcase-web) for startup instructions using the published images.

## Learn from the applications

- [Technical Support](https://showcase.execkernel.org/support/): guided diagnosis driven by contextual observations.
- [Booking Assistant](https://showcase.execkernel.org/booking/): availability, choices and confirmation deadlines.
- [Webhook Lab](https://showcase.execkernel.org/webhook-lab/): inspect an example notification and its receiver.

For your own application, install the [JavaScript/TypeScript SDK](https://www.npmjs.com/package/@execkernel/sdk) and connect to a trusted [ExecKernel API deployment](https://hub.docker.com/r/execkernel/api). This image is a demonstration runtime, not a general-purpose Node base image.

## Project

[Live Showcase](https://showcase.execkernel.org/) · [JavaScript/TypeScript Quick Start](https://docs.execkernel.org/getting-started/javascript-typescript-quickstart/) · [Demo source](https://github.com/exec-kernel/execkernel/tree/v{{CORE_VERSION}}/demos)

[Website](https://execkernel.org/) · [Docs](https://docs.execkernel.org/) · [Español](https://docs.execkernel.org/es/) · [Issues](https://github.com/exec-kernel/execkernel/issues)

[MIT license](https://github.com/exec-kernel/execkernel/blob/v{{CORE_VERSION}}/LICENSE) · [Showcase dependency notices](https://github.com/exec-kernel/execkernel/blob/v{{CORE_VERSION}}/demos/infrastructure/LICENSES.md)
