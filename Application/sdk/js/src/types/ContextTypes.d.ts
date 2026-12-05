import { JsonPrimitive, JsonValue } from './JsonTypes';

export type ContextValue = JsonValue;
export type Context = Record<string, ContextValue>;
/** The convenience builder deliberately retains its historical flat contract. */
export type BuilderContextValue = JsonPrimitive | JsonPrimitive[];
export type BuilderContext = Record<string, BuilderContextValue>;
