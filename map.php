<?php
require_once("includes/core.php");

$user->check_user_login();

$uid = $user->get_user_id();
$current_k_id = $user->get_current_kingdom();
$kingdom = new Kingdom($current_k_id);
$map = new Map($user);

// Load biomes
$res_fts = $db_instance->query("SELECT * FROM field_types ORDER BY fieldid");

$field_types_data = [];
$field_meta = [];
$field_rates = [];
while ($ft = $res_fts->fetch_assoc()) {
    $fid = (int)$ft["fieldid"];
    $field_types_data[$fid] = $ft;
    $field_meta[$fid] = (int)$ft["traversaltime"];
    $field_rates[$fid] = [
        "name" => $ft["fieldname"],
        "food" => BASE_FOOD_GAIN * (float)$ft["foodrate"],
        "wood" => BASE_WOOD_GAIN * (float)$ft["woodrate"],
        "stone" => BASE_STONE_GAIN * (float)$ft["stonerate"],
        "gold" => BASE_GOLD_GAIN * (float)$ft["goldrate"]
    ];
}

$biomes_to_show = [5, 2, 3, 4, 1];
$biome_html = "";

foreach ($biomes_to_show as $fid) {
    if (!isset($field_types_data[$fid])) continue;
    $ft = $field_types_data[$fid];
    $color = $map->get_field_type_color($fid);

    $f_yield = round(BASE_FOOD_GAIN * $ft["foodrate"]);
    $w_yield = round(BASE_WOOD_GAIN * $ft["woodrate"]);
    $s_yield = round(BASE_STONE_GAIN * $ft["stonerate"]);
    $g_yield = round(BASE_GOLD_GAIN * $ft["goldrate"]);
    $traversal = convert_sec_to_str($ft["traversaltime"]);

    $pop_id = "pop_biome_" . $fid;

    $biome_html .= "
    <div class='map-legend-item popup' id='$pop_id'>
        <span class='map-legend-inner-item' style='background-color: $color;'></span> " . e($ft["fieldname"]) . "
        <div id='{$pop_id}_box' class='popupbox' style='text-align: left; min-width: 170px;'>
            <b>" . e($ft["fieldname"]) . "</b><br>
            <small style='opacity: 0.8;'>Marschzeit: $traversal / Feld</small>
            <hr style='margin: 6px 0; border: 0; border-top: 1px solid rgba(212, 175, 55, 0.4);'>
            <div style='display: flex; align-items: center; gap: 6px; margin-bottom: 2px;'>
                " . get_resource_icon(ResourceTypes::RESOURCE_TYPE_FOOD) . " <span>+$f_yield / Std.</span>
            </div>
            <div style='display: flex; align-items: center; gap: 6px; margin-bottom: 2px;'>
                " . get_resource_icon(ResourceTypes::RESOURCE_TYPE_WOOD) . " <span>+$w_yield / Std.</span>
            </div>
            <div style='display: flex; align-items: center; gap: 6px; margin-bottom: 2px;'>
                " . get_resource_icon(ResourceTypes::RESOURCE_TYPE_STONE) . " <span>+$s_yield / Std.</span>
            </div>
            <div style='display: flex; align-items: center; gap: 6px;'>
                " . get_resource_icon(ResourceTypes::RESOURCE_TYPE_GOLD) . " <span>+$g_yield / Std.</span>
            </div>
        </div>
    </div>";
}

// Load troops
$res_troops = $db_instance->execute_query("SELECT soldierid, soldiercount FROM soldiers WHERE kingdomid = ?", [$current_k_id]);
$user_troops = [];
while ($t = $res_troops->fetch_assoc()) {
    $user_troops[(int)$t["soldierid"]] = (int)$t["soldiercount"];
}

$use_map_popup = (($_COOKIE["me_map_popup"] ?? "1") === "1");

// Check for troop marching limit
$cmd_stats = $kingdom->get_command_stats();
$occupied_commands = $cmd_stats["occupied"];
$max_commands = $cmd_stats["max"];
$commands_full = $cmd_stats["is_full"];

