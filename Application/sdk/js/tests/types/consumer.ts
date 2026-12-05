import { ExecKernelClient, Session, HttpTransport, ContextBuilder, EdgeChoiceBuilder, ExecKernelError,
  isNodePayload, isTerminalPayload, type Payload, type Context, type SessionSnapshot } from '../../index';
const context: Context = { nested: { list: [0, null, { enabled: true }] } };
const client = new ExecKernelClient({ baseUrl: 'https://example.test', flowId: 'demo', correlationId: null });
const builder = new ContextBuilder({ v: 1, list: [false, null] });
const choice = new EdgeChoiceBuilder().withEdgeId(0).withContext(builder).toObject();
const transport = new HttpTransport({ baseUrl: 'https://example.test' });
transport.setSessionId(null);
async function exercise() {
  const session = await client.startSession(context);
  if (session.sessionId) {
    await client.status(session.sessionId);
    const p = await session.selectEdge(choice.edge_id);
    if (isNodePayload(p)) {
      const id: number = p.nodeId;
      const label: string | null | undefined = p.edges[0]?.label;
      void id; void label;
    }
    if (isTerminalPayload(p)) {
      const content: string | null | undefined = p.outputs[0]?.content;
      void content;
    }
  }
  const snapshot: SessionSnapshot = session.export();
  if(snapshot.state) snapshot.state.current_node = 0;
  const restored = new Session().import(snapshot);
  void restored.context;void restored.history;void restored.timestamps;
  // @ts-expect-error live state is read-only
  restored.state.current_node = 3;
  // @ts-expect-error invalid identifier type
  await restored.selectEdge('0');
  // @ts-expect-error flat convenience builder does not accept nested records
  new ContextBuilder({ nested: { v: 1 } });
  const error = ExecKernelError.fromUnknown({error:{code:'EK-SESSION-002'}});
  if(error.isCode('EK-SESSION')) void error.context;
  await transport.post('/query', { n: 1 }, { sessionId: null });
}
void exercise;
