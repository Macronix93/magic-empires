<?php
// Simulation for CLI
$_SERVER["HTTP_HOST"] = "localhost";
$_SERVER["REMOTE_ADDR"] = "127.0.0.1";
$_SERVER["REQUEST_METHOD"] = "GET";

require_once(__DIR__ . "/../includes/core.php");

if (MAINTENANCE_MODE) {
    echo "[" . date("Y-m-d H:i:s") . "] Wartungsmodus ist aktiv. Cron-Tick abgebrochen.\n";
    exit;
}

$now = time();

echo "[" . date("Y-m-d H:i:s") . "] Starte Cron-Tick...\n";

$system_user = new User(-1, "System");
$global_em = new EventManager($system_user);
$global_em->process_mines();
$global_em->cleanup_marketplace();
$global_em->check_watchtower_notifications();
new GuildFortress()->process_constructions();
Alchemy::process_all();

$action_building_list = implode(',', [
    ActionTypes::ACTION_BUILD_BUILDING,
    ActionTypes::ACTION_RESEARCH_TECH,
    ActionTypes::ACTION_SMITHY_UPGRADE,
    ActionTypes::ACTION_FORTRESS_BUILD_BUILDING,
    ActionTypes::ACTION_FORTRESS_RESEARCH_TECH,
    ActionTypes::ACTION_FORTRESS_SMITHY_UPGRADE
]);

$action_movement_list = implode(',', [
    ActionTypes::ACTION_SEND_TROOPS,
    ActionTypes::ACTION_RETURN_TROOPS,
    ActionTypes::ACTION_RECEIVE_RESOURCES,
    ActionTypes::ACTION_RETURN_RESOURCES,
    ActionTypes::ACTION_STATION_TROOPS,
    ActionTypes::ACTION_SUPPORT_RETURN,
    ActionTypes::ACTION_FORTRESS_SEND_TROOPS,
    ActionTypes::ACTION_FORTRESS_RETURN_TROOPS,
    ActionTypes::ACTION_FORTRESS_RECEIVE_RESOURCES
]);

$query = "SELECT e.*, u.username 
          FROM events e
          JOIN users u ON e.userid = u.id
          WHERE (e.is_processing = 0 OR e.is_processing < " . (time() - EVENT_LOCK_TIMEOUT_SECONDS) . ")
          AND (
              (e.actionid IN ($action_building_list) AND e.buildingtime > 0 AND e.buildingtime <= ?) 
              OR (e.actionid IN ($action_movement_list) AND e.arrivaltime > 0 AND e.arrivaltime <= ?)
              OR (e.actionid IN (" . ActionTypes::ACTION_BUILD_TROOPS . ", " . ActionTypes::ACTION_FORTRESS_BUILD_TROOPS . ")
                AND (e.buildingtime + ((e.recruittime - e.buildingtime) / GREATEST(1, e.soldiergoal))) <= ?)
              OR (e.actionid IN (" . ActionTypes::ACTION_UPGRADE_TROOPS . ", " . ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS . ")
                AND (
                    (e.buildingtime > 0 AND (e.buildingtime + ((e.recruittime - e.buildingtime) / GREATEST(1, e.soldiergoal))) <= ?)
                    OR (e.buildingtime <= 0 AND e.recruittime > 0 AND e.recruittime <= ?)
                ))
          )";
$result = $db_instance->execute_query($query, [$now, $now, $now, $now, $now]);

