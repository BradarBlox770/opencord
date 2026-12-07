import test from 'node:test';
import assert from 'node:assert/strict';
import { OpenCordDatabase } from '../src/database.js';

class QueryPool {
  calls = [];

  async execute(sql, params) {
    this.calls.push({ sql, params });
    if (sql.includes('SELECT u.*, gm.joined_at')) {
      return [[{
        id: '101', username: 'friend', global_name: 'Friend', avatar: null,
        flags: 0, public_flags: 0, joined_at: '2026-01-01 00:00:00',
        nick: null, communication_disabled_until: null,
      }]];
    }
    if (sql.includes('SELECT user_id, role_id FROM guild_member_roles')) return [[]];
    if (sql.includes('SELECT rel.type')) {
      return [[
        { type: 1, nickname: 'Friend', relationship_id: '101', id: '101', username: 'friend', global_name: 'Friend', avatar: null, flags: 0, public_flags: 0 },
        { type: 3, nickname: null, relationship_id: '102', id: '102', username: 'incoming', global_name: null, avatar: null, flags: 0, public_flags: 0 },
      ]];
    }
    if (sql.includes('SELECT DISTINCT visible_user_id')) {
      return [[{ visible_user_id: '101' }, { visible_user_id: '102' }]];
    }
    if (sql.includes('FROM guild_members AS gm\n') && sql.includes('UNION')) {
      return [[{ guild_id: '200' }, { guild_id: '201' }]];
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

test('READY relationship bootstrap returns friends and incoming requests with normalized users', async () => {
  const pool = new QueryPool();
  const database = new OpenCordDatabase(pool);
  const relationships = await database.getRelationships('100');
  assert.deepEqual(relationships.map(({ id, type, nickname, user }) => ({
    id, type, nickname, userId: user.id, username: user.username,
  })), [
    { id: '101', type: 1, nickname: 'Friend', userId: '101', username: 'friend' },
    { id: '102', type: 3, nickname: null, userId: '102', username: 'incoming' },
  ]);
  assert.deepEqual(pool.calls[0].params, ['100', '100', '100']);
  assert.match(pool.calls[0].sql, /NOT EXISTS/);
});

test('Gateway member lookup honors explicit user IDs and reports only matching rows', async () => {
  const pool = new QueryPool();
  const database = new OpenCordDatabase(pool);
  const members = await database.getGuildMembers('200', 20, { userIds: ['101', 'invalid', '102'] });
  assert.deepEqual(members.map((member) => member.user.id), ['101']);
  assert.match(pool.calls[0].sql, /gm\.user_id IN \(\?,\?\)/);
  assert.deepEqual(pool.calls[0].params, ['200', '101', '102', 20]);
});

test('Gateway member prefix search escapes SQL LIKE wildcards', async () => {
  const pool = new QueryPool();
  const database = new OpenCordDatabase(pool);
  await database.getGuildMembers('200', 20, { query: 'ed%' });
  assert.match(pool.calls[0].sql, /u\.username LIKE \?/);
  assert.equal(pool.calls[0].params[1], 'ed\\%%');
});
