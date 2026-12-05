import { EdgePayload } from './EdgePayload';
import { JsonObject } from './JsonTypes';
export interface NodePayload {
  type: 'node';
  nodeId: number;
  title?: string | null;
  subtitle?: string | null;
  description?: string | null;
  extras?: JsonObject | null;
  edges: EdgePayload[];
}
