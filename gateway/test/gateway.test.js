import test from 'node:test';
import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { createInflate } from 'node:zlib';
import { OpenCordGateway } from '../src/gateway.js';

const user = {
  id: '100', username: 'tester', global_name: 'Tester', discriminator: '0',
  avatar: null, bot: false, system: false, mfa_enabled: false,
  verified: true, email: 'tester@example.invalid', flags: 0, public_flags: 0,
};
const guild = {
  id: '200', name: 'Test Guild', owner_id: '100', owner: true, permissions: '8',
  properties: { id: '200', name: 'Test Guild', owner_id: '100', features: [] },
  features: [], approximate_member_count: 1, member_count: 1, approximate_presence_count: 0,
  joined_at: '2026-12-08T12:00:00.000Z',
  roles: [], emojis: [], stickers: [], channels: [], threads: [], members: [],
  presences: [], voice_states: [], data_mode: 'full',
};

class FakeSocket extends EventEmitter {
  readyState = 1;
  sent = [];
  send(data, options = {}) {
    this.sent.push({ data: Buffer.from(data), binary: Boolean(options.binary) });
    this.emit('sent');
  }
  receive(packet) {
    this.emit('message', Buffer.from(JSON.stringify(packet)), false);
  }
  close(code = 1000, reason = 'closed') {
    if (this.readyState !== 1) return;
    this.readyState = 3;
    this.emit('close', code, Buffer.from(reason));
  }
}

class MemoryRepository {
  constructor() { this.messages = []; this.guildIds = ['200']; this.relationships = []; this.events = []; }
  async authenticateToken(token) { return token === 'test-token' ? user : null; }
  async getReadyData() {
    return { user, guilds: this.guildIds.map((id) => ({ ...guild, id })), privateChannels: [], relationships: this.relationships, userSettings: {} };
  }
  async getGuildIds() { return [...this.guildIds]; }
  async getGuildMembers() { return [{ user, roles: ['200'], nick: null }]; }
  async isGuildMember(userId, guildId) { return userId === '100' && guildId === '200'; }
  async getChannelAudience() { return ['100']; }
  async getPresenceAudience() { return ['100']; }
  async getMessageSnapshot() { return [...this.messages]; }
  async getLatestGatewayEventId() { return '0'; }
  async getGatewayEvents(afterId) { return this.events.filter((event) => BigInt(event.id) > BigInt(afterId)); }
  async getGuildMemberIds(guildId) { return guildId === '200' ? ['100'] : []; }
  async isVoiceChannel(guildId, channelId) { return guildId === '200' && channelId === '301'; }
  async canConnectVoiceChannel(guildId, channelId, userId) { return this.voiceAllowed !== false && guildId === '200' && channelId === '301' && userId === '100'; }
  async getGuildSoundboardSounds(guildId) {
    return guildId === '200' ? [{
      sound_id: '710', name: 'OpenCord sound', volume: 0.75,
      emoji_id: null, emoji_name: '🔊', guild_id: '200', available: true,
    }] : [];
  }
  async getChannelInfo(guildId, channelIds, fields) {
    if (guildId !== '200') return [];
    return channelIds.includes('301') ? [{
      id: '301',
      ...(fields.includes('status') ? { status: 'In a meeting' } : {}),
      ...(fields.includes('voice_start_time') ? { voice_start_time: 1796644800 } : {}),
    }] : [];
  }
}

const settings = {
  gatewayVersion: 9,
  heartbeatInterval: 6000,
  heartbeatTimeoutMultiplier: 3,
  sessionTtlMs: 60000,
  sessionHistoryLimit: 100,
  messagePollIntervalMs: 30000,
  messageSnapshotLimit: 100,
};

async function createFixture() {
  const repository = new MemoryRepository();
  const gateway = new OpenCordGateway({ repository, settings });
  await gateway.start();
  return { repository, gateway, connect(compression = null) {
    const socket = new FakeSocket();
    gateway.attachSocket(socket, {
      headers: { host: 'localhost:3001', 'x-forwarded-proto': 'http' },
      socket: { encrypted: false },
    }, compression);
    return socket;
  }, close() { gateway.stop(); } };
}

function parseFrame(frame) {
  return JSON.parse(frame.data.toString('utf8'));
}

