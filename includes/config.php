<?php

/*
    Constants (defines)
*/
// --- Server, System & Performance ---
const MAX_PLAYER_LIMIT = 100;
const TIMEOUT_MAX_SECONDS = 3600;                       // 60 Minutes
const ONLINE_MAX_SECONDS = 1800;                        // 30 Minutes
const AFK_SECONDS = 300;                                // 5 Minutes
const USER_UPDATE_TICK = 30;                            // 30 Seconds
const INACTIVITY_DELAY = 864000;
const REMEMBER_ME_COOKIE_DAYS = 365;
const ERROR_DATE_FORMAT = "D M d H:i:s";
const MAX_SQL_BACKUPS = 7;
const PAGE_ICONS = [
    'overview.php' => 'images/icons/icon_buildings.png',
    'messages.php' => 'images/icons/icon_messages.png',
    'worldchat' => 'images/icons/icon_worldchat.png',
    'guild.php' => 'images/icons/icon_guild.png',
    'ranking.php' => 'images/icons/icon_ranking.png',
    'map.php' => 'images/icons/icon_tech6.png',
    'techtree.php' => 'images/icons/icon_techtree.png',
    'warsim.php' => 'images/icons/icon_warsim.png',
    'arena.php' => 'images/icons/icon_arena.png',
    'achievements.php' => 'images/icons/icon_achievement.png',
    'halloffame.php' => 'images/icons/icon_score.png',
    'events.php' => 'images/icons/icon_lich.png',
    'adminpanel.php' => 'images/icons/icon_adminpanel.png',
    'news.php' => 'images/icons/icon_news.png',
    'forum.php' => 'images/icons/icon_forum.png',
    'settings.php' => 'images/icons/icon_settings.png',
    'rules.php' => 'images/icons/icon_rules.png',
    'faq.php' => 'images/icons/icon_faq.png',
    'donations.php' => 'images/icons/icon_guildtech1.png',
    'suggestions.php' => 'images/icons/icon_feedback.png',
    'stats.php' => 'images/icons/icon_statistics.png',
    'disclaimer.php' => 'images/icons/icon_disclaimer.png',
    'imprint.php' => 'images/icons/icon_imprint.png',
    'privacy.php' => 'images/icons/icon_privacy.png',
    'support.php' => 'images/icons/icon_question.png',
];
const EVENT_LOCK_TIMEOUT_SECONDS = 60;

// --- Admin-Level & Support-System ---
const ADMIN_LEVEL_SUPPORTER = 1;
const ADMIN_LEVEL_LIGHT_ADMIN = 2;
const ADMIN_LEVEL_FULL_ADMIN = 3;
const ADMIN_LOGS_PER_PAGE = 20;
const SUPPORT_TICKET_AUTO_DELETE_DAYS = 14;
const SUPPORT_TICKET_ROWS_PER_PAGE = 10;
const MAX_SUPPORT_TICKET_SUBJECT_LENGTH = 24;
const EMAIL_BLOCK_DAYS_AFTER_DELETION = 7;

// --- User-Accounts & Safety ---
const MIN_USERNAME_LENGTH = 4;
const MAX_USERNAME_LENGTH = 24;
const MIN_PASSWORD_LENGTH = 5;
const MAX_PASSWORD_LENGTH = 65;
const USERNAME_CHANGE_COOLDOWN_DAYS = 7;
const AVATAR_CHANGE_COOLDOWN_DAYS = 5;
const NUM_NAME_LENGTH_CHECK = 6;
const NUM_UNIQUE_CHARS = 3;
const UPLOADS_FILE_PATH = "uploads/";
const DEFAULT_AVATAR = UPLOADS_FILE_PATH . "default_avatar.jpg";
const AVATAR_SALT = "Dpf89!jkl#45mAlmDlp";
const MAX_UPLOAD_FILE_SIZE = 128; // In KB
const MAX_EMAIL_LENGTH = 64;
const MIN_VACATION_DAYS = 2;
const MAX_VACATION_DAYS = 14;
const COOKIE_LIFETIME_ONE_YEAR = 31536000;

// --- Worldmap ---
const MAP_USE_AUTOTILING = true;
const MAP_AUTOTILING_RADIUS = 0.1;
const MAP_AUTOTILING_PADDING = 0.13;
const MAX_X = 100;
const MAX_Y = 100;
const MAX_RESOURCE_TILES = 500;
const RESOURCE_TILES_SPAWN_RATE = 250;
const SPAWN_LIFETIME_MIN = 3;                       // In days
const SPAWN_LIFETIME_MAX = 5;                       // In days

// --- Economy & Resources Base Values ---
const STARTING_FOOD = 10000;
const STARTING_WOOD = 10000;
const STARTING_STONE = 10000;
const STARTING_GOLD = 10000;
const BASE_FOOD_GAIN = 1000;
const BASE_WOOD_GAIN = 1000;
const BASE_STONE_GAIN = 800;
const BASE_GOLD_GAIN = 600;
const HOURLY_COIN_GAIN = 5;
const MIN_RESOURCES_PER_TILE = 5890;
const MAX_RESOURCES_PER_TILE = 32334;
const STORAGE_STARTING_VALUE = 10000;
const STORAGE_INC_FACTOR = 1.888;
const STORAGE_SECURE_PERCENT_STEP = 0.015;
const STORAGE_PUSH_COOLDOWN = 14400;
const STORAGE_RESET_LIMIT = 0.85;
const BASE_BOOST_DURATION = 2;
const BOOST_BASE_AMOUNT = 400;
const BOOST_AMOUNT_PER_LEVEL = 50;
const BOOST_COIN_BASE = 25;
const BOOST_COIN_FACTOR = 10;
const SHRINE_CHANGE_COST = 25000;
const BOOST_MIN_BUILDING_LEVEL = 5;
const BOOST_ESTATE_VILLAGER_BASE_AMOUNT = 1;
const BOOST_ESTATE_HIGH_BUILDING_LEVEL = 9;
const BOOST_ESTATE_VILLAGER_HIGH_AMOUNT = 2;
const BOOST_WATCHTOWER_BASE_PERCENT = 0.30;
const BOOST_WATCHTOWER_STEP_PERCENT = 0.05;
const BOOST_WATCHTOWER_DURATION_FACTOR = 1.2;