$count = 0;
foreach ($result as $row) {
    // Locking
    $db_instance->execute_query(
        "UPDATE events SET is_processing = ? WHERE eventid = ? AND (is_processing = 0 OR is_processing < ?)",
        [$now, $row["eventid"], ($now - EVENT_LOCK_TIMEOUT_SECONDS)]
    );

    if ($db_instance->affected_rows > 0) {
        try {
            $event_owner = new User((int)$row["userid"], $row["username"]);
            $GLOBALS["user"] = $event_owner;

            $db_instance->begin_transaction();
            $em = new EventManager($event_owner);
            $em->handle_event($row);
            $db_instance->commit();

            $count++;
        } catch (Throwable $t) {
            $db_instance->rollback();
            $db_instance->execute_query("UPDATE events SET is_processing = 0 WHERE eventid = ?", [$row["eventid"]]);

            Logger::get_instance()->error("Cronjob Error in Event " . $row["eventid"] . ": " . $t->getMessage());
        }
    }
}

if ($count > 0) {
    echo "[" . date("H:i:s") . "] $count Events processed.\n";
}

//// World Event Logic
$we_logic = new WorldEvent();

$finished_events = $db_instance->execute_query("SELECT * FROM world_events WHERE is_rewarded = 0 AND end_time <= ?", [time()]);

while ($ev = $finished_events->fetch_assoc()) {
    $pool = $we_logic->get_monster_pool();
    $monster = $pool[$ev["monster_index"]] ?? $pool[0];

    $participants = $db_instance->execute_query("
        SELECT p.*, u.username, u.mainkingdom 
        FROM world_event_participants p 
        JOIN users u ON p.userid = u.id 
        WHERE p.event_id = ? AND p.total_damage > 0",
        [$ev["id"]]);

    while ($p = $participants->fetch_assoc()) {
        $u_id = (int)$p["userid"];
        $u_name = $p["username"];
        $is_boss_fail = false;

        $target_choice = (!empty($p["reward_kingdom_id"]) && (int)$p["reward_kingdom_id"] > 0)
            ? (int)$p["reward_kingdom_id"]
            : (int)$p["top_kingdom_id"];

        $actual_target_kid = $we_logic->get_valid_delivery_kingdom($u_id, $target_choice);

        if ($ev["event_type"] === "BOSS_HP") {
            if ($ev["current_hp"] <= 0) {
                if ($actual_target_kid > 0) {
                    $target_k_obj = new Kingdom($actual_target_kid);
                    $loot = $we_logic->generate_hp_boss_loot($u_id);

                    // Resources
                    foreach ($loot["resources"] as $res_id => $amount) {
                        $target_k_obj->modify_resource($res_id, $amount);
                    }

                    // Soldiers & Score
                    $delivery = Kingdom::deliver_reward_troops($u_id, $actual_target_kid, $loot["soldiers"]);

                    if ($delivery["score_gain"] > 0) {
                        $db_instance->execute_query("UPDATE users SET score = score + ? WHERE id = ?",
                            [$delivery["score_gain"], $u_id]
                        );
                        Achievement::check($u_id, AchievementTypes::ACHIEVEMENT_SCORE);
                    }

                    $hp_reward_json = [
                        "template" => "world_event_hp_reward",
                        "kingdom_name" => $target_k_obj->get_kingdom_name(),
                        "units" => $delivery["units"],
                        "resources" => $loot["resources"],
                        "redirected_units" => $delivery["redirects"]
                    ];

                    Messages::send_server_message($u_id, $u_name, MessageCategories::CATEGORY_EVENT, $hp_reward_json);
                }
            } else {
                $is_boss_fail = true;
            }
        } else if ($ev["event_type"] === "DAMAGE") {
            // DAMAGE EVENT
            $user_damage = (int)$p["total_damage"];
            $total_coins = 0;
            $total_gold = 0;
            $g_gold_lvl = Guild::get_user_guild_tech_level($u_id, GuildTechTypes::GUILD_TECH_EVENT_GOLD);
            $gold_mult = 1.0 + ($g_gold_lvl * GUILD_BONUS_EVENT_GOLD_PER_LVL);

            foreach (WORLD_EVENT_DAMAGE_TIERS as $threshold => $rewards) {
                if ($user_damage >= $threshold) {
                    $total_coins += $rewards["coins"];
                    $total_gold += (int)round($rewards["gold"] * $gold_mult);
                }
            }

            $loot_display = [];
            if ($total_coins > 0) {
                $loot_display[ResourceTypes::RESOURCE_TYPE_COINS] = $total_coins;
            }
            if ($total_gold > 0) {
                $loot_display[ResourceTypes::RESOURCE_TYPE_GOLD] = $total_gold;
            }

            $dmg_reward_json = [
                "template" => "world_event_dmg_reward",
                "total_damage" => $user_damage,
                "loot" => $loot_display
            ];

            Messages::send_server_message($u_id, $u_name, MessageCategories::CATEGORY_EVENT, $dmg_reward_json);
        }

        if ($is_boss_fail) {
            $boss_fail_json = [
                "template" => "world_event_boss_escaped",
                "monster_name" => $monster["name"]
            ];

            Messages::send_server_message($u_id, $u_name, MessageCategories::CATEGORY_EVENT, $boss_fail_json);
        }
    }

    $db_instance->execute_query("UPDATE world_events SET is_rewarded = 1, is_active = 0 WHERE id = ?", [$ev["id"]]);
}

