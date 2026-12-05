import { Context } from './ContextTypes';
export interface SessionHistory {
  edges?: number[];
  nodes?: number[];
  overflow_policy?: string;
}
/** Legacy reduced snapshots are supported. This is not server persistence. */
export interface SessionState {
  session_id?: string;
  sessionId?: string;
  graph_code?: string;
  flow_id?: number | string | null;
  current_node?: number;
  currentNode?: number;
  node_id?: number;
  nodeId?: number;
  is_terminal?: boolean;
  isTerminal?: boolean;
  context?: Context;
  history?: SessionHistory | number[];
  edges?: number[];
  nodes?: number[];
  created_at?: number;
  updated_at?: number;
  last_transition_at?: number;
  graph_version?: string | null;
  dsl_version?: string | null;
}
export interface SessionTimestamps {
  created_at?: number;
  updated_at?: number;
  last_transition_at?: number;
}