// --- Marketplace ---
const MARKET_DAILY_TRADES_BASE = 3;
const MARKET_TRADES_PER_UPGRADE = 0.2;
const MARKET_UPGRADE_LIMIT = 7;
const MARKET_BASE_FEE = 8;
const MARKET_OFFER_DURATION = 86400;                // 24 hours
const MARKET_CAPACITY_PER_LEVEL = 50000;
const MARKET_FEE_MULTIPLIER_FOOD = 0.000075;
const MARKET_FEE_MULTIPLIER_WOOD = 0.000075;
const MARKET_FEE_MULTIPLIER_STONE = 0.0001;
const MARKET_FEE_MULTIPLIER_GOLD = 0.00025;
const MAX_MARKET_RATIO = 10;
const MARKET_LISTING_FEE_STEP = 20000;
const CARAVAN_SPEED_FACTOR = 0.5;
const MAX_MARKETPLACE_OFFERS_PER_PAGE = 10;
const TRADE_REROUTE_DELAY = 1800;

// --- Building & Kingdom Development ---
const MAX_BUILDING_LEVEL = 10;
const EMBASSY_MAX_LEVEL = 1;
const SHRINE_MAX_LEVEL = 5;
const ALCHEMY_MAX_LEVEL = 5;
const MIN_KINGDOM_NAME_LENGTH = 3;
const MAX_KINGDOM_NAME_LENGTH = 32;
const KINGDOM_NAME_CHANGE_COOLDOWN_DAYS = 7;
const ESTATE_VILLAGER_GROWTH_STEP = 2;
const ESTATE_VILLAGER_BASE_INC = 10;
const ESTATE_VILLAGER_BASE_STEP = 5;
const WATCHTOWER_DETECTION_PER_LEVEL = 2100;
const WATCHTOWER_PUSH_COOLDOWN = 300;
const KINGDOM_OVERFLOW_FACTOR = 0.95;
const NEW_KINGDOM_PROTECTION_DAYS = 3;

// --- Military, Battle ---
const SHRINE_WAR_DEFAULT_BONUS = 0.08;
const SPY_INTEL_THRESHOLD_BUILDINGS = 5;
const SPY_INTEL_THRESHOLD_TROOPS = 15;
const SPY_INTEL_THRESHOLD_TECHS = 20;
const CONQUERED_HOME_REDIRECT_DELAY = 600;
const HERO_DISTRIBUTION_PLAYER_STEP = 8;
const STARTING_SCORE = 0;
const MAX_ROWS_PER_RANKING_PAGE = 10;
const RPS_BONUS = 0.75;
const BASE_SEND_TROOPS_LIMIT = 2;
const BASE_SETTLEMENT_LIMIT = 3;
const GLOBAL_SETTLEMENT_MAX = 8;
const DEFAULT_WALL_HP = 1000;
const WALL_ABSORPTION_PER_LEVEL = 100;
const WALL_EFFECTIVE_DMG_FACTOR = 0.03;
const WALL_DEF_FACTOR = 1.6;
const WALL_DEF_GROWTH = 1.25;
const BASE_WALL_REPAIR_COST = 20;
const DEFAULT_NOOB_PROTECTION_MULT = 0.5;
const RAM_FLAT_DAMAGE = 60;
const LETHALITY_PVP = 2.0;
const LETHALITY_PVE = 3.5;
const SCOUT_COMBAT_LETHALITY = 1.7;
const WALL_COUNTER_DAMAGE_FACTOR = 0.5;
const WALL_ABSORPTION_MULTIPLIER = 15;
const WALL_NORMAL_TROOP_DAMAGE_FACTOR = 0.03;
const WALL_MAX_NORMAL_DAMAGE_PERCENT = 0.05;
const PVP_DAMPING_THRESHOLD = 2.5;                  // At which Superiority Factor does damp begin
const PVP_DAMPING_MAX_RATIO = 4.0;                  // At which Superiority Factor is damage = 0 (Chip Damage Immunity)
const PVP_DAMPING_EXPONENT = 1.15;                  // Exponent for curve progress (like PvE)
const PVP_DAMPING_BASE_DISCOUNT = 0.9;
const PVP_DAMPING_MAX_DISCOUNT = 0.98;
const PVP_DAMPING_SLOPE = 0.015;
const RPS_TARGET_FOCUS = 0.7;                       // 70% damage on preferred counter target group
const ARMOR_WEIGHT_EXPONENT = 0.5;                  // Exponent for Armor Weighting (0.5 = square root)

// --- Troops, Recruiting ---
const MIN_SOLDIERS_RECRUIT_INPUT = 10;
const MAX_SOLDIERS_RECRUIT_INPUT = 99;
const TROOP_LIMIT_BASE = 50;
const TROOP_LIMIT_FACTOR = 50;
const TROOP_LIMIT_EXPONENT = 2.3;
const THIEF_BASE_CAPACITY = 400;
const RAIDER_BASE_CAPACITY = 300;
const RAIDER_LOSS_CHANCE = 10;
const RAIDER_LOSS_MIN_PERC = 5;
const RAIDER_LOSS_MAX_PERC = 8;
const RAIDER_MIN_RESOURCE_VARIANCE = 40;
const RAIDER_MAX_RESOURCE_VARIANCE = 200;
const RAIDER_RESOURCE_IGNORE_CHANCE = 35;
const BASE_CONQUEST_CHANCE = 0.1;
const MIN_CONQUEST_CHANCE = 0.05;
const MAX_CONQUEST_CHANCE = 0.9;
const BASE_SETTLER_CHANCE = 0.3;
const SETTLER_CHANCE_STEP = 0.2;
const MAX_SETTLER_CHANCE = 1.0;
const PLAYER_KINGDOM_SCOUT_BOOST = 0.5;
const RESOURCE_TILE_DEPLETED_THRESHOLD = 5;
const TROOP_LIMIT_EXEMPT = [
    Soldiers::SOLDIER_SETTLER_WAGON,
    Soldiers::SOLDIER_CONQUEROR,
    Soldiers::SOLDIER_RAIDER
];
const SPECIAL_UNIT_LIMITS = [
    Soldiers::SOLDIER_SETTLER_WAGON => [
        "name" => "Gründungskarren",
        "per_level" => 0.8,
        "min" => 2,
        "max" => 8
    ],
    Soldiers::SOLDIER_CONQUEROR => [
        "name" => "Eroberer",
        "per_level" => 2,
        "min" => 2,
        "max" => 20
    ],
    Soldiers::SOLDIER_RAIDER => [
        "name" => "Räuber",
        "per_level" => 80,
        "min" => 80,
        "max" => 800
    ],
    Soldiers::SOLDIER_THIEF => [
        "name" => "Diebe",
        "per_level" => 40,
        "min" => 40,
        "max" => 400
    ]
];

