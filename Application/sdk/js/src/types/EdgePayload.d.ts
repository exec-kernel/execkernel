import { JsonObject } from './JsonTypes';
export interface EdgeLabel {
  text: string;
  description?: string | null;
  extras?: JsonObject | null;
}
export interface EdgePayload {
  id: number;
  label?: string | null;
  from?: number;
  to?: number;
  labels?: EdgeLabel[];
  enabled?: boolean;
  availability?: 'available' | 'blocked' | 'pending';
  disabledReason?: string | null;
}
