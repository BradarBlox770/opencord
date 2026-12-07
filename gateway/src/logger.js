const priorities = { debug: 10, info: 20, warn: 30, error: 40 };
const threshold = priorities[process.env.LOG_LEVEL ?? 'info'] ?? priorities.info;

function write(level, message, details) {
  if (priorities[level] < threshold) return;
  const suffix = details === undefined ? '' : ` ${JSON.stringify(details)}`;
  const line = `${new Date().toISOString()} [${level.toUpperCase()}] ${message}${suffix}`;
  (level === 'error' ? console.error : level === 'warn' ? console.warn : console.log)(line);
}

export const logger = Object.freeze({
  debug: (message, details) => write('debug', message, details),
  info: (message, details) => write('info', message, details),
  warn: (message, details) => write('warn', message, details),
  error: (message, details) => write('error', message, details),
});
