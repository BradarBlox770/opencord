import mysql from 'mysql2/promise';
import { createHash } from 'node:crypto';
import { config } from './config.js';

const publicUser = (row) => ({
  id: String(row.id),
  username: String(row.username),
  global_name: row.global_name ?? null,
  discriminator: '0',
  avatar: row.avatar ?? null,
  banner: row.banner ?? null,
  accent_color: row.accent_color == null ? null : Number(row.accent_color),
  bio: row.bio ?? null,
  pronouns: row.pronouns ?? null,
  bot: false,
  system: false,
  flags: Number(row.flags ?? 0),
  public_flags: Number(row.public_flags ?? 0),
});

const fullUser = (row) => ({
  ...publicUser(row),
  email: String(row.email),
  mfa_enabled: Boolean(row.mfa_enabled),
  verified: Boolean(row.verified),
});

function serializeChannel(row, recipients = []) {
  const isDm = row.guild_id === null;
  return {
    id: String(row.id),
    type: Number(row.type),
    guild_id: isDm ? null : String(row.guild_id),
    position: Number(row.position ?? 0),
    name: isDm && String(row.name ?? '').trim() === '' ? null : String(row.name ?? ''),
    topic: row.topic ?? null,
    nsfw: Boolean(row.nsfw),
    last_message_id: row.last_message_id == null ? null : String(row.last_message_id),
    rate_limit_per_user: Number(row.rate_limit_per_user ?? 0),
    icon: row.icon ?? null,
    owner_id: row.owner_id == null ? null : String(row.owner_id),
    permission_overwrites: [],
    flags: 0,
    ...(isDm ? { recipients } : {}),
  };
}

function serializeGuild(row, membership, channels = [], members = [], roles = []) {
  const guildId = String(row.id);
  const defaultRole = {
    id: guildId,
    name: '@everyone',
    color: 0,
    hoist: false,
    icon: null,
    unicode_emoji: null,
    position: 0,
    permissions: '3072',
    managed: false,
    mentionable: false,
    flags: 0,
    tags: null,
  };
  const features = (() => {
    try {
      const parsed = JSON.parse(row.features_json ?? '[]');
      return Array.isArray(parsed) ? parsed.filter((value) => typeof value === 'string') : [];
    } catch {
      return [];
    }
  })();
  return {
    id: guildId,
    name: String(row.name),
    icon: row.icon ?? null,
    owner_id: String(row.owner_id),
    owner: Boolean(membership?.is_owner),
    permissions: String(membership?.permissions ?? '0'),
    features,
    approximate_member_count: Number(row.member_count ?? members.length),
    approximate_presence_count: 0,
    splash: row.splash ?? null,
    banner: row.banner ?? null,
    description: row.description ?? null,
    vanity_url_code: null,
    verification_level: Number(row.verification_level ?? 0),
    default_message_notifications: Number(row.default_message_notifications ?? 0),
    explicit_content_filter: Number(row.explicit_content_filter ?? 0),
    roles: roles.length ? roles : [defaultRole],
    emojis: [],
    stickers: [],
    mfa_level: 0,
    premium_tier: 0,
    premium_subscription_count: 0,
    nsfw_level: Number(row.nsfw_level ?? 0),
    system_channel_id: row.system_channel_id == null ? null : String(row.system_channel_id),
    rules_channel_id: row.rules_channel_id == null ? null : String(row.rules_channel_id),
    public_updates_channel_id: row.public_updates_channel_id == null ? null : String(row.public_updates_channel_id),
    channels,
    threads: [],
    members,
    presences: [],
    voice_states: [],
    stage_instances: [],
    incidents_data: null,
    data_mode: 'full',
  };
}

function serializeRole(row) {
  return {
    id: String(row.id),
    name: String(row.name),
    color: Number(row.color ?? 0),
    hoist: Boolean(row.hoist),
    icon: null,
    unicode_emoji: null,
    position: Number(row.position ?? 0),
    permissions: String(row.permissions ?? '0'),
    managed: Boolean(row.managed),
    mentionable: Boolean(row.mentionable),
    flags: 0,
    tags: null,
  };
}

function serializeMessage(row) {
  const author = {
    id: String(row.author_id),
    username: String(row.author_username ?? 'unknown'),
    global_name: row.author_global_name ?? null,
    discriminator: '0',
    avatar: row.author_avatar ?? null,
    bot: false,
    system: false,
    flags: Number(row.author_flags ?? 0),
    public_flags: Number(row.author_public_flags ?? 0),
  };
  return {
    id: String(row.id),
    channel_id: String(row.channel_id),
    guild_id: row.guild_id == null ? null : String(row.guild_id),
    author,
    content: String(row.content ?? ''),
    timestamp: new Date(row.created_at).toISOString(),
    edited_timestamp: row.edited_at ? new Date(row.edited_at).toISOString() : null,
    tts: false,
    mention_everyone: false,
    mentions: [],
    mention_roles: [],
    attachments: [],
    embeds: [],
    reactions: [],
    pinned: Boolean(row.pinned),
    type: 0,
    flags: 0,
    components: [],
  };
}