// --- Techs ---
const RESEARCH_FOOD_INC = 2500;
const RESEARCH_WOOD_INC = 2500;
const RESEARCH_STONE_INC = 2000;
const RESEARCH_GOLD_INC = 1250;
const RESEARCH_STORAGE_INC = 150000;
const RESEARCH_WALL_HP_INC = 250;
const CARTOGRAPHY_SPEED_BONUS = 0.075;
const PLUNDER_CAPACITY_BONUS = 0.035;
const ARCHITECTURE_TIME_REDUCTION = 0.04;
const MAINTENANCE_REPAIR_REDUCTION = 0.06;
const SHRINE_TECH_STEP = 0.05;
const SMITHY_INF_ATK_BONUS = 6;
const SMITHY_INF_DEF_BONUS = 8;
const SMITHY_CAV_ATK_BONUS = 9;
const SMITHY_CAV_DEF_BONUS = 9;
const SMITHY_ARC_ATK_BONUS = 8;
const SMITHY_ARC_DEF_BONUS = 6;
const SMITHY_WEIGHT_REDUCTION = 0.05;
const SMITHY_SIEGE_BONUS = 0.08;
const BARRACKS_EXPANSION_CAPACITY_PER_LEVEL = 500;
const SCHOLARSHIP_RESEARCH_REDUCTION = 0.04;
const METALLURGY_RESEARCH_REDUCTION = 0.04;

// --- Monster Camps ---
const MAX_MONSTER_CAMPS = 150;
const MONSTER_CAMP_SPAWN_RATE = 75;
const MONSTER_CAMP_TRAVEL_BOOST = 0.2;
const MONSTER_CAMP_SCOUT_BOOST = 0.0085;
const MONSTER_CAMP_BASE_RESOURCE_LOOT = 1344;
const MONSTER_CAMP_RES_CHANCE = 70;
const MONSTER_CAMP_COIN_MIN_PER_LVL = 1;
const MONSTER_CAMP_COIN_MAX_PER_LVL = 2;
const MIN_NUM_MONSTERS_PER_TYPE = 6;
const MAX_NUM_MONSTERS_PER_TYPE = 15;
const MONSTER_CAMP_EXTRA_MONSTER = 18;
const MONSTER_CAMP_EXTRA_LEVEL_CAP = 1;
const MIN_MONSTER_CAMP_EXTRA_SLOTS_LOW = 0;
const MAX_MONSTER_CAMP_EXTRA_SLOTS_LOW = 2;
const MIN_MONSTER_CAMP_EXTRA_SLOTS_HIGH = 2;
const MAX_MONSTER_CAMP_EXTRA_SLOTS_HIGH = 4;
const MIN_MONSTER_CAMP_RESOURCE_PERC = 90;
const MAX_MONSTER_CAMP_RESOURCE_PERC = 115;
const MIN_MONSTER_CAMP_WOOD_AND_STONE_PERC = 50;
const MAX_MONSTER_CAMP_WOOD_AND_STONE_PERC = 70;
const BASE_DANGER_RATE_SCOUTING = 40;
const MONSTER_CAMP_WEIGHT_LOW = 0.4;
const MONSTER_CAMP_WEIGHT_MID = 0.3;
const MONSTER_CAMP_WEIGHT_HIGH = 0.2;
const MONSTER_CAMP_WEIGHT_BOSS = 0.1;
const LOOT_FACTOR_HIGH_CAMPS = 2.5;
const LOOT_FACTOR_MID_CAMPS = 1.25;
const MONSTER_DMG_CLAMPED_MAX_VAL = 4.0;
const MONSTER_DMG_LOSS_EXPONENT = 1.15;
const SCOUT_CAMP_LOSS_FACTOR_MAX = 3.0;

// --- Communication & UI ---
const MAX_MESSAGE_LENGTH = 1000;
const MAX_LINE_BREAK_COUNT = 10;
const MESSAGES_RATE_INTERVAL = 60;
const MAX_MESSAGES_RATELIMIT = 10;
const SHOW_MESSAGES_LIMIT = 30;
const CONV_INACTIVITY_TIME = 1209600;
const MAX_NEWS_TITLE_LENGTH = 50;
const MAX_NEWS_CONTENT_LENGTH = 4000;
const MAX_WORLD_CHAT_MESSAGES_SHOWN = 30;
const MAX_UNIT_BADGES_PER_ROW_DESKTOP = 5;
const MAX_UNIT_BADGES_PER_ROW_MOBILE = 3;
const DATE_FORMAT_CHAT = "d.m.Y H:i:s";
const MAX_REACTIONS_PER_USER = 3;
const TITLE_FLASH_SECONDS = 120;
const SUGGESTION_TITLE_MIN_LENGTH = 5;
const SUGGESTION_TITLE_MAX_LENGTH = 50;
const SUGGESTION_DESC_MIN_LENGTH = 5;
const SUGGESTION_DESC_MAX_LENGTH = 2000;
const SUGGESTION_COOLDOWN_SECONDS = 600;
const MAX_SUGGESTIONS_PER_PAGE = 5;
const SUGGESTION_COMMENT_MIN_LENGTH = 3;
const SUGGESTION_COMMENT_MAX_LENGTH = 1000;
const SUGGESTION_COMMENT_COOLDOWN_SECONDS = 15;
const MAX_SUGGESTION_COMMENTS_PER_PAGE = 50;
const SUGGESTIONS_ENABLED = false;
const SHARED_REPORT_RETENTION_DAYS = 7;