async function waitForPacket(socket, predicate, timeoutMs = 3000) {
  const find = () => socket.sent.map(parseFrame).find(predicate);
  const existing = find();
  if (existing) return existing;
  return new Promise((resolve, reject) => {
    const timer = setTimeout(() => {
      socket.off('sent', check);
      reject(new Error('Timed out waiting for gateway packet'));
    }, timeoutMs);
    const check = () => {
      const packet = find();
      if (!packet) return;
      clearTimeout(timer);
      socket.off('sent', check);
      resolve(packet);
    };
    socket.on('sent', check);
  });
}

function compressedFrameReader(socket) {
  const inflater = createInflate();
  let text = '';
  const packets = [];
  const waiters = [];
  inflater.on('data', (chunk) => {
    text += chunk.toString('utf8');
    try {
      const packet = JSON.parse(text);
      text = '';
      packets.push(packet);
      for (let index = waiters.length - 1; index >= 0; index -= 1) {
        if (waiters[index].predicate(packet)) {
          const [{ resolve, timer }] = waiters.splice(index, 1);
          clearTimeout(timer);
          resolve(packet);
        }
      }
    } catch {
      // Another DEFLATE output chunk may complete this JSON document.
    }
  });
  socket.on('sent', () => {
    const frame = socket.sent.at(-1);
    if (frame?.binary) inflater.write(frame.data);
  });
  return {
    next(predicate, timeoutMs = 3000) {
      const index = packets.findIndex(predicate);
      if (index >= 0) return Promise.resolve(packets.splice(index, 1)[0]);
      return new Promise((resolve, reject) => {
        const timer = setTimeout(() => {
          const i = waiters.findIndex((item) => item.resolve === resolve);
          if (i >= 0) waiters.splice(i, 1);
          reject(new Error('Timed out waiting for compressed gateway packet'));
        }, timeoutMs);
        waiters.push({ predicate, resolve, reject, timer });
      });
    },
  };
}

test('JSON Gateway sends HELLO, READY, GUILD_CREATE, and heartbeat ACK', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  const socket = fixture.connect();

  const hello = await waitForPacket(socket, (packet) => packet.op === 10);
  assert.equal(hello.d.heartbeat_interval, 6000);
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: { status: 'online' } } });

  const ready = await waitForPacket(socket, (packet) => packet.t === 'READY');
  assert.equal(ready.d.user.id, '100');
  assert.equal(ready.d.guilds[0].unavailable, true);
  assert.deepEqual(ready.d.guild_scheduled_events, []);
  const create = await waitForPacket(socket, (packet) => packet.t === 'GUILD_CREATE');
  assert.equal(create.d.id, '200');
  assert.equal(create.d.properties.name, 'Test Guild');
  assert.equal(create.d.member_count, 1);
  assert.equal(create.d.unavailable, false);
  assert.equal(create.d.joined_at, '2026-12-08T12:00:00.000Z');
  const supplemental = await waitForPacket(socket, (packet) => packet.t === 'READY_SUPPLEMENTAL');
  assert.deepEqual(supplemental.d.guilds, []);

  socket.receive({ op: 40, d: { seq: ready.s, qos: { active: true } } });
  const ack = await waitForPacket(socket, (packet) => packet.op === 11);
  assert.equal(ack.d, null);
});

test('Gateway supports the browser client zlib-stream transport', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  const socket = fixture.connect('zlib-stream');
  const reader = compressedFrameReader(socket);
  const hello = await reader.next((packet) => packet.op === 10);
  assert.equal(hello.d.heartbeat_interval, 6000);
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: {} } });
  const ready = await reader.next((packet) => packet.t === 'READY');
  assert.equal(ready.d.user.id, '100');
  const guildCreate = await reader.next((packet) => packet.t === 'GUILD_CREATE');
  assert.equal(guildCreate.d.id, '200');
});

test('Gateway resumes a recent session and replays dispatches after seq_ack', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  const first = fixture.connect();
  await waitForPacket(first, (packet) => packet.op === 10);
  first.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: {} } });
  const ready = await waitForPacket(first, (packet) => packet.t === 'READY');
  const sessionId = ready.d.session_id;
  const create = await waitForPacket(first, (packet) => packet.t === 'GUILD_CREATE');
  first.close(1001, 'test disconnect');

  const second = fixture.connect();
  await waitForPacket(second, (packet) => packet.op === 10);
  second.receive({ op: 6, d: { token: 'test-token', session_id: sessionId, seq: ready.s } });
  const replayedCreate = await waitForPacket(second, (packet) => packet.t === 'GUILD_CREATE');
  assert.equal(replayedCreate.s, create.s);
  await waitForPacket(second, (packet) => packet.t === 'RESUMED');
});

