import { randomUUID, createHash } from 'node:crypto';
import { config } from './config.js';
import { logger } from './logger.js';
import { GatewayTransport } from './transport.js';

const OP = Object.freeze({
  DISPATCH: 0,
  HEARTBEAT: 1,
  IDENTIFY: 2,
  PRESENCE_UPDATE: 3,
  VOICE_STATE_UPDATE: 4,
  RESUME: 6,
  RECONNECT: 7,
  REQUEST_GUILD_MEMBERS: 8,
  INVALID_SESSION: 9,
  HELLO: 10,
  HEARTBEAT_ACK: 11,
  GUILD_SUBSCRIPTIONS: 14,
  REQUEST_SOUNDBOARD_SOUNDS: 31,
  GUILD_SUBSCRIPTIONS_BULK: 37,
  QOS_HEARTBEAT: 40,
  REQUEST_CHANNEL_INFO: 43,
});

function safeJson(value) {
  try { return JSON.parse(value); } catch { return null; }
}

function asId(value) {
  return value == null ? null : String(value);
}

function gatewayGuildPayload(guild, voiceStates = guild.voice_states) {
  const members = Array.isArray(guild.members) ? guild.members : [];
  const memberCount = Number.isFinite(Number(guild.member_count))
    ? Number(guild.member_count) : members.length;
  return {
    ...guild,
    id: String(guild.id),
    owner_id: asId(guild.owner_id),
    members,
    member_count: memberCount,
    large: typeof guild.large === 'boolean' ? guild.large : memberCount >= 250,
    unavailable: false,
    voice_states: Array.isArray(voiceStates) ? voiceStates : [],
  };
}

function messageFingerprint(row) {
  return JSON.stringify({
    content: row.content ?? '',
    edited_at: row.edited_at ?? null,
    pinned: Boolean(row.pinned),
    flags: Number(row.flags ?? 0),
    message_type: Number(row.message_type ?? 0),
    message_reference: row.message_reference ?? null,
    embeds: row.embeds ?? [],
    components: row.components ?? [],
    sticker_items: row.sticker_items ?? [],
    allowed_mentions: row.allowed_mentions ?? null,
    attachments: row.attachments ?? [],
    mentions: row.mentions ?? [],
    mention_roles: row.mention_roles ?? [],
    mention_everyone: Boolean(row.mention_everyone),
    poll: row.poll ?? null,
  });
}


function serializeGatewayMessage(row) {
  return {
    id: String(row.id),
    channel_id: String(row.channel_id),
    guild_id: row.guild_id == null ? null : String(row.guild_id),
    author: row.webhook_id ? { id: String(row.webhook_id), username: String(row.webhook_username ?? row.webhook_name ?? 'Webhook'), global_name: null, discriminator: '0000', avatar: row.webhook_avatar ?? null, bot: true, system: false, flags: 0, public_flags: 0 } : {
      id: String(row.author_id),
      username: String(row.author_username ?? 'unknown'),
      global_name: row.author_global_name ?? null,
      discriminator: '0',
      avatar: row.author_avatar ?? null,
      bot: false,
      system: false,
      flags: Number(row.author_flags ?? 0),
      public_flags: Number(row.author_public_flags ?? 0),
    },
    content: String(row.content ?? ''),
    timestamp: new Date(row.created_at).toISOString(),
    edited_timestamp: row.edited_at ? new Date(row.edited_at).toISOString() : null,
    tts: false,
    mention_everyone: Boolean(row.mention_everyone),
    mentions: row.mentions ?? [],
    mention_roles: row.mention_roles ?? [],
    attachments: row.attachments ?? [],
    embeds: row.embeds ?? [],
    reactions: [],
    pinned: Boolean(row.pinned),
    type: Number(row.message_type ?? 0),
    message_reference: row.message_reference ?? null,
    sticker_items: row.sticker_items ?? [],
    allowed_mentions: row.allowed_mentions ?? null,
    flags: Number(row.flags ?? 0),
    components: row.components ?? [],
    poll: row.poll ?? null,
    webhook_id: row.webhook_id == null ? null : String(row.webhook_id),
  };
}

function hashToken(token) {
  return createHash('sha256').update(String(token), 'utf8').digest('hex');
}

