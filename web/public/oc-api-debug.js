/* OpenCord API diagnostics. Enable/disable through window.OPENCORD_API_DEBUG. */
(() => {
  'use strict';
  if (window.__OC_API_DEBUG_INSTALLED__) return;
  window.__OC_API_DEBUG_INSTALLED__ = true;
  if (window.OPENCORD_API_DEBUG === false) return;

  const STORAGE_KEY = 'opencord.api-debug.logs.v1';
  const MAX_LOGS = 120;
  const SECRET_KEY = /(authorization|token|password|passwd|secret|cookie|session|email|captcha|mfa|code|key)/i;
  const startedAt = performance.now();
  let panel;
  let output;
  let entries = [];

  try {
    const saved = JSON.parse(localStorage.getItem(STORAGE_KEY) || '[]');
    if (Array.isArray(saved)) entries = saved.slice(-MAX_LOGS);
  } catch { /* Storage may be unavailable. */ }

  function redact(value, key = '', depth = 0) {
    if (SECRET_KEY.test(key)) return '[REDACTED]';
    if (depth > 5) return '[MAX_DEPTH]';
    if (value == null || typeof value === 'boolean' || typeof value === 'number') return value;
    if (typeof value === 'string') return value.length > 1000 ? value.slice(0, 1000) + '…' : value;
    if (Array.isArray(value)) return value.slice(0, 30).map((item) => redact(item, '', depth + 1));
    if (typeof value === 'object') {
      const clean = {};
      for (const [k, v] of Object.entries(value).slice(0, 80)) clean[k] = redact(v, k, depth + 1);
      return clean;
    }
    return String(value);
  }

  function safeUrl(raw) {
    try {
      const url = new URL(raw, location.href);
      const query = {};
      for (const [key, value] of url.searchParams) query[key] = redact(value, key);
      return { path: url.pathname, query };
    } catch { return { path: String(raw).slice(0, 500), query: {} }; }
  }

  function parseBody(body) {
    if (body == null) return null;
    if (typeof body === 'string') {
      try { return redact(JSON.parse(body)); } catch { return body.slice(0, 1000); }
    }
    if (body instanceof URLSearchParams) {
      const data = {};
      for (const [key, value] of body) data[key] = redact(value, key);
      return data;
    }
    if (body instanceof FormData) {
      const data = {};
      for (const [key, value] of body.entries()) data[key] = value instanceof File ? `[File ${value.name}, ${value.size} bytes]` : redact(value, key);
      return data;
    }
    if (body instanceof Blob) return `[Blob ${body.type || 'unknown'}, ${body.size} bytes]`;
    return '[Non-text request body]';
  }

  function persist() {
    try { localStorage.setItem(STORAGE_KEY, JSON.stringify(entries.slice(-MAX_LOGS))); } catch { /* Ignore quota/privacy mode. */ }
  }

  function render() {
    if (!output) return;
    output.textContent = entries.slice(-35).map((entry) => {
      const params = entry.params ? `\n  params: ${JSON.stringify(entry.params)}` : '';
      const response = entry.response ? `\n  response: ${JSON.stringify(entry.response)}` : '';
      return `[${entry.time}] ${entry.level.toUpperCase()} ${entry.method} ${entry.path} → ${entry.status ?? 'pending'} (${entry.duration ?? '?'}ms)${params}${response}`;
    }).join('\n\n');
    output.scrollTop = output.scrollHeight;
  }

  function log(level, method, url, details = {}) {
    const parsed = safeUrl(url);
    const entry = {
      time: new Date().toLocaleTimeString(),
      level,
      method: String(method || 'GET').toUpperCase(),
      path: parsed.path,
      params: redact({ query: parsed.query, body: details.body ?? undefined }),
      status: details.status ?? null,
      duration: details.duration == null ? null : Math.round(details.duration),
      response: details.response == null ? null : redact(details.response),
    };
    entries.push(entry);
    if (entries.length > MAX_LOGS) entries = entries.slice(-MAX_LOGS);
    persist();
    render();
    const fn = level === 'error' ? console.error : level === 'warn' ? console.warn : console.info;
    fn.call(console, `[OpenCord API ${level.toUpperCase()}]`, entry);
  }

  function isApi(url) {
    try { return new URL(url, location.href).pathname.startsWith('/api/'); } catch { return String(url).includes('/api/'); }
  }

  function responseProblem(url, status, text) {
    let parsed = null;
    try { parsed = JSON.parse(text); } catch { /* Not JSON. */ }
    if (status === 404) return { level: 'error', response: parsed ?? text.slice(0, 1000), reason: 'API_NOT_FOUND' };
    if (status >= 400) return { level: 'error', response: parsed ?? text.slice(0, 1000), reason: 'API_ERROR' };
    if (status !== 204 && text.trim() === '') return { level: 'warn', response: '[empty response body]', reason: 'EMPTY_RESPONSE' };
    if (Array.isArray(parsed) && parsed.length === 0 && /\/users\/@me\/(relationships|guilds)$/.test(new URL(url, location.href).pathname)) {
      return { level: 'warn', response: [], reason: 'EMPTY_COLLECTION' };
    }
    return null;
  }

  // Fetch instrumentation.
  if (typeof window.fetch === 'function') {
    const originalFetch = window.fetch.bind(window);
    window.fetch = async function(input, init = {}) {
      const url = typeof input === 'string' || input instanceof URL ? String(input) : input?.url || '';
      if (!isApi(url)) return originalFetch(input, init);
      const method = init.method || input?.method || 'GET';
      const body = parseBody(init.body);
      const started = performance.now();
      try {
        const response = await originalFetch(input, init);
        response.clone().text().then((text) => {
          const problem = responseProblem(url, response.status, text);
          const details = { body, status: response.status, duration: performance.now() - started, response: problem?.response };
          if (problem) log(problem.level, method, url, details);
          else log('info', method, url, { ...details, response: `HTTP ${response.status}` });
        }).catch(() => log('warn', method, url, { body, status: response.status, duration: performance.now() - started, response: '[response unreadable]' }));
        return response;
      } catch (error) {
        log('error', method, url, { body, duration: performance.now() - started, response: String(error?.message || error) });
        throw error;
      }
    };
  }

  // XMLHttpRequest instrumentation, used by some client subsystems.
  if (window.XMLHttpRequest) {
    const XHR = window.XMLHttpRequest;
    const originalOpen = XHR.prototype.open;
    const originalSend = XHR.prototype.send;
    XHR.prototype.open = function(method, url, ...rest) {
      this.__ocApiDebug = { method, url: String(url), started: 0 };
      return originalOpen.call(this, method, url, ...rest);
    };
    XHR.prototype.send = function(body) {
      const meta = this.__ocApiDebug;
      if (!meta || !isApi(meta.url)) return originalSend.call(this, body);
      meta.started = performance.now();
      meta.body = parseBody(body);
      this.addEventListener('loadend', () => {
        let responseText = '';
        try { responseText = this.responseType === '' || this.responseType === 'text' ? this.responseText : ''; } catch { /* Ignore binary responses. */ }
        const problem = responseProblem(meta.url, this.status, responseText);
        const details = { body: meta.body, status: this.status, duration: performance.now() - meta.started, response: problem?.response ?? `HTTP ${this.status}` };
        log(problem?.level || 'info', meta.method, meta.url, details);
      }, { once: true });
      return originalSend.call(this, body);
    };
  }

  function mountPanel() {
    if (panel || !document.body) return;
    panel = document.createElement('section');
    panel.id = 'oc-api-debug-panel';
    panel.style.cssText = 'position:fixed;z-index:2147483647;right:8px;bottom:8px;width:min(94vw,620px);max-height:48vh;background:#111214;color:#e7e7e7;border:1px solid #555;border-radius:8px;font:12px/1.4 monospace;box-shadow:0 4px 24px #0009;display:flex;flex-direction:column;';
    const bar = document.createElement('div');
    bar.style.cssText = 'display:flex;align-items:center;gap:8px;padding:7px;background:#202225;border-radius:8px 8px 0 0;';
    const title = document.createElement('strong'); title.textContent = 'OpenCord API Trace'; title.style.flex = '1';
    const button = (label, action) => { const b = document.createElement('button'); b.textContent = label; b.style.cssText = 'background:#3b3d44;color:white;border:0;border-radius:4px;padding:5px 8px;'; b.onclick = action; return b; };
    output = document.createElement('pre');
    output.style.cssText = 'white-space:pre-wrap;overflow:auto;margin:0;padding:8px;max-height:calc(48vh - 40px);overflow-wrap:anywhere;';
    bar.append(title,
      button('Copy', () => { const value = JSON.stringify(entries, null, 2); navigator.clipboard?.writeText(value).then(() => log('info', 'LOCAL', '/debug', { response: 'Logs copied' })).catch(() => {}); }),
      button('Clear', () => { entries = []; persist(); render(); }),
      button('Hide', () => { panel.style.display = 'none'; const show = document.getElementById('oc-api-debug-show'); if (show) show.style.display = 'block'; })
    );
    panel.append(bar, output);
    document.body.append(panel);
    const show = document.createElement('button'); show.id = 'oc-api-debug-show'; show.textContent = 'API Trace';
    show.style.cssText = 'display:none;position:fixed;z-index:2147483647;right:8px;bottom:8px;background:#202225;color:#fff;border:1px solid #777;border-radius:6px;padding:8px;font:12px monospace;';
    show.onclick = () => { panel.style.display = 'flex'; show.style.display = 'none'; };
    document.body.append(show);
    render();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mountPanel, { once: true });
  else mountPanel();
  log('info', 'INIT', '/api/', { response: `API tracing enabled (${Math.round(performance.now() - startedAt)}ms after document start)` });
})();