test('REST-backed message rows become MESSAGE_CREATE dispatches', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: {} } });
  await waitForPacket(socket, (packet) => packet.t === 'READY_SUPPLEMENTAL');

  fixture.repository.messages.push({
    id: '501', channel_id: '300', guild_id: '200', author_id: '100',
    content: 'hello realtime', pinned: false,
    created_at: new Date('2026-12-07T12:00:00.000Z'), edited_at: null,
    author_username: 'tester', author_global_name: 'Tester', author_avatar: null,
    author_flags: 0, author_public_flags: 0,
  });
  await fixture.gateway.pollMessages();
  const message = await waitForPacket(socket, (packet) => packet.t === 'MESSAGE_CREATE');
  assert.equal(message.d.content, 'hello realtime');
  assert.equal(message.d.channel_id, '300');
});



test('READY sends online friend presences that existed before the connection', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  fixture.repository.relationships = [{ id: '101', type: 1, user: { id: '101' } }];
  fixture.gateway.presences.set('101', {
    status: 'online', activities: [{ name: 'OpenCord Test', type: 0 }], since: null,
    afk: false, client_status: { desktop: 'online' },
  });
  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: { $os: 'Windows' }, presence: {} } });
  const friendPresence = await waitForPacket(socket, (packet) => packet.t === 'PRESENCE_UPDATE' && packet.d.user.id === '101');
  assert.equal(friendPresence.d.status, 'online');
  assert.equal(friendPresence.d.activities[0].name, 'OpenCord Test');
});

test('closing one device does not mark a user offline while another device is connected', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  const first = fixture.connect();
  await waitForPacket(first, (packet) => packet.op === 10);
  first.receive({ op: 2, d: { token: 'test-token', properties: { $os: 'Windows' }, presence: { status: 'online' } } });
  await waitForPacket(first, (packet) => packet.t === 'READY');

  const second = fixture.connect();
  await waitForPacket(second, (packet) => packet.op === 10);
  second.receive({ op: 2, d: { token: 'test-token', properties: { $os: 'Android' }, presence: { status: 'idle' } } });
  await waitForPacket(second, (packet) => packet.t === 'READY');
  second.close(1000, 'second device closed');
  assert.equal(fixture.gateway.presences.get('100').status, 'online');
  assert.equal(fixture.gateway.presences.get('100').client_status.desktop, 'online');
});

test('new guild memberships are synchronized to connected gateway sessions', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: {} } });
  await waitForPacket(socket, (packet) => packet.t === 'READY');
  fixture.repository.guildIds.push('201');
  await fixture.gateway.pollGuildMemberships();
  const created = await waitForPacket(socket, (packet) => packet.t === 'GUILD_CREATE' && packet.d.id === '201');
  assert.equal(created.d.name, 'Test Guild');
});


test('Gateway forwards queued REST dispatch events to active recipient sessions', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: {} } });
  await waitForPacket(socket, (packet) => packet.t === 'READY');

  fixture.repository.events.push({
    id: '1', recipients_json: '["100"]', event_name: 'TYPING_START',
    event_json: '{"channel_id":"300","user_id":"100","timestamp":123}',
  });
  await fixture.gateway.pollGatewayEvents();
  const typing = await waitForPacket(socket, (packet) => packet.t === 'TYPING_START');
  assert.equal(typing.d.channel_id, '300');
  assert.equal(typing.d.user_id, '100');
});

test('Gateway handles documented voice-state update opcode for valid guild voice channels', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: {} } });
  await waitForPacket(socket, (packet) => packet.t === 'READY');

  socket.receive({ op: 4, d: { guild_id: '200', channel_id: '301', self_mute: true, self_deaf: false } });
  const state = await waitForPacket(socket, (packet) => packet.t === 'VOICE_STATE_UPDATE');
  assert.equal(state.d.guild_id, '200');
  assert.equal(state.d.channel_id, '301');
  assert.equal(state.d.user_id, '100');
  assert.equal(state.d.self_mute, true);
});