// --- World Events ---
const WORLD_EVENT_DAYS = [2, 5];
const WORLD_EVENT_CENTER_X = 50;
const WORLD_EVENT_CENTER_Y = 50;
const WORLD_EVENT_MIN_SERVER_POWER = 50000;
const WORLD_EVENT_DURATION = 86400;
const WORLD_EVENT_HP_REWARD_TIME = 1800;
const WORLD_EVENT_POWER_FACTOR = 8;
const WORLD_EVENT_HP_ATTACK_DURATION = 900;
const WORLD_EVENT_DMG_ATTACK_DURATION = 30;
const WORLD_EVENT_MAX_ATTEMPTS = 5;
const WORLD_EVENT_REWARD_MIN_TRESHOLD = 1500;
const WORLD_EVENT_DAMAGE_TIERS = [
    1500 => ["coins" => 5, "gold" => 5000],
    25000 => ["coins" => 5, "gold" => 5500],
    150000 => ["coins" => 5, "gold" => 6000],
    500000 => ["coins" => 4, "gold" => 6500],
    2500000 => ["coins" => 4, "gold" => 7000],
    5000000 => ["coins" => 3, "gold" => 7500],
    10000000 => ["coins" => 3, "gold" => 8000],
    20000000 => ["coins" => 2, "gold" => 9000],
    30000000 => ["coins" => 1, "gold" => 10000],
    40000000 => ["coins" => 1, "gold" => 11000],
    80000000 => ["coins" => 1, "gold" => 13000],
    120000000 => ["coins" => 1, "gold" => 15000],
    150000000 => ["coins" => 1, "gold" => 17000],
];
// HP-Boss Resources
const WORLD_EVENT_HP_RES_BASE = 5000;            // Base resources per average building level
const WORLD_EVENT_HP_RES_VAR_MIN = 80;           // Min resource %
const WORLD_EVENT_HP_RES_VAR_MAX = 120;          // Max resource %
// HP-Boss Troop slots (TC Thresholds)
const WORLD_EVENT_HP_SLOT_LOW = 1;               // Standard slots
const WORLD_EVENT_HP_SLOT_MID_TC = 5;            // From this TC level: 2 slots
const WORLD_EVENT_HP_SLOT_HIGH_TC = 8;           // From this TC level: 3 slots
// HP-Boss Special units chance
const WORLD_EVENT_HP_SPECIAL_CHANCE_BASE = 5;   // Base chance in %
const WORLD_EVENT_HP_SPECIAL_CHANCE_TC_MULT = 2; // Bonus chance per TC level
// HP-Boss Number of troops for reward
const WORLD_EVENT_HP_UNIT_STD_MIN = 2;          // Standard troops min
const WORLD_EVENT_HP_UNIT_STD_MAX = 4;          // Standard troops max
const WORLD_EVENT_HP_UNIT_SPEC_MIN = 1;          // Special troops min
const WORLD_EVENT_HP_UNIT_SPEC_MAX = 2;          // Special troops max
const WORLD_EVENT_HP_CHANCE_CONQUEROR = 3;       // Chance for Conqueror Reward
const WORLD_EVENT_HP_MAX_CONQUEROR = 1;          // Number of Conqueror Rewards per slot
const WORLD_EVENT_HP_CHANCE_RAM = 2;            // Chance for Ram Reward
const WORLD_EVENT_HP_MAX_RAM = 1;               // Number of Ram Rewards per slot

// --- Guilds ---
const GUILD_TAG_MIN = 2;
const GUILD_TAG_MAX = 4;
const GUILD_NAME_MIN = 5;
const GUILD_NAME_MAX = 20;
const GUILD_MOTTO_MIN = 0;
const GUILD_MOTTO_MAX = 100;
const GUILD_INVITE_DURATION = 172800;           // 48 hours
const GUILD_BASE_MEMBER_LIMIT = 5;
const GUILD_MAX_MINIMUM_SCORE = 9999999;
const GUILD_JOIN_COOLDOWN = 86400;              // 24 hours
const MAX_GUILD_CHAT_MESSAGES_SHOWN = 30;
const SUPPORT_LIMIT_BASE = 50;
const SUPPORT_LIMIT_PER_BARRACKS = 100;
const GUILD_SUPPORT_TRAVEL_BOOST = 0.2;
const GUILD_UPLOADS_FILE_PATH = "guilds/";
const DEFAULT_GUILD_AVATAR = UPLOADS_FILE_PATH . GUILD_UPLOADS_FILE_PATH . "guild_default_avatar.png";
const GUILD_SETTINGS_CHANGE_COOLDOWN_DAYS = 2;
const GUILD_STORAGE_BASE_COAL = 1000;
const GUILD_STORAGE_BASE_IRON = 700;
const GUILD_STORAGE_BASE_SAPPHIRE = 200;
const GUILD_STORAGE_BASE_DIAMOND = 100;
const GUILD_STORAGE_INC_FACTOR = 1.58;
const GUILD_BONUS_EVENT_GOLD_PER_LVL = 0.065;
const GUILD_BONUS_ALLY_TRADE_SPEED_PER_LVL = 0.03;
const GUILD_BONUS_SUPPORT_CAP_PER_LVL = 50;
const GUILD_BONUS_SUPPORT_SPEED_PER_LVL = 0.03;
const GUILD_BONUS_MEMBER_LIMIT_PER_LVL = 2;
const NUM_LAST_GUILD_MINERS = 10;
const GUILD_BONUS_ALLY_TRADE_DISCOUNT_PER_LVL = 0.10;

// --- Abandoned Kingdoms ---
const ABANDONED_MIN_TC_LEVEL = 3;
const ABANDONED_MIN_STORAGE_LEVEL = 3;
const ABANDONED_RESOURCE_SHARE = 0.5;
const ABANDONED_HOURLY_PRODUCTION_BONUS = 2;
const ABANDONED_SOLDIER_TO_MONSTER_RATIO = 10;    // 10 soldiers = 1 monster
const ABANDONED_MIN_MONSTER_BASE = 10;

// --- Overview Pagination ---
const OVERVIEW_PAGESIZE_MIN = 5;
const OVERVIEW_PAGESIZE_MAX = 30;
const OVERVIEW_PAGESIZE_DEFAULT = 7;

// --- Worldmap Mines ---
const MAX_MINES = 125;
const MINE_SPAWN_RATE = 85;
const MINE_LIFETIME_MIN = 4;
const MINE_LIFETIME_MAX = 7;
const MINE_RESOURCE_MIN_RANGE = 85;
const MINE_RESOURCE_MAX_RANGE = 105;
const MINE_WEIGHT_LVL_1 = 0.3;
const MINE_WEIGHT_LVL_2 = 0.25;
const MINE_WEIGHT_LVL_3 = 0.2;
const MINE_WEIGHT_LVL_4 = 0.15;
const MINE_WEIGHT_LVL_5 = 0.1;
const MINE_CAPACITY = 100; // Max troop capacity per Mine Level
const MINE_TRAVEL_BOOST = 0.3; // 70% reduction
const MINE_MIN_DURATION_SECONDS = 1800;
const NUM_MINES_PER_PAGE = 10;

