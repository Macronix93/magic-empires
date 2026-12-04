<?php

$categories = [
    "ranking" => [
        "label" => "Weltrangliste",
        "title" => "Höchste Punktzahl",
        "limit" => 10,
        "type" => "player",
        "query" => "SELECT username, id as uid, ranking_points as val 
                    FROM users 
                    WHERE status = 1
                    ORDER BY val DESC, uid"
    ],
    "arena" => [
        "label" => "Arena",
        "title" => "Arena-Duelle",
        "limit" => 20,
        "type" => "player",
        "format" => "wins_losses",
        "val_label" => "S | N (Ges.)",
        "query" => "SELECT u.username, u.id as uid, s.arena_wins as val, s.arena_losses as extra_val, s.arena_battles as total_games
                    FROM player_stats s 
                    JOIN users u ON s.userid = u.id 
                    WHERE s.arena_battles > 0 AND u.status = 1 
                    ORDER BY val DESC, s.arena_losses, s.arena_battles DESC, uid"
    ],
    "monster" => [
        "label" => "Monster",
        "title" => "Besiegte Monster",
        "limit" => 20,
        "type" => "player",
        "query" => "SELECT u.username, u.id as uid, s.monster_kills as val 
                    FROM player_stats s 
                    JOIN users u ON s.userid = u.id 
                    WHERE s.monster_kills > 0 AND u.status = 1
                    ORDER BY val DESC, uid"
    ],
    "pvp_kills" => [
        "label" => "Kriegsherr",
        "title" => "Besiegte Truppen (PvP)",
        "limit" => 20,
        "type" => "player",
        "query" => "SELECT u.username, u.id as uid, s.units_defeated_pvp as val 
                    FROM player_stats s 
                    JOIN users u ON s.userid = u.id 
                    WHERE s.units_defeated_pvp > 0 AND u.status = 1
                    ORDER BY val DESC, uid"
    ],
    "martyr" => [
        "label" => "Märtyrer",
        "title" => "Truppenverluste (PvP)",
        "limit" => 20,
        "type" => "player",
        "query" => "SELECT u.username, u.id as uid, s.units_fallen_pvp as val 
                    FROM player_stats s 
                    JOIN users u ON s.userid = u.id 
                    WHERE s.units_fallen_pvp > 0 AND u.status = 1
                    ORDER BY val DESC, uid"
    ],
    "pve_martyr" => [
        "label" => "Monster-Opfer",
        "title" => "Truppenverluste (PvE)",
        "limit" => 20,
        "type" => "player",
        "query" => "SELECT u.username, u.id as uid, s.units_fallen_pve as val 
                    FROM player_stats s 
                    JOIN users u ON s.userid = u.id 
                    WHERE s.units_fallen_pve > 0 AND u.status = 1
                    ORDER BY val DESC, uid"
    ],
    "loot" => [
        "label" => "Plünderung",
        "title" => "Erbeutete Ressourcen",
        "limit" => 20,
        "type" => "player",
        "query" => "SELECT u.username, u.id as uid, s.resources_looted as val 
                    FROM player_stats s 
                    JOIN users u ON s.userid = u.id 
                    WHERE s.resources_looted > 0 AND u.status = 1
                    ORDER BY val DESC, uid"
    ],
    "mines" => [
        "label" => "Minen",
        "title" => "Minen abgebaut",
        "limit" => 20,
        "type" => "player",
        "query" => "SELECT u.username, u.id as uid, s.mines_depleted as val 
                    FROM player_stats s 
                    JOIN users u ON s.userid = u.id 
                    WHERE s.mines_depleted > 0 AND u.status = 1
                    ORDER BY val DESC, uid"
    ],
    "thieves" => [
        "label" => "Diebesgilde",
        "title" => "Gestohlene Ressourcen",
        "limit" => 20,
        "type" => "player",
        "query" => "SELECT u.username, u.id as uid, s.resources_stolen as val 
                    FROM player_stats s 
                    JOIN users u ON s.userid = u.id 
                    WHERE s.resources_stolen > 0 AND u.status = 1
                    ORDER BY val DESC, uid"
    ],
    "event" => [
        "label" => "Events",
        "title" => "Event-Schaden",
        "limit" => 20,
        "type" => "player",
        "query" => "SELECT u.username, u.id as uid, s.event_damage_total as val 
                    FROM player_stats s 
                    JOIN users u ON s.userid = u.id 
                    WHERE s.event_damage_total > 0 AND u.status = 1
                    ORDER BY val DESC, uid"
    ],
    "expansion" => [
        "label" => "Königreiche",
        "title" => "Anzahl Königreiche",
        "limit" => 20,
        "type" => "player",
        "query" => "SELECT u.username, u.id as uid, COUNT(k.id) as val 
                    FROM users u 
                    JOIN kingdoms k ON u.id = k.userid 
                    WHERE u.status = 1
                    GROUP BY u.id 
                    ORDER BY val DESC, uid"
    ],
    "center" => [
        "label" => "Zentrum",
        "title" => "Höchstes Dorfzentrum",
        "limit" => 20,
        "type" => "player",
        "val_label" => "Wert (Anz.)",
        "query" => "SELECT 
                        u.username, 
                        u.id AS uid, 
                        m.max_level AS val, 
                        COUNT(k.id) AS extra_count 
                    FROM users u 
                    JOIN kingdoms k ON u.id = k.userid 
                    JOIN buildings b ON k.id = b.kingdomid AND b.buildingid = " . BuildingTypes::BUILDING_TOWNCENTER . " 
                    JOIN (
                        SELECT k2.userid, MAX(b2.buildinglevel) AS max_level 
                        FROM kingdoms k2 
                        JOIN buildings b2 ON k2.id = b2.kingdomid AND b2.buildingid = " . BuildingTypes::BUILDING_TOWNCENTER . " 
                        GROUP BY k2.userid
                    ) m ON k.userid = m.userid AND b.buildinglevel = m.max_level 
                    WHERE u.status = 1 
                    GROUP BY u.id, u.username, m.max_level 
                    ORDER BY val DESC, extra_count DESC, uid"
    ],
    "builder_sum" => [
        "label" => "Bau-Magnat",
        "title" => "Gebäude-Stufen",
        "limit" => 20,
        "type" => "player",
        "val_label" => "Wert (&Oslash;)",
        "query" => "SELECT u.username, u.id AS uid, SUM(b.buildinglevel) AS val,
            (SUM(b.buildinglevel) / GREATEST(1, kc.kingdom_count)) AS extra_avg
            FROM users u
            JOIN kingdoms k ON u.id = k.userid
            JOIN (SELECT userid, COUNT(*) AS kingdom_count FROM kingdoms GROUP BY userid) kc ON kc.userid = u.id
            JOIN buildings b ON k.id = b.kingdomid
            WHERE u.status = 1
            GROUP BY u.id, u.username, kc.kingdom_count
            ORDER BY val DESC, extra_avg DESC, uid"
    ],
    "research_sum" => [
        "label" => "Forschungs-Magnat",
        "title" => "Universitäts-Forschungen",
        "limit" => 20,
        "type" => "player",
        "query" => "SELECT u.username, u.id AS uid, SUM(t.techlevel) AS val,
            (SUM(t.techlevel) / GREATEST(1, kc.kingdom_count)) AS extra_avg
            FROM users u
            JOIN kingdoms k ON u.id = k.userid
            JOIN (SELECT userid, COUNT(*) AS kingdom_count FROM kingdoms GROUP BY userid) kc ON kc.userid = u.id
            JOIN techs t ON k.id = t.kingdomid
            JOIN tech_list tl ON t.techid = tl.id
            WHERE tl.origin_building = " . BuildingTypes::BUILDING_UNIVERSITY . "
              AND t.techlevel > 0 AND u.status = 1
            GROUP BY u.id, u.username, kc.kingdom_count
            ORDER BY val DESC, extra_avg DESC, uid"
    ],
    "smithy_sum" => [
        "label" => "Schmiede-Magnat",
        "title" => "Schmiede-Verbesserungen",
        "limit" => 20,
        "type" => "player",
        "query" => "SELECT u.username, u.id AS uid, SUM(t.techlevel) AS val,
            (SUM(t.techlevel) / GREATEST(1, kc.kingdom_count)) AS extra_avg
            FROM users u
            JOIN kingdoms k ON u.id = k.userid
            JOIN (SELECT userid, COUNT(*) AS kingdom_count FROM kingdoms GROUP BY userid) kc ON kc.userid = u.id
            JOIN techs t ON k.id = t.kingdomid
            JOIN tech_list tl ON t.techid = tl.id
            WHERE tl.origin_building = " . BuildingTypes::BUILDING_SMITHY . "
              AND t.techlevel > 0 AND u.status = 1
            GROUP BY u.id, u.username, kc.kingdom_count
            ORDER BY val DESC, extra_avg DESC, uid"
    ],
    "guild_research" => [
        "label" => "Gilden-Forschung",
        "title" => "Gilden-Forschungen",
        "limit" => 20,
        "type" => "guild",
        "query" => "SELECT g.name as gname, g.tag, g.id as gid, SUM(gt.level) as val 
                    FROM guilds g 
                    JOIN guild_techs gt ON g.id = gt.guild_id 
                    WHERE gt.level > 0 
                    GROUP BY g.id, g.name, g.tag 
                    ORDER BY val DESC, gid"
    ],
    "guild_ores" => [
        "label" => "Gilden-Erze",
        "title" => "Eingelagerte Erze",
        "limit" => 20,
        "type" => "guild",
        "query" => "SELECT g.name as gname, g.tag, g.id as gid, g.total_special_mined as val 
                    FROM guilds g 
                    WHERE g.total_special_mined > 0 
                    ORDER BY val DESC, gid"
    ],
    "coins" => [
        "label" => "Schatzkammer",
        "title" => "Höchstes Münzlimit",
        "limit" => 20,
        "type" => "player",
        "query" => "SELECT 
                        u.username, 
                        u.id AS uid, 
                        COALESCE(
                            (2 * (" . BOOST_COIN_BASE . " + " . BOOST_COIN_FACTOR . " * GREATEST(0, MAX(b.buildinglevel) - 1))),
                            " . BOOST_COIN_BASE . "
                        ) AS val 
                    FROM users u 
                    LEFT JOIN kingdoms k ON u.id = k.userid 
                    LEFT JOIN buildings b ON k.id = b.kingdomid AND b.buildingid IN (" . BuildingTypes::BUILDING_MILL . ", 
                    " . BuildingTypes::BUILDING_SAWMILL . ", " . BuildingTypes::BUILDING_STONEMINE . ", " . BuildingTypes::BUILDING_GOLDMINE . ") 
                    WHERE u.status = 1 
                    GROUP BY u.id, u.username 
                    ORDER BY val DESC, uid"
    ],
    "merchants" => [
        "label" => "Händler",
        "title" => "Handelsabschlüsse",
        "limit" => 20,
        "type" => "player",
        "query" => "SELECT u.username, u.id as uid, s.trades_count as val 
                    FROM player_stats s 
                    JOIN users u ON s.userid = u.id 
                    WHERE s.trades_count > 0 AND u.status = 1
                    ORDER BY val DESC, uid"
    ],
    "spies" => [
        "label" => "Spionage",
        "title" => "Spionagemissionen",
        "limit" => 20,
        "type" => "player",
        "query" => "SELECT u.username, u.id as uid, s.spy_count as val 
                    FROM player_stats s 
                    JOIN users u ON s.userid = u.id 
                    WHERE s.spy_count > 0 AND u.status = 1
                    ORDER BY val DESC, uid"
    ],
    "achievements" => [
        "label" => "Errungenschaften",
        "title" => "Freigeschaltete Errungenschaften",
        "limit" => 20,
        "type" => "player",
        "query" => "SELECT u.username, u.id as uid, COUNT(ua.id) as val 
                FROM user_achievements ua 
                JOIN users u ON ua.user_id = u.id 
                WHERE u.status = 1 
                GROUP BY u.id 
                ORDER BY val DESC, uid"
    ]
];

