<?php
require_once("../includes/ajax_core.php");

session_write_close();

$uid = $user->get_user_id();
$my_gid = $user->get_user_guild_id();
$cache_file = sys_get_temp_dir() . "/me_map_cache_$uid.json";

// 2 seconds cache
if (file_exists($cache_file) && (time() - filemtime($cache_file)) < 2) {
    send_json((string)file_get_contents($cache_file));
}

$now = time();

$query = "SELECT m.mapx, m.mapy, m.fieldtype,
              CASE 
                WHEN m.kingdomid = " . MapFieldTypes::MAP_FIELD_RESOURCE_TILE . " AND (r.mapx IS NULL OR r.expires_at < $now) THEN " . MapFieldTypes::MAP_FIELD_EMPTY . "
                WHEN m.kingdomid = " . MapFieldTypes::MAP_FIELD_MONSTER_CAMP . " AND (mc.mapx IS NULL OR mc.expires_at < $now) THEN " . MapFieldTypes::MAP_FIELD_EMPTY . "
                WHEN m.kingdomid = " . MapFieldTypes::MAP_FIELD_ABANDONED_KINGDOM . " AND (ak.mapx IS NULL OR ak.expires_at < $now) THEN " . MapFieldTypes::MAP_FIELD_EMPTY . "
                WHEN m.kingdomid = " . MapFieldTypes::MAP_FIELD_MINE . " AND (mn.mapx IS NULL OR mn.expires_at < $now) THEN " . MapFieldTypes::MAP_FIELD_EMPTY . "
                ELSE m.kingdomid 
            END AS kingdomid, 
            COALESCE(k.username, u_mn.username, '') AS username,
            COALESCE(k.kingdomname, ak.kingdom_name, '') AS kingdomname,
            COALESCE(b_tc.buildinglevel, ak.tc_level, mn.level, 1) AS buildinglevel,
            u.ranking_points AS score,
            CASE WHEN m.kingdomid > 0 AND k.wallhp <= (
               (IFNULL(b_wall.buildinglevel, 1) * " . DEFAULT_WALL_HP . " + IFNULL(t_wall.techlevel, 0) * " . RESEARCH_WALL_HP_INC . ") / 2
            ) THEN 1 ELSE 0 END AS is_burning,
            IFNULL(mc.level, 0) AS monsterlevel,
            COALESCE(r.expires_at, mc.expires_at, ak.expires_at, mn.expires_at, 0) AS expires_at,
            COALESCE(k.userid, mn.claimed_user_id, 0) AS owner_id,
            COALESCE(u.guildid, u_mn.guildid, mn.claimed_guild_id, -1) AS guildid,
            e_mov.my_troop_icon,
            CASE
                WHEN k.userid = ? THEN 0
                WHEN m.kingdomid = " . MapFieldTypes::MAP_FIELD_GUILD_FORTRESS . " THEN 0
                WHEN e_mov.targetx IS NOT NULL THEN 1
                ELSE 0
            END AS has_outgoing_event,
            mn.work_done, mn.work_total, mn.max_troops,
            IFNULL(mst_agg.current_mine_troops, 0) AS current_mine_troops,
            IFNULL(mst_agg.current_mine_atk, 0) AS current_mine_atk,
            IFNULL(mst_agg.my_mine_troops, 0) AS my_mine_troops,
            mst_agg.my_mine_troop_icon,
            IFNULL(ag.day, 0) AS gift_day
          FROM map m 
          LEFT JOIN kingdoms k ON m.kingdomid = k.id
          LEFT JOIN users u ON k.userid = u.id
          LEFT JOIN buildings b_tc ON m.kingdomid = b_tc.kingdomid AND b_tc.buildingid = " . BuildingTypes::BUILDING_TOWNCENTER . "
          LEFT JOIN buildings b_wall ON m.kingdomid = b_wall.kingdomid AND b_wall.buildingid = " . BuildingTypes::BUILDING_WALL . "
          LEFT JOIN techs t_wall ON m.kingdomid = t_wall.kingdomid AND t_wall.techid = " . TechTypes::TECH_TYPE_WALL_HP_INC . "
          LEFT JOIN monster_camps mc ON m.mapx = mc.mapx AND m.mapy = mc.mapy
          LEFT JOIN resource_tiles_data r ON m.mapx = r.mapx AND m.mapy = r.mapy
          LEFT JOIN abandoned_kingdoms ak ON m.mapx = ak.mapx AND m.mapy = ak.mapy
          LEFT JOIN mines mn ON m.mapx = mn.mapx AND m.mapy = mn.mapy
          LEFT JOIN users u_mn ON mn.claimed_user_id = u_mn.id
          LEFT JOIN advent_calendar_gifts ag ON m.mapx = ag.mapx AND m.mapy = ag.mapy AND ag.user_id = ? AND ag.is_collected = 0
          LEFT JOIN (
              SELECT 
                  mst.mine_id,
                  SUM(mst.soldiercount) AS current_mine_troops,
                  SUM(mst.soldiercount * mst.unit_atk) AS current_mine_atk,
                  SUM(CASE WHEN mst.user_id = ? THEN mst.soldiercount ELSE 0 END) AS my_mine_troops,
                  SUBSTRING_INDEX(
                      GROUP_CONCAT(
                          CASE WHEN mst.user_id = ? THEN sl.icon ELSE NULL END
                          ORDER BY (CASE WHEN mst.user_id = ? THEN mst.soldiercount ELSE 0 END) DESC
                      ), ',', 1
                  ) AS my_mine_troop_icon
              FROM mine_stationed_troops mst
              JOIN soldier_list sl ON mst.soldier_id = sl.id
              GROUP BY mst.mine_id
          ) mst_agg ON mst_agg.mine_id = mn.id
          LEFT JOIN (
              SELECT e.targetx, e.targety, 
                     SUBSTRING_INDEX(
                        GROUP_CONCAT(
                            sl.icon 
                            ORDER BY 
                                (CASE 
                                    WHEN sl.category IN (0,1,2) THEN 1
                                    WHEN sl.id = " . Soldiers::SOLDIER_RAM . " THEN 2
                                    WHEN sl.id IN (" . Soldiers::SOLDIER_THIEF . ", " . Soldiers::SOLDIER_RAIDER . ") THEN 3
                                    WHEN sl.id IN (" . Soldiers::SOLDIER_CONQUEROR . ", " . Soldiers::SOLDIER_SETTLER_WAGON . ") THEN 4
                                    WHEN sl.id = " . Soldiers::SOLDIER_SCOUT . " THEN 5
                                    ELSE 6 
                                 END) ASC,
                                st.soldiercount DESC
                        ), ',', 1
                     ) as my_troop_icon
              FROM events e
              JOIN sent_troops st ON e.eventid = st.eventid
              JOIN soldier_list sl ON st.soldierid = sl.id
              WHERE e.userid = ? AND e.actionid = " . ActionTypes::ACTION_SEND_TROOPS . "
              GROUP BY e.targetx, e.targety
          ) e_mov ON e_mov.targetx = m.mapx AND e_mov.targety = m.mapy
          ORDER BY m.mapy, m.mapx";

