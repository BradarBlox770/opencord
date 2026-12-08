import http from 'node:http';
import { WebSocketServer } from 'ws';
import { config } from './config.js';
import { logger } from './logger.js';

function sendHttp(response, status, body) {
  const encoded = Buffer.from(JSON.stringify(body));
  response.writeHead(status, {
    'content-type': 'application/json; charset=utf-8',
    'content-length': encoded.length,
    'cache-control': 'no-store',
    'x-content-type-options': 'nosniff',
  });
  response.end(encoded);
}

function originAllowed(origin, allowedOrigins) {
  if (allowedOrigins.includes('*') || !origin) return true;
  try {
    const parsed = new URL(origin);
    return allowedOrigins.some((allowed) => {
      if (allowed === origin) return true;
      try { return new URL(allowed).origin === parsed.origin; } catch { return false; }
    });
  } catch {
    return false;
  }
}

export function createGatewayHttpServer({ gateway, settings = config }) {
  const server = http.createServer((request, response) => {
    const path = new URL(request.url ?? '/', 'http://localhost').pathname;
    if (request.method === 'GET' && path === '/health') {
      sendHttp(response, 200, {
        status: 'ok',
        service: 'opencord-gateway',
        protocol_version: settings.gatewayVersion,
        active_websockets: wss.clients.size,
      });
      return;
    }
    sendHttp(response, path === '/' ? 200 : 404, path === '/'
      ? { service: 'OpenCord Gateway', health: '/health', websocket: '/gateway' }
      : { message: 'Not Found' });
  });

  const wss = new WebSocketServer({
    noServer: true,
    clientTracking: true,
    perMessageDeflate: false,
    maxPayload: settings.maxPayloadBytes,
    skipUTF8Validation: false,
  });

  server.on('upgrade', (request, socket, head) => {
    let url;
    try { url = new URL(request.url ?? '/', 'http://localhost'); } catch {
      socket.write('HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n');
      socket.destroy();
      return;
    }

    // Some clients probe the trailing-slash form before using /gateway.
    if (url.pathname !== '/gateway' && url.pathname !== '/gateway/') {
      socket.write('HTTP/1.1 404 Not Found\r\nConnection: close\r\n\r\n');
      socket.destroy();
      return;
    }
    if (wss.clients.size >= settings.maxConnections) {
      socket.write('HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\n\r\n');
      socket.destroy();
      return;
    }
    if (!originAllowed(request.headers.origin, settings.allowedOrigins)) {
      socket.write('HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n');
      socket.destroy();
      return;
    }

    const encoding = url.searchParams.get('encoding') ?? 'json';
    const version = Number(url.searchParams.get('v') ?? settings.gatewayVersion);
    if (encoding !== 'json' || version !== settings.gatewayVersion) {
      socket.write('HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n');
      socket.destroy();
      return;
    }
    const compression = url.searchParams.get('compress');
    if (compression !== null && compression !== 'zlib-stream') {
      socket.write('HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n');
      socket.destroy();
      return;
    }

    wss.handleUpgrade(request, socket, head, (ws) => {
      // Preserve the gateway-level compression query; ws per-message compression
      // is deliberately disabled because zlib-stream is a continuous DEFLATE stream.
      ws.gatewayCompression = compression;
      wss.emit('connection', ws, request);
    });
  });

  wss.on('connection', (ws, request) => {
    logger.info('WebSocket connected', {
      remoteAddress: request.socket.remoteAddress ?? 'unknown',
    });
    gateway.attachSocket(ws, request, ws.gatewayCompression ?? null);
  });

  wss.on('error', (error) => logger.error('WebSocket server error', { error: error.message }));

  return { server, wss };
}