// Check Settlement Status
$res_ongoing = $db_instance->execute_query("
    SELECT COUNT(DISTINCT e.eventid) 
    FROM events e 
    JOIN sent_troops st ON e.eventid = st.eventid 
    WHERE e.userid = ? 
    AND e.targetid = ? 
    AND st.soldierid = ? 
    AND e.actionid = ?
", [$uid, MapFieldTypes::MAP_FIELD_EMPTY, Soldiers::SOLDIER_SETTLER_WAGON, ActionTypes::ACTION_SEND_TROOPS]);
$ongoing_foundations = (int)($res_ongoing->fetch_column() ?? 0);

$res_k_count = $db_instance->execute_query(
    "SELECT COUNT(*) FROM kingdoms WHERE userid = ? AND creation_method != ?",
    [$uid, KingdomCreationTypes::KINGDOM_CREATION_CONQUEST]
);
$current_settled = (int)($res_k_count->fetch_column() ?? 0);

$res_imp = $db_instance->execute_query(
    "SELECT IFNULL(MAX(t.techlevel), 0) FROM techs t JOIN kingdoms k ON t.kingdomid = k.id WHERE k.userid = ? AND t.techid = ?",
    [$uid, TechTypes::TECH_TYPE_IMPERIAL]
);
$imp_level = (int)($res_imp->fetch_column() ?? 0);
$max_allowed_slots = min(GLOBAL_SETTLEMENT_MAX, BASE_SETTLEMENT_LIMIT + $imp_level);

$settle_limit_reached = ($current_settled + $ongoing_foundations) >= $max_allowed_slots;
$can_research_imperium = ($max_allowed_slots < GLOBAL_SETTLEMENT_MAX);

// Guild fortress placing mode
$is_fortress_place_mode = false;
if (get_int("place_fortress") === 1) {
    $my_gid = $user->get_user_guild_id();
    if ($my_gid <= 0) {
        change_location("map.php", error: "Du musst Mitglied einer Gilde sein, um eine Gildenfestung zu errichten.");
    }
    $guild_logic_check = new Guild($user, $my_gid);
    $my_guild_perms = $guild_logic_check->get_user_permissions($uid);
    if (!$my_guild_perms["can_edit_settings"]) {
        change_location("map.php", error: "Nur Leader und Ratgeber können eine Gildenfestung platzieren!");
    }
    $fl_check = new GuildFortress();
    if ($fl_check->has_fortress($my_gid)) {
        change_location("map.php", error: "Deine Gilde besitzt bereits eine Festung!");
    }
    $cd_left = $fl_check->get_placement_cooldown_left($my_gid);
    if ($cd_left > 0) {
        change_location("guild.php?tab=fortress", error: "Sperrfrist aktiv: Neue Festung erst in " . convert_sec_to_str($cd_left) . " möglich!");
    }
    $res_check = $fl_check->check_placement_resources($my_gid);
    if (!$res_check["can_afford"]) {
        change_location("guild.php?tab=fortress", error: "Nicht genügend Spezialerze in der Schatzkammer! Es fehlen: " . implode(", ", $res_check["missing"]));
    }
    $is_fortress_place_mode = true;
}

$my_fortress_cfg = null;
$my_gid_map = $user->get_user_guild_id();
if ($my_gid_map > 0) {
    $fl_map = new GuildFortress();
    $mf = $fl_map->get_by_guild_id($my_gid_map);
    if ($mf && !empty($mf["is_built"])) {
        $mf_id = (int)$mf["id"];
        $mf_perms = new Guild($user, $my_gid_map)->get_user_permissions($uid);
        $mf_cmds = $fl_map->get_command_stats($mf_id);
        $mf_troops = $fl_map->get_combined_available_troops($mf_id);
        $active_targets = $db_instance->execute_query(
            "SELECT targetid FROM events WHERE source_fortress_id = ? AND actionid = ?",
            [$mf_id, ActionTypes::ACTION_FORTRESS_SEND_TROOPS]
        )->fetch_all(MYSQLI_ASSOC);

        $my_fortress_cfg = [
            "id" => $mf_id,
            "x" => (int)$mf["mapx"],
            "y" => (int)$mf["mapy"],
            "canManage" => !empty($mf_perms["can_edit_settings"]),
            "marchMultiplier" => $fl_map->get_march_speed_multiplier($mf_id),
            "occupiedCommands" => $mf_cmds["occupied"],
            "maxCommands" => $mf_cmds["max"],
            "commandsFull" => $mf_cmds["is_full"],
            "hasTroops" => !empty($mf_troops),
            "attackBoost" => FORTRESS_ATTACK_TRAVEL_BOOST,
            "scoutBoost" => FORTRESS_SCOUT_TRAVEL_BOOST,
            "activeTargetIds" => array_map("intval", array_column($active_targets, "targetid")),
        ];
    }
}

$js_config = [
    "userId" => $uid,
    "useAutoTiling" => MAP_USE_AUTOTILING,
    "autoTilingRadius" => MAP_AUTOTILING_RADIUS,
    "autoTilingPadding" => MAP_AUTOTILING_PADDING,
    "usePopup" => $use_map_popup,
    "settleStatus" => [
        "limitReached" => $settle_limit_reached,
        "canResearchImperium" => $can_research_imperium
    ],
    "currentKingdom" => [
        "id" => $current_k_id,
        "ownerId" => $uid,
        "x" => $kingdom->get_kingdom_map_x(),
        "y" => $kingdom->get_kingdom_map_y(),
        "marchMultiplier" => $kingdom->get_march_speed_multiplier(),
        "troops" => $user_troops,
        "guildId" => $user->get_user_guild_id(),
        "guildSupportSpeedLvl" => Guild::get_user_guild_tech_level($uid, GuildTechTypes::GUILD_TECH_SUPPORT_SPEED),
        "occupiedCommands" => $occupied_commands,
        "maxCommands" => $max_commands,
        "commandsFull" => $commands_full
    ],
    "fieldMeta" => $field_meta,
    "constants" => [
        "MINE_CAPACITY" => MINE_CAPACITY,
        "SOLDIER_SETTLER" => Soldiers::SOLDIER_SETTLER_WAGON,
        "SOLDIER_RAIDER" => Soldiers::SOLDIER_RAIDER,
        "SOLDIER_SCOUT" => Soldiers::SOLDIER_SCOUT,
        "MONSTER_CAMP_TRAVEL_BOOST" => MONSTER_CAMP_TRAVEL_BOOST,
        "MONSTER_CAMP_SCOUT_BOOST" => MONSTER_CAMP_SCOUT_BOOST,
        "PLAYER_KINGDOM_SCOUT_BOOST" => PLAYER_KINGDOM_SCOUT_BOOST,
        "GUILD_SUPPORT_TRAVEL_BOOST" => GUILD_SUPPORT_TRAVEL_BOOST,
        "GUILD_BONUS_SUPPORT_SPEED_PER_LVL" => GUILD_BONUS_SUPPORT_SPEED_PER_LVL,
        "MINE_TRAVEL_BOOST" => MINE_TRAVEL_BOOST,
        "ADVENT_TRAVEL_BOOST" => ADVENT_CALENDAR_TRAVEL_BOOST,
        "FORTRESS_GRID_SIZE" => FORTRESS_GRID_SIZE,
        "FORTRESS_TRAVEL_BOOST" => FORTRESS_TRAVEL_BOOST,
        "FORTRESS_MAX_TROOPS_BASE" => FORTRESS_MAX_TROOPS_BASE
    ],
    "fortressPlacementMode" => $is_fortress_place_mode,
    "fieldRates" => $field_rates,
    "fortressPlaceCosts" => GuildFortress::get_placement_costs(),
    "myFortress" => $my_fortress_cfg
];

// --- RECALL TROOPS FROM MINES ---
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (!verify_csrf_token()) {
        change_location("map.php", error: "Ungültiger Sicherheits-Token!");
    }

    if (isset($_POST["recall_mine_troops"])) {
        $x = post_int("mine_x");
        $y = post_int("mine_y");
        $recall_kingdom = new Kingdom(isset($_POST["kingdom_id"]) ? post_int("kingdom_id") : $current_k_id);

        if ($recall_kingdom->get_kingdom_owner_id() === $uid && $recall_kingdom->recall_mine_troops($x, $y)) {
            change_location("map.php?startx=$x&starty=$y", success: "Deine Schürfer haben die Mine verlassen und befinden sich mit der Beute auf dem Heimweg!");
        }

        change_location("map.php?startx=$x&starty=$y");
    }

    change_location("map.php");
}