$result = $db_instance->execute_query($query, [
    $uid,   // has_outgoing_event k.userid check
    $uid,   // ag.user_id (advent_calendar_gifts)
    $uid,   // mst_agg my_mine_troops
    $uid,   // mst_agg my_mine_troop_icon CASE
    $uid,   // mst_agg my_mine_troop_icon ORDER BY
    $uid    // e_mov e.userid
]);

$res_fortresses = $db_instance->execute_query("
    SELECT gf.id, gf.guild_id, gf.name, gf.mapx, gf.mapy, gf.is_built,
           gf.max_troops, gf.work_total, gf.work_done, gf.last_update,
           g.name AS guild_name, g.tag AS guild_tag,
           IFNULL(t_agg.cur_troops, 0) AS cur_troops,
           IFNULL(t_agg.current_atk, 0) AS current_atk,
           IFNULL(t_agg.my_troops, 0) AS my_troops
    FROM guild_fortresses gf
    JOIN guilds g ON gf.guild_id = g.id
    LEFT JOIN (
        SELECT fortress_id,
               SUM(soldiercount) AS cur_troops,
               SUM(soldiercount * unit_atk) AS current_atk,
               SUM(IF(user_id = ?, soldiercount, 0)) AS my_troops
        FROM guild_fortress_troops
        GROUP BY fortress_id
    ) t_agg ON t_agg.fortress_id = gf.id
", [$uid]);

$fortresses_data = [];
$fortress_tile_lookup = [];
while ($f = $res_fortresses->fetch_assoc()) {
    $fx = (int)$f["mapx"];
    $fy = (int)$f["mapy"];
    $is_built = (bool)$f["is_built"];
    $is_own_guild = ($my_gid > 0 && (int)$f["guild_id"] === $my_gid);

    $progress = $is_built
        ? ["work_done" => (float)$f["work_total"], "work_total" => (float)$f["work_total"], "est_seconds" => 0, "effective_rate" => 0.0]
        : GuildFortress::calculate_build_progress(
            (float)$f["work_done"],
            (float)$f["work_total"],
            (float)$f["current_atk"],
            (int)($f["last_update"] ?: $now),
            $now
        );

    $fortresses_data[] = [
        "id" => (int)$f["id"],
        "guild_id" => (int)$f["guild_id"],
        "guild_name" => $f["guild_name"],
        "guild_tag" => $f["guild_tag"],
        "name" => $f["name"],
        "mapx" => $fx,
        "mapy" => $fy,
        "is_built" => $is_built,
        "max_troops" => (int)$f["max_troops"],
        "cur_troops" => $is_own_guild ? (int)$f["cur_troops"] : 0,
        "my_troops" => (int)$f["my_troops"],
        "work_done" => (int)round($progress["work_done"]),
        "work_total" => (int)$progress["work_total"],
        "est_seconds" => $is_own_guild ? (int)$progress["est_seconds"] : 0,
        "effective_rate" => $is_own_guild ? round((float)$progress["effective_rate"], 3) : 0.0
    ];

    foreach (GuildFortress::get_footprint_coords($fx, $fy) as $fc) {
        $fortress_tile_lookup["{$fc["x"]}:{$fc["y"]}"] = true;
    }
}

$map_data = [];
while ($row = $result->fetch_assoc()) {
    $kid = (int)$row["kingdomid"];
    $gift_day = (int)($row["gift_day"] ?? 0);

    if ($kid === MapFieldTypes::MAP_FIELD_GUILD_FORTRESS && !isset($fortress_tile_lookup["{$row["mapx"]}:{$row["mapy"]}"])) {
        $kid = MapFieldTypes::MAP_FIELD_EMPTY;
    }

    $troop_icon_display = $row["my_troop_icon"] ?? "";
    if (empty($troop_icon_display) && (int)$row["kingdomid"] === MapFieldTypes::MAP_FIELD_MINE && (int)($row["my_mine_troops"] ?? 0) > 0) {
        $troop_icon_display = $row["my_mine_troop_icon"] ?? "";
    }

    $tile_username = $row["username"] ?? "";
    $tile_owner_id = (int)($row["owner_id"] ?? 0);
    $tile_guild_id = (int)($row["guildid"] ?? -1);
    $mine_info = null;

    if ($kid === MapFieldTypes::MAP_FIELD_MINE) {
        $my_mine_troops = (int)$row["my_mine_troops"];
        $is_friendly_mine = ($my_mine_troops > 0) || ($tile_owner_id === $uid) || ($my_gid > 0 && $tile_guild_id === $my_gid);

        if ($is_friendly_mine) {
            $progress = EventManager::calculate_mine_progress(
                (float)$row["work_done"],
                (float)$row["work_total"],
                (float)$row["current_mine_atk"]
            );
            $mine_info = [
                "w_done" => (int)$progress["work_done"],
                "w_total" => (int)$progress["work_total"],
                "cur_troops" => (int)$row["current_mine_troops"],
                "max_troops" => (int)$row["max_troops"],
                "my_troops" => $my_mine_troops,
                "est_seconds" => $progress["est_seconds"]
            ];
        } else {
            $tile_username = "";
            $tile_owner_id = 0;
            $tile_guild_id = -1;
        }
    }

    if ($kid === MapFieldTypes::MAP_FIELD_EMPTY && $gift_day === 0 && $troop_icon_display === "") {
        $map_data[] = [
            (int)$row["mapx"],
            (int)$row["mapy"],
            (int)$row["fieldtype"]
        ];
    } else {
        $map_data[] = [
            (int)$row["mapx"],
            (int)$row["mapy"],
            (int)$row["fieldtype"],
            $kid,
            (int)$row["buildinglevel"],
            (bool)$row["is_burning"],
            (int)$row["monsterlevel"],
            $tile_username,
            $row["kingdomname"] ?? "",
            (int)($row["score"] ?? 0),
            $tile_owner_id,
            (int)($row["expires_at"] ?? 0),
            $troop_icon_display,
            $tile_guild_id,
            (bool)($row["has_outgoing_event"] ?? false),
            $mine_info,
            $gift_day
        ];
    }
}

$world_event_manager = new WorldEvent();
$active_event = $world_event_manager->get_active_event();

$event_info = ["is_active" => false];

if ($active_event) {
    $pool = $world_event_manager->get_monster_pool();
    $monster = $pool[$active_event["monster_index"]] ?? $pool[0];

    $event_info = [
        "is_active" => true,
        "type" => $active_event["event_type"],
        "current_hp" => (int)$active_event["current_hp"],
        "total_hp" => (int)$active_event["total_hp"],
        "end_time" => (int)$active_event["end_time"],
        "monster_name" => $monster["name"],
        "monster_icon" => $monster["icon"],
        "attack_duration" => $world_event_manager->get_current_duration()
    ];
}

$response = [
    "map_data" => $map_data,
    "event_info" => $event_info,
    "fortresses" => $fortresses_data
];

$json = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
file_put_contents($cache_file, $json, LOCK_EX);

send_json($json);