export class OpenCordGateway {
  constructor({ repository, settings = config }) {
    this.repository = repository;
    this.settings = settings;
    this.sessions = new Map();
    this.userSessions = new Map();
    this.presences = new Map();
    this.customStatuses = new Map();
    this.messageSnapshot = new Map();
    this.maxKnownMessageId = 0n;
    this.pollTimer = null;
    this.polling = false;
    this.gatewayEventPolling = false;
    this.lastGatewayEventId = 0n;
    this.voiceStates = new Map();
    this.cleanupTimer = null;
    this.guildPollTimer = null;
    this.guildPolling = false;
  }

  attachSocket(ws, request, compression = null) {
    const connection = {
      ws,
      transport: new GatewayTransport(ws, compression),
      request,
      session: null,
      identified: false,
      identifying: false,
      lastHeartbeatAt: Date.now(),
      heartbeatWatchdog: null,
      identifyTimeout: null,
      closed: false,
    };

    connection.transport.send({
      op: OP.HELLO,
      d: { heartbeat_interval: this.settings.heartbeatInterval, _trace: [] },
    });

    connection.heartbeatWatchdog = setInterval(() => {
      if (connection.closed) return;
      const elapsed = Date.now() - connection.lastHeartbeatAt;
      if (elapsed > this.settings.heartbeatInterval * this.settings.heartbeatTimeoutMultiplier) {
        logger.warn('Heartbeat timeout', { identified: connection.identified });
        ws.close(4000, 'Heartbeat timeout');
      }
    }, Math.min(5000, this.settings.heartbeatInterval));
    connection.heartbeatWatchdog.unref?.();

    connection.identifyTimeout = setTimeout(() => {
      if (!connection.identified && ws.readyState === 1) {
        ws.close(4004, 'Identify timeout');
      }
    }, 15000);
    connection.identifyTimeout.unref?.();

    ws.on('message', (raw, isBinary) => {
      if (isBinary) {
        ws.close(4002, 'Only JSON gateway frames are supported');
        return;
      }
      const packet = safeJson(raw.toString());
      if (!packet || !Number.isInteger(packet.op)) {
        ws.close(4002, 'Invalid gateway packet');
        return;
      }
      void this.handlePacket(connection, packet).catch((error) => {
        logger.error('Gateway packet handler failed', { error: error.message, op: packet.op });
        if (ws.readyState === 1) ws.close(4000, 'Gateway internal error');
      });
    });

    ws.once('close', () => this.detachConnection(connection));
    ws.on('error', (error) => logger.warn('WebSocket transport error', { error: error.message }));
  }

  async handlePacket(connection, packet) {
    const { ws } = connection;
    switch (packet.op) {
      case OP.HEARTBEAT:
      case OP.QOS_HEARTBEAT:
        connection.lastHeartbeatAt = Date.now();
        connection.transport.send({ op: OP.HEARTBEAT_ACK, d: null });
        return;

      case OP.IDENTIFY:
        if (connection.identified || connection.identifying) {
          ws.close(4005, 'Already identified or identifying');
          return;
        }
        connection.identifying = true;
        await this.identify(connection, packet.d ?? {});
        return;

      case OP.RESUME:
        if (connection.identified || connection.identifying) {
          ws.close(4005, 'Already identified or identifying');
          return;
        }
        connection.identifying = true;
        await this.resume(connection, packet.d ?? {});
        return;

      case OP.PRESENCE_UPDATE:
        this.updatePresence(connection, packet.d ?? {});
        return;

      case OP.VOICE_STATE_UPDATE:
        await this.updateVoiceState(connection, packet.d ?? {});
        return;

      case OP.REQUEST_GUILD_MEMBERS:
        await this.requestGuildMembers(connection, packet.d ?? {});
        return;

      case OP.REQUEST_SOUNDBOARD_SOUNDS:
        await this.requestSoundboardSounds(connection, packet.d ?? {});
        return;

      case OP.REQUEST_CHANNEL_INFO:
        await this.requestChannelInfo(connection, packet.d ?? {});
        return;

      case OP.GUILD_SUBSCRIPTIONS:
      case OP.GUILD_SUBSCRIPTIONS_BULK:
        // Subscriptions are accepted. This host currently sends complete guild
        // membership on READY, so no subscription delta is needed for core chat.
        return;

      default:
        logger.debug('Ignored unsupported client opcode', { op: packet.op });
    }
  }