// Coordinate logic
$get_x = get_int("startx");
$get_y = get_int("starty");
$coords_valid = ($get_x >= 1 && $get_x <= MAX_X && $get_y >= 1 && $get_y <= MAX_Y);
if ($coords_valid) {
    $x = $get_x;
    $y = $get_y;
} else {
    $result = $db_instance->execute_query("SELECT mapx, mapy FROM kingdoms WHERE id = ?", [$user->get_current_kingdom()]);
    $row = $result->fetch_assoc();

    $x = $row["mapx"] ?? 1;
    $y = $row["mapy"] ?? 1;
}

// Winter theme icons
$is_winter = defined("WINTER_EVENT_ACTIVE") && WINTER_EVENT_ACTIVE;
$get_map_icon = static function (string $filename) use ($is_winter): string {
    if ($is_winter) {

        $winter_rel = "images/winter/icons/" . $filename;
        if (file_exists(__DIR__ . "/" . $winter_rel)) {
            return $winter_rel;
        }
    }
    return "images/icons/" . $filename;
};

$town_icon = $get_map_icon("icon_town.png");
$gems_icon = $get_map_icon("icon_gems.png");
$goblin_icon = $get_map_icon("icon_goblin.png");
$mine_icon = $get_map_icon("icon_mine.png");
$fortress_icon = $get_map_icon("icon_fortress.png");

