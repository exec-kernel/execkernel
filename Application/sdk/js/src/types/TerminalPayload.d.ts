import { JsonObject } from './JsonTypes';
export interface TerminalOutputPayload {
  type: string;
  url?: string | null;
  label?: string | null;
  lang?: string | null;
  content?: string | null;
  openBehavior?: string | null;
}
export interface TerminalPayload {
  type: 'terminal';
  nodeId: number;
  title?: string | null;
  subtitle?: string | null;
  description?: string | null;
  extras?: JsonObject | null;
  outputs: TerminalOutputPayload[];
}