  async identify(connection, data) {
    const token = typeof data.token === 'string' ? data.token : '';
    const user = await this.repository.authenticateToken(token);
    if (!user) {
      logger.warn('Gateway identify rejected');
      connection.ws.close(4004, 'Authentication failed');
      return;
    }

    // Avoid continuing database work if the client disconnected while token
    // authentication was pending.
    if (connection.closed || connection.ws.readyState !== 1) return;

    const rawReady = await this.repository.getReadyData(String(user.id));
    const ready = {
      ...rawReady,
      user: rawReady?.user ?? user,
      guilds: Array.isArray(rawReady?.guilds)
        ? rawReady.guilds.filter((guild) => guild && typeof guild === 'object' && guild.id != null).map((guild) => ({
          ...guild,
          features: Array.isArray(guild.features) ? guild.features : [],
          roles: Array.isArray(guild.roles) ? guild.roles : [],
          emojis: Array.isArray(guild.emojis) ? guild.emojis : [],
          stickers: Array.isArray(guild.stickers) ? guild.stickers : [],
          channels: Array.isArray(guild.channels) ? guild.channels : [],
          threads: Array.isArray(guild.threads) ? guild.threads : [],
          members: Array.isArray(guild.members) ? guild.members : [],
          presences: Array.isArray(guild.presences) ? guild.presences : [],
          voice_states: Array.isArray(guild.voice_states) ? guild.voice_states : [],
          guild_scheduled_events: Array.isArray(guild.guild_scheduled_events) ? guild.guild_scheduled_events : [],
          stage_instances: Array.isArray(guild.stage_instances) ? guild.stage_instances : [],
        }))
        : [],
      privateChannels: Array.isArray(rawReady?.privateChannels) ? rawReady.privateChannels : [],
      relationships: Array.isArray(rawReady?.relationships) ? rawReady.relationships : [],
      userSettings: rawReady?.userSettings && typeof rawReady.userSettings === 'object' && !Array.isArray(rawReady.userSettings)
        ? rawReady.userSettings : {},
      readState: Array.isArray(rawReady?.readState) ? rawReady.readState : [],
      userGuildSettings: Array.isArray(rawReady?.userGuildSettings) ? rawReady.userGuildSettings : [],
    };

    if (typeof this.repository.getCustomStatus === 'function') {
      const customStatus = await this.repository.getCustomStatus(String(user.id));
      if (customStatus) this.customStatuses.set(String(user.id), customStatus);
      else this.customStatuses.delete(String(user.id));
    }

    // The socket may close while authentication or READY data is being loaded.
    // Never create a detached session after its close handler has already run.
    if (connection.closed || connection.ws.readyState !== 1) return;

    connection.identified = true;
    connection.identifying = false;
    clearTimeout(connection.identifyTimeout);

    const session = {
      id: randomUUID().replaceAll('-', ''),
      userId: String(user.id),
      tokenHash: hashToken(token),
      ws: connection.ws,
      transport: connection.transport,
      seq: 0,
      history: [],
      createdAt: Date.now(),
      detachedAt: null,
      presence: this.normalizePresence(data.presence),
      presenceUpdatedAt: Date.now(),
      clientType: this.clientType(data.properties),
      guildIds: new Set(ready.guilds.map((guild) => String(guild.id))),
    };
    connection.session = session;
    this.sessions.set(session.id, session);
    this.addUserSession(session.userId, session.id);
    this.presences.set(session.userId, this.aggregateUserPresence(session.userId));

    const request = connection.request;
    const forwardedProto = String(request.headers['x-forwarded-proto'] ?? '').split(',')[0].trim();
    const secure = forwardedProto === 'https' || Boolean(request.socket.encrypted);
    const scheme = secure ? 'wss' : 'ws';
    const forwardedHost = String(request.headers['x-forwarded-host'] ?? request.headers.host ?? 'localhost').split(',')[0].trim();
    const resumeUrl = `${scheme}://${forwardedHost}/gateway`;

    this.dispatch(session, 'READY', {
      v: this.settings.gatewayVersion,
      user: ready.user,
      users: [],
      guilds: ready.guilds.map((guild) => ({
        id: guild.id,
        unavailable: true,
      })),
      // The web client's NotificationCenterItemsStore consumes scheduled
      // events from READY itself during CONNECTION_OPEN (not from the
      // unavailable guild stubs). Always provide the collection, including
      // when the account has no scheduled events.
      guild_scheduled_events: ready.guilds.flatMap((guild) =>
        Array.isArray(guild.guild_scheduled_events) ? guild.guild_scheduled_events : []),
      session_id: session.id,
      resume_gateway_url: resumeUrl,
      session_type: 'normal',
      application: { flags: 0 },
      private_channels: ready.privateChannels,
      relationships: ready.relationships,
      // CONNECTION_OPEN's notification-center store iterates this field unconditionally.
      game_relationships: Array.isArray(ready.gameRelationships) ? ready.gameRelationships : [],
      user_settings: ready.userSettings,
      experiments: [],
      guild_experiments: [],
      apex_experiments: {
          assignments: {
            1: {},
            2: {},
          },
      },
      notification_settings: { flags: 0 },
      read_state: { entries: ready.readState ?? [], partial: false },
      user_guild_settings: { entries: ready.userGuildSettings ?? [], partial: false },
      guild_join_requests: [],
      connected_accounts: [],
      country_code: 'US',
      auth: { authenticator_types: [] },
    });

    for (const guild of ready.guilds) {
      const voiceStates = [...(this.voiceStates.get(String(guild.id))?.values() ?? [])];
      this.dispatch(session, 'GUILD_CREATE', gatewayGuildPayload(guild, voiceStates));
    }

    this.dispatch(session, 'READY_SUPPLEMENTAL', {
      guilds: [],
      presences: [],
      lazy_private_channels: [],
      merged_members: [],
      merged_presences: { friends: [], guilds: [] },
    });

    // Friends who were already online before this session connected would
    // otherwise never send a new PRESENCE_UPDATE to this socket.
    for (const relationship of ready.relationships ?? []) {
      if (Number(relationship.type) !== 1) continue;
      const friendId = String(relationship.id ?? relationship.user?.id ?? '');
      const friendPresence = this.presences.get(friendId);
      if (friendId && friendPresence && friendPresence.status !== 'offline') {
        this.dispatch(session, 'PRESENCE_UPDATE', this.presencePayload(friendId, friendPresence));
      }
    }

    logger.info('Gateway session identified', { userId: session.userId, sessionId: session.id });
    this.broadcastPresence(session.userId, this.presences.get(session.userId)).catch((error) => {
      logger.warn('Initial presence broadcast failed', { error: error.message });
    });
  }

