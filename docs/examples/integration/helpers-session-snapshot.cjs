'use strict';

const {
  ExecKernelClient,
  ExecKernelError,
  ContextBuilder,
  EdgeChoiceBuilder,
  Session,
  isNodePayload,
  isTerminalPayload,
} = require('@execkernel/sdk');

function viewFor(session) {
  const payload = session.currentPayload;
  if (isNodePayload(payload)) {
    return {
      heading: payload.title ?? '',
      choices: payload.edges.map(edge => ({
        edgeId: edge.id,
        label: edge.label ?? String(edge.id),
        enabled: edge.enabled !== false,
      })),
    };
  }
  if (isTerminalPayload(payload)) {
    return {
      heading: payload.title ?? '',
      messages: payload.outputs.flatMap(output =>
        output.type === 'content' && typeof output.content === 'string'
          ? [output.content] : []),
      links: payload.outputs.flatMap(output =>
        (output.type === 'url' || output.type === 'redirect')
          && typeof output.url === 'string'
          ? [{ label: output.label ?? output.url, url: output.url }] : []),
    };
  }
  throw new Error('No displayable payload.');
}

async function main() {
  const baseUrl = process.env.EXECKERNEL_BASE_URL;
  const apiKey = process.env.EXECKERNEL_API_TOKEN;
  if (!baseUrl || !apiKey) {
    throw new Error('Set EXECKERNEL_BASE_URL and EXECKERNEL_API_TOKEN.');
  }
  const client = new ExecKernelClient({
    baseUrl,
    apiKey,
    flowId: process.env.EXECKERNEL_GRAPH_CODE || 'learning-path',
    lang: process.env.EXECKERNEL_LANG || 'en',
  });
  const base = ContextBuilder.from({ practiceEnabled: false });
  const context = base.with('practiceEnabled', true);
  const choice = new EdgeChoiceBuilder()
    .withEdgeId(101)
    .withContext(context)
    .toObject();

  const live = await client.startSession(context.toObject());
  const sessionId = live.sessionId;
  if (!sessionId) throw new Error('Missing session identifier.');
  try {
    const savedJson = JSON.stringify(live.export());
    await live.selectEdge(choice.edge_id, choice.context ?? {});

    // Both operations below restore a local representation, without HTTP.
    const detached = new Session().import(JSON.parse(savedJson));
    const cached = await client.restoreSession(JSON.parse(savedJson));

    // Passing the identifier instead makes a request to the API.
    const backend = await client.restoreSession(sessionId);
    console.log(JSON.stringify({
      baseContext: base.toObject(),
      request: choice,
      detachedView: viewFor(detached),
      cachedView: viewFor(cached),
      backendView: viewFor(backend),
    }, null, 2));
  } finally {
    await client.destroy(sessionId);
  }
}

if (require.main === module) {
  main().catch(error => {
    console.error(error instanceof ExecKernelError
      ? error.ekCode
      : error instanceof Error ? error.message : 'Unexpected failure.');
    process.exitCode = 1;
  });
}
