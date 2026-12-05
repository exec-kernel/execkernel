import { describe, expect, it } from 'vitest';
import { app } from './app';
describe('application infrastructure', () => {
  it('uses its own route and integration identifier', () => {
    expect(app.id).toBe("product-configurator");
    expect(app.base).toBe("/configurator/");
    expect(app.mode).toBe("local");
  });
});
