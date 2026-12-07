---
title: "Webhooks"
description: "Notify another service when something happens, with signatures, retries and queues."
---

In [Reacting to events](reacting-to-events.md), a listener updates a local summary when a session moves. A webhook listener can instead notify another service. Here we will complete a small review process, send a signed notification to a local receiver and observe what happens if delivery fails.

Three pieces take part: a **subscription** in the graph (where to send notifications and which events to send), a **listener** that turns runtime events into messages, and a **dispatcher** that sends or queues them. A subscription on its own sends nothing.

## Prepare the example

Download these four files beside your PHP project's `vendor/`:

- [webhook-graph.json](https://docs.execkernel.org/examples/extending/webhook-graph.json): the review-notice graph, with one choice leading from node 10 to terminal 20.
- [webhook-send.php](https://docs.execkernel.org/examples/extending/webhook-send.php): loads the graph, configures the listener and confirms the session before publishing.
- [webhook-dispatcher.php](https://docs.execkernel.org/examples/extending/webhook-dispatcher.php): HTTP delivery and retry configuration.
- [webhook-receiver.php](https://docs.execkernel.org/examples/extending/webhook-receiver.php): local inspection receiver, with signature verification and a controlled temporary failure.

The sender uses PHP's cURL extension. The receiver uses PHP's development server only for this local test. You do not need to deploy the ExecKernel HTTP API.

The graph contains this subscription:

```json
{
  "url": "http://127.0.0.1:8089/webhook",
  "events": ["execkernel.node.terminal"]
}
```

The example supplies the signing secret from the environment when loading the definition. Keep credentials and full webhook payloads private, and allow only destinations trusted by your application. For an application adapter that supplies a secret at dispatch time instead, see [Securing your integration](../production/security.md).

## Start the receiver

The receiver checks the HMAC over the **raw request body**, then validates the event. For each delivery identity, the first valid request will return 503 when the failure flag is enabled.

Set a shared test secret and create a fresh private directory for captured requests. This shell example uses OpenSSL to generate the secret:

```bash
export WEBHOOK_SECRET="$(openssl rand -hex 32)"
export WEBHOOK_RECEIVER_DIR="$(mktemp -d)"
chmod 700 "$WEBHOOK_RECEIVER_DIR"
WEBHOOK_FAIL_FIRST=1 php -S 127.0.0.1:8089 webhook-receiver.php
```

Keep the server on loopback. The receiver records raw bodies and headers for inspection; it is not a production receiver, a business transaction or an implementation of durable deduplication.

## Send the notification

In another terminal, with the same `WEBHOOK_SECRET` and working directory, run:

```bash
php webhook-send.php en direct 3
```

The third argument permits three total attempts, including the first one. The script registers a `WebhookRuntimeListener` for the graph, and uses the configured dispatcher for delivery.

It starts the session, saves it, then chooses edge 101. Both successful results use deferred events and confirm the filesystem save before publishing the corresponding batch. The terminal notification therefore follows confirmed progress. The example uses fixed identifiers and one writer; use a fresh test directory for independent runs, not your application's live session storage.

![The receiver responds 503 to the first attempt and 200 to the second; the retry carries the same delivery.](https://docs.execkernel.org/docs-assets/extending/webhook-retry-en.svg)

The sender reports terminal node 20. The receiver's `requests.jsonl` contains two requests, with HTTP statuses 503 and 200. Compare their raw bodies, `delivery_id`, signature and idempotency header: the retry represents the same delivery, not another navigation.

Stop the test server when finished. To repeat the experiment, use a fresh receiver log directory.

## Events and scope

| Event | Sent when |
| --- | --- |
| `execkernel.node.enter` | A session starts or reaches a node |
| `execkernel.edge.traverse` | A choice is taken |
| `execkernel.session.update` | A session starts or moves |
| `execkernel.node.terminal` | A final node is reached |
| `execkernel.rule.block` | A rule blocks an attempted choice |

Subscriptions can be on the graph, a node or an edge. For each event, all matching subscriptions at the first matching scope are selected. Edge events check the edge, then its source node, then the graph. Node events check that node, then the graph. A broader subscription is not added if a more specific matching scope exists.

Successful events describe the result; a rule-block notification can contain candidate context. Do not treat either kind of message as authorization for unrelated application actions.

## Retries and delivery failures

| Response | What the dispatcher does |
| --- | --- |
| `2xx` | Done |
| Timeout, network error, `408`, `429`, `5xx` | Retries while attempts remain |
| Other statuses, including `3xx` | Stops with a delivery error; redirects are not followed |

Direct delivery is synchronous: the publishing call waits for the dispatcher, including its configured retry delays. It does not interpret `Retry-After` or schedule a later background attempt.

In the helper, the circuit opens after three consecutive failed **deliveries** to the same URL, not after three individual attempts. The next trial becomes possible after its configured recovery interval. Circuit state lives in the dispatcher object; it is not shared across workers.

The listener reports a final dispatch failure through its optional `failureObserver`. The confirmed session is not undone. A direct call to the dispatcher can throw `WebhookRetryExceededException` or `WebhookCircuitOpenException`; handle that outcome independently of the session.

## Queue instead of waiting

Run the same sender against a fresh receiver directory, changing its mode:

```bash
php webhook-send.php en queued 3
```

`AsyncWebhookDispatcher` calls the supplied queue's `enqueue()`. The example prints an enqueued message at node 20, then explicitly sends that item through the HTTP dispatcher. That second step is application code, not an engine worker.

The included `InMemoryWebhookQueue` only lasts as long as its object. Reading `items()` does not remove or acknowledge them. Persistent storage, worker lifecycle, acknowledgements and recovery of pending messages are your application's responsibility.

## On the receiving side

Verify the signature before trusting the body. A valid signature does not establish that a notification is new, that the sender is entitled to every business action, or that a previous request failed to arrive.

A timeout can occur after processing. Record `delivery_id` alongside the business result, ideally in the same application transaction, and return the recorded outcome for repeat deliveries. An `Idempotency-Key` header does not implement deduplication on its own.

Publish only after a confirmed save if the receiving system must observe confirmed progress. Deferred publication does not create an atomic session-and-message transaction or a durable outbox. See [Reacting to events](reacting-to-events.md) and [Webhook contracts and signatures](https://docs.execkernel.org/reference/webhook-contracts-signatures/) for the wire contract.
