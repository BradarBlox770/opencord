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
  premium_type: row.is_nitro ? ({ Classic: 1, Full: 2, Basic: 3 }[row.nitro] ?? 3) : 0,
  premium_since: row.is_nitro && row.nitro_since ? new Date(row.nitro_since).toISOString() : null,
  bot: Boolean(row.bot),
  system: false,
  flags: Number(row.flags ?? 0),
  public_flags: Number(row.public_flags ?? 0),
  avatar_decoration_data: parseJson(row.avatar_decoration_json),
  primary_guild: row.primary_guild_id ? { identity_guild_id: String(row.primary_guild_id), identity_enabled: true, tag: null, badge: null } : null,
});

const fullUser = (row) => ({
  ...publicUser(row),
  email: String(row.email),
  mfa_enabled: Boolean(row.mfa_enabled),
  verified: Boolean(row.verified),
});

function parseJson(value) {
  if (typeof value !== 'string' || value.length === 0) return null;
  try { return JSON.parse(value); } catch { return null; }
}

function serializeChannel(row, recipients = [], permissionOverwrites = []) {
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
    parent_id: row.parent_id == null ? null : String(row.parent_id),
    ...(row.parent_id == null ? {} : { thread_metadata: { archived: Boolean(row.archived), auto_archive_duration: Number(row.auto_archive_duration ?? 1440), archive_timestamp: row.archived_at ? new Date(row.archived_at).toISOString() : null, locked: Boolean(row.locked), invitable: Boolean(row.invitable) } }),
    ...( [2, 13].includes(Number(row.type)) ? {
      bitrate: row.bitrate == null ? null : Number(row.bitrate),
      user_limit: Number(row.user_limit ?? 0),
      rtc_region: row.rtc_region ?? null,
      video_quality_mode: row.video_quality_mode == null ? null : Number(row.video_quality_mode),
      status: row.voice_status ?? null,
    } : {}),
    permission_overwrites: permissionOverwrites,
    flags: Number(row.flags ?? 0),
    ...(isDm ? { recipients } : {}),
  };
}