//// Storage Push Message
$full_storage_query = "
    SELECT k.id AS kingdom_id, k.userid, k.kingdomname,
           k.food, k.maxfood, k.wood, k.maxwood, k.stone, k.maxstone, k.gold, k.maxgold,
           k.last_storage_push
    FROM kingdoms k
    WHERE (
        k.food >= (k.maxfood * " . KINGDOM_OVERFLOW_FACTOR . ") OR 
        k.wood >= (k.maxwood * " . KINGDOM_OVERFLOW_FACTOR . ") OR 
        k.stone >= (k.maxstone * " . KINGDOM_OVERFLOW_FACTOR . ") OR 
        k.gold >= (k.maxgold * " . KINGDOM_OVERFLOW_FACTOR . ")
    )
    AND (? - k.last_storage_push) >= ?
";

$res_storage = $db_instance->execute_query($full_storage_query, [$now, STORAGE_PUSH_COOLDOWN]);

$user_notifications = [];
$updated_kingdom_ids = [];

while ($fs = $res_storage->fetch_assoc()) {
    $uid = (int)$fs["userid"];
    $kname = $fs["kingdomname"];
    $kid = (int)$fs["kingdom_id"];

    $user_notifications[$uid][] = $kname;
    $updated_kingdom_ids[] = $kid;
}

foreach ($user_notifications as $uid => $kingdom_names) {
    $k_count = count($kingdom_names);

    if ($k_count === 1) {
        $title = "🌾 Lager voll: " . $kingdom_names[0];
        $body = "Die Lagerkapazität in $kingdom_names[0] ist fast oder vollständig erschöpft!";
    } else {
        $names_preview = implode(", ", array_slice($kingdom_names, 0, 3));
        if ($k_count > 3) {
            $names_preview .= " und " . ($k_count - 3) . " weitere";
        }

        $title = "🌾 Lager voll in $k_count Königreichen";
        $body = "In folgenden Reichen drohen Ressourcen zu verfallen: $names_preview.";
    }

    send_user_push(
        $uid,
        $title,
        $body,
        "storage",
        "overview.php"
    );
}

if (!empty($updated_kingdom_ids)) {
    $ids_str = implode(',', $updated_kingdom_ids);
    $db_instance->execute_query("UPDATE kingdoms SET last_storage_push = ? WHERE id IN ($ids_str)", [$now]);
}

$db_instance->execute_query("
    UPDATE kingdoms 
    SET last_storage_push = 0 
    WHERE last_storage_push > 0 
      AND food < (maxfood * " . STORAGE_RESET_LIMIT . ") 
      AND wood < (maxwood * " . STORAGE_RESET_LIMIT . ") 
      AND stone < (maxstone * " . STORAGE_RESET_LIMIT . ") 
      AND gold < (maxgold * " . STORAGE_RESET_LIMIT . ")
");