// Required Work Points per Mine Level
const MINE_WORK_BY_LEVEL = [
    1 => 108000,
    2 => 216000,
    3 => 432000,
    4 => 880000,
    5 => 1200000
];

// Base Resources per Level
const MINE_BASE_RESOURCES_BY_LEVEL = [
    1 => 2000,
    2 => 4500,
    3 => 8750,
    4 => 15000,
    5 => 25000
];

// Guild Special Resources per Level
const MINE_GUILD_RESOURCES_BY_LEVEL = [
    1 => ["coal" => 100, "iron" => 20, "sapphire" => 5, "diamond" => 2],
    2 => ["coal" => 200, "iron" => 40, "sapphire" => 10, "diamond" => 4],
    3 => ["coal" => 300, "iron" => 60, "sapphire" => 15, "diamond" => 8],
    4 => ["coal" => 400, "iron" => 80, "sapphire" => 20, "diamond" => 10],
    5 => ["coal" => 500, "iron" => 100, "sapphire" => 25, "diamond" => 12]
];

// Mining Speed: 1 ATK Point = X Work Points per second
const MINE_WORK_RATE_FACTOR = 0.0075;

// --- Alchemy Lab ---
const ALCHEMY_OUTPUT_BUFFER_MULTIPLIER = 2;
const ALCHEMY_CAPACITY_BY_LEVEL = [
    1 => 50000,
    2 => 75000,
    3 => 125000,
    4 => 200000,
    5 => 300000
];
const ALCHEMY_SPEED_BY_LEVEL = [
    1 => 8000,
    2 => 8500,
    3 => 9250,
    4 => 10500,
    5 => 12000
];
const ALCHEMY_RESOURCE_WEIGHTS = [
    ResourceTypes::RESOURCE_TYPE_FOOD => 1.0,
    ResourceTypes::RESOURCE_TYPE_WOOD => 1.0,
    ResourceTypes::RESOURCE_TYPE_STONE => 0.5,
    ResourceTypes::RESOURCE_TYPE_GOLD => 0.2
];

// --- Achievements ---
const ACHIEVEMENT_FAQ_OPEN_TIME = 120;
const ARMY_BALANCE_TOLERANCE = 200;
const PERFECT_RESOURCE_PLUNDER_RANGE = 150;

// --- Arena System ---
const ARENA_DEFAULT_ELO = 1000;
const ARENA_ELO_K_FACTOR = 32;                   // Impact of wins/losses on rating
const ARENA_MAX_COINS = 5;                       // Maximum stackable arena coins (tickets)
const ARENA_COIN_REGEN_HOURS = 3;                // 1 coin every 3 hours (8 attacks per 24h with optimal usage)
const ARENA_ROLL_COUNT = 3;                      // Number of opponents displayed at once
const ARENA_ROLL_ELO_WINDOW = 150;               // Opponent search range (own Elo +/- X)
const ARENA_ARMY_UNIT_LIMIT = 5000;              // Fixed troop count to distribute freely
const ARENA_MAX_TECH_POINTS = 30;                // Total points for smith techs (e.g. level 0-10 per category)
const ARENA_MAX_TECH_LEVEL = 10;                 // Maximum level per individual smith tech
const ARENA_MAX_REROLLS_PER_DAY = 3;
const ARENA_MIN_ELO = 100;
const ARENA_ELO_LOSS_FACTOR = 0.9;
const ARENA_OPPONENT_ATTACK_COOLDOWN = 1800;
const ARENA_HERO_BASE_ATK = 5000;
const ARENA_HERO_BASE_DEF = 5000;
const ARENA_HERO_MAX_LEVEL = 20;
const ARENA_HERO_XP_WIN = 50;
const ARENA_HERO_XP_DRAW = 35;
const ARENA_HERO_XP_LOSS = 25;
const ARENA_HERO_BASE_XP = 60;
const ARENA_HERO_XP_FACTOR = 1.41;
const ARENA_HERO_STAT_FACTOR = 1.18;
const ARENA_HERO_RPS_BASE = 0.05;
const ARENA_HERO_RPS_FACTOR = 1.22;
const ARENA_SKILL_MAX_LEVEL = 10;
const ARENA_SKILL_BASE_XP = 50;
const ARENA_SKILL_XP_FACTOR = 2.1;
const ARENA_SMITHY_INF_ATK = 8;
const ARENA_SMITHY_INF_DEF = 8;
const ARENA_SMITHY_CAV_ATK = 8;
const ARENA_SMITHY_CAV_DEF = 8;
const ARENA_SMITHY_ARC_ATK = 8;
const ARENA_SMITHY_ARC_DEF = 8;
const ARENA_ARMOR_EXPONENT = 0;

// Allowed soldier IDs
const ARENA_ALLOWED_SOLDIER_IDS = [
    Soldiers::SOLDIER_HALBERDIER,
    Soldiers::SOLDIER_CUIRASSIER,
    Soldiers::SOLDIER_ELVENARCHER
];

// Allowed smith techs
const ARENA_ALLOWED_TECH_IDS = [
    TechTypes::TECH_TYPE_BLADES,
    TechTypes::TECH_TYPE_SHIELDWALL,
    TechTypes::TECH_TYPE_LANCE_RIDING,
    TechTypes::TECH_TYPE_CUIRASS,
    TechTypes::TECH_TYPE_ARROWHEADS,
    TechTypes::TECH_TYPE_DOUBLET
];

const ARENA_SEASON_REWARDS = [
    1 => ["coins" => 50, "res" => 225000],
    2 => ["coins" => 35, "res" => 150000],
    3 => ["coins" => 25, "res" => 112500],
    10 => ["coins" => 15, "res" => 60000],
    25 => ["coins" => 10, "res" => 37500],
    50 => ["coins" => 5, "res" => 22500],
    99999 => ["coins" => 2, "res" => 7500]
];
const ARENA_HERO_SKILLS = [
    1 => [
        "id" => 1,
        "name" => "Anti-Infanterie",
        "desc" => "Trifft gezielt Schwachstellen feindlicher Fußsoldaten.",
        "target_cat" => 0,
        "target_name" => "Infanterie"
    ],
    2 => [
        "id" => 2,
        "name" => "Anti-Kavallerie",
        "desc" => "Bricht mit schweren Piken den Ansturm berittener Einheiten.",
        "target_cat" => 1,
        "target_name" => "Kavallerie"
    ],
    3 => [
        "id" => 3,
        "name" => "Anti-Fernkampf",
        "desc" => "Durchbricht mit hoher Geschwindigkeit feindliche Schützenreihen.",
        "target_cat" => 2,
        "target_name" => "Fernkampf"
    ]
];