  async resume(connection, data) {
    const token = typeof data.token === 'string' ? data.token : '';
    const sessionId = typeof data.session_id === 'string' ? data.session_id : '';
    const requestedSeq = Number.isInteger(data.seq) ? data.seq : 0;
    const user = await this.repository.authenticateToken(token);
    const session = this.sessions.get(sessionId);

    if (connection.closed || connection.ws.readyState !== 1) return;

    if (!user || !session || session.userId !== String(user.id) || session.tokenHash !== hashToken(token)
      || Date.now() - (session.detachedAt ?? Date.now()) > this.settings.sessionTtlMs) {
      connection.identifying = false;
      connection.transport.send({ op: OP.INVALID_SESSION, d: false });
      return;
    }

    connection.identified = true;
    connection.identifying = false;
    clearTimeout(connection.identifyTimeout);
    session.ws = connection.ws;
    session.detachedAt = null;
    connection.session = session;

    const history = session.history.filter((packet) => packet.s > requestedSeq);
    session.transport = connection.transport;
    for (const packet of history) connection.transport.send(packet);
    this.dispatch(session, 'RESUMED', {});
    logger.info('Gateway session resumed', { userId: session.userId, sessionId, replayed: history.length });
  }

  dispatch(session, event, data) {
    const packet = { op: OP.DISPATCH, t: event, s: ++session.seq, d: data };
    session.history.push(packet);
    if (session.history.length > this.settings.sessionHistoryLimit) {
      session.history.splice(0, session.history.length - this.settings.sessionHistoryLimit);
    }
    session.transport?.send(packet);
    return packet;
  }

  addUserSession(userId, sessionId) {
    let set = this.userSessions.get(userId);
    if (!set) this.userSessions.set(userId, set = new Set());
    set.add(sessionId);
  }

