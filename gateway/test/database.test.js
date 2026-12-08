import test from 'node:test';
import assert from 'node:assert/strict';
import { OpenCordDatabase, serializeGuild } from '../src/database.js';

class QueryPool {
  calls = [];
  permissionOverwrites = [];
  voiceStateRow = null;

  async execute(sql, params) {
    this.calls.push({ sql, params });
    if (sql.includes('SELECT u.*, gm.joined_at')) {
      return [[{
        id: '101', username: 'friend', global_name: 'Friend', avatar: null,
        flags: 0, public_flags: 0, joined_at: '2026-01-01 00:00:00',
        nick: null, communication_disabled_until: null,
      }]];
    }
    if (sql.includes('FROM guild_soundboard_sounds')) {
      return [[{ id: '700', name: 'Bell', volume: '0.75', emoji_id: null, emoji_name: '🔔', creator_id: '100' }]];
    }
    if (sql.includes('SELECT is_owner, permissions FROM guild_members')) return [[{ is_owner: 0, permissions: '1024' }]];
    if (sql.includes('FROM guild_member_roles AS gmr')) return [[]];
    if (sql.includes('SELECT role_id FROM guild_member_roles WHERE guild_id')) return [[]];
    if (sql.includes('SELECT id, parent_id, voice_status, UNIX_TIMESTAMP(voice_start_time)')) return [[{ id: '301', parent_id: null, voice_status: 'Meeting', voice_start_time_unix: 1796637600 }]];
    if (sql.includes('SELECT id, permissions FROM guild_roles')) return [[]];
    if (sql.includes('SELECT id, parent_id FROM channels WHERE id = ? AND guild_id = ? AND type IN (2, 13)')) return [[{ id: '301', parent_id: null }]];
    if (sql.includes('SELECT channel_id, target_id, target_type, allow_permissions, deny_permissions FROM channel_permission_overwrites')) return [this.permissionOverwrites];
    if (sql.includes('SELECT channel_id, session_id FROM gateway_voice_states')) return [this.voiceStateRow ? [this.voiceStateRow] : []];
    if (sql.includes('INSERT INTO gateway_voice_states')) return [{ affectedRows: 1 }];
    if (sql.includes('UPDATE channels SET voice_start_time = COALESCE')) return [{ affectedRows: 1 }];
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
    if (sql.includes('FROM guild_members AS gm') && sql.includes('UNION')) {
      return [[{ guild_id: '200' }, { guild_id: '201' }]];
    }
    throw new Error(`Unexpected SQL: ${sql}`);
  }
}

test('GUILD_CREATE guild serializer includes nested properties required by the web GuildStore', () => {
  const guild = serializeGuild({
    id: '200', name: 'Test Guild', owner_id: '100',
    features_json: '["COMMUNITY"]', created_at: '2026-12-08 12:00:00',
    verification_level: 2, explicit_content_filter: 1,
  }, { is_owner: 1, permissions: '8', joined_at: '2026-12-08 12:00:00' });

  assert.equal(guild.id, '200');
  assert.equal(guild.properties.id, '200');
  assert.equal(guild.properties.name, 'Test Guild');
  assert.equal(guild.properties.owner_id, '100');
  assert.deepEqual(guild.properties.features, ['COMMUNITY']);
  assert.equal(guild.properties.verification_level, 2);
  assert.equal(guild.data_mode, 'full');
});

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


test('soundboard repository serializes persisted guild sounds without leaking storage keys', async () => {
  const pool = new QueryPool();
  const database = new OpenCordDatabase(pool);
  assert.deepEqual(await database.getGuildSoundboardSounds('200'), [{
    sound_id: '700', name: 'Bell', volume: 0.75, emoji_id: null,
    emoji_name: '🔔', guild_id: '200', available: true, user: { id: '100' },
  }]);
  assert.deepEqual(pool.calls[0].params, ['200']);
  assert.doesNotMatch(pool.calls[0].sql, /sound_hash|sound_ext|object_key/);
});