// --- Advent Calendar ---
const ADVENT_CALENDAR_TRAVEL_BOOST = 0.025;
const ADVENT_CALENDAR_MAX_UNITS = 1;
const ADVENT_CALENDAR_TOTAL_DAYS = 24;
const ADVENT_CALENDAR_GRACE_DAYS = 4;
const ADVENT_CALENDAR_CURVE_EXPONENT = 1.26;
const ADVENT_CALENDAR_CURVE_MULTIPLIER = 300;
const ADVENT_CALENDAR_BASE_RES_START = 300;
const ADVENT_CALENDAR_DAY_RES_INCREMENT = 80;
const ADVENT_CALENDAR_DAY_24_MULTIPLIER = 2.2;
const ADVENT_CALENDAR_RES_MIN_VARIANCE = 90;
const ADVENT_CALENDAR_RES_MAX_VARIANCE = 110;
const ADVENT_CALENDAR_BASE_TROOP_CHANCE = 25;
const ADVENT_CALENDAR_TROOP_CHANCE_INCREMENT = 2;
const ADVENT_CALENDAR_TROOP_CHANCE_DAY_24 = 90;
const ADVENT_CALENDAR_BUILDING_FACTOR_COEFF = 0.5;
const ADVENT_CALENDAR_MIN_BUILDING_FACTOR = 0.5;
const ADVENT_CALENDAR_DAY_24_HEROES = 4;

// --- Guild Fortress ---
const FORTRESS_GRID_SIZE = 2;                       // 2x2 field on the map
const FORTRESS_MAX_TROOPS_BASE = 5000;              // Max stationable troops at the beginning
const FORTRESS_BUILD_WORK_TOTAL = 5000000;          // Work points for building the fortress
const FORTRESS_BUILD_RATE_FACTOR = 0.0075;          // 1 ATK = X work points per second
const FORTRESS_BUILD_MIN_DURATION_SECONDS = 3600;   // Minimum building time
const FORTRESS_BUILD_MAX_DURATION_SECONDS = 604800; // Maximum building time
const FORTRESS_TRAVEL_BOOST = 0.25;                 // Walk time factor to the fortress (for guild)
const FORTRESS_COST_MULTIPLIER = 4;                 // Cost multiplicator for buildings, techs & troops
const FORTRESS_STORAGE_MULTIPLIER = 4;              // Storage multiplicator
const FORTRESS_WALL_HP_PER_LEVEL = 4000;
const FORTRESS_WALL_TECH_HP_INC = 1000;
const FORTRESS_BASE_COMMANDS = 2;
const FORTRESS_ATTACK_TRAVEL_BOOST = 1.0;
const FORTRESS_SCOUT_TRAVEL_BOOST = 0.5;
const FORTRESS_MARKET_DAILY_TRADES_BASE = 3;
const FORTRESS_MARKET_TRADES_PER_LEVEL = 1;
const FORTRESS_MARKET_CAPACITY_PER_LEVEL = 200000;
const FORTRESS_MARKET_OFFER_DURATION = 86400;
const FORTRESS_PLACE_COSTS = [
    "coal" => 500,
    "iron" => 250,
    "sapphire" => 50,
    "diamond" => 20
];
const FORTRESS_CANCEL_REFUND_RATE = 0.5;            // X% refund if fortress site is canceled
const FORTRESS_CANCEL_COOLDOWN_SECONDS = 86400;
const FORTRESS_DEMOLISH_COOLDOWN_SECONDS = 172800;
const FORTRESS_EXCLUDED_BUILDINGS = [
    BuildingTypes::BUILDING_EMBASSY,
    BuildingTypes::BUILDING_ALCHEMY_LAB
];
const FORTRESS_EXCLUDED_TECHS = [
    TechTypes::TECH_TYPE_IMPERIAL,
    TechTypes::TECH_TYPE_PLUNDER
];
const FORTRESS_EXCLUDED_SOLDIERS = [
    Soldiers::SOLDIER_SETTLER_WAGON,
    Soldiers::SOLDIER_CONQUEROR,
    Soldiers::SOLDIER_RAIDER,
    Soldiers::SOLDIER_HERO
];
const FORTRESS_MARKET_FEE_STEP = 100000;
const FORTRESS_MARKET_LISTING_FEE_MULT = 0.5;
const FORTRESS_MARKET_ORE_FEES = [
    ResourceTypes::RESOURCE_TYPE_FOOD => [
        "coal" => 15,
        "iron" => 0,
        "sapphire" => 0,
        "diamond" => 0,
    ],
    ResourceTypes::RESOURCE_TYPE_WOOD => [
        "coal" => 15,
        "iron" => 0,
        "sapphire" => 0,
        "diamond" => 0,
    ],
    ResourceTypes::RESOURCE_TYPE_STONE => [
        "coal" => 20,
        "iron" => 8,
        "sapphire" => 0,
        "diamond" => 0,
    ],
    ResourceTypes::RESOURCE_TYPE_GOLD => [
        "coal" => 25,
        "iron" => 12,
        "sapphire" => 4,
        "diamond" => 1,
    ],
];

/*
 * Interfaces
 */