  removeUserSession(userId, sessionId) {
    const set = this.userSessions.get(userId);
    if (!set) return;
    set.delete(sessionId);
    if (set.size === 0) this.userSessions.delete(userId);
  }

  detachConnection(connection) {
    connection.closed = true;
    clearInterval(connection.heartbeatWatchdog);
    clearTimeout(connection.identifyTimeout);
    const session = connection.session;
    connection.transport?.close();
    if (session && session.ws === connection.ws) {
      session.ws = null;
      session.transport = null;
      session.detachedAt = Date.now();
      const presence = this.aggregateUserPresence(session.userId);
      this.presences.set(session.userId, presence);
      this.broadcastPresence(session.userId, presence).catch(() => {});
      logger.info('Gateway connection closed', { userId: session.userId, sessionId: session.id });
    }
  }

  clientType(properties = {}) {
    if (!properties || typeof properties !== 'object' || Array.isArray(properties)) properties = {};
    const text = `${properties.$browser ?? ''} ${properties.$device ?? ''} ${properties.$os ?? ''}`.toLowerCase();
    if (/android|iphone|ipad|mobile/.test(text)) return 'mobile';
    if (/desktop|windows|mac|linux/.test(text)) return 'desktop';
    return 'web';
  }

  aggregateUserPresence(userId) {
    const ids = this.userSessions.get(String(userId));
    const active = [...(ids ?? [])]
      .map((id) => this.sessions.get(id))
      .filter((session) => session?.ws?.readyState === 1)
      .sort((a, b) => b.presenceUpdatedAt - a.presenceUpdatedAt);
    if (!active.length) return { status: 'offline', activities: [], since: null, afk: false, client_status: {} };

    const latest = active[0].presence;
    const clientStatus = {};
    for (const session of active) clientStatus[session.clientType] = session.presence.status;
    const activities = [];
    const seen = new Set();
    for (const session of active) {
      for (const activity of session.presence.activities) {
        const key = `${activity.name ?? ''}:${activity.type ?? 0}:${activity.application_id ?? ''}`;
        if (!seen.has(key)) { seen.add(key); activities.push(activity); }
      }
    }
    return { ...latest, activities: activities.slice(0, 10), client_status: clientStatus };
  }

  normalizePresence(presence) {
    const status = ['online', 'idle', 'dnd', 'invisible', 'offline'].includes(presence?.status)
      ? presence.status : 'online';
    const activities = Array.isArray(presence?.activities)
      ? presence.activities.filter((activity) => activity && typeof activity === 'object' && !Array.isArray(activity)).slice(0, 10)
      : [];
    return {
      status,
      activities,
      since: Number.isFinite(presence?.since) ? presence.since : null,
      afk: Boolean(presence?.afk),
    };
  }

  presencePayload(userId, presence) {
    const activities = [...(presence.activities ?? [])];
    const customStatus = this.customStatuses.get(String(userId));
    if (customStatus && !activities.some((activity) => Number(activity.type) === 4)) {
      activities.push({
        name: 'Custom Status',
        type: 4,
        ...(customStatus.text ? { state: customStatus.text } : {}),
        ...(customStatus.emoji ? { emoji: { name: customStatus.emoji } } : {}),
      });
    }
    return {
      user: { id: String(userId) },
      status: presence.status,
      activities: activities.slice(0, 10),
      since: presence.since ?? null,
      afk: Boolean(presence.afk),
      client_status: presence.client_status ?? { web: presence.status },
    };
  }

  updatePresence(connection, data) {
    const session = connection.session;
    if (!session) return;
    session.presence = this.normalizePresence(data);
    session.presenceUpdatedAt = Date.now();
    const presence = this.aggregateUserPresence(session.userId);
    this.presences.set(session.userId, presence);
    void this.broadcastPresence(session.userId, presence).catch((error) => {
      logger.warn('Presence broadcast failed', { error: error.message, userId: session.userId });
    });
  }

  async broadcastPresence(userId, presence) {
    const audience = await this.repository.getPresenceAudience(userId);
    const payload = this.presencePayload(userId, presence);
    for (const visibleUserId of audience) {
      const targetSessions = this.userSessions.get(visibleUserId);
      if (!targetSessions) continue;
      for (const id of targetSessions) {
        const target = this.sessions.get(id);
        if (target) this.dispatch(target, 'PRESENCE_UPDATE', payload);
      }
    }
  }

