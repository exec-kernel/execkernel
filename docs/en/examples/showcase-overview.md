---
title: "Examples and Showcase overview"
description: "Choose among the twelve Showcase demos and connect on-screen actions to the graph, engine data and the work of your application."
---

The Showcase lets you observe ExecKernel inside applications you can use in a browser. Choose an option, change a value or complete a process and see how execution responds. The twelve demos cover fundamentals, extensions and applications: each group answers different questions about integrating the engine.

You can explore them without installing ExecKernel. Start with a concrete question—why an option changes, where a label comes from or who produces a result—and compare the screen with the data that explains it.

## Choose a demo for your question

### Fundamentals: one relationship at a time

These four demos isolate the elements your application uses to guide a process.

| Demo | Question it helps answer | What to change and observe |
| --- | --- | --- |
| [Graph basics](https://showcase.execkernel.org/graph-basics/) | How does execution move from one node to another? | Choose an edge and compare the current node with the accumulated path. |
| [Labels and metadata](https://showcase.execkernel.org/labels-metadata/) | How does a graph become interface text and actions? | Switch EN/ES: text changes while the position stays the same. |
| [Terminal outputs](https://showcase.execkernel.org/terminal-outputs/) | What does the application receive at completion? | Choose an output type and compare its fields with the displayed message or link. |
| [Context and conditions](https://showcase.execkernel.org/context-conditions/) | Why is an option available with some data and blocked with other data? | Change `score` and `bonus`; compare the provisional evaluation with confirmed context. |

The [basic demos guide](https://docs.execkernel.org/examples/basic-demos/) proposes a short experiment for each demo and explains what to carry into your application.

### Extensions: add a specific capability

These demos show code that extends the engine's behavior alongside the application code that uses that extension.

| Demo | Question it helps answer | What to change and observe |
| --- | --- | --- |
| [Custom rules](https://showcase.execkernel.org/custom-rules/) | How does a check written by my application participate in a decision? | Compare quantities that fill boxes of six with quantities that leave a remainder. |
| [Chart Lab](https://showcase.execkernel.org/chart-lab/) | What changes when a presentation plugin is loaded? | Enter the same quantities with and without the plugin and compare the results. |
| [Webhook Lab](https://showcase.execkernel.org/webhook-lab/) | How does a terminal relate to an HTTP notification? | Confirm both steps, then inspect the receipt status and received JSON. |
| [QR Pass](https://showcase.execkernel.org/qr-pass/) | How does an application use its own output type? | Enter a fictional name and connect the terminal output to the QR and its link. |

The [advanced demos guide](https://docs.execkernel.org/examples/advanced-demos/) also identifies the file to open in **Source code** to connect each result with its implementation.

### Applications: combine navigation, data and business behavior

The case studies follow a complete experience and explain how its parts work together. Business data and operations belong to the demonstration: they let you study the integration without turning the displayed result into a real return, booking or support intervention.

| Demo | Central question | Case study |
| --- | --- | --- |
| [Technical Support](https://showcase.execkernel.org/support/) | How does the application turn its observations into a diagnostic path? | [Diagnosis and remote integration](https://docs.execkernel.org/examples/technical-support/) |
| [Returns Center](https://showcase.execkernel.org/returns/) | How does order data affect the proposed resolution and case record? | [Decisions and business state](https://docs.execkernel.org/examples/returns-center/) |
| [Booking Assistant](https://showcase.execkernel.org/booking/) | How do availability, a choice and its confirmation deadline work together? | [Interaction and time](https://docs.execkernel.org/examples/booking-assistant/) |
| [Product Configurator](https://showcase.execkernel.org/configurator/) | How does a selection affect subsequent options and the budget? | [Dependent selections and candidate context](https://docs.execkernel.org/examples/product-configurator/) |

## Connect the controls to execution

In the basic and advanced demos, start with **What you can try**. That card suggests an action in **Execution** or in the demo's form. Then compare these views:

| View or control | What you can check |
| --- | --- |
| **Graph** | The defined connections, current node and availability information the demo is displaying. The legend distinguishes these states. |
| **Path** | The nodes and edges of confirmed transitions. Editing a draft or requesting a preview does not add a step. |
| **Activity** | An explanation reconstructed from confirmed history and the demo's data. It is not a complete log of callbacks or timestamped events. |
| **Graph JSON** and **FlowDSL** | The definition used by the demo and its representation in both formats. Locate the node, edge or condition that explains the screen. |
| **Source code**, in advanced demos | The files of the demonstrated extension or integration. Select a file in the viewer to read or copy it. |
| **EN / ES** | Presentation in each language. In these demos, switching language presents the same execution again. |
| **Reset** | A new execution for comparing another path. When a confirmation appears, accept it to replace that demo's path. |

Read the indication next to the graph. In **Context and conditions**, for example, the node and path can remain confirmed while the edges show an evaluation of candidate data. An edge changing color does not mean the session has traversed it.

The support, returns, booking and configuration applications have their own forms and actions. Their case studies explain what to observe in each interface; you do not need to look for exactly the same arrangement of controls.

## Carry the observation into your application

There is a useful connection to recognize throughout these experiences. The application obtains or validates data, asks the engine to perform an operation and uses the response to continue the interaction. The engine evaluates navigation and returns state and a **payload**, the data the application uses to present the step or its result.

What changes between demos is the work the application adds around that operation. In **Labels and metadata**, it interprets text and `extras` values. In **Chart Lab**, it draws the series added by the plugin. In **Webhook Lab**, it configures delivery and displays what it has observed from the receiver. [Application responsibilities and boundaries](https://docs.execkernel.org/concepts/application-responsibilities/) develops this separation.

To build a small experience from start to finish, continue with [Building a guided multi-step process](https://docs.execkernel.org/examples/guided-multi-step-process/). That tutorial combines a form, a graph, the local PHP SDK, session recovery and an equipment-loan request record.
