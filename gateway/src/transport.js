import { createDeflate, constants as zlibConstants } from 'node:zlib';
import { logger } from './logger.js';

/**
 * The captured browser client selects `compress=zlib-stream` and keeps one
 * inflater for the lifetime of its WebSocket. We mirror that with one
 * persistent DEFLATE stream and a Z_SYNC_FLUSH boundary for every packet.
 */
export class GatewayTransport {
  constructor(ws, compression = null) {
    this.ws = ws;
    this.compression = compression;
    this.closed = false;
    this.queue = Promise.resolve();
    this.deflater = compression === 'zlib-stream'
      ? createDeflate({ level: 6 })
      : null;
    this.deflateError = null;
    this.deflater?.on('error', (error) => {
      this.deflateError = error;
      logger.warn('Gateway zlib stream failed', { error: error.message });
    });
  }

  send(packet) {
    if (this.closed || this.ws.readyState !== 1) return this.queue;
    const data = Buffer.from(JSON.stringify(packet), 'utf8');
    if (!this.deflater) {
      this.ws.send(data, { binary: false });
      return this.queue;
    }

    this.queue = this.queue
      .then(async () => {
        if (this.closed || this.ws.readyState !== 1) return;
        if (this.deflateError) throw this.deflateError;
        const compressed = await this.compressOne(data);
        if (!this.closed && this.ws.readyState === 1) {
          this.ws.send(compressed, { binary: true });
        }
      })
      .catch((error) => {
        // Closing a socket also destroys the deflater; pending queued writes may
        // reject as a consequence and should not be reported as runtime faults.
        if (this.closed) return;
        logger.error('Gateway packet compression failed', { error: error.message });
        if (this.ws.readyState === 1) this.ws.close(4000, 'Gateway compression failed');
      });
    return this.queue;
  }

  compressOne(data) {
    const chunks = [];
    const collect = (chunk) => chunks.push(chunk);
    this.deflater.on('data', collect);

    return new Promise((resolve, reject) => {
      this.deflater.write(data, (writeError) => {
        if (writeError) {
          this.deflater.off('data', collect);
          reject(writeError);
          return;
        }
        this.deflater.flush(zlibConstants.Z_SYNC_FLUSH, (flushError) => {
          this.deflater.off('data', collect);
          if (flushError) {
            reject(flushError);
            return;
          }
          resolve(Buffer.concat(chunks));
        });
      });
    });
  }

  close() {
    if (this.closed) return;
    this.closed = true;
    if (this.deflater && !this.deflater.destroyed) this.deflater.destroy();
  }
}
