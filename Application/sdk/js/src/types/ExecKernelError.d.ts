import { JsonObject } from './JsonTypes';
export interface ExecKernelErrorPayload {
  ek_code?: string;
  type?: string;
  message?: string;
  context?: JsonObject;
  severity?: string;
  hint?: string | null;
}
export class ExecKernelError extends Error {
  ekCode: string;
  context: JsonObject;
  type: string;
  severity?: string;
  hint?: string | null;
  constructor(payload: ExecKernelErrorPayload);
  isCode(prefix: string): boolean;
  static fromUnknown(error: unknown): ExecKernelError;
}
