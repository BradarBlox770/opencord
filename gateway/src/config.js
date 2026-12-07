function number(name, fallback, min, max) {
  const parsed = Number.parseInt(process.env[name] ?? '', 10);
  if (!Number.isFinite(parsed)) return fallback;
  return Math.min(max, Math.max(min, parsed));
}

const origins = (process.env.ALLOWED_ORIGINS ?? '*')
  .split(',')
  .map((value) => value.trim())
  .filter(Boolean);

export const config = Object.freeze({
  host: process.env.HOST ?? '127.0.0.1',
  port: number('PORT', 3001, 1, 65535),
  gatewayVersion: number('GATEWAY_VERSION', 9, 1, 99),
  heartbeatInterval: number('HEARTBEAT_INTERVAL', 30000, 5000, 120000),
  heartbeatTimeoutMultiplier: Number(process.env.HEARTBEAT_TIMEOUT_MULTIPLIER ?? 2.5),
  sessionTtlMs: number('SESSION_TTL_MS', 60000, 10000, 3600000),
  sessionHistoryLimit: number('SESSION_HISTORY_LIMIT', 2000, 100, 20000),
  messagePollIntervalMs: number('MESSAGE_POLL_INTERVAL_MS', 1000, 250, 30000),
  messageSnapshotLimit: number('MESSAGE_SNAPSHOT_LIMIT', 1000, 100, 10000),
  maxConnections: number('MAX_CONNECTIONS', 500, 1, 100000),
  maxPayloadBytes: number('MAX_PAYLOAD_BYTES', 1048576, 1024, 16777216),
  allowedOrigins: origins,
  logLevel: process.env.LOG_LEVEL ?? 'info',
  db: Object.freeze({
    host: process.env.DB_HOST ?? '127.0.0.1',
    port: number('DB_PORT', 3306, 1, 65535),
    database: process.env.DB_DATABASE ?? 'opencord',
    user: process.env.DB_USERNAME ?? 'opencord',
    password: process.env.DB_PASSWORD ?? '',
    connectionLimit: number('DB_CONNECTION_LIMIT', 10, 1, 100),
  }),
});
