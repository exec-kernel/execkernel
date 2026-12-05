import { describe, expect, it } from 'vitest';
import { app } from './app';
describe('application infrastructure', () => {
  it('uses its own route and integration identifier', () => {
    expect(app.id).toBe("showcase");
    expect(app.base).toBe("/");
    expect(app.mode).toBe("portal");
  });
});