$monster_legend_icon = "<img src='$goblin_icon' alt='' class='map-legend-entity-item'>";
if ($is_winter) {
    $hat_icon = $get_map_icon("icon_winter_hat.png");

    if (file_exists(__DIR__ . "/" . $hat_icon)) {
        $monster_legend_icon = "<span style='position: relative; display: inline-flex; line-height: 0;'>
            $monster_legend_icon
            <img src='$hat_icon' alt='' style='position: absolute; left: 30%; top: -8%; width: 42%; height: 42%; pointer-events: none;'>
        </span>";
    }
}

// Map legend
if ($is_fortress_place_mode) {
    $view .= "<div id='fortress-placement-banner' class='info-box event-warning' style='max-width: var(--map-viewport-width); margin: 0 auto 12px auto; justify-content: space-between; gap: 10px;'>
        <span><b>Festungs-Platzierungsmodus aktiv:</b> Klicke auf ein freies Gebiet auf der Karte, um den Standort deiner Gildenfestung auszuwählen.</span>
        <button type='button' data-on-click='cancelFortressPlacement' style='flex-shrink: 0;'>Abbrechen</button>
    </div>";
}

$view .= "<div class='map-toolbar'>
        <div class='legend-group'>
            $biome_html
        </div>
        <div class='legend-divider'></div>
        <div class='legend-group'>
            <div class='map-legend-item'><img src='$town_icon' alt='' class='map-legend-entity-item'> Spieler</div>
            <div class='map-legend-item'><img src='$gems_icon' alt='' class='map-legend-entity-item'> Lager</div>
            <div class='map-legend-item'>$monster_legend_icon Monster</div>
            <div class='map-legend-item'><img src='$mine_icon' alt='' class='map-legend-entity-item'> Minen</div>
            <div class='map-legend-item'><img src='$fortress_icon' alt='' class='map-legend-entity-item'> Festungen</div>
            <div class='map-legend-item' title='Eigenes Königreich'><span class='map-legend-inner-item legend-own-kingdom'></span> Eigene</div>
            <div class='map-legend-item' title='Allianz / Eigene Gilde'><span class='map-legend-inner-item legend-ally-kingdom'></span> Allianz</div>
            <div class='map-legend-item' title='Feindliche Gilde'><span class='map-legend-inner-item legend-enemy-guild-kingdom'></span> Gegner</div>
        </div>
    </div>";

// Search
$show_path_checked = (isset($_COOKIE["me_map_show_path"]) && $_COOKIE["me_map_show_path"] === "1") ? "checked" : "";