export function serializeGuild(row, membership, channels = [], members = [], roles = [], emojis = [], stickers = [], scheduledEvents = [], stageInstances = [], threads = []) {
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
  // The current Discord web client hydrates GUILD_CREATE from the nested
  // "properties" object. Flat guild fields alone are not enough: the client
  // deliberately throws when properties is null and there is no cached guild.
  const properties = {
    id: guildId,
    name: String(row.name),
    description: row.description ?? null,
    icon: row.icon ?? null,
    splash: row.splash ?? null,
    banner: row.banner ?? null,
    home_header: row.home_header ?? null,
    features,
    preferred_locale: row.preferred_locale ?? 'en-US',
    owner_id: String(row.owner_id),
    application_id: row.application_id == null ? null : String(row.application_id),
    afk_channel_id: row.afk_channel_id == null ? null : String(row.afk_channel_id),
    afk_timeout: Number(row.afk_timeout ?? 300),
    system_channel_id: row.system_channel_id == null ? null : String(row.system_channel_id),
    verification_level: Number(row.verification_level ?? 0),
    explicit_content_filter: Number(row.explicit_content_filter ?? 0),
    default_message_notifications: Number(row.default_message_notifications ?? 0),
    mfa_level: Number(row.mfa_level ?? 0),
    vanity_url_code: row.vanity_url_code ?? null,
    premium_tier: Number(row.premium_tier ?? 0),
    premium_progress_bar_enabled: Boolean(row.premium_progress_bar_enabled),
    premium_progress_bar_enabled_user_updated_at: row.premium_progress_bar_enabled_user_updated_at
      ? new Date(row.premium_progress_bar_enabled_user_updated_at).toISOString() : null,
    system_channel_flags: Number(row.system_channel_flags ?? 0),
    discovery_splash: row.discovery_splash ?? null,
    rules_channel_id: row.rules_channel_id == null ? null : String(row.rules_channel_id),
    safety_alerts_channel_id: row.safety_alerts_channel_id == null ? null : String(row.safety_alerts_channel_id),
    public_updates_channel_id: row.public_updates_channel_id == null ? null : String(row.public_updates_channel_id),
    max_stage_video_channel_users: row.max_stage_video_channel_users == null ? null : Number(row.max_stage_video_channel_users),
    max_video_channel_users: row.max_video_channel_users == null ? null : Number(row.max_video_channel_users),
    max_members: row.max_members == null ? null : Number(row.max_members),
    nsfw_level: Number(row.nsfw_level ?? 0),
    owner_configured_content_level: row.owner_configured_content_level == null ? null : Number(row.owner_configured_content_level),
    hub_type: row.hub_type ?? null,
    latest_onboarding_question_id: row.latest_onboarding_question_id == null ? null : String(row.latest_onboarding_question_id),
    profile: row.profile ?? parseJson(row.profile_json),
    guild_theme: row.guild_theme ?? parseJson(row.guild_theme_json),
    premium_features: row.premium_features ?? parseJson(row.premium_features_json),
    moderator_reporting: row.moderator_reporting ?? parseJson(row.moderator_reporting_json),
    guild_space_settings: row.guild_space_settings ?? parseJson(row.guild_space_settings_json),
    verification_role_id: row.verification_role_id == null ? null : String(row.verification_role_id),
    game_application_ids: row.game_application_ids ?? parseJson(row.game_application_ids_json),
    official_message_color: row.official_message_color == null ? null : Number(row.official_message_color),
    incidents_data: row.incidents_data ?? parseJson(row.incidents_data_json),
    linked_game_organization: row.linked_game_organization ?? parseJson(row.linked_game_organization_json),
  };
  return {
    id: guildId,
    properties,
    name: String(row.name),
    icon: row.icon ?? null,
    owner_id: String(row.owner_id),
    owner: Boolean(membership?.is_owner),
    permissions: String(membership?.permissions ?? '0'),
    features,
    approximate_member_count: Number(row.member_count ?? members.length),
    member_count: Number(row.member_count ?? members.length),
    approximate_presence_count: 0,
    joined_at: (membership?.joined_at ?? row.created_at) ? new Date(membership.joined_at ?? row.created_at).toISOString() : null,
    large: Number(row.member_count ?? members.length) >= 250,
    unavailable: false,
    splash: row.splash ?? null,
    banner: row.banner ?? null,
    description: row.description ?? null,
    vanity_url_code: null,
    verification_level: Number(row.verification_level ?? 0),
    default_message_notifications: Number(row.default_message_notifications ?? 0),
    explicit_content_filter: Number(row.explicit_content_filter ?? 0),
    roles: roles.length ? roles : [defaultRole],
    emojis,
    stickers,
    guild_scheduled_events: scheduledEvents,
    stage_instances: stageInstances,
    mfa_level: 0,
    premium_tier: 0,
    premium_subscription_count: 0,
    nsfw_level: Number(row.nsfw_level ?? 0),
    system_channel_id: row.system_channel_id == null ? null : String(row.system_channel_id),
    rules_channel_id: row.rules_channel_id == null ? null : String(row.rules_channel_id),
    public_updates_channel_id: row.public_updates_channel_id == null ? null : String(row.public_updates_channel_id),
    channels,
    threads,
    members,
    presences: [],
    voice_states: [],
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
    bot: Boolean(row.author_bot),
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

  async getRelationships(userId) {
    const [rows] = await this.pool.execute(
      `SELECT rel.type, rel.nickname, rel.relationship_id, u.*
       FROM (
         SELECT r.type, r.nickname, r.target_id AS relationship_id
         FROM relationships AS r
         WHERE r.user_id = ?
         UNION ALL
         SELECT CASE r.type WHEN 4 THEN 3 WHEN 3 THEN 4 ELSE 1 END AS type,
                NULL AS nickname, r.user_id AS relationship_id
         FROM relationships AS r
         WHERE r.target_id = ? AND r.type IN (1, 3, 4)
           AND NOT EXISTS (
             SELECT 1 FROM relationships AS own
             WHERE own.user_id = ? AND own.target_id = r.user_id
           )
       ) AS rel
       INNER JOIN users AS u ON u.id = rel.relationship_id
       WHERE u.disabled = 0
       ORDER BY u.username ASC`,
      [userId, userId, userId],
    );
    return rows.map((relationship) => ({
      id: String(relationship.relationship_id),
      type: Number(relationship.type),
      nickname: relationship.nickname ?? null,
      user: publicUser(relationship),
    }));
  }

  async getReadyData(userId) {
    // Repair owner memberships created by older imports. Without this row the
    // REST guild list and Gateway READY can disagree, making owned servers vanish.
    await this.pool.execute(
      `INSERT INTO guild_members (guild_id, user_id, is_owner, permissions, joined_at)
       SELECT g.id, g.owner_id, 1, 8, g.created_at
       FROM guilds AS g
       LEFT JOIN guild_members AS gm ON gm.guild_id = g.id AND gm.user_id = g.owner_id
       WHERE g.owner_id = ? AND gm.user_id IS NULL`,
      [userId],
    );
    await this.pool.execute(
      `UPDATE guild_members AS gm
       INNER JOIN guilds AS g ON g.id = gm.guild_id
       SET gm.is_owner = 1, gm.permissions = 8
       WHERE g.owner_id = ? AND gm.user_id = ?`,
      [userId, userId],
    );

    const [guildRows] = await this.pool.execute(
      `SELECT g.*, gm.is_owner, gm.permissions, gm.joined_at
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

    const relationships = await this.getRelationships(userId);

    const [settingsRows] = await this.pool.execute(
      'SELECT settings_json FROM user_settings WHERE user_id = ? LIMIT 1',
      [userId],
    );
    let userSettings = {};
    if (settingsRows[0]?.settings_json) {
      try { userSettings = JSON.parse(settingsRows[0].settings_json); } catch { userSettings = {}; }
    }

    const [readStateRows] = await this.pool.execute('SELECT channel_id, last_message_id, mention_count, last_pin_timestamp FROM channel_read_states WHERE user_id = ?', [userId]);
    const [guildSettingRows] = await this.pool.execute('SELECT guild_id, settings_json FROM user_guild_settings WHERE user_id = ?', [userId]);
    const userGuildSettings = guildSettingRows.map((row) => {
      let settings = {}; try { settings = JSON.parse(row.settings_json || '{}'); } catch { settings = {}; }
      return { guild_id: String(row.guild_id), ...settings };
    });
    const readState = readStateRows.map((row) => ({ channel_id: String(row.channel_id), last_message_id: row.last_message_id == null ? null : String(row.last_message_id), mention_count: Number(row.mention_count ?? 0), last_pin_timestamp: row.last_pin_timestamp ? new Date(row.last_pin_timestamp).toISOString() : null }));

    const [selfRows] = await this.pool.execute('SELECT * FROM users WHERE id = ? LIMIT 1', [userId]);
    const user = selfRows[0];
    if (!user) throw new Error(`User ${userId} disappeared while preparing READY`);

    const guilds = [];
    for (const guild of guildRows) {
      const [channelRows] = await this.pool.execute(
        'SELECT * FROM channels WHERE guild_id = ? AND parent_id IS NULL ORDER BY position ASC, id ASC',
        [guild.id],
      );
      const [threadRows] = await this.pool.execute(
        'SELECT * FROM channels WHERE guild_id = ? AND parent_id IS NOT NULL ORDER BY id ASC',
        [guild.id],
      );
      const channelIds = [...channelRows, ...threadRows].map((channel) => String(channel.id));
      const overwritesByChannel = new Map();
      if (channelIds.length) {
        const [overwriteRows] = await this.pool.execute(
          'SELECT channel_id, target_id, target_type, allow_permissions, deny_permissions FROM channel_permission_overwrites WHERE channel_id IN (' + channelIds.map(() => '?').join(',') + ')',
          channelIds,
        );
        for (const row of overwriteRows) {
          const key = String(row.channel_id);
          const list = overwritesByChannel.get(key) ?? [];
          list.push({ id: String(row.target_id), type: Number(row.target_type), allow: String(row.allow_permissions ?? '0'), deny: String(row.deny_permissions ?? '0') });
          overwritesByChannel.set(key, list);
        }
      }
      const [memberRows] = await this.pool.execute(
        `SELECT u.*, gm.joined_at, gm.nick, gm.communication_disabled_until FROM guild_members AS gm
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
      const [emojiRows] = await this.pool.execute('SELECT id, name, animated FROM guild_emojis WHERE guild_id = ?', [guild.id]);
      const [stickerRows] = await this.pool.execute('SELECT id, name, description, tags, format_type FROM guild_stickers WHERE guild_id = ?', [guild.id]);
      const [eventRows] = await this.pool.execute('SELECT * FROM scheduled_events WHERE guild_id = ? ORDER BY scheduled_start_time ASC', [guild.id]);
      const [stageRows] = await this.pool.execute('SELECT * FROM stage_instances WHERE guild_id = ?', [guild.id]);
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
        communication_disabled_until: member.communication_disabled_until ? new Date(member.communication_disabled_until).toISOString() : null,
      }));
      guilds.push(serializeGuild(
        guild,
        guild,
        channelRows.map((channel) => serializeChannel(channel, [], overwritesByChannel.get(String(channel.id)) ?? [])),
        members,
        roleRows.map(serializeRole),
        emojiRows.map((row) => ({ id: String(row.id), name: row.name, roles: [], user: null, require_colons: true, managed: false, animated: Boolean(row.animated), available: true })),
        stickerRows.map((row) => ({ id: String(row.id), guild_id: String(guild.id), name: row.name, description: row.description, tags: row.tags, type: 2, format_type: Number(row.format_type), available: true, user: null })),
        eventRows.map((row) => ({ id: String(row.id), guild_id: String(row.guild_id), channel_id: row.channel_id == null ? null : String(row.channel_id), creator_id: String(row.creator_id), name: row.name, description: row.description, scheduled_start_time: new Date(row.scheduled_start_time).toISOString(), scheduled_end_time: row.scheduled_end_time ? new Date(row.scheduled_end_time).toISOString() : null, privacy_level: Number(row.privacy_level), status: Number(row.status), entity_type: Number(row.entity_type), entity_id: row.entity_id == null ? null : String(row.entity_id), entity_metadata: row.entity_metadata_json ? JSON.parse(row.entity_metadata_json) : null })),
        stageRows.map((row) => ({ id: String(row.id), guild_id: String(row.guild_id), channel_id: String(row.channel_id), topic: row.topic, privacy_level: Number(row.privacy_level), discoverable_disabled: true })),
        threadRows.map((channel) => serializeChannel(channel, [], overwritesByChannel.get(String(channel.id)) ?? [])),
      ));
    }

    return {
      user: fullUser(user),
      guilds,
      privateChannels,
      relationships,
      userSettings,
      userGuildSettings,
      readState,
    };
  }

  async getLatestGatewayEventId() {
    const [rows] = await this.pool.query('SELECT COALESCE(MAX(id), 0) AS id FROM gateway_events');
    return String(rows[0]?.id ?? '0');
  }

  async getCustomStatus(userId) {
    const [rows] = await this.pool.execute(
      'SELECT status_text, status_emoji FROM users WHERE id = ? LIMIT 1',
      [userId],
    );
    const row = rows[0];
    if (!row || (!row.status_text && !row.status_emoji)) return null;
    return { text: row.status_text ?? null, emoji: row.status_emoji ?? null };
  }

  async getGatewayEvents(afterId, limit = 250) {
    const safeLimit = Math.min(1000, Math.max(1, Number(limit) || 250));
    const [rows] = await this.pool.execute(
      `SELECT id, recipients_json, event_name, event_json
       FROM gateway_events WHERE id > ? ORDER BY id ASC LIMIT ${safeLimit}`,
      [String(afterId)],
    );
    return rows;
  }

  async getGuildMemberIds(guildId) {
    const [rows] = await this.pool.execute(
      'SELECT user_id FROM guild_members WHERE guild_id = ?',
      [String(guildId)],
    );
    return rows.map((row) => String(row.user_id));
  }

  async isVoiceChannel(guildId, channelId) {
    const [rows] = await this.pool.execute(
      'SELECT 1 FROM channels WHERE id = ? AND guild_id = ? AND type IN (2, 13) LIMIT 1',
      [String(channelId), String(guildId)],
    );
    return rows.length > 0;
  }

  async canConnectVoiceChannel(guildId, channelId, userId) {
    const guild = String(guildId);
    const user = String(userId);
    const channel = String(channelId);
    const [membershipRows] = await this.pool.execute(
      'SELECT is_owner, permissions FROM guild_members WHERE guild_id = ? AND user_id = ? LIMIT 1',
      [guild, user],
    );
    const membership = membershipRows[0];
    if (!membership) return false;
    let permissions = BigInt(String(membership.permissions ?? '0'));
    if (Boolean(membership.is_owner) || (permissions & 8n) === 8n) return true;

    const [memberRoleRows] = await this.pool.execute(
      'SELECT role_id FROM guild_member_roles WHERE guild_id = ? AND user_id = ?',
      [guild, user],
    );
    const roleIds = [...new Set([guild, ...memberRoleRows.map((row) => String(row.role_id))])];
    if (roleIds.length) {
      const [roleRows] = await this.pool.execute(
        'SELECT id, permissions FROM guild_roles WHERE guild_id = ? AND id IN (' + roleIds.map(() => '?').join(',') + ')',
        [guild, ...roleIds],
      );
      for (const role of roleRows) permissions |= BigInt(String(role.permissions ?? '0'));
    }
    if ((permissions & 8n) === 8n) return true;

    const [channelRows] = await this.pool.execute(
      'SELECT id, parent_id FROM channels WHERE id = ? AND guild_id = ? AND type IN (2, 13) LIMIT 1',
      [channel, guild],
    );
    const target = channelRows[0];
    if (!target) return false;

    const permissionChannelIds = [String(target.id)];
    if (target.parent_id != null) {
      const [parentRows] = await this.pool.execute(
        'SELECT id FROM channels WHERE id = ? AND guild_id = ? AND type = 4 LIMIT 1',
        [String(target.parent_id), guild],
      );
      if (parentRows.length) permissionChannelIds.unshift(String(parentRows[0].id));
    }
    const [overwriteRows] = await this.pool.execute(
      'SELECT channel_id, target_id, target_type, allow_permissions, deny_permissions FROM channel_permission_overwrites WHERE channel_id IN (' + permissionChannelIds.map(() => '?').join(',') + ')',
      permissionChannelIds,
    );
    const overwritesByChannel = new Map();
    for (const row of overwriteRows) {
      const key = String(row.channel_id);
      const list = overwritesByChannel.get(key) ?? [];
      list.push({
        targetId: String(row.target_id),
        targetType: Number(row.target_type),
        allow: BigInt(String(row.allow_permissions ?? '0')),
        deny: BigInt(String(row.deny_permissions ?? '0')),
      });
      overwritesByChannel.set(key, list);
    }

    for (const permissionChannelId of permissionChannelIds) {
      const entries = overwritesByChannel.get(permissionChannelId) ?? [];
      const everyone = entries.find((entry) => entry.targetType === 0 && entry.targetId === guild);
      if (everyone) permissions = (permissions | everyone.allow) & ~everyone.deny;

      let roleAllow = 0n;
      let roleDeny = 0n;
      for (const entry of entries) {
        if (entry.targetType === 0 && entry.targetId !== guild && roleIds.includes(entry.targetId)) {
          roleAllow |= entry.allow;
          roleDeny |= entry.deny;
        }
      }
      permissions = (permissions | roleAllow) & ~roleDeny;

      const memberOverwrite = entries.find((entry) => entry.targetType === 1 && entry.targetId === user);
      if (memberOverwrite) permissions = (permissions | memberOverwrite.allow) & ~memberOverwrite.deny;
    }

    const viewChannel = (permissions & 1024n) === 1024n;
    const connect = (permissions & 1048576n) === 1048576n;
    return viewChannel && connect;
  }

  async setVoiceState({ guildId, channelId, userId, sessionId, selfDeaf = false, selfMute = false, selfVideo = false, selfStream = false }) {
    const guild = String(guildId);
    const user = String(userId);
    const [existing] = await this.pool.execute(
      'SELECT channel_id, session_id FROM gateway_voice_states WHERE guild_id = ? AND user_id = ? LIMIT 1',
      [guild, user],
    );
    const previousChannelId = existing[0]?.channel_id == null ? null : String(existing[0].channel_id);

    if (channelId == null) {
      // A stale device must not clear a newer device's voice state.
      if (!existing[0] || String(existing[0].session_id) !== String(sessionId)) {
        return { previousChannelId, channelId: null, applied: false };
      }
      await this.pool.execute(
        'DELETE FROM gateway_voice_states WHERE guild_id = ? AND user_id = ? AND session_id = ?',
        [guild, user, String(sessionId)],
      );
      if (previousChannelId !== null) {
        const [remaining] = await this.pool.execute(
          'SELECT COUNT(*) AS count FROM gateway_voice_states WHERE guild_id = ? AND channel_id = ?',
          [guild, previousChannelId],
        );
        if (Number(remaining[0]?.count ?? 0) === 0) {
          await this.pool.execute(
            'UPDATE channels SET voice_start_time = NULL WHERE id = ? AND guild_id = ?',
            [previousChannelId, guild],
          );
        }
      }
      return { previousChannelId, channelId: null, applied: true };
    }

    const targetChannelId = String(channelId);
    await this.pool.execute(
      `INSERT INTO gateway_voice_states (guild_id, channel_id, user_id, session_id, self_deaf, self_mute, self_video, self_stream)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE channel_id = VALUES(channel_id), session_id = VALUES(session_id), self_deaf = VALUES(self_deaf), self_mute = VALUES(self_mute), self_video = VALUES(self_video), self_stream = VALUES(self_stream)`,
      [guild, targetChannelId, user, String(sessionId), selfDeaf ? 1 : 0, selfMute ? 1 : 0, selfVideo ? 1 : 0, selfStream ? 1 : 0],
    );
    if (previousChannelId !== null && previousChannelId !== targetChannelId) {
      const [remaining] = await this.pool.execute(
        'SELECT COUNT(*) AS count FROM gateway_voice_states WHERE guild_id = ? AND channel_id = ?',
        [guild, previousChannelId],
      );
      if (Number(remaining[0]?.count ?? 0) === 0) {
        await this.pool.execute(
          'UPDATE channels SET voice_start_time = NULL WHERE id = ? AND guild_id = ?',
          [previousChannelId, guild],
        );
      }
    }
    await this.pool.execute(
      'UPDATE channels SET voice_start_time = COALESCE(voice_start_time, NOW()) WHERE id = ? AND guild_id = ?',
      [targetChannelId, guild],
    );
    return { previousChannelId, channelId: targetChannelId, applied: true };
  }

  async clearVoiceSession(sessionId) {
    const [rows] = await this.pool.execute(
      'SELECT guild_id, channel_id, user_id FROM gateway_voice_states WHERE session_id = ?',
      [String(sessionId)],
    );
    await this.pool.execute('DELETE FROM gateway_voice_states WHERE session_id = ?', [String(sessionId)]);
    const uniqueChannels = new Map(rows.map((row) => [String(row.guild_id) + ':' + String(row.channel_id), row]));
    for (const row of uniqueChannels.values()) {
      const [remaining] = await this.pool.execute(
        'SELECT COUNT(*) AS count FROM gateway_voice_states WHERE guild_id = ? AND channel_id = ?',
        [String(row.guild_id), String(row.channel_id)],
      );
      if (Number(remaining[0]?.count ?? 0) === 0) {
        await this.pool.execute(
          'UPDATE channels SET voice_start_time = NULL WHERE id = ? AND guild_id = ?',
          [String(row.channel_id), String(row.guild_id)],
        );
      }
    }
    return rows.map((row) => ({ guildId: String(row.guild_id), channelId: String(row.channel_id), userId: String(row.user_id) }));
  }

  async getVoiceAudience(guildId, channelId) {
    const [rows] = await this.pool.execute(
      'SELECT user_id FROM gateway_voice_states WHERE guild_id = ? AND channel_id = ?',
      [String(guildId), String(channelId)],
    );
    return rows.map((row) => String(row.user_id));
  }

  async getGuildSoundboardSounds(guildId) {
    const [rows] = await this.pool.execute(
      'SELECT id, name, volume, emoji_id, emoji_name, creator_id FROM guild_soundboard_sounds WHERE guild_id = ? ORDER BY id ASC',
      [String(guildId)],
    );
    return rows.map((row) => ({
      sound_id: String(row.id),
      name: String(row.name),
      volume: Number(row.volume ?? 1),
      emoji_id: row.emoji_id == null ? null : String(row.emoji_id),
      emoji_name: row.emoji_name ?? null,
      guild_id: String(guildId),
      available: true,
      user: row.creator_id == null ? null : { id: String(row.creator_id) },
    }));
  }

  async getChannelInfo(guildId, channelIds, fields = [], userId = null) {
    const ids = Array.isArray(channelIds)
      ? [...new Set(channelIds.map(String).filter((id) => /^[0-9]{1,20}$/.test(id)))].slice(0, 100)
      : [];
    if (!ids.length || userId == null) return [];
    const allowed = new Set(['status', 'voice_start_time']);
    const requested = new Set(Array.isArray(fields) ? fields.filter((field) => allowed.has(field)) : []);
    if (!requested.size) return [];

    const [membershipRows] = await this.pool.execute(
      'SELECT is_owner, permissions FROM guild_members WHERE guild_id = ? AND user_id = ? LIMIT 1',
      [String(guildId), String(userId)],
    );
    const membership = membershipRows[0];
    if (!membership) return [];
    let basePermissions = BigInt(String(membership.permissions ?? '0'));
    const [roleRows] = await this.pool.execute(
      'SELECT gr.permissions FROM guild_member_roles AS gmr INNER JOIN guild_roles AS gr ON gr.guild_id = gmr.guild_id AND gr.id = gmr.role_id WHERE gmr.guild_id = ? AND gmr.user_id = ?',
      [String(guildId), String(userId)],
    );
    for (const role of roleRows) basePermissions |= BigInt(String(role.permissions ?? '0'));
    if (Boolean(membership.is_owner) || (basePermissions & 8n) === 8n) basePermissions |= 8n;

    const [rows] = await this.pool.execute(
      'SELECT id, parent_id, voice_status, UNIX_TIMESTAMP(voice_start_time) AS voice_start_time_unix FROM channels WHERE guild_id = ? AND id IN (' + ids.map(() => '?').join(',') + ') AND type IN (2, 13)',
      [String(guildId), ...ids],
    );
    if (!rows.length) return [];

    const overwriteChannelIds = [...new Set(rows.flatMap((row) => [String(row.id), ...(row.parent_id == null ? [] : [String(row.parent_id)])]))];
    const [overwriteRows] = await this.pool.execute(
      'SELECT channel_id, target_id, target_type, allow_permissions, deny_permissions FROM channel_permission_overwrites WHERE channel_id IN (' + overwriteChannelIds.map(() => '?').join(',') + ')',
      overwriteChannelIds,
    );
    const overwritesByChannel = new Map();
    for (const overwrite of overwriteRows) {
      const key = String(overwrite.channel_id);
      const list = overwritesByChannel.get(key) ?? [];
      list.push({
        targetId: String(overwrite.target_id),
        targetType: Number(overwrite.target_type),
        allow: BigInt(String(overwrite.allow_permissions ?? '0')),
        deny: BigInt(String(overwrite.deny_permissions ?? '0')),
      });
      overwritesByChannel.set(key, list);
    }
    const [memberRoleRows] = await this.pool.execute(
      'SELECT role_id FROM guild_member_roles WHERE guild_id = ? AND user_id = ?',
      [String(guildId), String(userId)],
    );
    const roleIds = [...new Set([String(guildId), ...memberRoleRows.map((row) => String(row.role_id))])];

    const result = [];
    for (const row of rows) {
      let permissions = basePermissions;
      const applicableChannelIds = row.parent_id == null
        ? [String(row.id)]
        : [String(row.parent_id), String(row.id)];
      for (const channelId of applicableChannelIds) {
        const entries = overwritesByChannel.get(channelId) ?? [];
        const everyone = entries.find((entry) => entry.targetType === 0 && entry.targetId === String(guildId));
        if (everyone) permissions = (permissions | everyone.allow) & ~everyone.deny;
        let roleAllow = 0n;
        let roleDeny = 0n;
        for (const entry of entries) {
          if (entry.targetType === 0 && entry.targetId !== String(guildId) && roleIds.includes(entry.targetId)) {
            roleAllow |= entry.allow;
            roleDeny |= entry.deny;
          }
        }
        permissions = (permissions | roleAllow) & ~roleDeny;
        const memberOverwrite = entries.find((entry) => entry.targetType === 1 && entry.targetId === String(userId));
        if (memberOverwrite) permissions = (permissions | memberOverwrite.allow) & ~memberOverwrite.deny;
      }
      if ((permissions & 1024n) !== 1024n && (permissions & 8n) !== 8n) continue;
      const channel = { id: String(row.id) };
      if (requested.has('status')) channel.status = row.voice_status ?? null;
      if (requested.has('voice_start_time')) channel.voice_start_time = row.voice_start_time_unix == null ? null : Number(row.voice_start_time_unix);
      result.push(channel);
    }
    return result;
  }

  async getGuildIds(userId) {
    // Include ownership as a source of membership. Older imports and external
    // database edits can leave the owner row missing from guild_members; READY
    // repairs it, but this query must also let already-connected sessions
    // discover the guild so pollGuildMemberships can emit GUILD_CREATE.
    const [rows] = await this.pool.execute(
      `SELECT guild_id FROM (
         SELECT gm.guild_id AS guild_id
         FROM guild_members AS gm
         WHERE gm.user_id = ?
         UNION
         SELECT g.id AS guild_id
         FROM guilds AS g
         WHERE g.owner_id = ?
       ) AS memberships
       ORDER BY guild_id ASC`,
      [userId, userId],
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

  async getGuildMembers(guildId, limit = 1000, filters = {}) {
    const safeLimit = Math.min(1000, Math.max(1, Number(limit) || 1000));
    const userIds = Array.isArray(filters.userIds)
      ? [...new Set(filters.userIds.map(String).filter((id) => /^[0-9]{1,20}$/.test(id)))].slice(0, 100)
      : [];
    const query = typeof filters.query === 'string' ? filters.query.trim().slice(0, 32) : '';
    let where = 'gm.guild_id = ?';
    const params = [guildId];
    if (userIds.length) {
      where += ` AND gm.user_id IN (${userIds.map(() => '?').join(',')})`;
      params.push(...userIds);
    } else if (query !== '') {
      where += ' AND u.username LIKE ?';
      params.push(query.replace(/[\\%_]/g, (value) => '\\' + value) + '%');
    }
    params.push(safeLimit);
    const [rows] = await this.pool.execute(
      `SELECT u.*, gm.joined_at, gm.nick, gm.communication_disabled_until FROM guild_members AS gm
       INNER JOIN users AS u ON u.id = gm.user_id
       WHERE ${where} ORDER BY gm.joined_at ASC LIMIT ?`,
      params,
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
         FROM guild_members AS gm1
         INNER JOIN guild_members AS gm2 ON gm2.guild_id = gm1.guild_id
         WHERE gm1.user_id = ?
         UNION
         SELECT target_id AS visible_user_id
         FROM relationships
         WHERE user_id = ? AND type = 1
         UNION
         SELECT user_id AS visible_user_id
         FROM relationships
         WHERE target_id = ? AND type = 1
       ) AS audience
       WHERE visible_user_id <> ?`,
      [userId, userId, userId, userId],
    );
    return rows.map((row) => String(row.visible_user_id));
  }

  async getMessageSnapshot(limit = 1000) {
    const safeLimit = Math.min(10000, Math.max(100, Number(limit) || 1000));
    const [rows] = await this.pool.query(
      `SELECT m.*, u.username AS author_username, u.global_name AS author_global_name,
              u.avatar AS author_avatar, u.flags AS author_flags,
              u.public_flags AS author_public_flags, u.bot AS author_bot, w.name AS webhook_name, w.avatar AS webhook_default_avatar
       FROM messages AS m
       INNER JOIN users AS u ON u.id = m.author_id
       LEFT JOIN guild_webhooks AS w ON w.id = m.webhook_id
       ORDER BY m.id DESC LIMIT ${safeLimit}`,
    );
    rows.reverse();
    if (!rows.length) return [];
    const ids = rows.map((row) => String(row.id));
    const placeholders = ids.map(() => '?').join(',');
    const [mentionRows] = await this.pool.execute(
      `SELECT mm.message_id, u.id, u.username, u.global_name, u.avatar, u.flags, u.public_flags
       FROM message_mentions mm INNER JOIN users u ON u.id = mm.mentioned_user_id
       WHERE mm.message_id IN (${placeholders})`, ids,
    );
    const [attachmentRows] = await this.pool.execute(
      `SELECT * FROM message_attachments WHERE message_id IN (${placeholders}) ORDER BY id ASC`, ids,
    );
    const [pollRows] = await this.pool.execute(
      `SELECT * FROM message_polls WHERE message_id IN (${placeholders})`, ids,
    );
    const mentionsByMessage = new Map();
    for (const row of mentionRows) {
      const key = String(row.message_id); const list = mentionsByMessage.get(key) ?? [];
      list.push({ id: String(row.id), username: row.username, global_name: row.global_name ?? null, discriminator: '0', avatar: row.avatar ?? null, bot: false, system: false, flags: Number(row.flags ?? 0), public_flags: Number(row.public_flags ?? 0) });
      mentionsByMessage.set(key, list);
    }
    const attachmentsByMessage = new Map();
    for (const row of attachmentRows) {
      const key = String(row.message_id); const list = attachmentsByMessage.get(key) ?? [];
      list.push({ id: String(row.id), filename: row.filename, description: row.description ?? null, content_type: row.content_type ?? null, size: Number(row.size), url: row.url, proxy_url: row.proxy_url, width: row.width == null ? null : Number(row.width), height: row.height == null ? null : Number(row.height) });
      attachmentsByMessage.set(key, list);
    }
    const pollsByMessage = new Map(pollRows.map((row) => [String(row.message_id), { question: { text: row.question_text, emoji: null }, answers: JSON.parse(row.answers_json || '[]'), expiry: row.expires_at ? new Date(row.expires_at).toISOString() : null, allow_multiselect: Boolean(row.allow_multiselect), layout_type: Number(row.layout_type) }]));
    return rows.map((row) => ({
      id: String(row.id), channel_id: String(row.channel_id), guild_id: row.guild_id == null ? null : String(row.guild_id),
      author_id: String(row.author_id), content: String(row.content ?? ''), pinned: Boolean(row.pinned),
      created_at: row.created_at, edited_at: row.edited_at, author_username: row.author_username,
      author_global_name: row.author_global_name, author_avatar: row.author_avatar,
      author_flags: row.author_flags, author_public_flags: row.author_public_flags, author_bot: row.author_bot,
      webhook_id: row.webhook_id == null ? null : String(row.webhook_id), webhook_name: row.webhook_name ?? null,
      webhook_avatar: row.webhook_avatar ?? null, webhook_username: row.webhook_username ?? null,
      mentions: mentionsByMessage.get(String(row.id)) ?? [],
      mention_roles: [...new Set([...String(row.content ?? '').matchAll(/<@&([0-9]{1,20})>/g)].map((match) => match[1]))],
      mention_everyone: /@(everyone|here)\b/i.test(String(row.content ?? '')),
      attachments: attachmentsByMessage.get(String(row.id)) ?? [],
      embeds: parseJson(row.embeds_json) ?? [],
      components: parseJson(row.components_json) ?? [],
      sticker_items: parseJson(row.sticker_items_json) ?? [],
      message_reference: parseJson(row.message_reference_json),
      allowed_mentions: parseJson(row.allowed_mentions_json),
      flags: Number(row.flags ?? 0),
      message_type: Number(row.message_type ?? 0),
      poll: pollsByMessage.get(String(row.id)) ?? null,
    }));
  }

  async close() {
    await this.pool.end();
  }
}

export const serializers = Object.freeze({ publicUser, fullUser, serializeGuild, serializeChannel, serializeRole, serializeMessage });