  async updateVoiceState(connection, data) {
    const session = connection.session;
    if (!session || typeof data.guild_id !== 'string') return;
    const guildId = String(data.guild_id);
    const channelId = data.channel_id == null ? null : String(data.channel_id);
    if (!(await this.repository.isGuildMember(session.userId, guildId))) return;
    if (channelId) {
      if (typeof this.repository.canConnectVoiceChannel === 'function') {
        if (!(await this.repository.canConnectVoiceChannel(guildId, channelId, session.userId))) return;
      } else if (!(await this.repository.isVoiceChannel(guildId, channelId))) {
        return;
      }
    }

    let guildStates = this.voiceStates.get(guildId);
    if (!guildStates) this.voiceStates.set(guildId, guildStates = new Map());
    if (typeof this.repository.setVoiceState === 'function') {
      const result = await this.repository.setVoiceState({ guildId, channelId, userId: session.userId, sessionId: session.id, selfDeaf: Boolean(data.self_deaf), selfMute: Boolean(data.self_mute), selfVideo: Boolean(data.self_video), selfStream: Boolean(data.self_stream) });
      if (result && result.applied === false) return;
    }
    if (channelId === null) guildStates.delete(session.userId);
    else guildStates.set(session.userId, {
      guild_id: guildId,
      channel_id: channelId,
      user_id: session.userId,
      session_id: session.id,
      deaf: false,
      mute: false,
      self_deaf: Boolean(data.self_deaf),
      self_mute: Boolean(data.self_mute),
      self_stream: false,
      self_video: false,
      suppress: false,
      request_to_speak_timestamp: null,
    });

    const payload = channelId === null
      ? { guild_id: guildId, channel_id: null, user_id: session.userId, session_id: session.id }
      : { ...guildStates.get(session.userId) };
    const recipients = await this.repository.getGuildMemberIds(guildId);
    await this.broadcastUsers(recipients, 'VOICE_STATE_UPDATE', payload);
  }

  async pollGatewayEvents() {
    if (this.gatewayEventPolling || typeof this.repository.getGatewayEvents !== 'function') return;
    this.gatewayEventPolling = true;
    try {
      const rows = await this.repository.getGatewayEvents(this.lastGatewayEventId.toString(), 250);
      for (const row of rows) {
        this.lastGatewayEventId = BigInt(row.id);
        let recipients = [];
        let data = {};
        try { recipients = JSON.parse(row.recipients_json); } catch { /* malformed outbox row */ }
        try { data = JSON.parse(row.event_json); } catch { /* malformed outbox row */ }
        if (!Array.isArray(recipients) || !data || typeof data !== 'object') continue;
        if (String(row.event_name) === 'CUSTOM_STATUS_UPDATE') {
          const userId = String(data.user_id ?? '');
          if (userId && typeof this.repository.getCustomStatus === 'function') {
            const customStatus = await this.repository.getCustomStatus(userId);
            if (customStatus) this.customStatuses.set(userId, customStatus);
            else this.customStatuses.delete(userId);
            const presence = this.presences.get(userId);
            if (presence) await this.broadcastPresence(userId, presence);
          }
          continue;
        }
        await this.broadcastUsers(recipients, String(row.event_name), data);
      }
    } catch (error) {
      logger.warn('Gateway event queue polling failed', { error: error.message });
    } finally {
      this.gatewayEventPolling = false;
    }
  }

  async requestSoundboardSounds(connection, data) {
    const session = connection.session;
    if (!session || typeof this.repository.getGuildSoundboardSounds !== 'function') return;
    const guildIds = Array.isArray(data.guild_ids)
      ? [...new Set(data.guild_ids.map(String).filter((id) => /^[0-9]{1,20}$/.test(id)))].slice(0, 100)
      : [];
    for (const guildId of guildIds) {
      if (!(await this.repository.isGuildMember(session.userId, guildId))) continue;
      const sounds = await this.repository.getGuildSoundboardSounds(guildId);
      this.dispatch(session, 'SOUNDBOARD_SOUNDS', {
        guild_id: guildId,
        soundboard_sounds: Array.isArray(sounds) ? sounds : [],
      });
    }
  }

