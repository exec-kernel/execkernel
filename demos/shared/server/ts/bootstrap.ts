import { readFileSync } from 'node:fs';
import { DatabaseSync } from 'node:sqlite';
import { FastifyInstance, FastifyReply, FastifyRequest } from 'fastify';
import cookiePlugin from '@fastify/cookie';
import { ExecKernelClient } from '@execkernel/sdk';
import { VisitorStore } from './visitor-store';

export async function registerShowcase(app: FastifyInstance, id: string, prefix: string): Promise<void> {
  const store = new VisitorStore(new DatabaseSync('/var/lib/showcase/'+id+'/workspace.sqlite'));
  const secure = process.env.SHOWCASE_SECURE_COOKIES === '1';
  const cookie = 'ek_' + id.replaceAll('-', '_') + '_v';
  const token = readFileSync('/run/showcase/api-token','utf8').trim();
  if (!/^[a-f0-9]{64}$/.test(token)) throw new Error('Service credential unavailable');
  // Preparation health probe only; business flows are wired in the individual demo stints.
  const engine = new ExecKernelClient({baseUrl:'http://showcase-engine-http:8081',flowId:'showcase-prep-smoke',apiKey:token,lang:'en'});
  await app.register(cookiePlugin);
  app.addHook('onSend', async (_request, reply, payload) => {
    reply.header('Cache-Control','no-store');
    return payload;
  });
  app.setErrorHandler((error,_request,reply) => {
    const status = error !== null && typeof error === 'object' && 'statusCode' in error ? error.statusCode : undefined;
    const code = typeof status === 'number' && Number.isInteger(status) && status >= 400 && status < 500 ? status : 503;
    void reply.code(code).send({error:code === 503 ? 'workspace_unavailable' : 'invalid_request'});
  });
  const workspace = (request: FastifyRequest, reply: FastifyReply, reset: boolean) => {
    const existing = request.cookies[cookie];
    if (reset && request.headers.origin !== (secure?'https://':'http://') + request.headers.host) return reply.code(403).send({error:'origin_required'});
    const result = reset ? store.reset(existing) : store.open(existing);
    if (result.created) reply.setCookie(cookie,result.token,{
      path:prefix+'/', httpOnly:true, sameSite:'strict', secure,
      maxAge:Math.max(0,result.workspace.expiresAt-Math.floor(Date.now()/1000))
    });
    return {app:id,...result.workspace};
  };
  app.get(prefix+'/api/healthz', async () => {
    store.health();
    await engine.inspect();
    return {status:'ok',app:id,mode:'remote'};
  });
  // Graph inspection only: no HTTP session is created by this preparation view.
  app.get(prefix+'/api/inspection',async () => {
    const graph=await engine.inspect();
    return {mode:'remote',graphCode:'showcase-prep-smoke',provenance:'sdk-inspect',
      graph:{nodes:graph.nodes.map(n=>({id:n.id,isTerminal:n.isTerminal})),
        edges:graph.edges.map(e=>({id:e.id,fromNode:e.fromNode,toNode:e.toNode})),
        labels:graph.labels.map(l=>({edgeId:l.edgeId,lang:l.lang,text:l.text}))}};
  });
  app.get(prefix+'/api/workspace',(request,reply) => workspace(request,reply,false));
  app.post(prefix+'/api/workspace/reset',(request,reply) => workspace(request,reply,true));
}