test('Gateway propagates activity objects from Presence Update without dropping activity fields', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: { $browser: 'Chrome' }, presence: {} } });
  await waitForPacket(socket, (packet) => packet.t === 'READY');

  socket.receive({
    op: 3,
    d: {
      since: null,
      status: 'online',
      afk: false,
      activities: [{ name: 'OpenCord Test', type: 0, application_id: '900', details: 'Testing', state: 'Gateway' }],
    },
  });
  const presence = await waitForPacket(socket, (packet) => packet.t === 'PRESENCE_UPDATE' && packet.d.user.id === '100' && packet.d.activities?.some((activity) => activity.name === 'OpenCord Test'));
  assert.equal(presence.d.activities[0].name, 'OpenCord Test');
  assert.equal(presence.d.activities[0].application_id, '900');
  assert.equal(presence.d.activities[0].details, 'Testing');
});


test('Gateway includes operator-managed custom status in friend presence payloads', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  fixture.gateway.customStatuses.set('101', { text: 'Building OpenCord', emoji: '🛠️' });
  const payload = fixture.gateway.presencePayload('101', {
    status: 'online', activities: [], since: null, afk: false, client_status: { web: 'online' },
  });
  const custom = payload.activities.find((activity) => activity.type === 4);
  assert.equal(custom.name, 'Custom Status');
  assert.equal(custom.state, 'Building OpenCord');
  assert.equal(custom.emoji.name, '🛠️');
});

test('REQUEST_GUILD_MEMBERS forwards user filters and includes requested online presences', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: { status: 'online' } } });
  await waitForPacket(socket, (packet) => packet.t === 'READY');

  let received;
  fixture.repository.getGuildMembers = async (guildId, limit, filters) => {
    received = { guildId, limit, filters };
    return [{ user, roles: ['200'], nick: null }];
  };
  socket.receive({ op: 8, d: { guild_id: '200', user_ids: ['100', '101'], presences: true, nonce: 'member-request-1' } });
  const chunk = await waitForPacket(socket, (packet) => packet.t === 'GUILD_MEMBERS_CHUNK' && packet.d.nonce === 'member-request-1');
  assert.deepEqual(received, { guildId: '200', limit: 2, filters: { userIds: ['100', '101'], query: '' } });
  assert.deepEqual(chunk.d.members.map((member) => member.user.id), ['100']);
  assert.deepEqual(chunk.d.not_found, ['101']);
  assert.deepEqual(chunk.d.presences.map((presence) => presence.status), ['online']);
});


test('Gateway emits MESSAGE_UPDATE when attachment or embed metadata changes', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: {} } });
  await waitForPacket(socket, (packet) => packet.t === 'READY_SUPPLEMENTAL');

  fixture.repository.messages.push({
    id: '801', channel_id: '300', guild_id: '200', author_id: '100',
    content: 'metadata test', pinned: false,
    created_at: new Date('2026-12-07T12:00:00.000Z'), edited_at: null,
    author_username: 'tester', author_global_name: 'Tester', author_avatar: null,
    attachments: [], embeds: [], components: [], sticker_items: [], mentions: [],
    mention_roles: [], mention_everyone: false, poll: null, flags: 0, message_type: 0,
  });
  await fixture.gateway.pollMessages();
  await waitForPacket(socket, (packet) => packet.t === 'MESSAGE_CREATE' && packet.d.id === '801');

  const previous = fixture.repository.messages[0];
  fixture.repository.messages[0] = {
    ...previous,
    attachments: [{
      id: '901', filename: 'image.png', size: 1234,
      url: 'https://media.example.invalid/image.png', proxy_url: 'https://media.example.invalid/image.png',
    }],
    embeds: [{ title: 'Attachment metadata changed' }],
  };
  await fixture.gateway.pollMessages();
  const update = await waitForPacket(socket, (packet) => packet.t === 'MESSAGE_UPDATE' && packet.d.id === '801');
  assert.equal(update.d.attachments[0].id, '901');
  assert.equal(update.d.embeds[0].title, 'Attachment metadata changed');
});


test('REQUEST_SOUNDBOARD_SOUNDS returns persisted guild soundboard entries', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: {} } });
  await waitForPacket(socket, (packet) => packet.t === 'READY');

  socket.receive({ op: 31, d: { guild_ids: ['200', '999'] } });
  const packet = await waitForPacket(socket, (item) => item.t === 'SOUNDBOARD_SOUNDS');
  assert.equal(packet.d.guild_id, '200');
  assert.equal(packet.d.soundboard_sounds[0].sound_id, '710');
  assert.equal(packet.d.soundboard_sounds[0].name, 'OpenCord sound');
  assert.equal(socket.sent.map(parseFrame).filter((item) => item.t === 'SOUNDBOARD_SOUNDS').length, 1);
});