  async requestChannelInfo(connection, data) {
    const session = connection.session;
    if (!session || typeof data.guild_id !== 'string'
      || typeof this.repository.getChannelInfo !== 'function') return;
    const guildId = String(data.guild_id);
    if (!(await this.repository.isGuildMember(session.userId, guildId))) return;
    const channelIds = Array.isArray(data.channel_ids)
      ? [...new Set(data.channel_ids.map(String).filter((id) => /^[0-9]{1,20}$/.test(id)))].slice(0, 100)
      : [];
    if (!channelIds.length) return;
    const requestedFields = Array.isArray(data.fields)
      ? [...new Set(data.fields.filter((field) => field === 'status' || field === 'voice_start_time'))]
      : [];
    if (!requestedFields.length) return;
    const channels = await this.repository.getChannelInfo(guildId, channelIds, requestedFields, session.userId);
    this.dispatch(session, 'CHANNEL_INFO', {
      guild_id: guildId,
      channels: Array.isArray(channels) ? channels : [],
    });
  }

  async requestGuildMembers(connection, data) {
    const session = connection.session;
    if (!session || typeof data.guild_id !== 'string') return;
    const isMember = await this.repository.isGuildMember(session.userId, data.guild_id);
    if (!isMember) return;
    const userIds = Array.isArray(data.user_ids) ? data.user_ids.map(String).slice(0, 100) : [];
    const limit = userIds.length
      ? userIds.length
      : Math.max(1, Math.min(1000, Number(data.limit) || 1000));
    const members = await this.repository.getGuildMembers(data.guild_id, limit, {
      userIds,
      query: typeof data.query === 'string' ? data.query : '',
    });
    const presences = data.presences
      ? members.map((member) => this.presences.get(String(member.user.id)))
        .filter((presence) => presence && presence.status !== 'offline')
        .map((presence) => ({ ...presence }))
      : [];
    this.dispatch(session, 'GUILD_MEMBERS_CHUNK', {
      guild_id: data.guild_id,
      members,
      chunk_index: 0,
      chunk_count: 1,
      not_found: userIds.filter((id) => !members.some((member) => String(member.user.id) === id)),
      nonce: data.nonce ?? null,
      presences,
    });
  }

  async broadcastUsers(userIds, event, data) {
    const unique = new Set(userIds.map(asId).filter(Boolean));
    for (const userId of unique) {
      const ids = this.userSessions.get(userId);
      if (!ids) continue;
      for (const sessionId of ids) {
        const session = this.sessions.get(sessionId);
        if (session) this.dispatch(session, event, data);
      }
    }
  }

  async pollMessages() {
    if (this.polling) return;
    this.polling = true;
    try {
      const rows = await this.repository.getMessageSnapshot(this.settings.messageSnapshotLimit);
      const current = new Map(rows.map((row) => [row.id, row]));
      const newestId = rows.length ? BigInt(rows[rows.length - 1].id) : this.maxKnownMessageId;
      const oldestId = rows.length ? BigInt(rows[0].id) : 0n;

      for (const row of rows) {
        const previous = this.messageSnapshot.get(row.id);
        if (!previous) {
          if (BigInt(row.id) > this.maxKnownMessageId) {
            await this.publishMessage('MESSAGE_CREATE', row);
          }
        } else if (messageFingerprint(previous) !== messageFingerprint(row)) {
          await this.publishMessage('MESSAGE_UPDATE', row);
        }
      }

      if (this.messageSnapshot.size && rows.length) {
        for (const [id, oldRow] of this.messageSnapshot) {
          const numericId = BigInt(id);
          // Do not misreport rows that merely fell out of the bounded snapshot.
          if (numericId >= oldestId && !current.has(id)) {
            await this.publishMessage('MESSAGE_DELETE', oldRow);
          }
        }
      }

      this.messageSnapshot = current;
      if (newestId > this.maxKnownMessageId) this.maxKnownMessageId = newestId;
    } catch (error) {
      logger.error('Message change polling failed', { error: error.message });
    } finally {
      this.polling = false;
    }
  }

  async publishMessage(event, row) {
    const audience = await this.repository.getChannelAudience(row.channel_id, row.guild_id);
    let data;
    if (event === 'MESSAGE_DELETE') {
      data = {
        id: String(row.id),
        channel_id: String(row.channel_id),
        guild_id: row.guild_id == null ? null : String(row.guild_id),
      };
    } else {
      const message = serializeGatewayMessage(row);
      data = event === 'MESSAGE_CREATE'
        ? { ...message, nonce: null, message_reference: null }
        : message;
    }
    await this.broadcastUsers(audience, event, data);
  }