interface AchievementTypes
{
    const int ACHIEVEMENT_SCORE = 1;
    const int ACHIEVEMENT_MINES_DEPLETED = 2;
    const int ACHIEVEMENT_TRADES_COUNT = 3;
    const int ACHIEVEMENT_RESOURCES_LOOTED = 4;
    const int ACHIEVEMENT_MONSTER_KILLS = 5;
    const int ACHIEVEMENT_CAMPS_CLEARED = 6;
    const int ACHIEVEMENT_EVENT_DAMAGE = 7;
    const int ACHIEVEMENT_KINGDOMS_COUNT = 8;
    const int ACHIEVEMENT_SPY_COUNT = 9;
    const int ACHIEVEMENT_UNITS_FALLEN_PVP = 10;
    const int ACHIEVEMENT_RESOURCES_STOLEN = 11;
    const int ACHIEVEMENT_MAX_BUILDING = 12;
    const int ACHIEVEMENT_MAX_UNI_TECH = 13;
    const int ACHIEVEMENT_MAX_SMITHY_TECH = 14;
    const int ACHIEVEMENT_FOUNDED_KINGDOMS = 15;
    const int ACHIEVEMENT_MINE_CAPTURED = 16;
    const int ACHIEVEMENT_MINE_DEFENDED = 17;
    const int ACHIEVEMENT_EVENT_ATTENDED = 18;
    const int ACHIEVEMENT_PERFECT_CAMP_KILL = 19;
    const int ACHIEVEMENT_SHRINE_ALIGNMENT = 20;
    const int ACHIEVEMENT_ANCESTRAL_RITES = 21;
    const int ACHIEVEMENT_ALCHEMY_CLAIMED = 22;
    const int ACHIEVEMENT_INTERNAL_TRANSPORT = 23;
    const int ACHIEVEMENT_BOOST_ACTIVATED = 24;
    const int ACHIEVEMENT_SECRET_TECHTREE = 25;
    const int ACHIEVEMENT_SECRET_FAQ = 26;
    const int ACHIEVEMENT_SECRET_FORUM = 27;
    const int ACHIEVEMENT_SECRET_WARSIM = 28;
    const int ACHIEVEMENT_SECRET_RENAME = 29;
    const int ACHIEVEMENT_PERFECT_PLUNDER = 30;
    const int ACHIEVEMENT_MILITARY_UNITS_PRODUCED = 31;
    const int ACHIEVEMENT_BALANCED_ARMY = 32;
    const int ACHIEVEMENT_TROOPS_SENT_COMBAT = 33;
    const int ACHIEVEMENT_ARENA_BATTLES = 34;
    const int ACHIEVEMENT_ARENA_TOP3 = 35;
    const int ACHIEVEMENT_ARENA_TOP5 = 36;
    const int ACHIEVEMENT_ARENA_WINS = 37;
    const int ACHIEVEMENT_ARENA_HERO_LEVEL = 38;
    const int ACHIEVEMENT_SECRET_WINTER_THEME = 39;
}

interface TransportTypes
{
    const string TRANSPORT_TYPE_INTERNAL = "Intern";
    const string TRANSPORT_TYPE_TRADE_DELIVERY = "Warenlieferung";
    const string TRANSPORT_TYPE_TRADE_RETURN = "Transport-Rückkehr";
    const string TRANSPORT_TYPE_TRADE_PROCEEDS = "Handelserlös";
    const string TRANSPORT_TYPE_FORTRESS_DELIVERY = "Festungs-Lieferung";
    const string TRANSPORT_TYPE_FORTRESS_TRADE = "Festungs-Handel";
}

interface MapFieldTypes
{
    const int MAP_FIELD_EMPTY = -1;
    const int MAP_FIELD_RESOURCE_TILE = -2;
    const int MAP_FIELD_MONSTER_CAMP = -3;
    const int MAP_FIELD_ABANDONED_KINGDOM = -4;
    const int MAP_FIELD_MINE = -5;
    const int MAP_FIELD_GIFT = -6;
    const int MAP_FIELD_GUILD_FORTRESS = -7;
    const int MAP_FIELD_WORLD_EVENT = -999;
}

interface KingdomCreationTypes
{
    const int KINGDOM_CREATION_INITIAL = 0;  // Starting Kingdom
    const int KINGDOM_CREATION_CONQUEST = 1; // Received through Conquerors
    const int KINGDOM_CREATION_FOUNDED = 2;  // Received through Settlers
}

interface GuildTechTypes
{
    const int GUILD_TECH_TYPE_STORAGE = 0;
    const int GUILD_TECH_EVENT_GOLD = 1;
    const int GUILD_TECH_ALLY_TRADE_SPEED = 2;
    const int GUILD_TECH_SUPPORT_CAPACITY = 3;
    const int GUILD_TECH_SUPPORT_SPEED = 4;
    const int GUILD_TECH_MEMBER_LIMIT = 5;
    const int GUILD_TECH_ALLY_TRADE_DISCOUNT = 6;
}

interface GuildRanks
{
    const int GUILD_LEADER = 1;
    const int GUILD_OFFICER = 2;
    const int GUILD_DIPLOMAT = 3;
    const int GUILD_RECRUITER = 4;
    const int GUILD_MEMBER = 5;
}

interface AlignmentTypes
{
    const int ALIGN_NONE = 0;
    const int ALIGN_WAR = 1;
    const int ALIGN_IDOL = 2;
    const int ALIGN_NATURE = 3;
}

interface BuildingTypes
{
    const int BUILDING_TOWNCENTER = 0;
    const int BUILDING_UNIVERSITY = 1;
    const int BUILDING_BARRACKS = 2;
    const int BUILDING_WALL = 3;
    const int BUILDING_SMITHY = 4;
    const int BUILDING_MILL = 5;
    const int BUILDING_SAWMILL = 6;
    const int BUILDING_STONEMINE = 7;
    const int BUILDING_GOLDMINE = 8;
    const int BUILDING_STORAGE = 9;
    const int BUILDING_MARKETPLACE = 10;
    const int BUILDING_ESTATE = 11;
    const int BUILDING_WATCHTOWER = 12;
    const int BUILDING_SHRINE = 13;
    const int BUILDING_EMBASSY = 14;
    const int BUILDING_ALCHEMY_LAB = 15;
}

interface ResourceTypes
{
    const int RESOURCE_TYPE_FOOD = 0;
    const int RESOURCE_TYPE_WOOD = 1;
    const int RESOURCE_TYPE_STONE = 2;
    const int RESOURCE_TYPE_GOLD = 3;
    const int RESOURCE_TYPE_TIME = 4;
    const int RESOURCE_TYPE_VILLAGER = 5;
    const int RESOURCE_TYPE_ATTACK = 6;
    const int RESOURCE_TYPE_DEFENSE = 7;
    const int RESOURCE_TYPE_RECRUIT_TIME = 8;
    const int RESOURCE_TYPE_HEALTH = 9;
    const int RESOURCE_TYPE_COINS = 10;
    const int RESOURCE_TYPE_COAL = 11;
    const int RESOURCE_TYPE_IRON = 12;
    const int RESOURCE_TYPE_SAPPHIRE = 13;
    const int RESOURCE_TYPE_DIAMOND = 14;
    const int RESOURCE_TYPE_ARENA_COINS = 15;
    const int RESOURCE_TYPE_WATCHTOWER = 16;
}

