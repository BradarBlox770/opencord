import test from 'node:test';
import assert from 'node:assert/strict';
import { OpenCordDatabase } from '../src/database.js';

class QueryPool {
  calls = [];
  async execute(sql, params) {
    this.calls.push({ sql, params });
    if (sql.includes('FROM guild_members AS gm\n') && sql.includes('UNION')) {
      return [[{ guild_id: '200' }, { guild_id: '201' }]];
    }
    if (sql.includes('FROM relationships')) {
      return [[{ visible_user_id: '101' }, { visible_user_id: '102' }]];
    }
    throw new Error(`Unexpected SQL: ${sql}`);
  }
}

test('guild discovery includes owned guilds missing a guild_members row', async () => {
  const pool = new QueryPool();
  const database = new OpenCordDatabase(pool);
  assert.deepEqual(await database.getGuildIds('100'), ['200', '201']);
  assert.deepEqual(pool.calls[0].params, ['100', '100']);
  assert.match(pool.calls[0].sql, /g\.owner_id = \?/);
});

test('presence audience only includes friends, excludes self, and retains shared guild members', async () => {
  const pool = new QueryPool();
  const database = new OpenCordDatabase(pool);
  assert.deepEqual(await database.getPresenceAudience('100'), ['101', '102']);
  const query = pool.calls[0].sql;
  assert.equal((query.match(/type = 1/g) ?? []).length, 2);
  assert.match(query, /visible_user_id <> \?/);
  assert.deepEqual(pool.calls[0].params, ['100', '100', '100', '100']);
});
