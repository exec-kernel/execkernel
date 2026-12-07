import type { DeepReadonly, Payload } from '@execkernel/sdk';

export function describe(payload: DeepReadonly<Payload>): string[] {
  return payload.type === 'node'
    ? payload.edges.map(edge => edge.label ?? String(edge.id))
    : payload.outputs.flatMap(o => typeof o.content === 'string' ? [o.content] : []);
}