test('REQUEST_CHANNEL_INFO returns only requested voice channel fields', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: {} } });
  await waitForPacket(socket, (packet) => packet.t === 'READY');

  socket.receive({ op: 43, d: { guild_id: '200', channel_ids: ['301', '302'], fields: ['status', 'voice_start_time'] } });
  const packet = await waitForPacket(socket, (item) => item.t === 'CHANNEL_INFO');
  assert.equal(packet.d.guild_id, '200');
  assert.deepEqual(packet.d.channels, [{
    id: '301', status: 'In a meeting', voice_start_time: 1796644800,
  }]);
});


test('Gateway rejects voice joins when the user lacks CONNECT permission', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  fixture.repository.voiceAllowed = false;
  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: {} } });
  await waitForPacket(socket, (packet) => packet.t === 'READY');
  socket.receive({ op: 4, d: { guild_id: '200', channel_id: '301' } });
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(socket.sent.map(parseFrame).some((packet) => packet.t === 'VOICE_STATE_UPDATE'), false);
});

test('Gateway ignores stale-session voice disconnects', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: {} } });
  await waitForPacket(socket, (packet) => packet.t === 'READY');
  fixture.repository.setVoiceState = async () => ({ applied: false });
  socket.receive({ op: 4, d: { guild_id: '200', channel_id: null } });
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(socket.sent.map(parseFrame).some((packet) => packet.t === 'VOICE_STATE_UPDATE'), false);
});


test('Gateway does not create a session when the socket closes during IDENTIFY', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());

  let releaseAuthentication;
  let authenticationStarted;
  const started = new Promise((resolve) => { authenticationStarted = resolve; });
  fixture.repository.authenticateToken = () => {
    authenticationStarted();
    return new Promise((resolve) => { releaseAuthentication = resolve; });
  };

  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: {} } });
  await started;

  socket.close(1001, 'client disconnected during identify');
  releaseAuthentication(user);
  await new Promise((resolve) => setImmediate(resolve));

  assert.equal(fixture.gateway.sessions.size, 0);
  assert.equal(fixture.gateway.userSessions.size, 0);
});

test('Gateway rejects concurrent IDENTIFY packets on the same connection', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());

  let releaseAuthentication;
  let authenticationStarted;
  const started = new Promise((resolve) => { authenticationStarted = resolve; });
  fixture.repository.authenticateToken = () => {
    authenticationStarted();
    return new Promise((resolve) => { releaseAuthentication = resolve; });
  };

  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: {} } });
  await started;
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: {} } });

  assert.equal(socket.readyState, 3);
  releaseAuthentication(user);
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(fixture.gateway.sessions.size, 0);
});

test('Gateway safely handles null IDENTIFY properties', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());

  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: null, presence: {} } });
  const ready = await waitForPacket(socket, (packet) => packet.t === 'READY');
  assert.equal(ready.d.user.id, '100');
});


test('READY normalizes optional collections and malformed guild collection fields', async (t) => {
  const fixture = await createFixture();
  t.after(() => fixture.close());
  fixture.repository.getReadyData = async () => ({
    user,
    guilds: [{ id: '200', name: 'Incomplete Guild', channels: null, members: undefined }],
    privateChannels: null,
    relationships: undefined,
    userSettings: null,
    readState: null,
    userGuildSettings: null,
  });

  const socket = fixture.connect();
  await waitForPacket(socket, (packet) => packet.op === 10);
  socket.receive({ op: 2, d: { token: 'test-token', properties: {}, presence: {} } });

  const ready = await waitForPacket(socket, (packet) => packet.t === 'READY');
  assert.deepEqual(ready.d.private_channels, []);
  assert.deepEqual(ready.d.relationships, []);
  assert.deepEqual(ready.d.read_state.entries, []);
  assert.deepEqual(ready.d.user_guild_settings.entries, []);

  const create = await waitForPacket(socket, (packet) => packet.t === 'GUILD_CREATE');
  assert.deepEqual(create.d.channels, []);
  assert.deepEqual(create.d.members, []);
  assert.deepEqual(create.d.threads, []);
  assert.deepEqual(create.d.presences, []);
  assert.deepEqual(create.d.voice_states, []);
});
