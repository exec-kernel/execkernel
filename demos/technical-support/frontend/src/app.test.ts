import { describe, expect, it } from 'vitest';
import { app } from './app';
describe('application infrastructure', () => {
  it('uses its own route and integration identifier', () => {
    expect(app.id).toBe("technical-support");
    expect(app.base).toBe("/support/");
    expect(app.mode).toBe("remote");
  });
});
