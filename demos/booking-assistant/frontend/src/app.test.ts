import { describe, expect, it } from 'vitest';
import { app } from './app';
describe('application infrastructure', () => {
  it('uses its own route and integration identifier', () => {
    expect(app.id).toBe("booking-assistant");
    expect(app.base).toBe("/booking/");
    expect(app.mode).toBe("remote");
  });
});
