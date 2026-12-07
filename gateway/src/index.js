import 'dotenv/config';
import { config } from './config.js';
import { logger } from './logger.js';
import { OpenCordDatabase } from './database.js';
import { OpenCordGateway } from './gateway.js';
import { createGatewayHttpServer } from './http-server.js';

const repository = OpenCordDatabase.create();
let gateway;
let httpServer;
let shuttingDown = false;

async function shutdown(signal) {
  if (shuttingDown) return;
  shuttingDown = true;
  logger.info(`Received ${signal}; shutting down`);
  gateway?.stop();
  if (httpServer?.listening) {
    await new Promise((resolve) => httpServer.close(resolve));
  }
  await repository.close().catch((error) => logger.warn('Database close failed', { error: error.message }));
  process.exit(0);
}

async function main() {
  await repository.pool.query('SELECT 1');
  gateway = new OpenCordGateway({ repository });
  await gateway.start();
  const service = createGatewayHttpServer({ gateway });
  httpServer = service.server;
  await new Promise((resolve, reject) => {
    httpServer.once('error', reject);
    httpServer.listen(config.port, config.host, resolve);
  });
  logger.info('OpenCord Gateway is listening', {
    host: config.host,
    port: config.port,
    version: config.gatewayVersion,
    path: '/gateway',
  });
}

process.once('SIGINT', () => void shutdown('SIGINT'));
process.once('SIGTERM', () => void shutdown('SIGTERM'));

main().catch(async (error) => {
  logger.error('Gateway startup failed', { error: error.message });
  await repository.close().catch(() => {});
  process.exit(1);
});