$view .= '<div class="map-options">
        <form id="update-map" style="display: inline-flex; align-items: center; gap: 6px; margin: 0;">
            <button type="button" data-on-click="jumpToHome" title="Zum aktuellen Königreich springen" style="margin-right: 15px;">Home</button>
            <b>X:</b><input type="text" inputmode="numeric" id="startx" name="startx" size="2" maxlength="3" value="' . $x . '" style="width: 37px; text-align: center;">
            <b>Y:</b><input type="text" inputmode="numeric" id="starty" name="starty" size="2" maxlength="3" value="' . $y . '" style="width: 37px; text-align: center;">
            <input type="submit" id="send-map-request" value="Los" style="padding: 2px 8px;">
            
            <label for="show-path-toggle" style="display: inline-flex; align-items: center; gap: 4px; cursor: pointer; margin-left: 8px;">
                <input type="checkbox" id="show-path-toggle" style="cursor: pointer; margin: 0;" ' . $show_path_checked . '>
                <span>Pfad</span>
            </label>
        </form>
        <span class="search-divider" style="opacity: 0.3;">|</span>
        <div id="map-filters">
            <label class="map-legend-label"><input type="checkbox" id="filter-players" checked> Spieler</label>
            <label class="map-legend-label"><input type="checkbox" id="filter-resources" checked> Lager</label>
            <label class="map-legend-label"><input type="checkbox" id="filter-monsters" checked> Monster</label>
            <label class="map-legend-label"><input type="checkbox" id="filter-ruins" checked> Ruinen</label>
            <label class="map-legend-label"><input type="checkbox" id="filter-mines" checked> Minen</label>
            <label class="map-legend-label"><input type="checkbox" id="filter-fortresses" checked> Festungen</label>
        </div>
    </div>';

// Map Container
$cmd_color = $commands_full ? "color: #ff4d4d;" : "";

$view .= '<div id="map-container" 
            data-start-x="' . $x . '" 
            data-start-y="' . $y . '" 
            data-config=\'' . e(json_encode($js_config)) . '\'
            style="height: var(--map-viewport-height); overflow: hidden;">';
$view .= '<div id="map-sync-indicator" class="map-sync-spinner" style="display: none;" title="Karte wird aktualisiert"></div>';
$view .= '<div id="map-loader">
            <div class="loading-spinner"></div>
            <div class="loader-text">Kartograph zeichnet Karte...</div>
          </div>';
$view .= '<div id="coords-display" class="map-coords-overlay" style="display: flex; align-items: center; gap: 8px;">
            <span id="coords-text">
                X: <span class="coord" id="coord-x">' . $x . '</span> | Y: <span class="coord" id="coord-y">' . $y . '</span>
            </span>
            <span>|</span>
            <span id="map-commands-display" title="Aktive Truppenbewegungen" style="display: inline-flex; align-items: center; gap: 8px; ' . $cmd_color . '">
                <img src="images/icons/icon_sword.png" alt="Befehle" class="map-commands-icon">
                <span id="map-commands-count">' . $occupied_commands . '/' . $max_commands . '</span>
            </span>
        </div>';
$view .= '<div class="map-viewport" id="map-viewport">
            <canvas id="map-canvas" style="display: block;"></canvas>
          </div>';
$view .= '<div id="field-popup-box" class="map-floating-popup"></div>';
$view .= '</div>';

// Info Box
$view .= '<div id="field-info" style="' . ($use_map_popup ? "display: none;" : "margin-top: 20px;") . '"></div>';

// Key Shortcut Info
$view .= '<div class="map-key-legend">
    <div class="map-key-item">
        <kbd class="key-badge">W</kbd><kbd class="key-badge">A</kbd><kbd class="key-badge">S</kbd><kbd class="key-badge">D</kbd>
        <span>Bewegen</span>
    </div>
    <div class="legend-divider show"></div>
    <div class="map-key-item">
        <kbd class="key-badge">Shift</kbd>
        <span>+ Schneller</span>
    </div>
    <div class="legend-divider show"></div>
    <div class="map-key-item">
        <kbd class="key-badge">Leertaste</kbd>
        <span>Home</span>
    </div>
</div>';

/*
 * HTML Section
 */
$title = "Landschaft";
$header = "Landschaft";
$script_files = ["map", "userinfo", "guild", "timer", "sendtroops"];

include("layout/base.php");