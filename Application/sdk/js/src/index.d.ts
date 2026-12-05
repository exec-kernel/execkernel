import { ExecKernelError as ExecKernelErrorClass } from './types/ExecKernelError';
import { GraphInspectResponse } from './types/GraphInspect';
import { NodePayload } from './types/NodePayload';
import { Payload } from './types/Payload';
import { SessionStatusResponse } from './types/SessionStatus';
import { TerminalPayload } from './types/TerminalPayload';
import { Context, ContextValue, BuilderContext, BuilderContextValue } from './types/ContextTypes';
import { JsonObject, JsonValue } from './types/JsonTypes';
import { SessionState, SessionHistory, SessionTimestamps } from './types/SessionState';

export type { NodePayload, TerminalPayload, SessionState, Context, ContextValue, BuilderContext,
  BuilderContextValue, GraphInspectResponse, JsonObject, JsonValue, Payload, SessionStatusResponse,
  SessionHistory, SessionTimestamps };
export type DeepReadonly<T> = T extends readonly (infer U)[] ? readonly DeepReadonly<U>[]
  : T extends object ? {readonly [K in keyof T]: DeepReadonly<T[K]>} : T;

export interface ExecKernelClientOptions {
  baseUrl: string;
  flowId: string;
  apiKey?: string;
  fetchImpl?: typeof fetch;
  lang?: string;
  correlationId?: string | null;
}
export class EventEmitter<TEvents = unknown> {
  on(event: string, handler: (payload: TEvents) => void | Promise<void>): () => void;
  off(event: string, handler: (payload: TEvents) => void | Promise<void>): void;
  emit(event: string, payload?: TEvents): void;
}
export interface SessionSnapshotPayload {
  sessionId?: string;
  session_id?: string;
  state?: SessionState;
  payload?: Payload | null;
  flowId?: string;
  flow_id?: string;
  lang?: string | null;
  correlationId?: string | null;
  correlation_id?: string | null;
}
export class ContextBuilder {
  constructor(values?: BuilderContext);
  static from(values?: BuilderContext): ContextBuilder;
  with(key: string, value: BuilderContextValue): ContextBuilder;
  remove(key: string): ContextBuilder;
  merge(values: BuilderContext): ContextBuilder;
  toObject(): BuilderContext;
  toJSON(): BuilderContext;
}
export class EdgeChoiceBuilder {
  constructor(args?: { edgeId?: number | null; context?: BuilderContext | ContextBuilder; lang?: string | null });
  withEdgeId(edgeId: number): EdgeChoiceBuilder;
  withContext(context: BuilderContext | ContextBuilder): EdgeChoiceBuilder;
  withLang(lang: string | null): EdgeChoiceBuilder;
  toObject(): EdgeChoicePayload;
  toJSON(): EdgeChoicePayload;
  toJson(): string;
}
export function isNodePayload(payload: unknown): payload is DeepReadonly<NodePayload>;
export function isTerminalPayload(payload: unknown): payload is DeepReadonly<TerminalPayload>;
export const PayloadTypeGuards: { isNodePayload: typeof isNodePayload; isTerminalPayload: typeof isTerminalPayload };

export interface RequestScope {
  sessionId?: string | null;
  correlationId?: string | null;
}
export class HttpTransport {
  constructor(args: { baseUrl: string; apiKey?: string; fetchImpl?: typeof fetch; emitter?: EventEmitter;
    correlationId?: string | null; sessionId?: string | null });
  post<T = JsonObject>(path: string, body?: JsonObject, scope?: RequestScope): Promise<T>;
  get<T = JsonObject>(path: string, scope?: RequestScope): Promise<T>;
  delete<T = JsonObject>(path: string, scope?: RequestScope): Promise<T>;
  setSessionId(id: string | null): void;
  setCorrelationId(id: string | null): void;
}
export interface SessionTransport {
  post(path: string, body: JsonObject, scope?: RequestScope): Promise<unknown>;
}
export class Session {
  readonly sessionId?: string;
  readonly state: DeepReadonly<SessionState>;
  readonly currentPayload: DeepReadonly<Payload> | null;
  transport?: SessionTransport | null;
  emitter?: EventEmitter | null;
  readonly flowId?: string;
  readonly lang?: string | null;
  readonly correlationId: string | null;
  constructor(args?: { sessionId?: string; state?: SessionState; payload?: Payload | null;
    transport?: SessionTransport | null; emitter?: EventEmitter | null; flowId?: string;
    lang?: string | null; correlationId?: string | null });
  get currentNode(): DeepReadonly<NodePayload> | null;
  get context(): DeepReadonly<Context> | null;
  get history(): DeepReadonly<SessionHistory | number[]> | null;
  get timestamps(): SessionTimestamps | null;
  start(context?: Context): Promise<DeepReadonly<Payload>>;
  selectEdge(edgeId: number, context?: Context): Promise<DeepReadonly<Payload>>;
  import(snapshot: SessionSnapshotPayload): this;
  export(): SessionSnapshotPayload & {state: SessionState; payload: Payload | null; correlationId: string | null};
}
export class ExecKernelClient extends EventEmitter {
  constructor(options: ExecKernelClientOptions);
  startSession(context?: Context): Promise<Session>;
  inspect(flowId?: string): Promise<GraphInspectResponse>;
  status(sessionId: string): Promise<SessionStatusResponse>;
  destroy(sessionId: string): Promise<boolean>;
  restoreSession(session: string | SessionSnapshotPayload): Promise<Session>;
}
export type SessionSnapshot = SessionSnapshotPayload;
export interface EdgeChoicePayload { edge_id: number; context?: BuilderContext; lang?: string; }
export interface SessionStartPayload { flow: string; context?: Context; lang?: string; }
export interface SessionNavigatePayload { session_id: string; edge_id: number; context?: Context; lang?: string | null; }
export interface SessionResumePayload { session_id: string; lang?: string | null; }
/** Wire payload may use snake_case; the client normalizes it before exposing Session. */
export interface SessionResponsePayload { session_id?: string; sessionId?: string; state: SessionState; payload: JsonObject; persisted?: boolean; trace_id?: string; }
export { ExecKernelErrorClass as ExecKernelError };