  async start() {
    const rows = await this.repository.getMessageSnapshot(this.settings.messageSnapshotLimit);
    this.messageSnapshot = new Map(rows.map((row) => [row.id, row]));
    if (rows.length) this.maxKnownMessageId = BigInt(rows[rows.length - 1].id);

    this.pollTimer = setInterval(() => void this.pollMessages(), this.settings.messagePollIntervalMs);
    this.pollTimer.unref?.();
    this.cleanupTimer = setInterval(() => this.cleanupExpiredSessions(), 10000);
    this.cleanupTimer.unref?.();
    this.guildPollTimer = setInterval(() => void this.pollGuildMemberships(), 1500);
    this.guildPollTimer.unref?.();
    if (typeof this.repository.getLatestGatewayEventId === 'function') {
      this.lastGatewayEventId = BigInt(await this.repository.getLatestGatewayEventId());
    }
    this.gatewayEventTimer = setInterval(() => void this.pollGatewayEvents(), 250);
    this.gatewayEventTimer.unref?.();
  }

  async pollGuildMemberships() {
    if (this.guildPolling || typeof this.repository.getGuildIds !== 'function') return;
    this.guildPolling = true;
    try {
      const activeUsers = new Set([...this.sessions.values()].filter((s) => s.ws?.readyState === 1).map((s) => s.userId));
      for (const userId of activeUsers) {
        const sessionIds = this.userSessions.get(userId);
        if (!sessionIds?.size) continue;
        const currentIds = new Set((await this.repository.getGuildIds(userId)).map(String));
        const representative = this.sessions.get([...sessionIds][0]);
        if (!representative) continue;
        const previousIds = representative.guildIds ?? new Set();
        const added = [...currentIds].filter((id) => !previousIds.has(id));
        const removed = [...previousIds].filter((id) => !currentIds.has(id));
        if (added.length && typeof this.repository.getReadyData === 'function') {
          const ready = await this.repository.getReadyData(userId);
          for (const guild of ready.guilds.filter((item) => added.includes(String(item.id)))) {
            for (const sessionId of sessionIds) {
              const target = this.sessions.get(sessionId);
              if (target) {
                const voiceStates = [...(this.voiceStates.get(String(guild.id))?.values() ?? [])];
                this.dispatch(target, 'GUILD_CREATE', gatewayGuildPayload(guild, voiceStates));
                target.guildIds.add(String(guild.id));
              }
            }
          }
        }
        for (const guildId of removed) {
          for (const sessionId of sessionIds) {
            const target = this.sessions.get(sessionId);
            if (target) {
              this.dispatch(target, 'GUILD_DELETE', { id: guildId, unavailable: false });
              target.guildIds.delete(guildId);
            }
          }
        }
      }
    } catch (error) {
      logger.warn('Guild membership polling failed', { error: error.message });
    } finally {
      this.guildPolling = false;
    }
  }

  async cleanupExpiredSessions() {
    const now = Date.now();
    for (const [id, session] of this.sessions) {
      if (session.ws === null && session.detachedAt !== null && now - session.detachedAt > this.settings.sessionTtlMs) {
        this.sessions.delete(id);
        this.removeUserSession(session.userId, id);
        if (typeof this.repository.clearVoiceSession === 'function') {
          const removedVoiceStates = await this.repository.clearVoiceSession(id);
          for (const state of removedVoiceStates) {
            const guildStates = this.voiceStates.get(state.guildId);
            guildStates?.delete(state.userId);
            const recipients = await this.repository.getGuildMemberIds(state.guildId);
            await this.broadcastUsers(recipients, 'VOICE_STATE_UPDATE', { guild_id: state.guildId, channel_id: null, user_id: state.userId, session_id: id });
          }
        }
      }
    }
  }

  stop() {
    clearInterval(this.pollTimer);
    clearInterval(this.cleanupTimer);
    clearInterval(this.guildPollTimer);
    clearInterval(this.gatewayEventTimer);
    for (const session of this.sessions.values()) {
      if (session.ws?.readyState === 1) session.ws.close(1001, 'Gateway shutting down');
    }
  }
}

export { OP };