test('channel info repository limits fields to requested voice metadata', async () => {
  const pool = new QueryPool();
  const database = new OpenCordDatabase(pool);
  const rows = await database.getChannelInfo('200', ['301', 'invalid', '302'], ['status', 'voice_start_time', 'email'], '100');
  assert.equal(rows.length, 1);
  assert.deepEqual(rows[0], {
    id: '301', status: 'Meeting', voice_start_time: 1796637600,
  });
  assert.match(pool.calls.find((call) => call.sql.includes('type IN (2, 13)')).sql, /type IN \(2, 13\)/);
  assert.deepEqual(pool.calls.find((call) => call.sql.includes('type IN (2, 13)')).params, ['200', '301', '302']);
});

test('voice join creates a start timestamp without replacing an existing timestamp', async () => {
  const pool = new QueryPool();
  const database = new OpenCordDatabase(pool);
  await database.setVoiceState({
    guildId: '200', channelId: '301', userId: '100', sessionId: 'session-1',
    selfDeaf: false, selfMute: false, selfVideo: false, selfStream: false,
  });
  assert.match(pool.calls[1].sql, /INSERT INTO gateway_voice_states/);
  assert.match(pool.calls[2].sql, /COALESCE\(voice_start_time, NOW\(\)\)/);
  assert.deepEqual(pool.calls[2].params, ['301', '200']);
});


test('channel info hides voice channel metadata when VIEW_CHANNEL is denied', async () => {
  const pool = new QueryPool();
  pool.permissionOverwrites = [{
    channel_id: '301', target_id: '200', target_type: 0,
    allow_permissions: '0', deny_permissions: '1024',
  }];
  const database = new OpenCordDatabase(pool);
  const rows = await database.getChannelInfo('200', ['301'], ['status'], '100');
  assert.deepEqual(rows, []);
});


test('voice connection requires both VIEW_CHANNEL and CONNECT', async () => {
  const pool = new QueryPool();
  const database = new OpenCordDatabase(pool);
  assert.equal(await database.canConnectVoiceChannel('200', '301', '100'), false);
});

test('voice channel overwrites can explicitly deny CONNECT', async () => {
  const pool = new QueryPool();
  pool.permissionOverwrites = [{
    channel_id: '301', target_id: '200', target_type: 0,
    allow_permissions: '0', deny_permissions: '1048576',
  }];
  // The base membership permissions include VIEW_CHANNEL and CONNECT.
  pool.execute = async function(sql, params) {
    this.calls.push({ sql, params });
    if (sql.includes('SELECT is_owner, permissions FROM guild_members')) return [[{ is_owner: 0, permissions: '1049600' }]];
    if (sql.includes('SELECT role_id FROM guild_member_roles')) return [[]];
    if (sql.includes('SELECT id, permissions FROM guild_roles')) return [[]];
    if (sql.includes('SELECT id, parent_id FROM channels WHERE id = ? AND guild_id = ? AND type IN (2, 13)')) return [[{ id: '301', parent_id: null }]];
    if (sql.includes('SELECT channel_id, target_id, target_type, allow_permissions, deny_permissions FROM channel_permission_overwrites')) return [this.permissionOverwrites];
    throw new Error('Unexpected SQL: ' + sql);
  };
  const database = new OpenCordDatabase(pool);
  assert.equal(await database.canConnectVoiceChannel('200', '301', '100'), false);
});

test('a stale voice session cannot disconnect the current device session', async () => {
  const pool = new QueryPool();
  pool.voiceStateRow = { channel_id: '301', session_id: 'current-session' };
  const database = new OpenCordDatabase(pool);
  const result = await database.setVoiceState({
    guildId: '200', channelId: null, userId: '100', sessionId: 'old-session',
  });
  assert.equal(result.applied, false);
  assert.equal(pool.calls.some((call) => call.sql.startsWith('DELETE FROM gateway_voice_states')), false);
});