interface ActionTypes
{
    const int ACTION_BUILD_BUILDING = 0;
    const int ACTION_BUILD_TROOPS = 1;
    const int ACTION_SEND_TROOPS = 2;
    const int ACTION_RETURN_TROOPS = 3;
    const int ACTION_RESEARCH_TECH = 4;
    const int ACTION_RECEIVE_RESOURCES = 5;
    const int ACTION_RETURN_RESOURCES = 6;
    const int ACTION_UPGRADE_TROOPS = 7;
    const int ACTION_SMITHY_UPGRADE = 8;
    const int ACTION_STATION_TROOPS = 9;
    const int ACTION_SUPPORT_RETURN = 10;
    const int ACTION_FORTRESS_BUILD_BUILDING = 11;
    const int ACTION_FORTRESS_RESEARCH_TECH = 12;
    const int ACTION_FORTRESS_SMITHY_UPGRADE = 13;
    const int ACTION_FORTRESS_BUILD_TROOPS = 14;
    const int ACTION_FORTRESS_UPGRADE_TROOPS = 15;
    const int ACTION_FORTRESS_SEND_TROOPS = 16;
    const int ACTION_FORTRESS_RETURN_TROOPS = 17;
    const int ACTION_FORTRESS_RECEIVE_RESOURCES = 18;
}

interface TechTypes
{
    const int TECH_TYPE_FOOD_INC = 0;
    const int TECH_TYPE_WOOD_INC = 1;
    const int TECH_TYPE_STONE_INC = 2;
    const int TECH_TYPE_GOLD_INC = 3;
    const int TECH_TYPE_WALL_HP_INC = 4;
    const int TECH_TYPE_STORAGE_INC = 5;
    const int TECH_TYPE_CARTOGRAPHY = 6;
    const int TECH_TYPE_PLUNDER = 7;
    const int TECH_TYPE_ARCHITECTURE = 8;
    const int TECH_TYPE_ARCANE_INTEL = 9;
    const int TECH_TYPE_ANCESTRAL_RITES = 10;
    const int TECH_TYPE_MAINTENANCE = 11;
    const int TECH_TYPE_IMPERIAL = 12;
    const int TECH_TYPE_BLADES = 13;
    const int TECH_TYPE_SHIELDWALL = 14;
    const int TECH_TYPE_LANCE_RIDING = 15;
    const int TECH_TYPE_CUIRASS = 16;
    const int TECH_TYPE_ARROWHEADS = 17;
    const int TECH_TYPE_DOUBLET = 18;
    const int TECH_TYPE_WEIGHT = 19;
    const int TECH_TYPE_SIEGE = 20;
    const int TECH_TYPE_BARRACKS_EXPANSION = 21;
    const int TECH_TYPE_SCHOLARSHIP = 22;
    const int TECH_TYPE_METALLURGY = 23;
}

interface Soldiers
{
    const int SOLDIER_MILITIA = 0;
    const int SOLDIER_SWORDSMAN = 1;
    const int SOLDIER_HALBERDIER = 2;
    const int SOLDIER_KNIGHT = 3;
    const int SOLDIER_PALADIN = 4;
    const int SOLDIER_CUIRASSIER = 5;
    const int SOLDIER_ARCHER = 6;
    const int SOLDIER_LONGBOWMAN = 7;
    const int SOLDIER_ELVENARCHER = 8;
    const int SOLDIER_CONQUEROR = 9;
    const int SOLDIER_SETTLER_WAGON = 10;
    const int SOLDIER_THIEF = 11;
    const int SOLDIER_SCOUT = 12;
    const int SOLDIER_RAIDER = 13;
    const int SOLDIER_HERO = 14;
    const int SOLDIER_RAM = 15;
    const int SOLDIER_FORTRESS_INF = 16;
    const int SOLDIER_FORTRESS_CAV = 17;
    const int SOLDIER_FORTRESS_ARC = 18;
}

class AchievementCategories
{
    const int CATEGORY_SCORE = 1;
    const int CATEGORY_COMBAT = 2;
    const int CATEGORY_ECONOMY = 3;
    const int CATEGORY_EXPANSION = 4;
    const int CATEGORY_EVENTS = 5;
    const int CATEGORY_SPECIAL = 6;

    public static function get_labels(): array
    {
        return [
            self::CATEGORY_SCORE => "Rang & Macht",
            self::CATEGORY_COMBAT => "Militär & Kampf",
            self::CATEGORY_ECONOMY => "Wirtschaft & Minen",
            self::CATEGORY_EXPANSION => "Expansion & Reich",
            self::CATEGORY_EVENTS => "Events",
            self::CATEGORY_SPECIAL => "Geheim"
        ];
    }
}

class MessageCategories
{
    const int CATEGORY_DEFAULT = 0;
    const int CATEGORY_PVP = 1;
    const int CATEGORY_TRADE = 2;
    const int CATEGORY_EVENT = 3;
    const int CATEGORY_GUILD = 4;
    const int CATEGORY_PVE = 5;

    public static function get_labels(): array
    {
        return [
            self::CATEGORY_DEFAULT => "Allgemein",
            self::CATEGORY_PVP => "PvP",
            self::CATEGORY_PVE => "PvE",
            self::CATEGORY_TRADE => "Handel",
            self::CATEGORY_EVENT => "Event",
            self::CATEGORY_GUILD => "Gilde"
        ];
    }
}

class SoldierTypes
{
    const int SOLDIER_TYPE_INFANTRY = 0;
    const int SOLDIER_TYPE_CAVALRY = 1;
    const int SOLDIER_TYPE_ARCHERS = 2;
    const int SOLDIER_TYPE_SPECIAL = 3;
    const int SOLDIER_TYPE_SUPPORT = 4;

    public static function get_labels(): array
    {
        return [
            self::SOLDIER_TYPE_INFANTRY => "Infanterie",
            self::SOLDIER_TYPE_CAVALRY => "Kavallerie",
            self::SOLDIER_TYPE_ARCHERS => "Schützen",
            self::SOLDIER_TYPE_SPECIAL => "Spezial",
            self::SOLDIER_TYPE_SUPPORT => "Unterstützung"
        ];
    }

    public static function get_empty_category_map(int|float $default = 0): array
    {
        return [
            self::SOLDIER_TYPE_INFANTRY => $default,
            self::SOLDIER_TYPE_CAVALRY => $default,
            self::SOLDIER_TYPE_ARCHERS => $default,
            self::SOLDIER_TYPE_SPECIAL => $default
        ];
    }
}

/*
 * Interfaces end
 */