export class OpenCordDatabase {
  constructor(pool) {
    this.pool = pool;
  }

  static create() {
    const pool = mysql.createPool({
      ...config.db,
      waitForConnections: true,
      queueLimit: 0,
      supportBigNumbers: true,
      bigNumberStrings: true,
      dateStrings: false,
      charset: 'utf8mb4',
      enableKeepAlive: true,
      keepAliveInitialDelay: 0,
    });
    return new OpenCordDatabase(pool);
  }

  async authenticateToken(token) {
    if (typeof token !== 'string' || token.length < 32 || token.length > 512) return null;
    const digest = createHash('sha256').update(token, 'utf8').digest('hex');
    const [rows] = await this.pool.execute(
      `SELECT u.*
       FROM auth_tokens AS a
       INNER JOIN users AS u ON u.id = a.user_id
       WHERE a.token_hash = ?
         AND (a.expires_at IS NULL OR a.expires_at > NOW())
         AND u.disabled = 0
       LIMIT 1`,
      [digest],
    );
    return rows[0] ?? null;
  }

  async getReadyData(userId) {
    const [guildRows] = await this.pool.execute(
      `SELECT g.*, gm.is_owner, gm.permissions
       FROM guild_members AS gm
       INNER JOIN guilds AS g ON g.id = gm.guild_id
       WHERE gm.user_id = ?
       ORDER BY g.id ASC`,
      [userId],
    );

    const [dmRows] = await this.pool.execute(
      `SELECT c.*
       FROM channel_recipients AS cr
       INNER JOIN channels AS c ON c.id = cr.channel_id
       WHERE cr.user_id = ? AND cr.hidden = 0 AND c.guild_id IS NULL
       ORDER BY c.id DESC`,
      [userId],
    );

    const privateChannels = [];
    for (const channel of dmRows) {
      const [recipientRows] = await this.pool.execute(
        `SELECT u.* FROM channel_recipients AS cr
         INNER JOIN users AS u ON u.id = cr.user_id
         WHERE cr.channel_id = ? AND cr.user_id <> ?`,
        [channel.id, userId],
      );
      privateChannels.push(serializeChannel(channel, recipientRows.map(publicUser)));
    }

    const [relationshipRows] = await this.pool.execute(
      `SELECT r.type, r.nickname, r.target_id AS relationship_id, u.* FROM relationships AS r
       INNER JOIN users AS u ON u.id = r.target_id
       WHERE r.user_id = ? ORDER BY u.username ASC`,
      [userId],
    );

    const [settingsRows] = await this.pool.execute(
      'SELECT settings_json FROM user_settings WHERE user_id = ? LIMIT 1',
      [userId],
    );
    let userSettings = {};
    if (settingsRows[0]?.settings_json) {
      try { userSettings = JSON.parse(settingsRows[0].settings_json); } catch { userSettings = {}; }
    }

    const [selfRows] = await this.pool.execute('SELECT * FROM users WHERE id = ? LIMIT 1', [userId]);
    const user = selfRows[0];
    if (!user) throw new Error(`User ${userId} disappeared while preparing READY`);

    const guilds = [];
    for (const guild of guildRows) {
      const [channelRows] = await this.pool.execute(
        'SELECT * FROM channels WHERE guild_id = ? ORDER BY position ASC, id ASC',
        [guild.id],
      );
      const [memberRows] = await this.pool.execute(
        `SELECT u.*, gm.joined_at, gm.nick FROM guild_members AS gm
         INNER JOIN users AS u ON u.id = gm.user_id
         WHERE gm.guild_id = ? ORDER BY gm.joined_at ASC`,
        [guild.id],
      );
      const [roleRows] = await this.pool.execute(
        'SELECT * FROM guild_roles WHERE guild_id = ? ORDER BY position DESC, id ASC',
        [guild.id],
      );
      const [memberRoleRows] = await this.pool.execute(
        'SELECT user_id, role_id FROM guild_member_roles WHERE guild_id = ?',
        [guild.id],
      );
      const rolesByUser = new Map();
      for (const row of memberRoleRows) {
        const key = String(row.user_id);
        const ids = rolesByUser.get(key) ?? [];
        ids.push(String(row.role_id));
        rolesByUser.set(key, ids);
      }
      const members = memberRows.map((member) => ({
        user: publicUser(member),
        nick: member.nick ?? null,
        roles: [...new Set([String(guild.id), ...(rolesByUser.get(String(member.id)) ?? [])])],
        joined_at: new Date(member.joined_at).toISOString(),
        deaf: false,
        mute: false,
        pending: false,
        flags: 0,
      }));
      guilds.push(serializeGuild(
        guild,
        guild,
        channelRows.map((channel) => serializeChannel(channel)),
        members,
        roleRows.map(serializeRole),
      ));
    }

    return {
      user: fullUser(user),
      guilds,
      privateChannels,
      relationships: relationshipRows.map((relationship) => ({
        id: String(relationship.relationship_id),
        type: Number(relationship.type),
        nickname: relationship.nickname ?? null,
        user: publicUser(relationship),
      })),
      userSettings,
    };
  }