function render_hof_tab_content(array $data, mysqli $db, User $current_user): string
{
    $is_guild = ($data["type"] ?? "player") === "guild";
    $second_col_title = $is_guild ? "Gilde" : "Herrscher";
    $val_header = $data["val_label"] ?? "Wert";

    $html = "<h3 class='title-border' style='margin-top: 25px;'>Top {$data["limit"]}: {$data["title"]}</h3>";
    $html .= "<table class='table' style='max-width: 600px; width: 100%; table-layout: fixed;'>
        <colgroup>
            <col style='width: 15%;'>
            <col style='width: 55%;'>
            <col style='width: 30%;'>
        </colgroup>
        <tr>
            <td class='td-center td-gradient'><b>#</b></td>
            <td class='td-gradient'><b>$second_col_title</b></td>
            <td class='td-center td-gradient'><b>$val_header</b></td>
        </tr>";

    $final_query = $data["query"] . " LIMIT " . (int)$data["limit"];
    $res = $db->query($final_query);
    $rank = 1;

    if ($res && $res->num_rows > 0) {
        $guild_logic = new Guild($current_user);
        while ($row = $res->fetch_assoc()) {
            $rank_class = match ($rank) {
                1 => "rank-gold",
                2 => "rank-silver",
                3 => "rank-bronze",
                default => ""
            };

            if ($is_guild) {
                $is_me = ($row["gid"] == $current_user->get_user_guild_id());
                $style = $is_me ? " background: rgba(212, 175, 55, 0.2);" : "";
                $badge = $guild_logic->render_badge((int)$row["gid"], $row["tag"], $row["gname"]);
                $cell_content = "<div style='cursor: pointer;' data-on-click='openGuildInfo' data-id='{$row["gid"]}'>$badge</div>";
            } else {
                $is_me = ($row["uid"] == $current_user->get_user_id());
                $style = $is_me ? " background: rgba(255, 255, 255, 0.2);" : "";
                $player = new User($row["uid"], $row["username"]);
                $cell_content = $player->render_user();
            }

            if (($data["format"] ?? "") === "wins_losses") {
                $wins = (int)$row["val"];
                $losses = (int)($row["extra_val"] ?? 0);
                $total_games = isset($row["total_games"]) ? (int)$row["total_games"] : ($wins + $losses);

                $val_display = "
                <div style='display: flex; flex-direction: column; align-items: center; justify-content: center;'>
                    <div style='display: inline-flex; align-items: center; justify-content: center; width: 100%;'>
                        <span class='passed' style='min-width: 44px; text-align: right;'>" . fnum($wins) . "</span>
                        <span style='padding: 0 5px; opacity: 0.4; font-weight: normal; color: rgb(230, 220, 200);'>|</span>
                        <span class='error' style='min-width: 44px; text-align: left;'>" . fnum($losses) . "</span>
                    </div>
                    <div class='hof-arena-stats'>
                        " . fnum($total_games) . " " . ($total_games === 1 ? "Duell" : "Duelle") . "
                    </div>
                </div>";
            } else {
                $val_display = fnum($row["val"]);

                if (isset($row["extra_count"])) {
                    $val_display .= " <small class='hof-extra-count'>(" . (int)$row["extra_count"] . ")</small>";
                }

                if (isset($row["extra_avg"])) {
                    $avg_formatted = fdec((float)$row["extra_avg"]);
                    $val_display .= " <small class='hof-extra-avg'>($avg_formatted)</small>";
                }
            }

            $html .= "<tr>
                <td class='td-center $rank_class' style='$style'>$rank</td>
                <td style='overflow: hidden; text-overflow: ellipsis; white-space: nowrap; $style'>
                    $cell_content
                </td>
                <td class='td-center $rank_class' style='$style'>$val_display</td>
            </tr>";
            $rank++;
        }
    } else {
        $html .= "<tr><td colspan='3' class='td-center'>Noch keine Einträge vorhanden.</td></tr>";
    }

    $html .= "</table>";
    return $html;
}