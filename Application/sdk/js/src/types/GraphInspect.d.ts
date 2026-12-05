export interface GraphNode {
  id: number;
  isTerminal: boolean;
}

export interface GraphEdge {
  id: number;
  fromNode: number;
  toNode: number;
}

export interface GraphLabel {
  edgeId: number;
  lang: string;
  text: string;
  description?: string | null;
  extras?: Record<string, unknown> | null;
}

export interface GraphInspectResponse {
  nodes: GraphNode[];
  edges: GraphEdge[];
  labels: GraphLabel[];
}
