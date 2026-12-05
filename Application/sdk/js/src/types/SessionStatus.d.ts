export interface SessionStatusResponse {
  currentNode: number;
  nodeStatus?: string | null;
  logsTail?: unknown[] | null;
}