  async getGuildIds(userId) {
    const [rows] = await this.pool.execute(
      'SELECT guild_id FROM guild_members WHERE user_id = ? ORDER BY guild_id ASC',
      [userId],
    );
    return rows.map((row) => String(row.guild_id));
  }

  async isGuildMember(userId, guildId) {
    const [rows] = await this.pool.execute(
      'SELECT 1 FROM guild_members WHERE user_id = ? AND guild_id = ? LIMIT 1',
      [userId, guildId],
    );
    return rows.length > 0;
  }

  async getGuildMembers(guildId, limit = 1000) {
    const [rows] = await this.pool.execute(
      `SELECT u.*, gm.joined_at, gm.nick FROM guild_members AS gm
       INNER JOIN users AS u ON u.id = gm.user_id
       WHERE gm.guild_id = ? ORDER BY gm.joined_at ASC LIMIT ?`,
      [guildId, Math.min(1000, Math.max(1, Number(limit) || 1000))],
    );
    const [memberRoleRows] = await this.pool.execute(
      'SELECT user_id, role_id FROM guild_member_roles WHERE guild_id = ?',
      [guildId],
    );
    const rolesByUser = new Map();
    for (const role of memberRoleRows) {
      const key = String(role.user_id);
      const ids = rolesByUser.get(key) ?? [];
      ids.push(String(role.role_id));
      rolesByUser.set(key, ids);
    }
    return rows.map((row) => ({
      user: publicUser(row),
      nick: row.nick ?? null,
      roles: [...new Set([String(guildId), ...(rolesByUser.get(String(row.id)) ?? [])])],
      joined_at: new Date(row.joined_at).toISOString(),
      deaf: false,
      mute: false,
      pending: false,
      flags: 0,
    }));
  }

  async getChannelAudience(channelId, guildId) {
    const sql = guildId === null
      ? 'SELECT user_id FROM channel_recipients WHERE channel_id = ? AND hidden = 0'
      : 'SELECT user_id FROM guild_members WHERE guild_id = ?';
    const [rows] = await this.pool.execute(sql, [guildId === null ? channelId : guildId]);
    return rows.map((row) => String(row.user_id));
  }

  async getPresenceAudience(userId) {
    const [rows] = await this.pool.execute(
      `SELECT DISTINCT visible_user_id FROM (
         SELECT gm2.user_id AS visible_user_id
         FROM guild_members gm1
         INNER JOIN guild_members gm2 ON gm2.guild_id = gm1.guild_id
         WHERE gm1.user_id = ?
         UNION
         SELECT target_id AS visible_user_id FROM relationships WHERE user_id = ?
         UNION
         SELECT user_id AS visible_user_id FROM relationships WHERE target_id = ?
       ) AS audience`,
      [userId, userId, userId],
    );
    return rows.map((row) => String(row.visible_user_id));
  }

  async getMessageSnapshot(limit = 1000) {
    const safeLimit = Math.min(10000, Math.max(100, Number(limit) || 1000));
    const [rows] = await this.pool.query(
      `SELECT m.*, u.username AS author_username, u.global_name AS author_global_name,
              u.avatar AS author_avatar, u.flags AS author_flags,
              u.public_flags AS author_public_flags
       FROM messages AS m
       INNER JOIN users AS u ON u.id = m.author_id
       ORDER BY m.id DESC LIMIT ${safeLimit}`,
    );
    rows.reverse();
    return rows.map((row) => ({
      id: String(row.id),
      channel_id: String(row.channel_id),
      guild_id: row.guild_id == null ? null : String(row.guild_id),
      author_id: String(row.author_id),
      content: String(row.content ?? ''),
      pinned: Boolean(row.pinned),
      created_at: row.created_at,
      edited_at: row.edited_at,
      author_username: row.author_username,
      author_global_name: row.author_global_name,
      author_avatar: row.author_avatar,
      author_flags: row.author_flags,
      author_public_flags: row.author_public_flags,
    }));
  }

  async close() {
    await this.pool.end();
  }
}

export const serializers = Object.freeze({ publicUser, fullUser, serializeGuild, serializeChannel, serializeRole, serializeMessage });
