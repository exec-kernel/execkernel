class EventEmitter {
  constructor() {
    this.listeners = new Map();
  }

  on(event, handler) {
    if (!this.listeners.has(event)) {
      this.listeners.set(event, new Set());
    }

    this.listeners.get(event).add(handler);
    return () => this.off(event, handler);
  }

  off(event, handler) {
    const handlers = this.listeners.get(event);
    if (!handlers) {
      return;
    }

    handlers.delete(handler);
    if (handlers.size === 0) {
      this.listeners.delete(event);
    }
  }

  emit(event, payload) {
    const handlers = this.listeners.get(event);
    if (!handlers) {
      return;
    }

    for (const handler of [...handlers]) {
      try {
        const result=handler(payload);
        if(result && typeof result.then==='function') Promise.resolve(result).catch(()=>{});
      } catch (_) {
        // Best-effort observers cannot change an operation outcome.
      }
    }
  }
}

module.exports = EventEmitter;
