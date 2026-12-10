<?php

class EventManager
{
    private static ?array $cached_soldiers = null;
    private mysqli $db;
    private User $user;

    public function __construct(User $user)
    {
        $this->db = Database::get_instance()->get_connection();
        $this->user = $user;
    }

    public function process_all(): void
    {
        $uid = $this->user->get_user_id();
        if ($uid <= 0) return;

        $this->process_mines($uid);
        $this->check_watchtower_notifications($uid);
        $user_gid = $this->user->get_user_guild_id();
        if ($user_gid > 0) {
            new GuildFortress()->process_constructions($user_gid);
        }

        $current_kid = $this->user->get_current_kingdom();
        if ($current_kid > 0) {
            $lab_lvl = (int)($this->db->execute_query(
                "SELECT b.buildinglevel
                 FROM kingdom_alchemy a
                 JOIN buildings b ON b.kingdomid = a.kingdom_id AND b.buildingid = ?
                 WHERE a.kingdom_id = ? AND a.input_amount > 0 AND a.input_resource != -1
                 LIMIT 1",
                [BuildingTypes::BUILDING_ALCHEMY_LAB, $current_kid]
            )->fetch_column() ?? 0);

            if ($lab_lvl > 0) {
                new Alchemy()->process_kingdom($current_kid, $lab_lvl);
            }
        }

        $now = time();

        $time_actions_buildings = implode(',', [
            ActionTypes::ACTION_BUILD_BUILDING,
            ActionTypes::ACTION_RESEARCH_TECH,
            ActionTypes::ACTION_SMITHY_UPGRADE,
            ActionTypes::ACTION_FORTRESS_BUILD_BUILDING,
            ActionTypes::ACTION_FORTRESS_RESEARCH_TECH,
            ActionTypes::ACTION_FORTRESS_SMITHY_UPGRADE
        ]);

        $time_actions_movements = implode(',', [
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

        $due_condition = "
            (
                (e.actionid IN ($time_actions_buildings) AND e.buildingtime <= ?)
                OR (e.actionid IN ($time_actions_movements) AND e.arrivaltime <= ?)
                OR (e.actionid IN (
                    " . ActionTypes::ACTION_BUILD_TROOPS . ",
                    " . ActionTypes::ACTION_UPGRADE_TROOPS . ",
                    " . ActionTypes::ACTION_FORTRESS_BUILD_TROOPS . ",
                    " . ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS . "
                ))
            )
        ";
        $branches = [
            "SELECT e.* FROM events e WHERE e.userid = ? AND $due_condition",
            "SELECT e.* FROM events e JOIN kingdoms k ON e.targetid = k.id WHERE k.userid = ? AND e.userid != ? AND $due_condition",
            "SELECT e.* FROM events e WHERE e.targetid = " . MapFieldTypes::MAP_FIELD_MINE . " AND e.userid != ? AND $due_condition AND EXISTS (
                SELECT 1 FROM mines mn JOIN mine_stationed_troops mst ON mn.id = mst.mine_id
                WHERE mn.mapx = e.targetx AND mn.mapy = e.targety AND mst.user_id = ?
            )"
        ];
        $params = [
            $uid, $now, $now,
            $uid, $uid, $now, $now,
            $uid, $now, $now, $uid
        ];

        $gid = $this->user->get_user_guild_id();
        if ($gid > 0) {
            $branches[] = "SELECT e.* FROM events e WHERE e.guild_id = ? AND e.userid != ? AND $due_condition";
            array_push($params, $gid, $uid, $now, $now);

            $branches[] = "SELECT e.* FROM events e
                   JOIN guild_fortresses gf ON e.targetid = gf.id
                   WHERE gf.guild_id = ?
                     AND e.actionid = " . ActionTypes::ACTION_FORTRESS_SEND_TROOPS . "
                     AND e.arrivaltime <= ?";
            array_push($params, $gid, $now);
        }

        $query = implode(" UNION ALL ", $branches);
        $result = $this->db->execute_query($query, $params);

        foreach ($result as $row) {
            $is_due = false;

            if (in_array((int)$row["actionid"], [
                    ActionTypes::ACTION_BUILD_BUILDING,
                    ActionTypes::ACTION_RESEARCH_TECH,
                    ActionTypes::ACTION_SMITHY_UPGRADE,
                    ActionTypes::ACTION_FORTRESS_BUILD_BUILDING,
                    ActionTypes::ACTION_FORTRESS_RESEARCH_TECH,
                    ActionTypes::ACTION_FORTRESS_SMITHY_UPGRADE
                ], true) && $row["buildingtime"] <= $now) $is_due = true;

            if (in_array((int)$row["actionid"], [
                ActionTypes::ACTION_BUILD_TROOPS,
                ActionTypes::ACTION_UPGRADE_TROOPS,
                ActionTypes::ACTION_FORTRESS_BUILD_TROOPS,
                ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS
            ], true)) {
                if ((int)$row["buildingtime"] > 0) {
                    $unit_duration = ($row["recruittime"] - $row["buildingtime"]) / max(1, (int)$row["soldiergoal"]);
                    if ($now >= ($row["buildingtime"] + $unit_duration)) $is_due = true;
                } else {
                    $is_due = true; // Fallback
                }
            }

            if (in_array((int)$row["actionid"], [
                    ActionTypes::ACTION_SEND_TROOPS,
                    ActionTypes::ACTION_RETURN_TROOPS,
                    ActionTypes::ACTION_RECEIVE_RESOURCES,
                    ActionTypes::ACTION_RETURN_RESOURCES,
                    ActionTypes::ACTION_STATION_TROOPS,
                    ActionTypes::ACTION_SUPPORT_RETURN,
                    ActionTypes::ACTION_FORTRESS_SEND_TROOPS,
                    ActionTypes::ACTION_FORTRESS_RETURN_TROOPS,
                    ActionTypes::ACTION_FORTRESS_RECEIVE_RESOURCES
                ], true) && $row["arrivaltime"] <= $now) {
                $is_due = true;
            }

            if (!$is_due) continue;

            if ($row["is_processing"] > 0 && ($now - $row["is_processing"]) < EVENT_LOCK_TIMEOUT_SECONDS) {
                continue;
            }

            $this->db->execute_query(
                "UPDATE events SET is_processing = ? WHERE eventid = ? AND (is_processing = 0 OR is_processing < ?)",
                [$now, $row["eventid"], ($now - EVENT_LOCK_TIMEOUT_SECONDS)]
            );

            if ($this->db->affected_rows === 1) {
                $max_retries = 3;

                for ($attempt = 1; $attempt <= $max_retries; $attempt++) {
                    try {
                        $this->db->begin_transaction();
                        $this->handle_event($row);
                        $this->db->commit();
                        break;
                    } catch (Throwable $t) {
                        $this->db->rollback();

                        // Check if it's a concurrency or deadlock error
                        $error_code = ($t instanceof mysqli_sql_exception) ? $t->getCode() : 0;
                        $is_lock_conflict = in_array($error_code, [1213, 1205, 1020])
                            || str_contains($t->getMessage(), "Deadlock")
                            || str_contains($t->getMessage(), "try restarting transaction")
                            || str_contains($t->getMessage(), "Record has changed");

                        // If there is a lock conflict, and we still have retries: sleep & retry
                        if ($is_lock_conflict && $attempt < $max_retries) {
                            usleep(mt_rand(30000, 50000)); // wait 30-50ms
                            continue;
                        }

                        // Real code error OR after 3 failed retries: logging & cancel
                        $this->db->execute_query("UPDATE events SET is_processing = 0 WHERE eventid = ?", [$row["eventid"]]);
                        $action_name = $this->get_action_name((int)$row["actionid"]);
                        $event_data = json_encode($row, JSON_UNESCAPED_UNICODE);

                        Logger::get_instance()->error(sprintf(
                            "Event ID %d crashed (Versuch %d/%d): Action: %s | User: %d | Error (%d): %s | Data: %s",
                            $row["eventid"], $attempt, $max_retries, $action_name, $row["userid"], $error_code, $t->getMessage(), $event_data
                        ));
                        break;
                    }
                }
            }
        }
    }

    public static function calculate_mine_progress(float $work_done, float $work_total, float $current_atk,
                                                   int   $last_update = 0, ?int  $now = null): array
    {
        $res = EconomyFormulas::calculate_work_progress(
            $work_done,
            $work_total,
            $current_atk,
            MINE_WORK_RATE_FACTOR,
            MINE_MIN_DURATION_SECONDS,
            null,
            $last_update,
            $now
        );
        $res["mined_ratio"] = $res["progress_ratio"];
        unset($res["progress_ratio"]);
        return $res;
    }

    public static function sync_mine_progress(array  $mine, ?int   $now = null, ?float $current_atk = null,
                                              bool   $update_mine_row = true): array
    {
        $db = Database::get_instance()->get_connection();
        $now = $now ?? time();
        $mine_id = (int)$mine["id"];
        $raw_last_update = (int)($mine["last_update"] ?? 0);
        $last_update = ($raw_last_update > 0) ? $raw_last_update : $now;
        $elapsed = max(0, $now - $last_update);

        if ($current_atk === null) {
            $current_atk = ($elapsed > 0)
                ? (float)$db->execute_query(
                    "SELECT IFNULL(SUM(soldiercount * unit_atk), 0) FROM mine_stationed_troops WHERE mine_id = ?",
                    [$mine_id]
                )->fetch_column()
                : 0.0;
        }

        $progress = self::calculate_mine_progress(
            (float)$mine["work_done"],
            (float)$mine["work_total"],
            $current_atk,
            $last_update,
            $now
        );

        if ($progress["work_delta"] > 0 && $current_atk > 0) {
            $db->execute_query("
                UPDATE mine_stationed_troops
                SET work_contributed = work_contributed + (? * ((soldiercount * unit_atk) / ?))
                WHERE mine_id = ?
            ", [$progress["work_delta"], $current_atk, $mine_id]);

            if ($update_mine_row) {
                $db->execute_query(
                    "UPDATE mines SET work_done = ?, last_update = ? WHERE id = ?",
                    [$progress["work_done"], $now, $mine_id]
                );
            }
        } else if ($update_mine_row && $raw_last_update === 0) {
            $db->execute_query("UPDATE mines SET last_update = ? WHERE id = ?", [$now, $mine_id]);
        }

        $progress["current_atk"] = $current_atk;
        return $progress;
    }

    public function process_mines(?int $user_id = null): void
    {
        $now = time();
        $mine_id_filter = null;

        if ($user_id !== null && $user_id > 0) {
            $has_mine_activity = $this->db->execute_query("
                SELECT 1 FROM mine_stationed_troops WHERE user_id = ?
                UNION ALL
                SELECT 1 FROM events WHERE userid = ? AND targetid = " . MapFieldTypes::MAP_FIELD_MINE . " AND actionid = " . ActionTypes::ACTION_SEND_TROOPS . "
                LIMIT 1
            ", [$user_id, $user_id])->fetch_column();

            if (!$has_mine_activity) {
                return;
            }

            $gid = (int)$this->db->execute_query("SELECT guildid FROM users WHERE id = ?", [$user_id])->fetch_column();

            $filter_sql = "
                SELECT DISTINCT mn.id 
                FROM mines mn
                LEFT JOIN mine_stationed_troops mst ON mn.id = mst.mine_id
                LEFT JOIN events e ON e.targetid = " . MapFieldTypes::MAP_FIELD_MINE . " 
                    AND e.targetx = mn.mapx AND e.targety = mn.mapy 
                    AND e.actionid = " . ActionTypes::ACTION_SEND_TROOPS . "
                WHERE mst.user_id = ?
                   OR mn.claimed_user_id = ?
                   OR e.userid = ?
            ";
            $params = [$user_id, $user_id, $user_id];

            if ($gid > 0) {
                $filter_sql .= " OR mn.claimed_guild_id = ? OR mst.user_id IN (SELECT id FROM users WHERE guildid = ?)";
                $params[] = $gid;
                $params[] = $gid;
            }

            $res_ids = $this->db->execute_query($filter_sql, $params);
            $mine_id_filter = array_column($res_ids->fetch_all(MYSQLI_ASSOC), "id");

            if (empty($mine_id_filter)) {
                return;
            }
        }

        // Check empty, expired mines
        if ($mine_id_filter === null) {
            $this->db->execute_query("DELETE FROM mines WHERE expires_at <= ? AND id NOT IN (SELECT DISTINCT mine_id FROM mine_stationed_troops)", [$now]);
        } else {
            $placeholders = implode(',', array_fill(0, count($mine_id_filter), '?'));
            $this->db->execute_query("DELETE FROM mines WHERE id IN ($placeholders) AND expires_at <= ? AND id NOT IN (SELECT DISTINCT mine_id FROM mine_stationed_troops)", array_merge($mine_id_filter, [$now]));
        }

        // Get active mines
        if ($mine_id_filter === null) {
            $active_mines = $this->db->query("
                SELECT m.*, IFNULL(SUM(mst.soldiercount * mst.unit_atk), 0) AS current_atk 
                FROM mines m 
                JOIN mine_stationed_troops mst ON m.id = mst.mine_id 
                GROUP BY m.id
            ");
        } else {
            $placeholders = implode(',', array_fill(0, count($mine_id_filter), '?'));
            $active_mines = $this->db->execute_query("
                SELECT m.*, IFNULL(SUM(mst.soldiercount * mst.unit_atk), 0) AS current_atk 
                FROM mines m 
                JOIN mine_stationed_troops mst ON m.id = mst.mine_id 
                WHERE m.id IN ($placeholders)
                GROUP BY m.id
            ", $mine_id_filter);
        }

        while ($m = $active_mines->fetch_assoc()) {
            $progress = self::sync_mine_progress($m, $now, (float)$m["current_atk"]);
            $work_total = $progress["work_total"];
            $new_work_done = $progress["work_done"];
            $is_completed = $progress["is_completed"];
            $is_expired = ((int)$m["expires_at"] <= $now);

            if ($is_expired && !$is_completed) {
                $res_in_time = $this->db->execute_query("
                    SELECT e.* 
                    FROM events e
                    WHERE e.targetid = ? 
                      AND e.targetx = ? 
                      AND e.targety = ? 
                      AND e.actionid = ?
                      AND e.arrivaltime <= ?
                    ORDER BY e.arrivaltime
                ", [
                    MapFieldTypes::MAP_FIELD_MINE,
                    (int)$m["mapx"],
                    (int)$m["mapy"],
                    ActionTypes::ACTION_SEND_TROOPS,
                    (int)$m["expires_at"]
                ]);

                $processed_any_arrival = false;
                while ($inc_event = $res_in_time->fetch_assoc()) {
                    try {
                        $this->handle_combat($inc_event);
                        $processed_any_arrival = true;
                    } catch (Throwable $t) {
                        Logger::get_instance()->error("Fehler beim verspäteten Minen-Eintreffen (Event {$inc_event["eventid"]}): " . $t->getMessage());
                    }
                }

                if ($processed_any_arrival) {
                    $refreshed_m = $this->db->execute_query("SELECT * FROM mines WHERE id = ?", [$m["id"]])->fetch_assoc();
                    if ($refreshed_m) {
                        $m = array_merge($m, $refreshed_m);
                    }
                }
            }

            if ($is_completed || $is_expired) {
                $participants = $this->db->execute_query("
                    SELECT user_id, kingdom_id, SUM(work_contributed) as my_work 
                    FROM mine_stationed_troops 
                    WHERE mine_id = ? 
                    GROUP BY user_id, kingdom_id
                ", [$m["id"]])->fetch_all(MYSQLI_ASSOC);

                $total_participant_work = (float)array_sum(array_column($participants, "my_work"));
                $num_participants = count($participants);

                $completion_ratio = min(1.0, $new_work_done / $work_total);
                $total_stone = (int)floor($m["stone"] * $completion_ratio);
                $total_gold = (int)floor($m["gold"] * $completion_ratio);
                $total_coal = (int)floor($m["coal"] * $completion_ratio);
                $total_iron = (int)floor($m["iron"] * $completion_ratio);
                $total_sapphire = (int)floor($m["sapphire"] * $completion_ratio);
                $total_diamond = (int)floor($m["diamond"] * $completion_ratio);

                $rem_stone = $total_stone;
                $rem_gold = $total_gold;
                $rem_coal = $total_coal;
                $rem_iron = $total_iron;
                $rem_sapphire = $total_sapphire;
                $rem_diamond = $total_diamond;

                $event_name = $is_completed ? "Minen-Ertrag" : "Minen-Ablauf";

                foreach ($participants as $idx => $p) {
                    $is_last = ($idx === $num_participants - 1);
                    if ($total_participant_work > 0) {
                        $share = (float)$p["my_work"] / $total_participant_work;
                    } else {
                        $share = 1.0 / max(1, $num_participants);
                    }

                    if ($is_last) {
                        $p_stone = $rem_stone;
                        $p_gold = $rem_gold;
                        $p_coal = $rem_coal;
                        $p_iron = $rem_iron;
                        $p_sapphire = $rem_sapphire;
                        $p_diamond = $rem_diamond;
                    } else {
                        $p_stone = (int)floor($total_stone * $share);
                        $p_gold = (int)floor($total_gold * $share);
                        $p_coal = (int)floor($total_coal * $share);
                        $p_iron = (int)floor($total_iron * $share);
                        $p_sapphire = (int)floor($total_sapphire * $share);
                        $p_diamond = (int)floor($total_diamond * $share);

                        $rem_stone -= $p_stone;
                        $rem_gold -= $p_gold;
                        $rem_coal -= $p_coal;
                        $rem_iron -= $p_iron;
                        $rem_sapphire -= $p_sapphire;
                        $rem_diamond -= $p_diamond;
                    }

                    $res_k = $this->db->execute_query("SELECT mapx, mapy FROM kingdoms WHERE id = ?", [$p["kingdom_id"]])->fetch_assoc();
                    $kx = (int)($res_k["mapx"] ?? 1);
                    $ky = (int)($res_k["mapy"] ?? 1);

                    $map_helper = new Map(new User((int)$p["user_id"], ""));
                    $travel_time = $map_helper->get_arrival_time($kx, $ky, (int)$m["mapx"], (int)$m["mapy"], (int)$p["kingdom_id"], MapFieldTypes::MAP_FIELD_MINE);

                    $this->db->execute_query("
                        INSERT INTO events (actionid, userid, kingdomid, targetid, targetx, targety, arrivaltime, buildingtime, 
                                            loot_food, loot_wood, loot_stone, loot_gold, loot_coal, loot_iron, loot_sapphire, loot_diamond, buildingname)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, ?, ?, ?)
                    ", [
                        ActionTypes::ACTION_RETURN_TROOPS,
                        $p["user_id"],
                        $p["kingdom_id"],
                        MapFieldTypes::MAP_FIELD_MINE,
                        $m["mapx"],
                        $m["mapy"],
                        $now + $travel_time,
                        $now,
                        $p_stone,
                        $p_gold,
                        $p_coal,
                        $p_iron,
                        $p_sapphire,
                        $p_diamond,
                        $event_name
                    ]);

                    $return_eid = $this->db->insert_id;

                    $troops = $this->db->execute_query("
                        SELECT soldier_id, SUM(soldiercount) as soldiercount 
                        FROM mine_stationed_troops 
                        WHERE mine_id = ? AND user_id = ? AND kingdom_id = ?
                        GROUP BY soldier_id
                    ", [$m["id"], $p["user_id"], $p["kingdom_id"]]);

                    $insert_troops = [];
                    while ($t = $troops->fetch_assoc()) {
                        $sid = (int)$t["soldier_id"];
                        $scnt = (int)$t["soldiercount"];
                        $insert_troops[] = "($return_eid, $sid, $scnt, $scnt, " . (int)$p["kingdom_id"] . ")";
                    }
                    if (!empty($insert_troops)) {
                        $this->db->query("INSERT INTO sent_troops (eventid, soldierid, soldiercount, initial_count, source_kingdom_id) VALUES " . implode(',', $insert_troops));
                    }

                    $k_name = $this->db->execute_query("SELECT kingdomname FROM kingdoms WHERE id = ?", [$p["kingdom_id"]])->fetch_column() ?: "Dein Königreich";
                    $status_text = $is_completed ? "vollständig abgebaut" : "abgelaufen und geräumt";
                    send_user_push(
                        (int)$p["user_id"],
                        "⛏️ Mine geräumt: $k_name",
                        "Die Erzmine bei ({$m['mapx']}:{$m['mapy']}) ist $status_text. Deine Truppen treten mit ihrer Beute den Rückmarsch an.",
                        "troops",
                        "overview.php"
                    );

                    if ($is_completed) {
                        Stats::update_player_stat((int)$p["user_id"], "mines_depleted");
                    }
                }

                $res_incoming = $this->db->execute_query("
                    SELECT e.*, u.username, k.kingdomname 
                    FROM events e
                    JOIN users u ON e.userid = u.id
                    JOIN kingdoms k ON e.kingdomid = k.id
                    WHERE e.targetid = ? 
                      AND e.targetx = ? 
                      AND e.targety = ? 
                      AND e.actionid = ?
                ", [
                    MapFieldTypes::MAP_FIELD_MINE,
                    (int)$m["mapx"],
                    (int)$m["mapy"],
                    ActionTypes::ACTION_SEND_TROOPS
                ]);

                while ($inc = $res_incoming->fetch_assoc()) {
                    $event_id = (int)$inc["eventid"];
                    $incoming_uid = (int)$inc["userid"];
                    $already_marched = max(5, $now - (int)$inc["buildingtime"]);
                    $new_arrival = $now + $already_marched;

                    $this->db->execute_query("
                        UPDATE events 
                        SET actionid = ?, 
                            arrivaltime = ?, 
                            buildingtime = ?, 
                            buildingname = 'Mine erschöpft', 
                            is_processing = 0 
                        WHERE eventid = ?
                    ", [
                        ActionTypes::ACTION_RETURN_TROOPS,
                        $new_arrival,
                        $now,
                        $event_id
                    ]);

                    $units_res = $this->db->execute_query("
                        SELECT soldierid, soldiercount FROM sent_troops WHERE eventid = ?
                    ", [$event_id]);
                    $units_data = [];
                    while ($u = $units_res->fetch_assoc()) {
                        $units_data[] = [
                            "id" => (int)$u["soldierid"],
                            "count" => (int)$u["soldiercount"]
                        ];
                    }

                    $mine_turnback_json = [
                        "template" => "mine_depleted_early_return",
                        "target_x" => (int)$m["mapx"],
                        "target_y" => (int)$m["mapy"],
                        "home_name" => $inc["kingdomname"],
                        "units" => $units_data
                    ];
                    Messages::send_server_message($incoming_uid, $inc["username"], MessageCategories::CATEGORY_PVP, $mine_turnback_json);

                    send_user_push(
                        $incoming_uid,
                        "⛏️ Mine erschöpft: Truppen kehren um",
                        "Die Erzmine bei ({$m['mapx']}:{$m['mapy']}) ist weg. Deine Truppen kehren um.",
                        "troops",
                        "overview.php"
                    );
                }

                $this->db->execute_query("DELETE FROM mine_stationed_troops WHERE mine_id = ?", [$m["id"]]);
                $this->db->execute_query("DELETE FROM mines WHERE id = ?", [$m["id"]]);
                $this->db->execute_query("UPDATE map SET kingdomid = -1 WHERE mapx = ? AND mapy = ?", [$m["mapx"], $m["mapy"]]);

                $log_action = $is_completed ? "MINE_DEPLETED" : "MINE_EXPIRED";
                Logger::get_instance()->log_game("ECONOMY", $log_action, [
                    "mine_id" => $m["id"],
                    "coords" => "{$m['mapx']}:{$m['mapy']}",
                    "level" => $m["level"],
                    "completion_percent" => round($completion_ratio * 100, 1)
                ]);
            }
        }
    }

    public function handle_combat(array $row): void
    {
        $target_id = (int)$row["targetid"];
        $attacker_id = (int)$row["userid"];

        $res_atk = $this->db->execute_query("SELECT username FROM users WHERE id = ?", [$attacker_id]);
        $atk_data = $res_atk->fetch_assoc();
        $attacker_name = $atk_data["username"] ?? "Unbekannt";
        $attacker_user_obj = new User($attacker_id, $attacker_name, (int)$row["kingdomid"]);

        $home_kingdom = new Kingdom($row["kingdomid"]);
        $return_time = (int)($row["arrivaltime"] - $row["buildingtime"]);

        // Check for troop composition
        $res = $this->db->execute_query(
            "SELECT soldierid, soldiercount FROM sent_troops WHERE eventid = ?",
            [$row["eventid"]]
        );

        $combat_units = 0;
        $scout_count = 0;
        $thief_count = 0;
        while ($st = $res->fetch_assoc()) {
            $sid = (int)$st["soldierid"];

            if ($sid === Soldiers::SOLDIER_SCOUT) {
                $scout_count = (int)$st["soldiercount"];
            } else if ($sid === Soldiers::SOLDIER_THIEF) {
                $thief_count = (int)$st["soldiercount"];
            } else {
                $combat_units += (int)$st["soldiercount"];
            }
        }

        $is_pure_spy = ($combat_units === 0 && $thief_count === 0 && $scout_count > 0);
        $is_pure_thief = ($combat_units === 0 && $scout_count === 0 && $thief_count > 0);

        if ($target_id > 0) {
            $check = $this->db->execute_query("SELECT id FROM kingdoms WHERE id = ?", [$target_id]);

            if ($check->num_rows === 0) {
                $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, targetid = -1, is_processing = 0 WHERE eventid = ?",
                    [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $row["eventid"]]);

                $target_lost_json = [
                    "template" => "target_lost"
                ];
                Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $target_lost_json);
                return;
            }
        }

        if ($target_id == MapFieldTypes::MAP_FIELD_GUILD_FORTRESS) {
            $this->handle_fortress_arrival($row, $attacker_user_obj, $home_kingdom, $return_time);
            return;
        }

        if ($target_id === MapFieldTypes::MAP_FIELD_GIFT) {
            $this->handle_gift_collection($row);
            return;
        }

        if ($target_id == MapFieldTypes::MAP_FIELD_WORLD_EVENT) {
            $world_event_manager = new WorldEvent();
            $active_event = $world_event_manager->get_active_event();

            if ($active_event) {
                $raw_damage = 0;
                $report_units = [];
                $damage_per_kingdom = [];

                $res_troops = $this->db->execute_query("
                    SELECT st.soldierid, st.soldiercount, st.source_kingdom_id, sl.attack, sl.category
                    FROM sent_troops st 
                    JOIN soldier_list sl ON st.soldierid = sl.id 
                    WHERE st.eventid = ?",
                    [$row["eventid"]]
                );

                $kingdom_cache = [];

                while ($t = $res_troops->fetch_assoc()) {
                    $src_kid = (int)$t["source_kingdom_id"];

                    if (!isset($kingdom_cache[$src_kid])) {
                        $kingdom_cache[$src_kid] = new Kingdom($src_kid)->get_combat_modifiers();
                    }

                    $unit_stats = CombatEngine::calculate_unit_stats(
                        (int)$t["attack"],
                        0,
                        (int)$t["category"],
                        $kingdom_cache[$src_kid]
                    );
                    $unit_damage = ($unit_stats["atk"] * (int)$t["soldiercount"]);
                    $raw_damage += $unit_damage;

                    $damage_per_kingdom[$src_kid] = ($damage_per_kingdom[$src_kid] ?? 0) + $unit_damage;

                    $s_id = (int)$t["soldierid"];
                    if (!isset($report_units[$s_id])) {
                        $report_units[$s_id] = [
                            "id" => $s_id,
                            "count" => 0
                        ];
                    }

                    $report_units[$s_id]["count"] += (int)$t["soldiercount"];
                }

                $event_type = $active_event["event_type"] ?? "BOSS_HP";
                $target_kid = (int)$row["kingdomid"];

                if ($event_type === "BOSS_HP" && !empty($damage_per_kingdom)) {
                    arsort($damage_per_kingdom);
                    $target_kid = array_key_first($damage_per_kingdom);
                }

                $result_dmg = $world_event_manager->record_damage($active_event["id"], $attacker_id, $raw_damage, $active_event["event_type"], $target_kid);

                $pool = $world_event_manager->get_monster_pool();
                $monster = $pool[$active_event["monster_index"]];
                $event_title = ($active_event["event_type"] === "BOSS_HP") ? "Schlacht gegen " . $monster["name"] : "Angriff auf das Zentrum";

                if ($result_dmg == -1 || $result_dmg == -2) {
                    $event_json = [
                        "template" => "world_event_missed",
                        "status" => ($result_dmg == -1) ? "boss_dead" : "no_attempts",
                        "event_title" => $event_title,
                        "units" => array_values($report_units)
                    ];
                    Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVE, $event_json);
                } else {
                    // Successful Attack
                    Logger::get_instance()->log_game("COMBAT", "WORLD_EVENT_ATTACK", [
                        "event_id" => $active_event["id"],
                        "event_type" => $active_event["event_type"],
                        "damage_caused" => $result_dmg,
                        "is_boss_kill" => ($active_event["event_type"] === "BOSS_HP" && $result_dmg >= $active_event["current_hp"]),
                        "troops" => array_values($report_units)
                    ], (int)$row["kingdomid"]);
                }
            } else {
                $no_event_json = [
                    "template" => "world_event_missed",
                    "status" => "no_event",
                    "event_title" => "Event-Bericht",
                    "units" => []
                ];
                Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVE, $no_event_json);
            }

            $duration = $world_event_manager->get_current_duration();
            $event_type = $active_event["event_type"] ?? "BOSS_HP";

            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, buildingname = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $duration, $event_type, $row["eventid"]]);

            return;
        }

        if ($target_id == MapFieldTypes::MAP_FIELD_MINE) {
            $tx = (int)$row["targetx"];
            $ty = (int)$row["targety"];
            $event_id = (int)$row["eventid"];

            if ($is_pure_spy) {
                $this->process_mine_spy_mission($row, $scout_count, $attacker_user_obj, $return_time);
                return;
            }

            $mine = $this->db->execute_query("SELECT * FROM mines WHERE mapx = ? AND mapy = ? FOR UPDATE", [$tx, $ty])->fetch_assoc();

            if (!$mine || ($mine["expires_at"] > 0 && (int)$row["arrivaltime"] > (int)$mine["expires_at"])) {
                $empty_mine_json = [
                    "template" => "mine_depleted",
                    "target_x" => $tx,
                    "target_y" => $ty
                ];
                Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $empty_mine_json);

                $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                    [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]);
                return;
            }

            $mine_id = (int)$mine["id"];
            $attacker_guild_id = $attacker_user_obj->get_user_guild_id();
            $now = time();

            $defenders = $this->db->execute_query("
                SELECT mst.*, u.username, u.guildid, k.kingdomname, sl.attack, sl.defense, IFNULL(sl.category, 0) AS category
                FROM mine_stationed_troops mst
                JOIN users u ON mst.user_id = u.id
                JOIN kingdoms k ON mst.kingdom_id = k.id
                JOIN soldier_list sl ON mst.soldier_id = sl.id
                WHERE mst.mine_id = ?
            ", [$mine_id])->fetch_all(MYSQLI_ASSOC);

            $is_mine_empty = empty($defenders);

            $claimed_gid = (int)($mine["claimed_guild_id"] ?? 0);

            $occupants_share_guild = false;
            if (!$is_mine_empty && $attacker_guild_id > 0) {
                $occupants_share_guild = true;

                foreach ($defenders as $d) {
                    if ((int)$d["guildid"] !== $attacker_guild_id) {
                        $occupants_share_guild = false;
                        break;
                    }
                }
            }

            $same_guild = (!$is_mine_empty && $attacker_guild_id > 0 && ($claimed_gid === $attacker_guild_id || $occupants_share_guild));
            $same_user = (!$is_mine_empty && (int)$mine["claimed_user_id"] === $attacker_id);

            if ($same_guild && $claimed_gid !== $attacker_guild_id) {
                $this->db->execute_query("UPDATE mines SET claimed_guild_id = ? WHERE id = ?", [$attacker_guild_id, $mine_id]);
            }

            // PEACEFUL ARRIVAL
            if ($is_mine_empty || $same_guild || $same_user) {
                $max_capacity = (int)$mine["max_troops"];

                $current_troops_count = (int)$this->db->execute_query(
                    "SELECT IFNULL(SUM(soldiercount), 0) FROM mine_stationed_troops WHERE mine_id = ?",
                    [$mine_id]
                )->fetch_column();

                $free_space = max(0, $max_capacity - $current_troops_count);

                $res_sent = $this->db->execute_query("
                    SELECT st.soldierid, st.soldiercount, sl.attack 
                    FROM sent_troops st 
                    JOIN soldier_list sl ON st.soldierid = sl.id 
                    WHERE st.eventid = ?", [$event_id]
                );
                $incoming_troops = $res_sent->fetch_all(MYSQLI_ASSOC);

                $src_k = new Kingdom((int)$row["kingdomid"]);
                $src_kname = $src_k->get_kingdom_name();
                $sx = $src_k->get_kingdom_map_x();
                $sy = $src_k->get_kingdom_map_y();

                if ($free_space <= 0 && !$is_mine_empty) {
                    $this->db->execute_query(
                        "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                        [ActionTypes::ACTION_RETURN_TROOPS, $now + $return_time, $event_id]
                    );

                    $units_data = [];
                    foreach ($incoming_troops as $u) {
                        $units_data[] = [
                            "id" => (int)$u["soldierid"],
                            "count" => (int)$u["soldiercount"]
                        ];
                    }

                    $full_json = [
                        "template" => "mine_station_result",
                        "status" => "full",
                        "target_x" => $tx,
                        "target_y" => $ty,
                        "src_kname" => $src_kname,
                        "max_capacity" => $max_capacity,
                        "units" => $units_data
                    ];

                    Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $full_json);

                    send_user_push(
                        $attacker_id,
                        "⛏️ Mine voll!",
                        "Deine Truppen konnten die Mine bei ($tx:$ty) nicht betreten, da sie voll ist.",
                        "troops",
                        "overview.php"
                    );

                    return;
                }

                $troops_to_station = [];
                $troops_to_return = [];
                $remaining_slots = $free_space;

                foreach ($incoming_troops as $t) {
                    $cnt = (int)$t["soldiercount"];
                    $sid = (int)$t["soldierid"];
                    $atk = (int)$t["attack"];

                    if ($remaining_slots > 0) {
                        $take = min($cnt, $remaining_slots);
                        $overflow = $cnt - $take;

                        $troops_to_station[] = [
                            "soldierid" => $sid,
                            "soldiercount" => $take,
                            "attack" => $atk
                        ];
                        $remaining_slots -= $take;

                        if ($overflow > 0) {
                            $troops_to_return[] = [
                                "soldierid" => $sid,
                                "soldiercount" => $overflow
                            ];
                        }
                    } else {
                        $troops_to_return[] = [
                            "soldierid" => $sid,
                            "soldiercount" => $cnt
                        ];
                    }
                }

                if (!$is_mine_empty) {
                    self::sync_mine_progress($mine, $now);
                }

                $insert_batch = [];
                foreach ($troops_to_station as $ts) {
                    $insert_batch[] = "($mine_id, $attacker_id, " . (int)$row["kingdomid"] . ", {$ts["soldierid"]}, {$ts["soldiercount"]}, {$ts["attack"]}, $now)";
                }
                if (!empty($insert_batch)) {
                    $this->db->query("INSERT INTO mine_stationed_troops (mine_id, user_id, kingdom_id, soldier_id, soldiercount, unit_atk, arrived_at) VALUES " . implode(',', $insert_batch));
                }

                if ($is_mine_empty) {
                    $this->db->execute_query(
                        "UPDATE mines SET claimed_guild_id = ?, claimed_user_id = ?, last_update = ? WHERE id = ?",
                        [$attacker_guild_id > 0 ? $attacker_guild_id : null, $attacker_id, $now, $mine_id]
                    );
                }

                $this->db->execute_query("DELETE FROM sent_troops WHERE eventid = ?", [$event_id]);
                if (empty($troops_to_return)) {
                    $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);

                    $stationed_units = [];
                    foreach ($troops_to_station as $u) {
                        $stationed_units[] = ["id" => (int)$u["soldierid"], "count" => (int)$u["soldiercount"]];
                    }

                    $started_json = [
                        "template" => "mine_station_result",
                        "status" => "started",
                        "target_x" => $tx,
                        "target_y" => $ty,
                        "src_kname" => $src_kname,
                        "src_x" => $sx,
                        "src_y" => $sy,
                        "units" => $stationed_units
                    ];

                    Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $started_json);
                } else {
                    $return_batch = [];
                    foreach ($troops_to_return as $tr) {
                        $return_batch[] = "($event_id, {$tr["soldierid"]}, {$tr["soldiercount"]}, {$tr["soldiercount"]}, " . (int)$row["kingdomid"] . ")";
                    }
                    if (!empty($return_batch)) {
                        $this->db->query("INSERT INTO sent_troops (eventid, soldierid, soldiercount, initial_count, source_kingdom_id) VALUES " . implode(',', $return_batch));
                    }

                    $this->db->execute_query(
                        "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                        [ActionTypes::ACTION_RETURN_TROOPS, $now + $return_time, $event_id]
                    );

                    $stationed_units = [];
                    foreach ($troops_to_station as $ts) {
                        $stationed_units[] = ["id" => (int)$ts["soldierid"], "count" => (int)$ts["soldiercount"]];
                    }

                    $returned_units = [];
                    foreach ($troops_to_return as $tr) {
                        $returned_units[] = ["id" => (int)$tr["soldierid"], "count" => (int)$tr["soldiercount"]];
                    }

                    $partial_json = [
                        "template" => "mine_station_result",
                        "status" => "partial",
                        "target_x" => $tx,
                        "target_y" => $ty,
                        "src_kname" => $src_kname,
                        "stationed_units" => $stationed_units,
                        "returned_units" => $returned_units
                    ];

                    Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $partial_json);
                }

                Logger::get_instance()->log_game("ECONOMY", "MINE_OCCUPY", [
                    "mine_id" => $mine_id,
                    "coords" => "$tx:$ty"
                ], (int)$row["kingdomid"]);

                return;
            }

            // BATTLE FOR THE MINE
            if ((int)$mine["level"] === 1) {
                $claimed_uid = (int)$mine["claimed_user_id"];
                $claimed_score = (int)$this->db->execute_query("SELECT score FROM users WHERE id = ?", [$claimed_uid])->fetch_column();

                if (Conquest::has_noob_protection($attacker_user_obj->get_user_score(), $claimed_score)) {
                    $this->db->execute_query(
                        "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                        [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]
                    );

                    $noob_mine_json = [
                        "template" => "mine_station_result",
                        "status" => "noob_protected",
                        "target_x" => $tx,
                        "target_y" => $ty
                    ];

                    Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $noob_mine_json);
                    return;
                }
            }

            // Attacker Boni per Kingdom
            $atk_modifiers = $home_kingdom->get_combat_modifiers();
            $res_atk_troops = $this->db->execute_query("
                SELECT st.soldierid, st.soldiercount, sl.attack, sl.defense, sl.category 
                FROM sent_troops st 
                JOIN soldier_list sl ON st.soldierid = sl.id 
                WHERE st.eventid = ?", [$event_id])->fetch_all(MYSQLI_ASSOC);

            // Troop cards and base values for Attacker
            $atk_cards = [];
            $atk_prepared = [];

            foreach ($res_atk_troops as $idx => $at) {
                $cat = (int)$at["category"];
                $unit_stats = CombatEngine::calculate_unit_stats((int)$at["attack"], (int)$at["defense"], $cat, $atk_modifiers);
                $key = "atk_" . $idx;
                $atk_prepared[] = [
                    "id" => (int)$at["soldierid"],
                    "key" => $key,
                    "count" => (int)$at["soldiercount"],
                    "category" => $cat,
                    "atk" => $unit_stats["atk"],
                    "def" => $unit_stats["def"]
                ];
                $atk_cards[$idx] = [
                    "id" => (int)$at["soldierid"],
                    "initial" => (int)$at["soldiercount"],
                    "losses" => 0,
                    "atk" => $unit_stats["atk"],
                    "def" => $unit_stats["def"]
                ];
            }

            // Troop cards and base values for Defender
            $def_cards = [];
            $def_prepared = [];
            $k_cache = [];

            foreach ($defenders as $idx => $dt) {
                $dkid = (int)$dt["kingdom_id"];

                if (!isset($k_cache[$dkid])) {
                    $k_cache[$dkid] = new Kingdom($dkid)->get_combat_modifiers();
                }

                $cat = (int)$dt["category"];
                $unit_stats = CombatEngine::calculate_unit_stats((int)$dt["attack"], (int)$dt["defense"], $cat, $k_cache[$dkid]);
                $key = "def_" . $idx;
                $def_prepared[] = [
                    "id" => (int)$dt["soldier_id"],
                    "key" => $key,
                    "count" => (int)$dt["soldiercount"],
                    "category" => $cat,
                    "atk" => $unit_stats["atk"],
                    "def" => $unit_stats["def"]
                ];
                $def_cards[$idx] = [
                    "id" => (int)$dt["soldier_id"],
                    "initial" => (int)$dt["soldiercount"],
                    "losses" => 0,
                    "atk" => $unit_stats["atk"],
                    "def" => $unit_stats["def"]
                ];
            }

            // Centralized battle calculation
            $combat_result = CombatEngine::calculate_pvp($atk_prepared, $def_prepared);

            // Fictional losses in mine battles
            foreach ($atk_cards as $idx => &$ac) {
                $ac["losses"] = $combat_result["attacker_losses"]["atk_" . $idx] ?? 0;
            }
            unset($ac);

            foreach ($def_cards as $idx => &$dc) {
                $dc["losses"] = $combat_result["defender_losses"]["def_" . $idx] ?? 0;
            }
            unset($dc);

            $attacker_wins = $combat_result["attacker_won"];

            $def_players = [];
            foreach ($defenders as $d) {
                $key = $d["username"] . " (" . $d["kingdomname"] . ")";
                $def_players[$key] = true;
            }
            $def_list = !empty($def_players) ? implode(", ", array_keys($def_players)) : "Unbekannt";

            if ($attacker_wins) {
                // ATTACKER WINS - MINE OVERTAKEN
                $def_groups = [];
                foreach ($defenders as $d) {
                    $key = $d["user_id"] . "_" . $d["kingdom_id"];
                    if (!isset($def_groups[$key])) {
                        $def_groups[$key] = ["user_id" => (int)$d["user_id"], "username" => $d["username"], "kingdom_id" => (int)$d["kingdom_id"], "troops" => []];
                    }
                    $def_groups[$key]["troops"][] = $d;
                }

                foreach ($def_groups as $dg) {
                    $res_dg_k = $this->db->execute_query("SELECT kingdomname, mapx, mapy FROM kingdoms WHERE id = ?", [$dg["kingdom_id"]])->fetch_assoc();
                    $dg_name = $res_dg_k["kingdomname"] ?? "Königreich";
                    $dg_x = (int)($res_dg_k["mapx"] ?? 1);
                    $dg_y = (int)($res_dg_k["mapy"] ?? 1);

                    $map_helper = new Map(new User((int)$dg["user_id"], ""));
                    $travel_time = $map_helper->get_arrival_time($dg_x, $dg_y, $tx, $ty, (int)$dg["kingdom_id"], MapFieldTypes::MAP_FIELD_MINE);

                    $this->db->execute_query("
                        INSERT INTO events (actionid, userid, kingdomid, targetid, targetx, targety, arrivaltime, buildingtime, loot_food, loot_wood, loot_stone, loot_gold, buildingname)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, 0, 'Minen-Vertreibung')
                    ", [ActionTypes::ACTION_RETURN_TROOPS, $dg["user_id"], $dg["kingdom_id"], MapFieldTypes::MAP_FIELD_MINE, $tx, $ty, $now + $travel_time, $now]);
                    $ret_id = $this->db->insert_id;

                    $insert_def_troops = [];
                    foreach ($dg["troops"] as $dt) {
                        $insert_def_troops[] = "($ret_id, " . (int)$dt["soldier_id"] . ", " . (int)$dt["soldiercount"] . ", " . (int)$dt["soldiercount"] . ", " . (int)$dg["kingdom_id"] . ")";
                    }
                    if (!empty($insert_def_troops)) {
                        $this->db->query("INSERT INTO sent_troops (eventid, soldierid, soldiercount, initial_count, source_kingdom_id) VALUES " . implode(',', $insert_def_troops));
                    }

                    $def_json = [
                        "template" => "mine_battle",
                        "role" => "defender",
                        "outcome" => "evicted",
                        "target_x" => $tx,
                        "target_y" => $ty,
                        "home_kname" => $dg_name,
                        "home_x" => $dg_x,
                        "home_y" => $dg_y,
                        "attacker_name" => $attacker_name,
                        "def_units" => $def_cards,
                        "atk_units" => $atk_cards
                    ];
                    Messages::send_server_message($dg["user_id"], $dg["username"], MessageCategories::CATEGORY_PVP, $def_json);

                    send_user_push(
                        (int)$dg["user_id"],
                        "⚔️ Mine verloren!",
                        "Deine Schürfer in der Erzmine bei ($tx:$ty) wurden von $attacker_name vertrieben!",
                        "combat",
                        "map.php?startx=$tx&starty=$ty"
                    );
                }

                $this->db->execute_query("DELETE FROM mine_stationed_troops WHERE mine_id = ?", [$mine_id]);
                $this->db->execute_query("
                    UPDATE mines SET 
                        claimed_guild_id = ?, claimed_user_id = ?, last_update = ? 
                    WHERE id = ?
                ", [$attacker_guild_id > 0 ? $attacker_guild_id : null, $attacker_id, $now, $mine_id]);

                $insert_atk_batch = [];
                foreach ($res_atk_troops as $at) {
                    $insert_atk_batch[] = "($mine_id, $attacker_id, " . (int)$row["kingdomid"] . ", " . (int)$at["soldierid"] . ", " . (int)$at["soldiercount"] . ", " . (int)$at["attack"] . ", $now)";
                }
                if (!empty($insert_atk_batch)) {
                    $this->db->query("INSERT INTO mine_stationed_troops (mine_id, user_id, kingdom_id, soldier_id, soldiercount, unit_atk, arrived_at) VALUES " . implode(',', $insert_atk_batch));
                }

                Stats::update_player_stat($attacker_id, "mines_captured");

                $this->db->execute_query("DELETE FROM sent_troops WHERE eventid = ?", [$event_id]);
                $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);

                $atk_json = [
                    "template" => "mine_battle",
                    "role" => "attacker",
                    "outcome" => "conquered",
                    "target_x" => $tx,
                    "target_y" => $ty,
                    "def_list" => $def_list,
                    "atk_units" => $atk_cards,
                    "def_units" => $def_cards
                ];
                Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $atk_json);

                Logger::get_instance()->log_game("COMBAT", "MINE_OVERTAKEN", [
                    "mine_id" => $mine_id,
                    "coords" => "$tx:$ty",
                    "attacker" => $attacker_name
                ], (int)$row["kingdomid"]);
            } else {
                // DEFENDER WINS
                $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                    [ActionTypes::ACTION_RETURN_TROOPS, $now + $return_time, $event_id]);

                $atk_json = [
                    "template" => "mine_battle",
                    "role" => "attacker",
                    "outcome" => "repelled",
                    "target_x" => $tx,
                    "target_y" => $ty,
                    "def_list" => $def_list,
                    "atk_units" => $atk_cards,
                    "def_units" => $def_cards
                ];
                Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $atk_json);

                $def_users = [];
                foreach ($defenders as $d) {
                    $def_users[(int)$d["user_id"]] = $d["username"];
                }

                foreach ($def_users as $duid => $dname) {
                    Stats::update_player_stat($duid, "mines_defended");

                    $def_json = [
                        "template" => "mine_battle",
                        "role" => "defender",
                        "outcome" => "defended",
                        "target_x" => $tx,
                        "target_y" => $ty,
                        "attacker_name" => $attacker_name,
                        "def_units" => $def_cards,
                        "atk_units" => $atk_cards
                    ];
                    Messages::send_server_message($duid, $dname, MessageCategories::CATEGORY_PVP, $def_json);

                    send_user_push(
                        (int)$duid,
                        "🛡️ Mine verteidigt!",
                        "Ein Angriff von $attacker_name auf deine Erzmine bei ($tx:$ty) wurde erfolgreich abgewehrt!",
                        "combat",
                        "map.php?startx=$tx&starty=$ty"
                    );
                }

                Logger::get_instance()->log_game("COMBAT", "MINE_DEFENDED", [
                    "mine_id" => $mine_id,
                    "coords" => "$tx:$ty",
                    "attacker" => $attacker_name
                ], (int)$row["kingdomid"]);
            }
            return;
        }

        if ($target_id == MapFieldTypes::MAP_FIELD_ABANDONED_KINGDOM) {
            if ($is_pure_spy) {
                $this->process_ruin_spy_mission($row, $scout_count, $attacker_user_obj, $return_time);
            } else {
                $this->process_ruin_battle($row, $home_kingdom, $attacker_user_obj, $return_time);
            }
            return;
        }

        if ($target_id == MapFieldTypes::MAP_FIELD_MONSTER_CAMP) {
            if ($is_pure_spy) {
                $this->process_monster_spy_mission($row, $scout_count, $attacker_user_obj, $return_time);
            } else {
                $this->process_monster_battle($row, $home_kingdom, $attacker_user_obj, $return_time);
            }
            return;
        }

        if ($target_id == MapFieldTypes::MAP_FIELD_RESOURCE_TILE) {
            if ($is_pure_spy) {
                $this->process_resource_spy_mission($row, $scout_count, $attacker_user_obj, $return_time);
            } else {
                $this->handle_raider_plunder($row, $attacker_user_obj);
            }
            return;
        }

        if ($target_id == MapFieldTypes::MAP_FIELD_EMPTY) {
            $this->process_empty_field_conquest($row, $attacker_user_obj);

            // Troop return
            $res_check = $this->db->execute_query("SELECT COUNT(*) FROM sent_troops WHERE eventid = ?", [$row["eventid"]]);
            if ($res_check->fetch_row()[0] > 0) {
                $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                    [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $row["eventid"]]);
            } else {
                $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);
            }
            return;
        }

        $enemy_kingdom = new Kingdom($target_id);

        // User only sent spies to scout
        if ($is_pure_spy && $attacker_id != $enemy_kingdom->get_kingdom_owner_id()) {
            $this->process_spy_mission($row, $scout_count, $home_kingdom, $enemy_kingdom, $attacker_user_obj, $return_time);
            return;
        }

        // User only sent thiefs
        if ($is_pure_thief && $attacker_id != $enemy_kingdom->get_kingdom_owner_id()) {
            $this->process_thief_mission($row, $thief_count, $home_kingdom, $enemy_kingdom, $attacker_user_obj, $return_time);
            return;
        }

        $conquest = new Conquest();
        $conquest->set_event_id($row["eventid"]);
        $conquest->fetch_sent_troops();
        $conquest->initialize_soldier_types();
        $current_owner_id = $enemy_kingdom->get_kingdom_owner_id();

        if ($attacker_id == $current_owner_id) {
            $conquest->set_initial_soldiers();
            $stationed_units = [];
            foreach ($conquest->get_initial_soldiers_detailed() as $sid => $cnt) {
                $stationed_units[] = ["id" => $sid, "count" => $cnt];
            }
            $conquest->set_target_id($row["targetid"]);
            $conquest->deploy_soldiers_to_kingdom();

            $reinforce_json = [
                "template" => "reinforce_self",
                "target_name" => $enemy_kingdom->get_kingdom_name(),
                "target_x" => (int)$row["targetx"],
                "target_y" => (int)$row["targety"],
                "units" => $stationed_units
            ];

            Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $reinforce_json);
        } else {
            $this->process_battle($row, $conquest, $home_kingdom, $enemy_kingdom, $attacker_user_obj, $return_time);
        }
    }

    private function process_mine_spy_mission(array $row, int $atk_scouts, User $attacker_user, int $return_time): void
    {
        $attacker_id = $attacker_user->get_user_id();
        $attacker_name = $attacker_user->get_user_name();
        $tx = (int)$row["targetx"];
        $ty = (int)$row["targety"];
        $event_id = (int)$row["eventid"];

        $mine = $this->db->execute_query("SELECT * FROM mines WHERE mapx = ? AND mapy = ?", [$tx, $ty])->fetch_assoc();

        if (!$mine) {
            $empty_mine_json = [
                "template" => "mine_depleted",
                "target_x" => $tx,
                "target_y" => $ty
            ];
            Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $empty_mine_json);

            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]);
            return;
        }

        $mine_id = (int)$mine["id"];
        $now = time();

        // Sync live mining status
        $progress = self::sync_mine_progress($mine, $now);

        // Calculate remaining loot
        $remaining_ratio = max(0.0, 1.0 - $progress["mined_ratio"]);

        // Get stationed troops
        $defenders = $this->db->execute_query("
            SELECT mst.*, u.username, u.guildid
            FROM mine_stationed_troops mst
            JOIN users u ON mst.user_id = u.id
            WHERE mst.mine_id = ?
        ", [$mine_id])->fetch_all(MYSQLI_ASSOC);

        // Calculate scout losses
        $losses = 0;
        if (!empty($defenders)) {
            $def_count = (int)array_sum(array_column($defenders, "soldiercount"));

            if ($def_count > 0) {
                $mine_lvl = (int)($mine["level"] ?? 1);

                $detection_chance = min(85, BASE_DANGER_RATE_SCOUTING + ($mine_lvl * 2) + (int)floor($def_count / 4));

                if (mt_rand(1, 100) <= $detection_chance) {
                    $min_roll = max(1, (int)floor($def_count / 10));
                    $max_roll = max(2, (int)ceil($def_count / 4));
                    $base_losses_roll = mt_rand($min_roll, $max_roll);

                    $losses = min($atk_scouts, $base_losses_roll);
                }
            }
        }

        $survivors = $atk_scouts - $losses;

        if ($losses > 0) {
            $res_scout_score = $this->db->execute_query("SELECT scoregain FROM soldier_list WHERE id = ?", [Soldiers::SOLDIER_SCOUT]);
            $scout_score_val = (int)$res_scout_score->fetch_column() ?: 1;
            $total_score_loss = $losses * $scout_score_val;

            $this->db->execute_query(
                "UPDATE sent_troops SET soldiercount = soldiercount - ? WHERE eventid = ? AND soldierid = ?",
                [$losses, $event_id, Soldiers::SOLDIER_SCOUT]
            );

            Stats::update_global_stat("total_fallen_soldiers", $losses);
            Stats::update_player_stat($attacker_id, "units_fallen_pvp", $losses);

            $this->db->execute_query("UPDATE users SET score = GREATEST(0, score - ?) WHERE id = ?", [$total_score_loss, $attacker_id]);
        }

        $home_k = new Kingdom((int)$row["kingdomid"]);

        $res_standard = [
            "stone" => (int)floor($mine["stone"] * $remaining_ratio),
            "gold" => (int)floor($mine["gold"] * $remaining_ratio)
        ];

        $res_special = [
            "coal" => (int)floor($mine["coal"] * $remaining_ratio),
            "iron" => (int)floor($mine["iron"] * $remaining_ratio),
            "sapphire" => (int)floor($mine["sapphire"] * $remaining_ratio),
            "diamond" => (int)floor($mine["diamond"] * $remaining_ratio)
        ];

        $occupier_names = array_values(array_unique(array_column($defenders, "username")));
        $defender_cards = [];
        foreach ($defenders as $d) {
            $defender_cards[] = [
                "id" => (int)$d["soldier_id"],
                "count" => (int)$d["soldiercount"]
            ];
        }

        $attacker_json = [
            "template" => "spy_mine",
            "success" => ($survivors > 0),
            "target_x" => $tx,
            "target_y" => $ty,
            "home_name" => $home_k->get_kingdom_name(),
            "home_x" => $home_k->get_kingdom_map_x(),
            "home_y" => $home_k->get_kingdom_map_y(),
            "mine_level" => (int)$mine["level"],
            "atk_scouts" => $atk_scouts,
            "losses" => $losses,
            "res_standard" => $res_standard,
            "res_special" => $res_special,
            "occupiers" => $occupier_names,
            "defenders" => $defender_cards
        ];

        Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $attacker_json);

        $attacker_gid = $attacker_user->get_user_guild_id();
        $is_friendly_mine = ($attacker_id === (int)($mine["claimed_user_id"] ?? 0))
            || ($attacker_gid > 0 && $attacker_gid === (int)($mine["claimed_guild_id"] ?? 0));

        // Inform defenders of scouting
        if (!empty($defenders) && !$is_friendly_mine) {
            $def_users = [];
            foreach ($defenders as $d) {
                $def_users[(int)$d["user_id"]] = [
                    "username" => $d["username"],
                    "guildid" => (int)$d["guildid"]
                ];
            }

            $defender_json = [
                "template" => "spy_mine_detected",
                "attacker_name" => $attacker_name,
                "target_x" => $tx,
                "target_y" => $ty
            ];

            foreach ($def_users as $duid => $dinfo) {
                if (($duid === $attacker_id) || ($attacker_gid > 0 && $attacker_gid === $dinfo["guildid"])) {
                    continue;
                }

                Messages::send_server_message($duid, $dinfo["username"], MessageCategories::CATEGORY_PVP, $defender_json);
            }
        }

        if ($survivors > 0) {
            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]);
        } else {
            $this->db->execute_query("DELETE FROM sent_troops WHERE eventid = ?", [$event_id]);
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
        }

        Stats::update_player_stat($attacker_id, "spy_count");
    }

    public function process_ruin_spy_mission(array $row, int $atk_scouts, User $attacker_user, int $return_time): void
    {
        $attacker_id = $attacker_user->get_user_id();
        $tx = (int)$row["targetx"];
        $ty = (int)$row["targety"];
        $event_id = (int)$row["eventid"];

        $res_ruin = $this->db->execute_query("SELECT * FROM abandoned_kingdoms WHERE mapx = ? AND mapy = ?", [$tx, $ty])->fetch_assoc();
        if (!$res_ruin) {
            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?", [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]);
            return;
        }

        $ruin_lvl = max(1, (int)($res_ruin["tc_level"] ?? 1));
        $detection_chance = BASE_DANGER_RATE_SCOUTING + ($ruin_lvl - 1);

        $units = $this->db->execute_query(
            "SELECT monster_id, count, initial_count FROM abandoned_kingdom_units WHERE mapx = ? AND mapy = ?",
            [$tx, $ty]
        )->fetch_all(MYSQLI_ASSOC);

        $current_monsters = 0;
        $initial_monsters = 0;
        foreach ($units as $u) {
            $current_monsters += (int)$u["count"];
            $initial_monsters += (int)($u["initial_count"] > 0 ? $u["initial_count"] : $u["count"]);
        }

        $losses = 0;
        if (mt_rand(1, 100) <= $detection_chance) {
            $min_roll = $ruin_lvl;
            $max_roll = (int)round($ruin_lvl * SCOUT_CAMP_LOSS_FACTOR_MAX);
            $base_losses_roll = mt_rand($min_roll, $max_roll);

            $remaining_ratio = ($initial_monsters > 0) ? min(1.0, max(0.05, $current_monsters / $initial_monsters)) : 1.0;
            $losses = max(1, (int)round($base_losses_roll * $remaining_ratio));

            if ($losses >= $atk_scouts) {
                $losses = $atk_scouts;
            }
        }

        $survivors = $atk_scouts - $losses;
        if ($losses > 0) {
            $res_scout_score = $this->db->execute_query("SELECT scoregain FROM soldier_list WHERE id = ?", [Soldiers::SOLDIER_SCOUT]);
            $scout_score_val = (int)$res_scout_score->fetch_column() ?: 1;
            $total_score_loss = $losses * $scout_score_val;
            $this->db->execute_query("UPDATE sent_troops SET soldiercount = soldiercount - ? WHERE eventid = ? AND soldierid = ?", [$losses, $event_id, Soldiers::SOLDIER_SCOUT]);

            Stats::update_global_stat("total_fallen_soldiers", $losses);
            Stats::update_player_stat($attacker_id, "units_fallen_pve", $losses);

            $this->db->execute_query("UPDATE users SET score = GREATEST(0, score - ?) WHERE id = ?", [$total_score_loss, $attacker_id]);
        }

        $is_success = ($survivors > 0);
        $monster_units = [];
        $resources = [];

        if ($is_success) {
            foreach ($units as $u) {
                $monster_units[] = [
                    "id" => "m" . (int)$u["monster_id"],
                    "count" => (int)$u["count"]
                ];
            }

            $resources = [
                "food" => (int)$res_ruin["food"],
                "wood" => (int)$res_ruin["wood"],
                "stone" => (int)$res_ruin["stone"],
                "gold" => (int)$res_ruin["gold"]
            ];
        }

        $spy_json = [
            "template" => "spy_ruin",
            "success" => $is_success,
            "target_x" => $tx,
            "target_y" => $ty,
            "ruin_name" => $res_ruin["kingdom_name"],
            "atk_scouts" => $atk_scouts,
            "losses" => $losses,
            "resources" => $resources,
            "monsters" => $monster_units
        ];

        Messages::send_server_message($attacker_id, $attacker_user->get_user_name(), MessageCategories::CATEGORY_PVE, $spy_json);

        if ($survivors > 0) {
            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?", [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]);
        } else {
            $this->db->execute_query("DELETE FROM sent_troops WHERE eventid = ?", [$event_id]);
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
        }

        Stats::update_player_stat($attacker_id, "spy_count");
    }

    public function process_ruin_battle(array $row, Kingdom $home_k, User $attacker_user, int $return_time): void
    {
        $attacker_id = $attacker_user->get_user_id();
        $tx = (int)$row["targetx"];
        $ty = (int)$row["targety"];
        $event_id = (int)$row["eventid"];

        $res_ruin = $this->db->execute_query(
            "SELECT * FROM abandoned_kingdoms WHERE mapx = ? AND mapy = ? FOR UPDATE",
            [$tx, $ty]
        )->fetch_assoc();

        if (!$res_ruin || (time() > $res_ruin["expires_at"] && $res_ruin["expires_at"] > 0)) {
            $decayed_json = [
                "template" => "ruin_decayed",
                "target_x" => $tx,
                "target_y" => $ty
            ];
            Messages::send_server_message($attacker_id, $attacker_user->get_user_name(), MessageCategories::CATEGORY_PVE, $decayed_json);

            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]);
            return;
        }

        $res_units = $this->db->execute_query("
            SELECT aku.count, ml.id as monster_id, ml.attack, ml.defense
            FROM abandoned_kingdom_units aku
            JOIN monster_list ml ON aku.monster_id = ml.id
            WHERE aku.mapx = ? AND aku.mapy = ?", [$tx, $ty]);

        $enemy_monsters = [];
        foreach ($res_units as $m) {
            $enemy_monsters[$m["monster_id"]] = [
                "count" => (int)$m["count"],
                "atk" => (int)$m["attack"],
                "def" => (int)$m["defense"],
            ];
        }

        $conquest = new Conquest();
        $conquest->set_event_id($event_id);
        $conquest->fetch_sent_troops();
        $conquest->initialize_soldier_types();
        $conquest->initialize_soldier_values();
        $conquest->set_initial_monster_battle();

        $combat = $this->execute_pve_combat_math($conquest, $home_k, $enemy_monsters);

        foreach ($combat["report_attacker_units"] as $au) {
            if ($au["losses"] >= $au["initial"]) {
                $this->db->execute_query(
                    "DELETE FROM sent_troops WHERE eventid = ? AND soldierid = ?",
                    [$event_id, $au["id"]]
                );
            } else if ($au["losses"] > 0) {
                $this->db->execute_query(
                    "UPDATE sent_troops SET soldiercount = soldiercount - ? WHERE eventid = ? AND soldierid = ?",
                    [$au["losses"], $event_id, $au["id"]]
                );
            }
        }

        if ($combat["monsters_slain"] > 0) {
            Stats::update_player_stat($attacker_id, "monster_kills", $combat["monsters_slain"]);
            Stats::update_global_stat("total_slain_monsters", $combat["monsters_slain"]);
        }
        if ($combat["total_atk_loss"] > 0) {
            Stats::update_player_stat($attacker_id, "units_fallen_pve", $combat["total_atk_loss"]);
        }

        $victory = $combat["victory"];
        $loot = ["food" => 0, "wood" => 0, "stone" => 0, "gold" => 0];

        if ($victory) {
            if ($combat["surviving_attacker_units"] > 0) {
                $loot["food"] = (int)$res_ruin["food"];
                $loot["wood"] = (int)$res_ruin["wood"];
                $loot["stone"] = (int)$res_ruin["stone"];
                $loot["gold"] = (int)$res_ruin["gold"];
            }

            $this->db->execute_query("DELETE FROM abandoned_kingdoms WHERE mapx = ? AND mapy = ?", [$tx, $ty]);
            $this->db->execute_query("UPDATE map SET kingdomid = -1 WHERE mapx = ? AND mapy = ?", [$tx, $ty]);
        } else {
            foreach ($combat["report_monster_units"] as $rm) {
                $mid = (int)substr($rm["id"], 1);
                $rem = $rm["initial"] - $rm["losses"];

                if ($rem <= 0) {
                    $this->db->execute_query("DELETE FROM abandoned_kingdom_units WHERE mapx = ? AND mapy = ? AND monster_id = ?", [$tx, $ty, $mid]);
                } else {
                    $this->db->execute_query("UPDATE abandoned_kingdom_units SET count = ? WHERE mapx = ? AND mapy = ? AND monster_id = ?", [$rem, $tx, $ty, $mid]);
                }
            }
        }

        $loot_display = [];
        if ($victory) {
            if ($combat["surviving_attacker_units"] > 0) {
                $loot_display = [
                    ResourceTypes::RESOURCE_TYPE_FOOD => $loot["food"],
                    ResourceTypes::RESOURCE_TYPE_WOOD => $loot["wood"],
                    ResourceTypes::RESOURCE_TYPE_STONE => $loot["stone"],
                    ResourceTypes::RESOURCE_TYPE_GOLD => $loot["gold"]
                ];
            }

            Stats::update_player_stat($attacker_id, "resources_looted", array_sum($loot));
        }

        $outcome_code = $victory ? (($combat["surviving_attacker_units"] > 0) ? "victory" : "pyrrhic_victory") : "defeat";

        $ruin_json = [
            "template" => "battle_ruin",
            "target_x" => $tx,
            "target_y" => $ty,
            "ruin_name" => $res_ruin["kingdom_name"],
            "atk_units" => $combat["report_attacker_units"],
            "def_units" => $combat["report_monster_units"],
            "outcome" => $outcome_code,
            "loot" => $loot_display
        ];

        Messages::send_server_message($attacker_id, $attacker_user->get_user_name(), MessageCategories::CATEGORY_PVE, $ruin_json);

        if ($combat["total_score_loss"] > 0) {
            $this->db->execute_query("UPDATE users SET score = GREATEST(0, score - ?) WHERE id = ?", [$combat["total_score_loss"], $attacker_id]);
        }

        if ($combat["surviving_attacker_units"] > 0) {
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, loot_food = ?, loot_wood = ?, loot_stone = ?, loot_gold = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $loot["food"], $loot["wood"], $loot["stone"], $loot["gold"], $event_id]
            );
        } else {
            $this->db->execute_query("DELETE FROM sent_troops WHERE eventid = ?", [$event_id]);
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
        }
    }

    private function execute_pve_combat_math(
        Conquest $conquest,
        Kingdom  $home_k,
        array    $enemy_monsters
    ): array
    {
        $soldier_types = $conquest->get_soldier_types();

        $atk_atk_pool = 0;
        $atk_def_pool = 0;
        $mon_atk_pool = 0;
        $mon_def_pool = 0;

        $modifiers = $home_k->get_combat_modifiers();
        $unit_stats = [];

        foreach ($soldier_types as $id => $s) {
            $initial_own = $conquest->get_initial_count_by_id($id, true);
            $stats = CombatEngine::calculate_unit_stats(
                (int)$s["attack"],
                (int)$s["defense"],
                (int)$s["category"],
                $modifiers
            );
            $unit_stats[$id] = ["atk" => $stats["atk"], "def" => $stats["def"]];

            if ($initial_own > 0) {
                $atk_atk_pool += ($initial_own * $stats["atk"]);
                $atk_def_pool += ($initial_own * $stats["def"]);
            }
        }

        foreach ($enemy_monsters as $m) {
            $mon_atk_pool += ($m["count"] * $m["atk"]);
            $mon_def_pool += ($m["count"] * $m["def"]);
        }

        $lethality = LETHALITY_PVE;
        $atk_raw_ratio = ($atk_def_pool > 0) ? ($mon_atk_pool / ($atk_def_pool * $lethality)) : 1.0;
        $mon_raw_ratio = ($mon_def_pool > 0) ? ($atk_atk_pool / ($mon_def_pool * $lethality)) : 1.0;

        if ($atk_atk_pool > 0 && $mon_atk_pool > 0) {
            $ratio = $atk_atk_pool / $mon_atk_pool;
            $clamped_ratio_val = max(0.0, min(1.0, $ratio / MONSTER_DMG_CLAMPED_MAX_VAL));
            $lossMultiplier = pow(1.0 - $clamped_ratio_val, MONSTER_DMG_LOSS_EXPONENT);
            $atk_raw_ratio *= $lossMultiplier;
        }

        $distribute_pve_losses = static function (array $entries, float $raw_ratio, float $avg_def): array {
            if ($raw_ratio <= 0.0 || empty($entries)) {
                return array_fill_keys(array_keys($entries), 0);
            }

            $losses = [];
            $remainders = [];
            $sum_exact = 0.0;
            $sum_floor = 0;

            foreach ($entries as $key => $e) {
                $init = (int)$e["initial"];

                if ($init <= 0) {
                    $losses[$key] = 0;
                    continue;
                }

                $armor = pow($avg_def / max(1, (int)$e["def"]), ARMOR_WEIGHT_EXPONENT);
                $unit_ratio = max(0.0, min(1.0, $raw_ratio * $armor));
                $ex = $init * $unit_ratio;
                $fl = min($init, (int)floor($ex));

                $losses[$key] = $fl;
                $remainders[$key] = $ex - $fl;
                $sum_exact += $ex;
                $sum_floor += $fl;
            }

            $extra = max(0, (int)round($sum_exact) - $sum_floor);
            if ($extra > 0) {
                $keys = array_keys($remainders);

                usort($keys, static function ($a, $b) use ($remainders, $entries) {
                    $cmp = $remainders[$b] <=> $remainders[$a];
                    return ($cmp !== 0) ? $cmp : ((int)$entries[$a]["def"] <=> (int)$entries[$b]["def"]);
                });

                foreach ($keys as $key) {
                    if ($extra <= 0) break;
                    if ($losses[$key] < (int)$entries[$key]["initial"]) {
                        $losses[$key]++;
                        $extra--;
                    }
                }
            }

            return $losses;
        };

        // Player losses
        $atk_entries = [];
        $total_atk_units = 0;
        foreach ($soldier_types as $id => $s) {
            $initial = $conquest->get_initial_count_by_id($id, true);
            if ($initial > 0) {
                $atk_entries[$id] = ["initial" => $initial, "def" => $unit_stats[$id]["def"]];
                $total_atk_units += $initial;
            }
        }
        $avg_atk_def = ($total_atk_units > 0) ? ($atk_def_pool / $total_atk_units) : 1.0;
        $atk_losses_map = $distribute_pve_losses($atk_entries, $atk_raw_ratio, $avg_atk_def);

        $report_attacker_units = [];
        $total_score_loss = 0;
        $surviving_attacker_units = 0;
        $total_atk_loss = 0;
        foreach ($atk_entries as $id => $e) {
            $initial = $e["initial"];
            $loss = $atk_losses_map[$id] ?? 0;
            $surviving_attacker_units += ($initial - $loss);
            $total_atk_loss += $loss;
            $total_score_loss += ($loss * $soldier_types[$id]["score"]);
            $report_attacker_units[] = [
                "id" => $id,
                "initial" => $initial,
                "losses" => $loss,
                "atk" => $unit_stats[$id]["atk"],
                "def" => $unit_stats[$id]["def"]
            ];
        }

        // Monster losses
        $mon_entries = [];
        $total_mon_units = 0;
        foreach ($enemy_monsters as $m_id => $m) {
            $initial = (int)$m["count"];
            if ($initial > 0) {
                $mon_entries[$m_id] = ["initial" => $initial, "def" => (int)$m["def"]];
                $total_mon_units += $initial;
            }
        }
        $avg_mon_def = ($total_mon_units > 0) ? ($mon_def_pool / $total_mon_units) : 1.0;
        $mon_losses_map = $distribute_pve_losses($mon_entries, $mon_raw_ratio, $avg_mon_def);

        $report_monster_units = [];
        $monsters_slain = 0;
        $total_monsters_remaining = 0;
        foreach ($enemy_monsters as $m_id => $m) {
            $initial = (int)$m["count"];
            $loss = $mon_losses_map[$m_id] ?? 0;
            $survivors = max(0, $initial - $loss);
            $monsters_slain += $loss;
            $total_monsters_remaining += $survivors;
            $report_monster_units[] = [
                "id" => "m" . $m_id,
                "initial" => $initial,
                "losses" => $loss,
                "atk" => $m["atk"],
                "def" => $m["def"]
            ];
        }

        return [
            "report_attacker_units" => $report_attacker_units,
            "report_monster_units" => $report_monster_units,
            "surviving_attacker_units" => $surviving_attacker_units,
            "total_monsters_remaining" => $total_monsters_remaining,
            "total_score_loss" => $total_score_loss,
            "total_atk_loss" => $total_atk_loss,
            "monsters_slain" => $monsters_slain,
            "victory" => ($total_monsters_remaining <= 0)
        ];
    }

    public function process_monster_spy_mission(array $row, int $atk_scouts, User $attacker_user, int $return_time): void
    {
        $attacker_id = $attacker_user->get_user_id();
        $event_id = (int)$row["eventid"];
        $tx = (int)$row["targetx"];
        $ty = (int)$row["targety"];

        $res_camp = $this->db->execute_query("
            SELECT mcu.monster_id, mc.level, mc.expires_at, mcu.count, mcu.initial_count 
            FROM monster_camps mc
            JOIN monster_camp_units mcu ON mc.mapx = mcu.mapx AND mc.mapy = mcu.mapy
            WHERE mc.mapx = ? AND mc.mapy = ?", [$tx, $ty]);

        $units = $res_camp->fetch_all(MYSQLI_ASSOC);

        if (empty($units) || (time() > $units[0]["expires_at"] && $units[0]["expires_at"] > 0)) {
            $cleared_json = [
                "template" => "camp_cleared",
                "target_x" => $tx,
                "target_y" => $ty,
                "is_spy" => true
            ];
            Messages::send_server_message($attacker_id, $attacker_user->get_user_name(), MessageCategories::CATEGORY_PVE, $cleared_json);

            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]);
            return;
        }

        $camp_lvl = $units[0]["level"] ?? 1;
        $detection_chance = BASE_DANGER_RATE_SCOUTING + ($camp_lvl - 1);

        $current_monsters = 0;
        $initial_monsters = 0;
        foreach ($units as $u) {
            $current_monsters += (int)$u["count"];
            $initial_monsters += (int)($u["initial_count"] > 0 ? $u["initial_count"] : $u["count"]);
        }

        $losses = 0;
        if (mt_rand(1, 100) <= $detection_chance) {
            $min_roll = $camp_lvl;
            $max_roll = (int)round($camp_lvl * SCOUT_CAMP_LOSS_FACTOR_MAX);
            $base_losses_roll = mt_rand($min_roll, $max_roll);

            $remaining_ratio = ($initial_monsters > 0) ? min(1.0, max(0.05, $current_monsters / $initial_monsters)) : 1.0;

            $losses = max(1, (int)round($base_losses_roll * $remaining_ratio));

            if ($losses >= $atk_scouts) {
                $losses = $atk_scouts;
            }
        }

        $survivors = $atk_scouts - $losses;

        if ($losses > 0) {
            $res_scout_score = $this->db->execute_query("SELECT scoregain FROM soldier_list WHERE id = ?", [Soldiers::SOLDIER_SCOUT]);
            $scout_score_val = (int)$res_scout_score->fetch_column() ?: 1;
            $total_score_loss = $losses * $scout_score_val;

            $this->db->execute_query("UPDATE sent_troops SET soldiercount = soldiercount - ? WHERE eventid = ? AND soldierid = ?",
                [$losses, $event_id, Soldiers::SOLDIER_SCOUT]);
            Stats::update_global_stat("total_fallen_soldiers", $losses);
            Stats::update_player_stat($attacker_id, "units_fallen_pve", $losses);

            $this->db->execute_query("UPDATE users SET score = GREATEST(0, score - ?) WHERE id = ?", [$total_score_loss, $attacker_id]);
        }

        $home_k = new Kingdom((int)$row["kingdomid"]);

        $monster_units = [];
        foreach ($units as $u) {
            $monster_units[] = [
                "id" => "m" . (int)$u["monster_id"],
                "count" => (int)$u["count"]
            ];
        }

        $reward_factor = 1.0;
        if ($camp_lvl >= 8) $reward_factor += LOOT_FACTOR_HIGH_CAMPS;
        else if ($camp_lvl >= 5) $reward_factor += LOOT_FACTOR_MID_CAMPS;

        $est_min_coins = (int)(MONSTER_CAMP_COIN_MIN_PER_LVL * $camp_lvl);
        $est_max_coins = (int)(MONSTER_CAMP_COIN_MAX_PER_LVL * $camp_lvl);
        $base_res_amount = $camp_lvl * MONSTER_CAMP_BASE_RESOURCE_LOOT * $reward_factor;

        $spy_json = [
            "template" => "spy_monster_camp",
            "success" => ($survivors > 0),
            "target_x" => $tx,
            "target_y" => $ty,
            "home_name" => $home_k->get_kingdom_name(),
            "home_x" => $home_k->get_kingdom_map_x(),
            "home_y" => $home_k->get_kingdom_map_y(),
            "camp_level" => $camp_lvl,
            "atk_scouts" => $atk_scouts,
            "losses" => $losses,
            "monsters" => $monster_units,
            "est_loot" => [
                "coins_min" => $est_min_coins,
                "coins_max" => $est_max_coins,
                "food_gold_min" => (int)($base_res_amount * (MIN_MONSTER_CAMP_RESOURCE_PERC / 100)),
                "food_gold_max" => (int)($base_res_amount * (MAX_MONSTER_CAMP_RESOURCE_PERC / 100)),
                "wood_stone_min" => (int)($base_res_amount * (MIN_MONSTER_CAMP_WOOD_AND_STONE_PERC / 100)),
                "wood_stone_max" => (int)($base_res_amount * (MAX_MONSTER_CAMP_WOOD_AND_STONE_PERC / 100))
            ]
        ];

        Messages::send_server_message($attacker_id, $attacker_user->get_user_name(), MessageCategories::CATEGORY_PVE, $spy_json);

        if ($survivors > 0) {
            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]);
        } else {
            $this->db->execute_query("DELETE FROM sent_troops WHERE eventid = ?", [$event_id]);
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
        }

        Stats::update_player_stat($attacker_id, "spy_count");
    }

    public function process_monster_battle(array $row, Kingdom $home_k, User $attacker_user, int $return_time): void
    {
        $attacker_id = $attacker_user->get_user_id();
        $tx = (int)$row["targetx"];
        $ty = (int)$row["targety"];
        $event_id = (int)$row["eventid"];

        $res_expires = $this->db->execute_query("SELECT expires_at FROM monster_camps WHERE mapx = ? AND mapy = ? FOR UPDATE",
            [$tx, $ty]
        );
        $row_camp = $res_expires->fetch_assoc();

        if (!$row_camp || (time() > $row_camp["expires_at"] && $row_camp["expires_at"] > 0)) {
            $cleared_json = [
                "template" => "camp_cleared",
                "target_x" => $tx,
                "target_y" => $ty
            ];

            Messages::send_server_message($attacker_id, $attacker_user->get_user_name(), MessageCategories::CATEGORY_PVE, $cleared_json);

            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]);
            return;
        }

        $res_pristine = $this->db->execute_query("
            SELECT 
                SUM(count) AS cur_monsters, 
                SUM(initial_count) AS init_monsters
            FROM monster_camp_units 
            WHERE mapx = ? AND mapy = ?
        ", [$tx, $ty])->fetch_assoc();

        $is_pristine_camp = $res_pristine && (int)$res_pristine["cur_monsters"] > 0
            && (int)$res_pristine["cur_monsters"] === (int)$res_pristine["init_monsters"];

        $conquest = new Conquest();
        $conquest->set_event_id($event_id);
        $conquest->fetch_sent_troops();
        $conquest->initialize_soldier_types();
        $conquest->get_monster_defenders($tx, $ty);
        $conquest->initialize_soldier_values();
        $conquest->set_initial_monster_battle();

        $camp_res = $this->db->execute_query("SELECT level FROM monster_camps WHERE mapx = ? AND mapy = ?", [$tx, $ty]);
        $camp_lvl = (int)($camp_res->fetch_column() ?: 1);

        // PvE Calculation
        $combat = $this->execute_pve_combat_math($conquest, $home_k, $conquest->get_monster_enemy_data());

        // Insert losses to database
        foreach ($combat["report_attacker_units"] as $au) {
            if ($au["losses"] >= $au["initial"]) {
                $this->db->execute_query(
                    "DELETE FROM sent_troops WHERE eventid = ? AND soldierid = ?",
                    [$event_id, $au["id"]]
                );
            } else if ($au["losses"] > 0) {
                $this->db->execute_query(
                    "UPDATE sent_troops SET soldiercount = soldiercount - ? WHERE eventid = ? AND soldierid = ?",
                    [$au["losses"], $event_id, $au["id"]]
                );
            }
        }

        Stats::update_player_stat($attacker_id, "monster_kills", $combat["monsters_slain"]);
        if ($combat["total_atk_loss"] > 0) {
            Stats::update_player_stat($attacker_id, "units_fallen_pve", $combat["total_atk_loss"]);
        }

        $looted_coins = 0;
        $loot_res = ["food" => 0, "wood" => 0, "stone" => 0, "gold" => 0];
        $victory = $combat["victory"];

        if (!$victory) {
            foreach ($combat["report_monster_units"] as $rep_m) {
                $current_m_id = (int)substr($rep_m["id"], 1);
                $rem_count = $rep_m["initial"] - $rep_m["losses"];

                if ($rep_m["losses"] > 0) {
                    if ($rem_count <= 0) {
                        $this->db->execute_query("DELETE FROM monster_camp_units WHERE mapx = ? AND mapy = ? AND monster_id = ?", [$tx, $ty, $current_m_id]);
                    } else {
                        $this->db->execute_query("UPDATE monster_camp_units SET count = ? WHERE mapx = ? AND mapy = ? AND monster_id = ?", [$rem_count, $tx, $ty, $current_m_id]);
                    }
                }
            }
        } else {
            $reward_factor = 1.0;
            if ($camp_lvl >= 8) {
                $reward_factor += LOOT_FACTOR_HIGH_CAMPS;
            } else if ($camp_lvl >= 5) {
                $reward_factor += LOOT_FACTOR_MID_CAMPS;
            }

            $looted_coins = mt_rand(
                MONSTER_CAMP_COIN_MIN_PER_LVL * $camp_lvl,
                MONSTER_CAMP_COIN_MAX_PER_LVL * $camp_lvl
            );

            $res_keys = ["food", "wood", "stone", "gold"];
            foreach ($res_keys as $key) {
                $spawn_chance = in_array($key, ["gold", "food"]) ? 100 : MONSTER_CAMP_RES_CHANCE;

                if (mt_rand(1, 100) <= $spawn_chance) {
                    $base_amount = $camp_lvl * MONSTER_CAMP_BASE_RESOURCE_LOOT * $reward_factor;

                    if (in_array($key, ["wood", "stone"])) {
                        $min_p = MIN_MONSTER_CAMP_WOOD_AND_STONE_PERC;
                        $max_p = MAX_MONSTER_CAMP_WOOD_AND_STONE_PERC;
                    } else {
                        $min_p = MIN_MONSTER_CAMP_RESOURCE_PERC;
                        $max_p = MAX_MONSTER_CAMP_RESOURCE_PERC;
                    }

                    $loot_res[$key] = (int)round($base_amount * (mt_rand($min_p, $max_p) / 100));
                } else {
                    $loot_res[$key] = 0;
                }
            }

            if (array_sum($loot_res) === 0) {
                $random_key = $res_keys[array_rand($res_keys)];
                $loot_res[$random_key] = (int)($camp_lvl * MONSTER_CAMP_BASE_RESOURCE_LOOT);
            }

            $this->db->execute_query("DELETE FROM monster_camps WHERE mapx = ? AND mapy = ?", [$tx, $ty]);
            $this->db->execute_query("UPDATE map SET kingdomid = -1 WHERE mapx = ? AND mapy = ?", [$tx, $ty]);

            if ($camp_lvl === 10 && $combat["total_atk_loss"] === 0 && $is_pristine_camp) {
                Achievement::unlock($attacker_id, AchievementTypes::ACHIEVEMENT_PERFECT_CAMP_KILL);
            }
        }

        $loot_display = [];

        if ($victory) {
            $outcome_code = ($combat["surviving_attacker_units"] > 0) ? "victory" : "pyrrhic_victory";

            if ($combat["surviving_attacker_units"] > 0) {
                $loot_display = [
                    ResourceTypes::RESOURCE_TYPE_COINS => $looted_coins,
                    ResourceTypes::RESOURCE_TYPE_FOOD => $loot_res["food"],
                    ResourceTypes::RESOURCE_TYPE_WOOD => $loot_res["wood"],
                    ResourceTypes::RESOURCE_TYPE_STONE => $loot_res["stone"],
                    ResourceTypes::RESOURCE_TYPE_GOLD => $loot_res["gold"]
                ];
            }

            Stats::update_player_stat($attacker_id, "camps_cleared");
        } else {
            if ($combat["surviving_attacker_units"] > 0) {
                if ($combat["total_atk_loss"] === 0 && $combat["monsters_slain"] === 0) {
                    $outcome_code = "stalemate";
                } else if ($combat["total_atk_loss"] === 0 && $combat["monsters_slain"] > 0) {
                    $outcome_code = "flawless";
                } else if ($combat["monsters_slain"] >= $combat["total_atk_loss"]) {
                    $outcome_code = "tactical_retreat";
                } else {
                    $outcome_code = "hard_resistance";
                }
            } else {
                $outcome_code = "total_defeat";
            }
        }

        $battle_json = [
            "template" => "battle_monster",
            "target_x" => $tx,
            "target_y" => $ty,
            "home_name" => $home_k->get_kingdom_name(),
            "home_x" => $home_k->get_kingdom_map_x(),
            "home_y" => $home_k->get_kingdom_map_y(),
            "camp_level" => $camp_lvl,
            "atk_units" => $combat["report_attacker_units"],
            "def_units" => $combat["report_monster_units"],
            "outcome" => $outcome_code,
            "loot" => $loot_display
        ];

        Messages::send_server_message($attacker_id, $attacker_user->get_user_name(), MessageCategories::CATEGORY_PVE, $battle_json);

        if ($combat["total_score_loss"] > 0) {
            $this->db->execute_query("UPDATE users SET score = GREATEST(0, score - ?) WHERE id = ?", [$combat["total_score_loss"], $attacker_id]);
        }
        Stats::update_global_stat("total_slain_monsters", $combat["monsters_slain"]);

        $total_loot = array_sum($loot_res);
        if ($total_loot > 0) {
            Stats::update_player_stat($attacker_id, "resources_looted", $total_loot);
        }

        if ($combat["surviving_attacker_units"] > 0) {
            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, loot_coins = ?, 
                    loot_food = ?, loot_wood = ?, loot_stone = ?, loot_gold = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $looted_coins,
                    $loot_res["food"], $loot_res["wood"], $loot_res["stone"], $loot_res["gold"], $event_id]
            );
        } else {
            $this->db->execute_query("DELETE FROM sent_troops WHERE eventid = ?", [$event_id]);
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
        }

        $troops_sent_details = [];
        foreach ($combat["report_attacker_units"] as $u) {
            $troops_sent_details[(int)$u["id"]] = (int)$u["initial"];
        }

        Logger::get_instance()->log_game("COMBAT", "MONSTER_BATTLE", [
            "target_coords" => "$tx:$ty",
            "victory" => $victory,
            "troops_sent" => $troops_sent_details,
            "attacker_losses" => $combat["total_atk_loss"],
            "monsters_slain" => $combat["monsters_slain"],
            "loot_res" => $loot_res,
            "loot_coins" => $looted_coins
        ], $row["kingdomid"]);
    }

    private function process_resource_spy_mission(array $row, int $atk_scouts, User $attacker_user, int $return_time): void
    {
        $tx = (int)$row["targetx"];
        $ty = (int)$row["targety"];
        $event_id = (int)$row["eventid"];
        $u_id = $attacker_user->get_user_id();

        $res_tile = $this->db->execute_query("SELECT * FROM resource_tiles_data WHERE mapx = ? AND mapy = ?", [$tx, $ty])->fetch_assoc();

        if (!$res_tile || (time() > $res_tile["expires_at"] && $res_tile["expires_at"] > 0)) {
            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]);
            return;
        }

        $detection_chance = BASE_DANGER_RATE_SCOUTING + min(5, (int)($atk_scouts / 5));

        $losses = 0;
        if (mt_rand(1, 100) <= $detection_chance) {
            $loss_pct = mt_rand(RAIDER_LOSS_MIN_PERC, RAIDER_LOSS_MAX_PERC) / 100;
            $losses = max(1, (int)ceil($atk_scouts * $loss_pct));
            $losses = min($losses, $atk_scouts);
        }

        $survivors = $atk_scouts - $losses;

        if ($losses > 0) {
            $res_scout_score = $this->db->execute_query("SELECT scoregain FROM soldier_list WHERE id = ?", [Soldiers::SOLDIER_SCOUT]);
            $scout_score_val = (int)$res_scout_score->fetch_column() ?: 1;

            $this->db->execute_query("UPDATE users SET score = GREATEST(0, score - ?) WHERE id = ?", [$losses * $scout_score_val, $u_id]);
            Stats::update_global_stat("total_fallen_soldiers", $losses);
            Stats::update_player_stat($u_id, "units_fallen_pve", $losses);

            $this->db->execute_query("UPDATE sent_troops SET soldiercount = soldiercount - ? WHERE eventid = ? AND soldierid = ?",
                [$losses, $event_id, Soldiers::SOLDIER_SCOUT]);
        }

        $home_k = new Kingdom((int)$row["kingdomid"]);

        $spy_json = [
            "template" => "spy_resource_tile",
            "success" => ($survivors > 0),
            "target_x" => $tx,
            "target_y" => $ty,
            "home_name" => $home_k->get_kingdom_name(),
            "home_x" => $home_k->get_kingdom_map_x(),
            "home_y" => $home_k->get_kingdom_map_y(),
            "atk_scouts" => $atk_scouts,
            "losses" => $losses,
            "resources" => [
                "food" => (int)$res_tile["food"],
                "wood" => (int)$res_tile["wood"],
                "stone" => (int)$res_tile["stone"],
                "gold" => (int)$res_tile["gold"]
            ]
        ];

        Messages::send_server_message($u_id, $attacker_user->get_user_name(), MessageCategories::CATEGORY_PVE, $spy_json);

        if ($survivors > 0) {
            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]);
        } else {
            $this->db->execute_query("DELETE FROM sent_troops WHERE eventid = ?", [$event_id]);
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
        }

        Stats::update_player_stat($u_id, "spy_count");

        Logger::get_instance()->log_game("COMBAT", "TILE_SPY", [
            "target_coords" => "$tx:$ty",
            "scouts_sent" => $atk_scouts,
            "scouts_lost" => $losses,
            "success" => ($survivors > 0)
        ], $row["kingdomid"]);
    }

    // Helper functions

    private function handle_raider_plunder(array $row, User $attacker_user): void
    {
        $event_id = $row["eventid"];
        $target_x = $row["targetx"];
        $target_y = $row["targety"];
        $home_kingdom_id = $row["kingdomid"];

        // Check already plundered tile
        $res_data = $this->db->execute_query("SELECT * FROM resource_tiles_data WHERE mapx = ? AND mapy = ? FOR UPDATE",
            [$target_x, $target_y]
        );
        $tile = $res_data->fetch_assoc();

        if (!$tile || (time() > $tile["expires_at"] && $tile["expires_at"] > 0)) {
            Messages::send_server_message($attacker_user->get_user_id(), $attacker_user->get_user_name(), MessageCategories::CATEGORY_PVE, [
                "template" => "plunder_already_empty",
                "target_x" => (int)$target_x,
                "target_y" => (int)$target_y
            ]);

            $this->db->execute_query("UPDATE map SET kingdomid = -1 WHERE mapx = ? AND mapy = ?", [$target_x, $target_y]);

            $return_time = max(60, (int)($row["arrivaltime"] - $row["buildingtime"]));
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]
            );
            return;
        }

        // Count raiders
        $res = $this->db->execute_query(
            "SELECT soldiercount FROM sent_troops WHERE eventid = ? AND soldierid = ?",
            [$event_id, Soldiers::SOLDIER_RAIDER]
        );
        $raider_count = ($res->num_rows > 0) ? (int)$res->fetch_column() : 0;

        if ($raider_count > 0) {
            $home_k = new Kingdom($home_kingdom_id);
            $plunder_lvl = $home_k->get_kingdom_tech_level(TechTypes::TECH_TYPE_PLUNDER);
            $tile_total = $tile["food"] + $tile["wood"] + $tile["stone"] + $tile["gold"];

            $losses = 0;

            if (mt_rand(1, 100) <= RAIDER_LOSS_CHANCE) {
                $loss_roll = mt_rand(RAIDER_LOSS_MIN_PERC, RAIDER_LOSS_MAX_PERC) / 100;
                $losses = min($raider_count, (int)ceil($raider_count * $loss_roll));

                $res_score = $this->db->execute_query("SELECT scoregain FROM soldier_list WHERE id = ?", [Soldiers::SOLDIER_RAIDER]);

                $total_score_loss = $losses * ($res_score->fetch_column() ?: 1);
                $this->db->execute_query("UPDATE users SET score = GREATEST(0, score - ?) WHERE id = ?", [$total_score_loss, $attacker_user->get_user_id()]);

                Stats::update_global_stat("total_fallen_soldiers", $losses);
                Stats::update_player_stat($attacker_user->get_user_id(), "units_fallen_pve", $losses);

                if ($losses >= $raider_count) {
                    $this->db->execute_query("DELETE FROM sent_troops WHERE eventid = ? AND soldierid = ?", [$event_id, Soldiers::SOLDIER_RAIDER]);
                } else {
                    $this->db->execute_query("UPDATE sent_troops SET soldiercount = soldiercount - ? WHERE eventid = ? AND soldierid = ?", [$losses, $event_id, Soldiers::SOLDIER_RAIDER]);
                }
            }

            $survivors = $raider_count - $losses;
            $loot_f = $loot_w = $loot_s = $loot_g = 0;
            $total_actually_looted = 0;
            $loot_data = [];

            if ($survivors > 0) {
                $capacity_per_raider = (int)floor(RAIDER_BASE_CAPACITY * (1 + ($plunder_lvl * PLUNDER_CAPACITY_BONUS)));
                $total_capacity = $survivors * $capacity_per_raider;

                $loot = $this->distribute_plunder_capacity([
                    "food" => (int)$tile["food"],
                    "wood" => (int)$tile["wood"],
                    "stone" => (int)$tile["stone"],
                    "gold" => (int)$tile["gold"]
                ], $total_capacity);

                $loot_f = (int)$loot["food"];
                $loot_w = (int)$loot["wood"];
                $loot_s = (int)$loot["stone"];
                $loot_g = (int)$loot["gold"];

                if ($loot_f > 0) $loot_data[ResourceTypes::RESOURCE_TYPE_FOOD] = $loot_f;
                if ($loot_w > 0) $loot_data[ResourceTypes::RESOURCE_TYPE_WOOD] = $loot_w;
                if ($loot_s > 0) $loot_data[ResourceTypes::RESOURCE_TYPE_STONE] = $loot_s;
                if ($loot_g > 0) $loot_data[ResourceTypes::RESOURCE_TYPE_GOLD] = $loot_g;

                $total_actually_looted = $loot_f + $loot_w + $loot_s + $loot_g;
                Stats::update_player_stat($attacker_user->get_user_id(), "resources_looted", $total_actually_looted);
            }

            // Build message
            $is_success = ($survivors > 0);
            $is_empty = (($tile_total - $total_actually_looted) <= RESOURCE_TILE_DEPLETED_THRESHOLD);

            $plunder_json = [
                "template" => "plunder",
                "target_x" => $target_x,
                "target_y" => $target_y,
                "home_name" => $home_k->get_kingdom_name(),
                "raiders_sent" => $raider_count,
                "raiders_lost" => $losses,
                "loot" => $loot_data,
                "was_emptied" => $is_empty
            ];

            Messages::send_server_message($attacker_user->get_user_id(), $attacker_user->get_user_name(), MessageCategories::CATEGORY_PVE, $plunder_json);

            // If we could take everything (or the field is now empty), we remove the field
            if ($is_empty) {
                Stats::update_player_stat($attacker_user->get_user_id(), "res_tiles_cleared");

                $this->db->execute_query("UPDATE map SET kingdomid = -1 WHERE mapx = ? AND mapy = ?", [$target_x, $target_y]);
                $this->db->execute_query("DELETE FROM resource_tiles_data WHERE mapx = ? AND mapy = ?", [$target_x, $target_y]);

                $this->turn_back_incoming_resource_tile_troops($target_x, $target_y, $event_id);

                if ($total_actually_looted >= (MAX_RESOURCES_PER_TILE - PERFECT_RESOURCE_PLUNDER_RANGE)) {
                    Achievement::unlock($attacker_user->get_user_id(), AchievementTypes::ACHIEVEMENT_PERFECT_PLUNDER);
                }
            } else {
                $this->db->execute_query("UPDATE resource_tiles_data SET food = food - ?, wood = wood - ?, stone = stone - ?, gold = gold - ? WHERE mapx = ? AND mapy = ?",
                    [$loot_f, $loot_w, $loot_s, $loot_g, $target_x, $target_y]);
            }

            // Save loot / Update event
            if ($is_success) {
                $this->db->execute_query(
                    "UPDATE events SET actionid = ?, arrivaltime = ?, loot_food = ?, loot_wood = ?, loot_stone = ?, loot_gold = ?, is_processing = 0 WHERE eventid = ?",
                    [ActionTypes::ACTION_RETURN_TROOPS, time() + (int)($row["arrivaltime"] - $row["buildingtime"]), $loot_f, $loot_w, $loot_s, $loot_g, $event_id]
                );
            } else {
                $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
            }
        } else {
            Messages::send_server_message($attacker_user->get_user_id(), $attacker_user->get_user_name(), MessageCategories::CATEGORY_PVE, [
                "template" => "plunder_no_raiders"
            ]);

            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + (int)($row["arrivaltime"] - $row["buildingtime"]), $event_id]);
        }

        Logger::get_instance()->log_game("ECONOMY", "TILE_PLUNDER", [
            "target_coords" => "$target_x:$target_y",
            "raiders_sent" => $raider_count,
            "raiders_lost" => $losses ?? 0,
            "loot" => $loot_data ?? [],
            "was_emptied" => $is_empty ?? false,
        ], $home_kingdom_id);
    }

    public function turn_back_incoming_resource_tile_troops(int $x, int $y, ?int $exclude_event_id = null): void
    {
        $now = time();
        $sql = "
            SELECT e.*, u.username, k.kingdomname 
            FROM events e 
            JOIN users u ON e.userid = u.id 
            JOIN kingdoms k ON e.kingdomid = k.id 
            WHERE e.targetid = ? 
              AND e.targetx = ? 
              AND e.targety = ? 
              AND e.actionid = ?
        ";
        $params = [MapFieldTypes::MAP_FIELD_RESOURCE_TILE, $x, $y, ActionTypes::ACTION_SEND_TROOPS];

        if ($exclude_event_id !== null) {
            $sql .= " AND e.eventid != ?";
            $params[] = $exclude_event_id;
        }

        $res_incoming = $this->db->execute_query($sql, $params);

        while ($inc = $res_incoming->fetch_assoc()) {
            $event_id = (int)$inc["eventid"];
            $user_id = (int)$inc["userid"];
            $already_marched = max(5, $now - (int)$inc["buildingtime"]);
            $new_arrival = $now + $already_marched;

            $this->db->execute_query("
                UPDATE events 
                SET actionid = ?, 
                    arrivaltime = ?, 
                    buildingtime = ?, 
                    buildingname = 'Lager erschöpft', 
                    is_processing = 0 
                WHERE eventid = ?
            ", [ActionTypes::ACTION_RETURN_TROOPS, $new_arrival, $now, $event_id]);

            $units_res = $this->db->execute_query("
                SELECT soldierid, soldiercount FROM sent_troops WHERE eventid = ?
            ", [$event_id]);

            $units_data = [];
            while ($u = $units_res->fetch_assoc()) {
                $units_data[] = [
                    "id" => (int)$u["soldierid"],
                    "count" => (int)$u["soldiercount"]
                ];
            }

            $turnback_json = [
                "template" => "resource_tile_depleted_early_return",
                "target_x" => $x,
                "target_y" => $y,
                "home_name" => $inc["kingdomname"],
                "units" => $units_data
            ];

            Messages::send_server_message($user_id, $inc["username"], MessageCategories::CATEGORY_PVE, $turnback_json);

            send_user_push(
                $user_id,
                "🌾 Vorratslager geplündert: Truppen kehren um",
                "Das Vorratslager bei ($x:$y) wurde vor deiner Ankunft geleert. Deine Truppen kehren vorzeitig um.",
                "troops",
                "overview.php"
            );
        }
    }

    private function process_empty_field_conquest(array $row, User $attacker_user): void
    {
        $event_id = $row["eventid"];
        $target_x = $row["targetx"];
        $target_y = $row["targety"];
        $uid = $attacker_user->get_user_id();

        $check_field = $this->db->execute_query("
            SELECT m.kingdomid, ft.fieldname 
            FROM map m 
            JOIN field_types ft ON m.fieldtype = ft.fieldid 
            WHERE m.mapx = ? AND m.mapy = ? FOR UPDATE",
            [$target_x, $target_y]
        )->fetch_assoc();

        $field_name = $check_field["fieldname"] ?? "Unbekannt";

        if (!$check_field || (int)$check_field["kingdomid"] !== MapFieldTypes::MAP_FIELD_EMPTY) {
            Messages::send_server_message($uid, $attacker_user->get_user_name(), MessageCategories::CATEGORY_DEFAULT, [
                "template" => "settle_result",
                "status" => "blocked",
                "target_x" => $target_x,
                "target_y" => $target_y,
                "field_name" => $field_name
            ]);
            return;
        }

        $res_curr = $this->db->execute_query("SELECT COUNT(*) FROM kingdoms WHERE userid = ? AND creation_method != " . KingdomCreationTypes::KINGDOM_CREATION_CONQUEST,
            [$uid]);
        $current_count = (int)$res_curr->fetch_column();

        $res_imp = $this->db->execute_query("
            SELECT IFNULL(MAX(t.techlevel), 0) FROM techs t JOIN kingdoms k ON t.kingdomid = k.id 
            WHERE k.userid = ? AND t.techid = ?
        ", [$uid, TechTypes::TECH_TYPE_IMPERIAL]);
        $imp_bonus = (int)$res_imp->fetch_column();
        $limit = min(GLOBAL_SETTLEMENT_MAX, BASE_SETTLEMENT_LIMIT + $imp_bonus);

        if ($current_count >= $limit) {
            Messages::send_server_message($uid, $attacker_user->get_user_name(), MessageCategories::CATEGORY_DEFAULT, [
                "template" => "settle_result",
                "status" => "limit_reached",
                "target_x" => $target_x,
                "target_y" => $target_y,
                "field_name" => $field_name
            ]);
            return;
        }

        $res = $this->db->execute_query(
            "SELECT soldiercount FROM sent_troops WHERE eventid = ? AND soldierid = ?",
            [$event_id, Soldiers::SOLDIER_SETTLER_WAGON]
        );
        $wagon_count = ($res->num_rows > 0) ? $res->fetch_column() : 0;

        if ($wagon_count > 0) {
            $chance = min(MAX_SETTLER_CHANCE, BASE_SETTLER_CHANCE + (($wagon_count - 1) * SETTLER_CHANCE_STEP));

            if (mt_rand(1, 100) <= ($chance * 100)) {
                $new_kingdom_obj = new Kingdom();
                $new_kingdom_id = $new_kingdom_obj->create_kingdom(
                    $attacker_user->get_user_id(),
                    $attacker_user->get_user_name(),
                    KingdomCreationTypes::KINGDOM_CREATION_FOUNDED,
                    $target_x,
                    $target_y
                );

                if ($new_kingdom_id) {
                    if ($wagon_count > 1) {
                        $this->db->execute_query(
                            "UPDATE sent_troops SET soldiercount = soldiercount - 1 WHERE eventid = ? AND soldierid = ?",
                            [$event_id, Soldiers::SOLDIER_SETTLER_WAGON]
                        );
                    } else {
                        $this->db->execute_query(
                            "DELETE FROM sent_troops WHERE eventid = ? AND soldierid = ?",
                            [$event_id, Soldiers::SOLDIER_SETTLER_WAGON]
                        );
                    }

                    Achievement::check($uid, [
                        AchievementTypes::ACHIEVEMENT_FOUNDED_KINGDOMS,
                        AchievementTypes::ACHIEVEMENT_KINGDOMS_COUNT
                    ]);

                    $founded_name = $new_kingdom_obj->get_kingdom_name();

                    Messages::send_server_message($uid, $attacker_user->get_user_name(), MessageCategories::CATEGORY_DEFAULT, [
                        "template" => "settle_result",
                        "status" => "success",
                        "founded_name" => $founded_name,
                        "target_x" => $target_x,
                        "target_y" => $target_y,
                        "field_name" => $field_name
                    ]);

                    Logger::get_instance()->log_game("ECONOMY", "KINGDOM_FOUNDED", [
                        "new_kingdom_id" => $new_kingdom_id,
                        "new_name" => $founded_name,
                        "x" => $target_x,
                        "y" => $target_y
                    ], $new_kingdom_id);
                } else {
                    Messages::send_server_message($uid, $attacker_user->get_user_name(), MessageCategories::CATEGORY_DEFAULT, [
                        "template" => "settle_result",
                        "status" => "creation_error"
                    ]);
                }
            } else {
                Messages::send_server_message($uid, $attacker_user->get_user_name(), MessageCategories::CATEGORY_DEFAULT, [
                    "template" => "settle_result",
                    "status" => "failed_roll",
                    "chance" => (int)($chance * 100),
                    "target_x" => $target_x,
                    "target_y" => $target_y,
                    "field_name" => $field_name
                ]);

                Logger::get_instance()->log_game("ECONOMY", "SETTLE_FAILED", [
                    "x" => $target_x,
                    "y" => $target_y,
                    "reason" => "Error or not free"
                ], $row["kingdomid"]);
            }
        } else {
            Messages::send_server_message($uid, $attacker_user->get_user_name(), MessageCategories::CATEGORY_DEFAULT, [
                "template" => "settle_result",
                "status" => "no_settlers",
                "target_x" => $target_x,
                "target_y" => $target_y,
                "field_name" => $field_name
            ]);
        }
    }

    private function process_spy_mission(
        array   $row,
        int     $atk_scouts,
        Kingdom $home_k,
        Kingdom $enemy_k,
        User    $attacker_user,
        int     $return_time
    ): void
    {
        $enemy_owner_id = $enemy_k->get_kingdom_owner_id();
        $enemy_owner_name = $enemy_k->get_kingdom_owner_name();
        $attacker_id = $attacker_user->get_user_id();
        $attacker_name = $attacker_user->get_user_name();
        $event_id = (int)$row["eventid"];

        $attacker_gid = $attacker_user->get_user_guild_id();
        $enemy_user_obj = new User($enemy_owner_id, $enemy_owner_name);
        $enemy_gid = $enemy_user_obj->get_user_guild_id();

        if ($attacker_gid > 0 && $attacker_gid === $enemy_gid) {
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]
            );

            $spy_abort_json = [
                "template" => "spy_aborted_guild",
                "opponent_name" => $enemy_owner_name,
                "target_kname" => $enemy_k->get_kingdom_name(),
                "target_x" => (int)$row["targetx"],
                "target_y" => (int)$row["targety"]
            ];

            Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $spy_abort_json);
            return;
        }

        // Scouts vs scouts
        $combat = $this->execute_stealth_combat(
            $event_id,
            Soldiers::SOLDIER_SCOUT,
            $atk_scouts,
            $attacker_id,
            $enemy_k
        );

        $atk_losses = $combat["atk_losses"];
        $def_scouts = $combat["def_scouts"];
        $def_losses = $combat["def_losses"];
        $survivors = $combat["survivors"];

        // Message for attacker
        if ($survivors > 0) {
            $attacker_json = [
                "template" => "spy_report",
                "success" => true,
                "target_kname" => $enemy_k->get_kingdom_name(),
                "opp_name" => $enemy_owner_name,
                "target_x" => $enemy_k->get_kingdom_map_x(),
                "target_y" => $enemy_k->get_kingdom_map_y(),
                "home_kname" => $home_k->get_kingdom_name(),
                "home_x" => $home_k->get_kingdom_map_x(),
                "home_y" => $home_k->get_kingdom_map_y(),
                "atk_scouts" => $atk_scouts,
                "atk_losses" => $atk_losses,
                "intel" => $this->get_scouted_kingdom_intel($enemy_k, $survivors, true)
            ];

            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]
            );
        } else {
            $attacker_json = [
                "template" => "spy_report",
                "success" => false,
                "target_kname" => $enemy_k->get_kingdom_name(),
                "opp_name" => $enemy_owner_name,
                "target_x" => $enemy_k->get_kingdom_map_x(),
                "target_y" => $enemy_k->get_kingdom_map_y(),
                "home_kname" => $home_k->get_kingdom_name(),
                "home_x" => $home_k->get_kingdom_map_x(),
                "home_y" => $home_k->get_kingdom_map_y(),
                "atk_scouts" => $atk_scouts,
                "atk_losses" => $atk_losses
            ];

            $this->db->execute_query("DELETE FROM sent_troops WHERE eventid = ?", [$event_id]);
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
        }

        // Message for defender
        $defender_json = [
            "template" => "spy_detected",
            "attacker_name" => $attacker_name,
            "home_kname" => $home_k->get_kingdom_name(),
            "home_x" => $home_k->get_kingdom_map_x(),
            "home_y" => $home_k->get_kingdom_map_y(),
            "target_kname" => $enemy_k->get_kingdom_name(),
            "target_x" => $enemy_k->get_kingdom_map_x(),
            "target_y" => $enemy_k->get_kingdom_map_y(),
            "atk_scouts" => $atk_scouts,
            "atk_losses" => $atk_losses,
            "def_scouts" => $def_scouts,
            "def_losses" => $def_losses,
            "all_eliminated" => ($survivors === 0)
        ];

        Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $attacker_json);
        Messages::send_server_message($enemy_owner_id, $enemy_owner_name, MessageCategories::CATEGORY_PVP, $defender_json);

        send_user_push(
            $enemy_owner_id,
            "🕵️ Späher gesichtet: " . $enemy_k->get_kingdom_name(),
            "Späher von $attacker_name wurden in {$enemy_k->get_kingdom_name()} entdeckt!",
            "combat",
            "messages.php?servermsgs"
        );

        Stats::update_player_stat($attacker_id, "spy_count");

        Logger::get_instance()->log_game("COMBAT", "SPY_RESULT", [
            "attacker_id" => $attacker_id,
            "defender_id" => $enemy_owner_id,
            "target_coords" => $row["targetx"] . ":" . $row["targety"],
            "scouts_sent" => $atk_scouts,
            "scouts_lost" => $atk_losses,
            "success" => ($survivors > 0)
        ], $home_k->get_kingdom_id());
    }

    private function get_scouted_kingdom_intel(Kingdom $enemy_k, int $survivors, bool $include_garrison = false): array
    {
        $intel = [
            "resources" => [
                "food" => $enemy_k->get_kingdom_food(),
                "wood" => $enemy_k->get_kingdom_wood(),
                "stone" => $enemy_k->get_kingdom_stone(),
                "gold" => $enemy_k->get_kingdom_gold(),
                "villager" => $enemy_k->get_kingdom_villager()
            ],
            "production" => [
                "food" => $enemy_k->get_kingdom_food_per_hour(),
                "wood" => $enemy_k->get_kingdom_wood_per_hour(),
                "stone" => $enemy_k->get_kingdom_stone_per_hour(),
                "gold" => $enemy_k->get_kingdom_gold_per_hour(),
                "villager" => $enemy_k->get_kingdom_villager_per_hour()
            ]
        ];

        // Wall values
        $wall_hp = $enemy_k->get_wall_hp();
        $wall_max_hp = $enemy_k->get_wall_max_hp();
        $wall_lvl = $enemy_k->get_kingdom_building_level(BuildingTypes::BUILDING_WALL);
        $wall_def = $enemy_k->calculate_wall_defense($wall_hp, $wall_lvl);
        $intel["wall"] = [
            "level" => $wall_lvl,
            "hp" => $wall_hp,
            "max_hp" => $wall_max_hp,
            "def" => $wall_def
        ];

        // TIER 2: Buildings
        if ($survivors >= SPY_INTEL_THRESHOLD_BUILDINGS) {
            $buildings = [];

            if ($survivors >= SPY_INTEL_THRESHOLD_TROOPS) {
                $b_res = $this->db->execute_query(
                    "SELECT buildingid, buildingname, buildinglevel FROM buildings WHERE kingdomid = ? ORDER BY buildinglevel DESC",
                    [$enemy_k->get_kingdom_id()]
                );
                while ($b = $b_res->fetch_assoc()) {
                    $buildings[] = [
                        "id" => (int)$b["buildingid"],
                        "name" => $b["buildingname"],
                        "level" => (int)$b["buildinglevel"]
                    ];
                }
            } else {
                $buildings[] = ["id" => BuildingTypes::BUILDING_TOWNCENTER, "name" => "Dorfzentrum", "level" => $enemy_k->get_kingdom_building_level(BuildingTypes::BUILDING_TOWNCENTER)];
                $buildings[] = ["id" => BuildingTypes::BUILDING_WALL, "name" => "Mauer", "level" => $enemy_k->get_kingdom_building_level(BuildingTypes::BUILDING_WALL)];
                $buildings[] = ["id" => BuildingTypes::BUILDING_STORAGE, "name" => "Lager", "level" => $enemy_k->get_kingdom_building_level(BuildingTypes::BUILDING_STORAGE)];
            }

            $intel["buildings"] = $buildings;
        }

        // TIER 3: Troops
        if ($include_garrison && $survivors >= SPY_INTEL_THRESHOLD_TROOPS) {
            $intel["garrison_scouted"] = true;
            $def_modifiers = $enemy_k->get_combat_modifiers();
            $res_sol_meta = $this->db->query("SELECT id, attack, defense, category FROM soldier_list");

            $sol_meta_map = [];
            while ($sm = $res_sol_meta->fetch_assoc()) {
                $sol_meta_map[(int)$sm["id"]] = $sm;
            }

            $total_garrison_atk = 0;
            $total_garrison_def = 0;
            $total_support_atk = 0;
            $total_support_def = 0;
            $calc_unit_power = static function (int $sid) use ($sol_meta_map, $def_modifiers): array {
                if (!isset($sol_meta_map[$sid])) {
                    return ["atk" => 0, "def" => 0];
                }

                $sm = $sol_meta_map[$sid];

                return CombatEngine::calculate_unit_stats(
                    (int)$sm["attack"],
                    (int)$sm["defense"],
                    (int)$sm["category"],
                    $def_modifiers
                );
            };

            $troops = [];
            $t_res = $this->db->execute_query(
                "SELECT soldierid, soldiercount FROM soldiers WHERE kingdomid = ? AND soldiercount > 0",
                [$enemy_k->get_kingdom_id()]
            );
            while ($t = $t_res->fetch_assoc()) {
                $sid = (int)$t["soldierid"];
                $cnt = (int)$t["soldiercount"];
                $power = $calc_unit_power($sid);
                $total_garrison_atk += ($cnt * $power["atk"]);
                $total_garrison_def += ($cnt * $power["def"]);
                $troops[] = [
                    "id" => $sid,
                    "count" => $cnt
                ];
            }
            $intel["troops"] = $troops;

            $support_troops = [];
            $st_res = $this->db->execute_query(
                "SELECT soldier_id, SUM(soldiercount) AS total_count 
                 FROM stationed_troops 
                 WHERE target_kingdom_id = ? 
                 GROUP BY soldier_id 
                 HAVING total_count > 0 
                 ORDER BY soldier_id",
                [$enemy_k->get_kingdom_id()]
            );
            while ($st = $st_res->fetch_assoc()) {
                $sid = (int)$st["soldier_id"];
                $cnt = (int)$st["total_count"];
                $power = $calc_unit_power($sid);
                $total_support_atk += ($cnt * $power["atk"]);
                $total_support_def += ($cnt * $power["def"]);
                $support_troops[] = [
                    "id" => $sid,
                    "count" => $cnt
                ];
            }

            if (!empty($support_troops)) {
                $intel["support_troops"] = $support_troops;
                $intel["support_atk"] = $total_support_atk;
                $intel["support_def"] = $total_support_def;
            }

            $intel["total_atk"] = $total_garrison_atk;
            $intel["total_def"] = $total_garrison_def;
        }

        // TIER 4: Techs
        if ($survivors >= SPY_INTEL_THRESHOLD_TECHS) {
            $techs = [];
            $t_res = $this->db->execute_query(
                "SELECT t.techid, t.techname, t.techlevel, tl.origin_building
                 FROM techs t
                 JOIN tech_list tl ON t.techid = tl.id
                 WHERE t.kingdomid = ? AND t.techlevel > 0
                 ORDER BY tl.origin_building, t.techlevel DESC, t.techid",
                [$enemy_k->get_kingdom_id()]
            );

            while ($t = $t_res->fetch_assoc()) {
                $techs[] = [
                    "id" => (int)$t["techid"],
                    "name" => $t["techname"],
                    "level" => (int)$t["techlevel"],
                    "origin_building" => (int)$t["origin_building"]
                ];
            }

            $intel["techs"] = $techs;
        }

        return $intel;
    }

    private function process_battle(array $row, Conquest $conquest, Kingdom $home_kingdom, Kingdom $enemy_kingdom, User $attacker_user, int $return_time): void
    {
        $attacker_id = $attacker_user->get_user_id();
        $attacker_name = $attacker_user->get_user_name();

        $enemy_user_id = $enemy_kingdom->get_kingdom_owner_id();
        $enemy_user_name = $enemy_kingdom->get_kingdom_owner_name();
        $enemy_user = new User($enemy_user_id, $enemy_user_name);

        $this->db->execute_query("SELECT id FROM kingdoms WHERE id = ? FOR UPDATE",
            [$enemy_kingdom->get_kingdom_id()]
        );

        if (Conquest::has_noob_protection($attacker_user->get_user_score(), $enemy_user->get_user_score())) {
            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $row["eventid"]]);

            Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, [
                "template" => "noob_protection",
                "opponent_name" => $enemy_user_name,
                "target_kname" => $enemy_kingdom->get_kingdom_name(),
                "target_x" => (int)$row["targetx"],
                "target_y" => (int)$row["targety"]
            ]);
            return;
        }

        if ($enemy_kingdom->has_new_kingdom_protection()) {
            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $row["eventid"]]);

            Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, [
                "template" => "noob_protection",
                "reason" => "new_kingdom",
                "opponent_name" => $enemy_user_name,
                "target_kname" => $enemy_kingdom->get_kingdom_name(),
                "target_x" => (int)$row["targetx"],
                "target_y" => (int)$row["targety"]
            ]);
            return;
        }

        $res_guilds = $this->db->execute_query("
            SELECT u1.guildid AS atk_gid, u2.guildid AS def_gid 
            FROM users u1, users u2 
            WHERE u1.id = ? AND u2.id = ?",
            [$attacker_id, $enemy_user_id]
        )->fetch_assoc();

        $is_now_ally = (!empty($res_guilds["atk_gid"]) && $res_guilds["atk_gid"] > 0 && $res_guilds["atk_gid"] === $res_guilds["def_gid"]);

        if ($is_now_ally) {
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $row["eventid"]]
            );

            $atk_notice = [
                "template" => "attack_aborted_guild",
                "opponent_name" => $enemy_user_name,
                "target_kname" => $enemy_kingdom->get_kingdom_name(),
                "target_x" => (int)$row["targetx"],
                "target_y" => (int)$row["targety"]
            ];
            Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $atk_notice);
            return;
        }

        // Initialize battle calculation
        $conquest->set_target_id($row["targetid"]);
        $conquest->set_enemy_kingdom($enemy_kingdom);
        $conquest->initialize_soldier_values();
        $conquest->get_enemy_soldiers();
        $conquest->set_initial_soldiers();
        $conquest->set_soldier_stats($home_kingdom, $enemy_kingdom);
        $wall_def_bonus = $conquest->calculate_wall_bonus();
        $conquest->calculate_battle_outcome();
        $conquest->calculate_loss_counts();

        $total_def_initial = $conquest->get_initial_enemy_count();
        $total_def_losses = $conquest->get_enemy_loss_count();
        $supporters_data = $conquest->apply_losses_to_stationed_troops();

        $atk_units = $conquest->get_battle_result_data(true);
        $def_units = $conquest->get_battle_result_data(false);

        Stats::update_player_stat($attacker_id, "units_fallen_pvp", $conquest->get_my_loss_count());
        Stats::update_player_stat($enemy_user_id, "units_fallen_pvp", $conquest->get_enemy_garrison_loss_count());
        Stats::update_player_stat($attacker_id, "units_defeated_pvp", $total_def_losses);
        Stats::update_player_stat($enemy_user_id, "units_defeated_pvp", $conquest->get_my_loss_count());

        // Variables for Battle Log
        $victory = ($total_def_losses == $total_def_initial);
        $wall_before = $enemy_kingdom->get_wall_hp();
        $wall_after = $conquest->calculate_wall_damage();

        // Battle Outcome Logic
        $no_defenders = ($total_def_initial == 0);
        $attacker_total_loss = ($conquest->get_initial_soldier_count() == $conquest->get_my_loss_count());
        $surviving_scouts = $conquest->get_surviving_count(Soldiers::SOLDIER_SCOUT);
        $def_units_for_attacker = $attacker_total_loss ? [] : $conquest->get_censored_defender_units();

        // Attacker Box Logic
        $is_mutual_annihilation = (!$no_defenders && $victory && $attacker_total_loss);

        if ($no_defenders) {
            // CASE A: No Defenders -> Troops always survive
            $outcome_code = "unhindered";
        } else if ($attacker_total_loss && $surviving_scouts <= 0) {
            // CASE B: Normal Battle, but all troops lost
            $outcome_code = "total_defeat";
        } else if ($victory) {
            // CASE C: Normal Battle against troops
            $outcome_code = "victory";
        } else {
            // Defender won
            $outcome_code = "repelled";
        }

        $outcome_code_defender = $is_mutual_annihilation ? "mutual_annihilation" : $outcome_code;

        // Conquering logic
        $conquest_code_attacker = null;
        $conquest_code_defender = null;
        $was_conquered = false;
        $conquest_chance = null;

        if ($victory && $conquest->has_conquerer()) {
            $conquest_chance = $conquest->get_conquering_rate($conquest->get_conquerer_count());
            $was_conquered = $this->handle_post_battle_conquest(
                $row, $conquest, $enemy_kingdom, $enemy_user, $attacker_user,
                $conquest_code_attacker, $conquest_code_defender
            );
        }

        // Score & Wall-Updates
        $this->db->execute_query("UPDATE users SET score = GREATEST(0, score - ?) WHERE id = ?", [$conquest->get_my_score_loss(), $attacker_id]);
        $this->db->execute_query("UPDATE users SET score = GREATEST(0, score - ?) WHERE id = ?", [$conquest->get_enemy_score_loss(), $enemy_user_id]);
        $enemy_kingdom->set_wall_hp($wall_after);

        // Event-Handling: Delete troops or send back
        $total_attacker_gone = $conquest->get_my_loss_count() + ($was_conquered ? 1 : 0);
        if ($total_attacker_gone >= $conquest->get_initial_soldier_count()) {
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);
        } else {
            $this->db->execute_query("UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $row["eventid"]]
            );
        }

        // Thieving logic
        $surviving_thieves = $conquest->get_surviving_count(Soldiers::SOLDIER_THIEF);
        $loot = [];

        if ($surviving_thieves > 0 && !$was_conquered) {
            $loot = $this->steal_kingdom_resources($home_kingdom, $enemy_kingdom, $surviving_thieves, (int)$row["eventid"], $attacker_id);
        }

        $scout_intel = null;

        if ($surviving_scouts > 0 && !$was_conquered) {
            $scout_intel = $this->get_scouted_kingdom_intel($enemy_kingdom, $surviving_scouts);
        }

        $total_losses_in_this_battle = $conquest->get_my_loss_count() + $conquest->get_enemy_loss_count();

        if ($total_losses_in_this_battle > 0) {
            Stats::update_global_stat("total_fallen_soldiers", $total_losses_in_this_battle);
        }

        // Send message to both sides and supporters
        $support_summary = [];
        foreach ($supporters_data as $sup) {
            $support_summary[] = [
                "username" => $sup["username"],
                "units" => $sup["units"]
            ];
        }

        $attacker_json = [
            "template" => "battle_pvp",
            "role" => "attacker",
            "attacker_name" => $attacker_name,
            "defender_name" => $enemy_user_name,
            "opponent_name" => $enemy_user_name,
            "opponent_kname" => $enemy_kingdom->get_kingdom_name(),
            "opp_x" => (int)$row["targetx"],
            "opp_y" => (int)$row["targety"],
            "my_kname" => $home_kingdom->get_kingdom_name(),
            "my_x" => $home_kingdom->get_kingdom_map_x(),
            "my_y" => $home_kingdom->get_kingdom_map_y(),
            "atk_units" => $atk_units,
            "def_units" => $def_units_for_attacker,
            "wall_before" => $wall_before,
            "wall_after" => $wall_after,
            "wall_defense" => $wall_def_bonus,
            "outcome" => $outcome_code,
            "conquest" => $conquest_code_attacker,
            "loot" => $loot,
            "scout_intel" => $scout_intel
        ];

        $defender_json = [
            "template" => "battle_pvp",
            "role" => "defender",
            "attacker_name" => $attacker_name,
            "defender_name" => $enemy_user_name,
            "opponent_name" => $attacker_name,
            "opponent_kname" => $home_kingdom->get_kingdom_name(),
            "opp_x" => $home_kingdom->get_kingdom_map_x(),
            "opp_y" => $home_kingdom->get_kingdom_map_y(),
            "my_kname" => $enemy_kingdom->get_kingdom_name(),
            "my_x" => (int)$row["targetx"],
            "my_y" => (int)$row["targety"],
            "atk_units" => $def_units,
            "def_units" => $atk_units,
            "wall_before" => $wall_before,
            "wall_after" => $wall_after,
            "wall_defense" => $wall_def_bonus,
            "outcome" => $outcome_code_defender,
            "conquest" => $conquest_code_defender,
            "loot" => $loot,
            "support_summary" => $support_summary,
        ];

        // Send server messages to both sides
        Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $attacker_json);
        Messages::send_server_message($enemy_user_id, $enemy_user_name, MessageCategories::CATEGORY_PVP, $defender_json);

        // Send whole battle report to all supporters
        foreach ($supporters_data as $sup_uid => $sup_info) {
            $supporter_json = [
                "template" => "battle_pvp",
                "role" => "supporter",
                "attacker_name" => $attacker_name,
                "defender_name" => $enemy_user_name,
                "opponent_name" => $attacker_name,
                "opponent_kname" => $home_kingdom->get_kingdom_name(),
                "opp_x" => $home_kingdom->get_kingdom_map_x(),
                "opp_y" => $home_kingdom->get_kingdom_map_y(),
                "my_kname" => $enemy_kingdom->get_kingdom_name(),
                "my_x" => (int)$row["targetx"],
                "my_y" => (int)$row["targety"],
                "atk_units" => $def_units,
                "def_units" => $atk_units,
                "wall_before" => $wall_before,
                "wall_after" => $wall_after,
                "wall_defense" => $wall_def_bonus,
                "outcome" => $outcome_code_defender,
                "conquest" => $conquest_code_defender,
                "my_support_units" => $sup_info["units"]
            ];
            Messages::send_server_message($sup_uid, $sup_info["username"], MessageCategories::CATEGORY_PVP, $supporter_json);

            send_user_push(
                $sup_uid,
                "🛡️ Unterstützungskampf: {$enemy_kingdom->get_kingdom_name()}",
                "Deine Truppen waren in {$enemy_kingdom->get_kingdom_name()} in eine Schlacht gegen $attacker_name verwickelt!",
                "combat",
                "messages.php?servermsgs"
            );
        }

        // Send push message
        $def_kname = $enemy_kingdom->get_kingdom_name();
        if ($is_mutual_annihilation) {
            $battle_title = "⚔️ Gegenseitige Vernichtung: $def_kname";
            $battle_text = "In $def_kname fielen alle Verteidiger sowie die gesamte Armee von $attacker_name!";
        } else if ($victory) {
            $battle_title = "🚨 Überrannt: $def_kname";
            $battle_text = "Dein Königreich $def_kname wurde von $attacker_name überrannt!";
        } else {
            $battle_title = "🛡️ Verteidigt: $def_kname";
            $battle_text = "Deine Verteidiger in $def_kname haben den Angriff von $attacker_name erfolgreich abgewehrt!";
        }

        send_user_push(
            $enemy_user_id,
            $battle_title,
            $battle_text,
            "combat",
            "messages.php?servermsgs"
        );

        // Logging
        $log_details = [
            "attacker_id" => $attacker_id,
            "defender_id" => $enemy_user_id,
            "target_coords" => $row["targetx"] . ":" . $row["targety"],
            "troops_sent" => $conquest->get_initial_soldiers_detailed(),
            "troops_defender" => $conquest->get_initial_enemy_detailed(),
            "losses_attacker" => $conquest->get_attacker_losses_detailed(),
            "losses_defender" => $conquest->get_defender_losses_detailed(),
            "wall_before" => $wall_before,
            "wall_after" => $wall_after
        ];

        if ($conquest_chance !== null) {
            $log_details["conquest_chance"] = $conquest_chance;
            $log_details["conquered"] = $was_conquered;
        }

        Logger::get_instance()->log_game("COMBAT", "RESULT", $log_details, $row["kingdomid"]);

        Stats::update_global_stat("total_battles");
    }

    private function handle_post_battle_conquest(array $row, Conquest $conquest, Kingdom $enemy_kingdom, User $enemy_user,
                                                 User  $attacker_user, ?array &$conquest_data_out, ?array &$defender_conquest_out): bool
    {
        $rate = $conquest->get_conquering_rate($conquest->get_conquerer_count());
        $is_conquered = $conquest->is_conquered($rate);

        if ($is_conquered) {
            $this->db->execute_query("DELETE FROM events WHERE kingdomid = ? AND actionid IN (?, ?, ?, ?, ?)",
                [
                    $enemy_kingdom->get_kingdom_id(),
                    ActionTypes::ACTION_BUILD_BUILDING,
                    ActionTypes::ACTION_RESEARCH_TECH,
                    ActionTypes::ACTION_SMITHY_UPGRADE,
                    ActionTypes::ACTION_BUILD_TROOPS,
                    ActionTypes::ACTION_UPGRADE_TROOPS
                ]
            );

            $c_id = Soldiers::SOLDIER_CONQUEROR;
            $soldier_types = $conquest->get_soldier_types();
            $score_loss = $soldier_types[$c_id]["score"];

            // Score decrease for losing one Conquerer
            $this->db->execute_query("UPDATE users SET score = GREATEST(0, score - ?) WHERE id = ?", [$score_loss, $attacker_user->get_user_id()]);

            $this->db->execute_query($conquest->get_conquerer_count() <= 1 ? "DELETE FROM sent_troops WHERE eventid = ? AND soldierid = ?"
                : "UPDATE sent_troops SET soldiercount = soldiercount - 1 WHERE eventid = ? AND soldierid = ?", [$row["eventid"], $c_id]);

            // Check: Is it the last kingdom of the defender?
            $k_count_res = $this->db->execute_query("SELECT COUNT(*) FROM kingdoms WHERE userid = ?", [$enemy_user->get_user_id()]);
            $has_more_kingdoms = ($k_count_res->fetch_column() > 1);

            // Get all Buildings for score loss
            $base_buildings = implode(',', [BuildingTypes::BUILDING_TOWNCENTER, BuildingTypes::BUILDING_WALL, BuildingTypes::BUILDING_STORAGE]);

            $res_b_score = $this->db->execute_query("
                SELECT SUM(
                    IF(b.buildingid IN ($base_buildings), GREATEST(0, (b.buildinglevel * (b.buildinglevel + 1) / 2) - 1) * bl.buildingscore, 
                    (b.buildinglevel * (b.buildinglevel + 1) / 2) * bl.buildingscore)
                ) AS loss 
                FROM buildings b 
                JOIN building_list bl ON b.buildingid = bl.id 
                WHERE b.kingdomid = ? AND b.buildingid != " . BuildingTypes::BUILDING_EMBASSY, [$enemy_kingdom->get_kingdom_id()]);
            $village_building_score = (int)($res_b_score->fetch_assoc()["loss"] ?? 0);

            // Get all techs for score loss
            $res_t_score = $this->db->execute_query("
                SELECT SUM((t.techlevel * (t.techlevel + 1) / 2) * tl.techscore) AS loss 
                FROM techs t 
                JOIN tech_list tl ON t.techid = tl.id 
                WHERE t.kingdomid = ? AND t.techid != ?",
                [$enemy_kingdom->get_kingdom_id(), TechTypes::TECH_TYPE_IMPERIAL]
            );
            $village_tech_score = (int)($res_t_score->fetch_assoc()["loss"] ?? 0);

            // Total of the kingdom
            $total_village_value = $village_building_score + $village_tech_score;

            // Defender still has some other kingdoms
            if ($has_more_kingdoms) {
                $now = time();
                $conquered_kid = $enemy_kingdom->get_kingdom_id();
                $conquered_name = $enemy_kingdom->get_kingdom_name();
                $tx = $enemy_kingdom->get_kingdom_map_x();
                $ty = $enemy_kingdom->get_kingdom_map_y();
                $old_owner_id = $enemy_user->get_user_id();

                $res_inc_station = $this->db->execute_query("
                    SELECT e.eventid, e.buildingtime, k.kingdomname AS home_name
                    FROM events e
                    JOIN kingdoms k ON e.kingdomid = k.id
                    WHERE e.targetid = ?
                      AND e.userid = ?
                      AND e.actionid = ?
                ", [$conquered_kid, $old_owner_id, ActionTypes::ACTION_SEND_TROOPS]);

                while ($inc = $res_inc_station->fetch_assoc()) {
                    $inc_event_id = (int)$inc["eventid"];
                    $already_marched = max(5, $now - (int)$inc["buildingtime"]);
                    $new_arrival = $now + $already_marched;

                    $this->db->execute_query("
                        UPDATE events
                        SET actionid = ?,
                            arrivaltime = ?,
                            buildingtime = ?,
                            buildingname = 'Ziel erobert',
                            is_processing = 0
                        WHERE eventid = ?
                    ", [ActionTypes::ACTION_RETURN_TROOPS, $new_arrival, $now, $inc_event_id]);

                    $units_res = $this->db->execute_query(
                        "SELECT soldierid, soldiercount FROM sent_troops WHERE eventid = ?",
                        [$inc_event_id]
                    );
                    $units_data = [];
                    while ($u = $units_res->fetch_assoc()) {
                        $units_data[] = [
                            "id" => (int)$u["soldierid"],
                            "count" => (int)$u["soldiercount"]
                        ];
                    }

                    $turnback_json = [
                        "template" => "station_target_conquered_early_return",
                        "target_name" => $conquered_name,
                        "target_x" => $tx,
                        "target_y" => $ty,
                        "home_name" => $inc["home_name"],
                        "units" => $units_data
                    ];
                    Messages::send_server_message($old_owner_id, $enemy_user->get_user_name(), MessageCategories::CATEGORY_PVP, $turnback_json);

                    send_user_push(
                        $old_owner_id,
                        "🛡️ Stationierung abgebrochen: Truppen kehren um",
                        "Dein Ziel-Königreich $conquered_name ($tx:$ty) wurde erobert. Deine Truppen kehren um.",
                        "troops",
                        "overview.php"
                    );
                }

                // Remove score from defender
                $this->db->execute_query("UPDATE users SET score = GREATEST(0, score - ?) WHERE id = ?", [$total_village_value, $enemy_user->get_user_id()]);
                // Add score to attacker
                $this->db->execute_query("UPDATE users SET score = score + ? WHERE id = ?", [$total_village_value, $attacker_user->get_user_id()]);
                Achievement::check($attacker_user->get_user_id(), AchievementTypes::ACHIEVEMENT_SCORE);

                if ($enemy_kingdom->get_kingdom_id() == $enemy_user->get_main_kingdom()) {
                    $new_main_id = $this->db->execute_query("SELECT id FROM kingdoms WHERE userid = ? AND id != ? LIMIT 1",
                        [$enemy_user->get_user_id(), $enemy_kingdom->get_kingdom_id()])->fetch_column();

                    if ($new_main_id) {
                        $this->db->execute_query("UPDATE users SET mainkingdom = ? WHERE id = ?", [$new_main_id, $enemy_user->get_user_id()]);

                        // Move Embassy, if it exists
                        $check_embassy = $this->db->execute_query(
                            "SELECT buildinglevel FROM buildings WHERE kingdomid = ? AND buildingid = ?",
                            [$enemy_kingdom->get_kingdom_id(), BuildingTypes::BUILDING_EMBASSY]
                        );

                        if ($check_embassy->num_rows > 0) {
                            $this->db->execute_query(
                                "UPDATE buildings SET kingdomid = ? WHERE kingdomid = ? AND buildingid = ?",
                                [$new_main_id, $enemy_kingdom->get_kingdom_id(), BuildingTypes::BUILDING_EMBASSY]
                            );
                        }

                        // Move Imperial Tech, if it exists
                        $check_imperium = $this->db->execute_query(
                            "SELECT techlevel FROM techs WHERE kingdomid = ? AND techid = ?",
                            [$enemy_kingdom->get_kingdom_id(), TechTypes::TECH_TYPE_IMPERIAL]
                        );

                        if ($check_imperium->num_rows > 0) {
                            $this->db->execute_query(
                                "UPDATE techs SET kingdomid = ? WHERE kingdomid = ? AND techid = ?",
                                [$new_main_id, $enemy_kingdom->get_kingdom_id(), TechTypes::TECH_TYPE_IMPERIAL]
                            );
                        }
                    }
                }

                $fallback_kid = !empty($new_main_id) ? (int)$new_main_id : $enemy_user->get_main_kingdom();
                if ($fallback_kid > 0 && $fallback_kid !== $conquered_kid) {
                    $this->db->execute_query(
                        "UPDATE mine_stationed_troops SET kingdom_id = ? WHERE user_id = ? AND kingdom_id = ?",
                        [$fallback_kid, $old_owner_id, $conquered_kid]
                    );
                    $this->db->execute_query(
                        "UPDATE marketplace SET kingdomid = ? WHERE userid = ? AND kingdomid = ?",
                        [$fallback_kid, $old_owner_id, $conquered_kid]
                    );
                    $this->db->execute_query(
                        "UPDATE stationed_troops SET source_kingdom_id = ? WHERE owner_id = ? AND source_kingdom_id = ?",
                        [$fallback_kid, $old_owner_id, $conquered_kid]
                    );
                    $this->db->execute_query(
                        "UPDATE sent_troops st
                         JOIN events e ON st.eventid = e.eventid
                         SET st.source_kingdom_id = ?
                         WHERE e.userid = ? AND st.source_kingdom_id = ? AND e.actionid IN (?, ?)",
                        [$fallback_kid, $old_owner_id, $conquered_kid, ActionTypes::ACTION_SEND_TROOPS, ActionTypes::ACTION_STATION_TROOPS]
                    );
                    $this->db->execute_query(
                        "UPDATE events SET kingdomid = ? WHERE userid = ? AND kingdomid = ? AND actionid IN (?, ?)",
                        [$fallback_kid, $old_owner_id, $conquered_kid, ActionTypes::ACTION_SEND_TROOPS, ActionTypes::ACTION_STATION_TROOPS]
                    );
                    $this->db->execute_query(
                        "UPDATE guild_fortress_troops gft_old
                         JOIN guild_fortress_troops gft_new
                           ON gft_new.fortress_id = gft_old.fortress_id
                          AND gft_new.user_id = gft_old.user_id
                          AND gft_new.kingdom_id = ?
                          AND gft_new.soldier_id = gft_old.soldier_id
                         SET gft_new.soldiercount = gft_new.soldiercount + gft_old.soldiercount,
                             gft_new.work_contributed = gft_new.work_contributed + gft_old.work_contributed
                         WHERE gft_old.user_id = ? AND gft_old.kingdom_id = ?",
                        [$fallback_kid, $old_owner_id, $conquered_kid]
                    );
                    $this->db->execute_query(
                        "DELETE gft_old FROM guild_fortress_troops gft_old
                         JOIN guild_fortress_troops gft_new
                           ON gft_new.fortress_id = gft_old.fortress_id
                          AND gft_new.user_id = gft_old.user_id
                          AND gft_new.kingdom_id = ?
                          AND gft_new.soldier_id = gft_old.soldier_id
                         WHERE gft_old.user_id = ? AND gft_old.kingdom_id = ?",
                        [$fallback_kid, $old_owner_id, $conquered_kid]
                    );
                    $this->db->execute_query(
                        "UPDATE guild_fortress_troops SET kingdom_id = ? WHERE user_id = ? AND kingdom_id = ?",
                        [$fallback_kid, $old_owner_id, $conquered_kid]
                    );
                }
            } else {
                // Give attacker score
                $this->db->execute_query("UPDATE users SET score = score + ? WHERE id = ?", [$total_village_value, $attacker_user->get_user_id()]);
                Achievement::check($attacker_user->get_user_id(), AchievementTypes::ACHIEVEMENT_SCORE);

                // Defender was completely destroyed -> defender starts over again
                $this->db->execute_query("UPDATE users SET score = ?, ranking_points = ? WHERE id = ?",
                    [STARTING_SCORE, STARTING_SCORE, $enemy_user->get_user_id()]
                );
                $this->db->execute_query("DELETE FROM events WHERE userid = ? AND guild_id IS NULL", [$enemy_user->get_user_id()]);

                $res_stationed = $this->db->execute_query("
                    SELECT st.target_kingdom_id, k.userid as host_uid, k.username as host_name, k.kingdomname as host_kname
                    FROM stationed_troops st
                    JOIN kingdoms k ON st.target_kingdom_id = k.id
                    WHERE st.owner_id = ?
                    GROUP BY st.target_kingdom_id, k.userid, k.username, k.kingdomname
                ", [$enemy_user->get_user_id()]);

                while ($host = $res_stationed->fetch_assoc()) {
                    $disband_json = [
                        "template" => "support_disbanded",
                        "host_kname" => $host["host_kname"],
                        "ally_name" => $enemy_user->get_user_name()
                    ];
                    Messages::send_server_message((int)$host["host_uid"], $host["host_name"], MessageCategories::CATEGORY_GUILD, $disband_json);
                }

                $this->db->execute_query("DELETE FROM stationed_troops WHERE owner_id = ?", [$enemy_user->get_user_id()]);
                $this->db->execute_query("DELETE FROM marketplace WHERE userid = ?", [$enemy_user->get_user_id()]);
                $this->db->execute_query(
                    "UPDATE mines m SET
                        m.claimed_user_id = (SELECT mst.user_id FROM mine_stationed_troops mst WHERE mst.mine_id = m.id AND mst.user_id != ? LIMIT 1),
                        m.claimed_guild_id = IF(
                            EXISTS(SELECT 1 FROM mine_stationed_troops mst WHERE mst.mine_id = m.id AND mst.user_id != ?),
                            m.claimed_guild_id,
                            NULL
                        )
                     WHERE m.claimed_user_id = ?",
                    [$enemy_user->get_user_id(), $enemy_user->get_user_id(), $enemy_user->get_user_id()]
                );
                $this->db->execute_query("DELETE FROM mine_stationed_troops WHERE user_id = ?", [$enemy_user->get_user_id()]);

                $new_k_id = new Kingdom()->create_kingdom($enemy_user->get_user_id(), $enemy_user->get_user_name());

                if ($new_k_id) {
                    $this->db->execute_query("UPDATE users SET mainkingdom = ? WHERE id = ?", [$new_k_id, $enemy_user->get_user_id()]);
                }

                new GuildFortress()->remove_user_troops_on_wipe($enemy_user->get_user_id());
            }

            // Safety deletion for Embassy, Imperial and Alchemylab for the conquered kingdom
            $this->db->execute_query("DELETE FROM buildings WHERE kingdomid = ? AND buildingid = ?",
                [$enemy_kingdom->get_kingdom_id(), BuildingTypes::BUILDING_EMBASSY]);
            $this->db->execute_query("DELETE FROM techs WHERE kingdomid = ? AND techid = ?",
                [$enemy_kingdom->get_kingdom_id(), TechTypes::TECH_TYPE_IMPERIAL]);
            $this->db->execute_query("DELETE FROM kingdom_alchemy WHERE kingdom_id = ?",
                [$enemy_kingdom->get_kingdom_id()]);

            // Kingdom now belongs to the attacker
            $this->db->execute_query("UPDATE kingdoms SET userid = ?, username = ?, creation_method = ?, created_at = ? WHERE id = ?",
                [$attacker_user->get_user_id(), $attacker_user->get_user_name(), KingdomCreationTypes::KINGDOM_CREATION_CONQUEST,
                    time(), $enemy_kingdom->get_kingdom_id()]);

            Achievement::check($attacker_user->get_user_id(), AchievementTypes::ACHIEVEMENT_KINGDOMS_COUNT);

            // Message for Attacker and Defender
            $conquest_data_out = "conquered_attacker";
            $defender_conquest_out = !$has_more_kingdoms ? "conquered_defender_wiped" : "conquered_defender";

            return true;
        } else {
            $conquest_data_out = "failed_attacker";
            $defender_conquest_out = null;
            return false;
        }
    }

    public function check_watchtower_notifications(?int $specific_user_id = null): void
    {
        $current_time = time();
        $user_filter = $specific_user_id
            ? " AND (k.userid = $specific_user_id OR EXISTS (
                SELECT 1 FROM stationed_troops st_wt
                WHERE st_wt.target_kingdom_id = k.id
                  AND st_wt.owner_id = $specific_user_id
                  AND st_wt.soldiercount > 0
            ))"
            : "";

        $query = "
        SELECT e.eventid, e.userid AS attacker_id, e.arrivaltime, e.targetid, e.kingdomid AS source_id, 
               k.userid, k.username, k.kingdomname, k.last_watchtower_push,
               IFNULL(t_intel.techlevel, 0) AS intel_level
        FROM events e
            JOIN kingdoms k ON e.targetid = k.id
            JOIN buildings b ON k.id = b.kingdomid 
                AND b.buildingid = " . BuildingTypes::BUILDING_WATCHTOWER . " 
                AND b.buildinglevel > 0
            LEFT JOIN kingdom_boosts kb_wt ON k.id = kb_wt.kingdomid 
                AND kb_wt.resource_type = " . ResourceTypes::RESOURCE_TYPE_WATCHTOWER . " 
                AND kb_wt.ticks_remaining > 0
            LEFT JOIN techs t_intel ON k.id = t_intel.kingdomid 
                AND t_intel.techid = " . TechTypes::TECH_TYPE_ARCANE_INTEL . "
            WHERE e.actionid = " . ActionTypes::ACTION_SEND_TROOPS . "
              AND e.userid != k.userid
              AND e.notification_sent = 0
              AND e.arrivaltime <= ($current_time + (b.buildinglevel * " . WATCHTOWER_DETECTION_PER_LEVEL . ") + IFNULL(kb_wt.boost_amount, 0))
              AND EXISTS (
                  SELECT 1 FROM sent_troops st 
                  WHERE st.eventid = e.eventid 
                  HAVING MAX(st.soldierid NOT IN (" . Soldiers::SOLDIER_SCOUT . ", " . Soldiers::SOLDIER_THIEF . ")) = 1
                      OR COUNT(DISTINCT st.soldierid) > 1
              )
            $user_filter
        ";

        $results = $this->db->query($query);
        $push_queue = [];

        foreach ($results as $row) {
            $this->db->execute_query(
                "UPDATE events SET notification_sent = 1 WHERE eventid = ? AND notification_sent = 0",
                [$row["eventid"]]
            );

            if ($this->db->affected_rows !== 1) {
                continue;
            }

            $wt_json = Conquest::build_watchtower_alert_data($row, $current_time);
            $intel_level = $wt_json["intel_level"];
            $time_to_arrival = convert_sec_to_str($wt_json["arrival_seconds"]);
            $kid = (int)$row["targetid"];
            $owner_id = (int)$row["userid"];
            $attacker_id = (int)$row["attacker_id"];

            Messages::send_server_message($owner_id, $row["username"], MessageCategories::CATEGORY_PVP, $wt_json);

            $supporters = $this->db->execute_query(
                "SELECT DISTINCT u.id, u.username
             FROM stationed_troops st
             JOIN users u ON st.owner_id = u.id
             WHERE st.target_kingdom_id = ?
               AND st.soldiercount > 0
               AND st.owner_id != ?
               AND st.owner_id != ?",
                [$kid, $owner_id, $attacker_id]
            )->fetch_all(MYSQLI_ASSOC);

            if (!empty($supporters)) {
                $sup_wt_json = $wt_json;
                $sup_wt_json["kingdom_name"] = $row["kingdomname"] . " (" . $row["username"] . ")";
                foreach ($supporters as $sup) {
                    Messages::send_server_message((int)$sup["id"], $sup["username"], MessageCategories::CATEGORY_PVP, $sup_wt_json);
                }
            }

            if (!isset($push_queue[$kid])) {
                $push_queue[$kid] = [
                    "user_id" => $owner_id,
                    "owner_name" => $row["username"],
                    "kingdom_name" => $row["kingdomname"],
                    "last_push" => (int)$row["last_watchtower_push"],
                    "has_time_intel" => ($intel_level >= 1),
                    "earliest_arrival" => $time_to_arrival,
                    "supporters" => $supporters,
                    "count" => 0
                ];
            }
            $push_queue[$kid]["count"]++;
        }

        // Push notifications
        foreach ($push_queue as $kid => $data) {
            if (($current_time - $data["last_push"]) >= WATCHTOWER_PUSH_COOLDOWN) {
                $arrival_text = $data["has_time_intel"] ? " Ankunft in ca. {$data["earliest_arrival"]}." : "";

                if ($data["count"] === 1) {
                    $push_title = "⚠️ Wachturm: " . $data["kingdom_name"];
                    $push_body = "Feindliche Truppen vor {$data["kingdom_name"]} gesichtet!$arrival_text";
                    $sup_body = "Feindliche Truppen vor {$data["kingdom_name"]} ({$data["owner_name"]}) gesichtet!$arrival_text";
                } else {
                    $push_title = "🚨 Alarm: " . $data["kingdom_name"];
                    $push_body = "{$data["count"]} feindliche Angriffswellen im Anmarsch auf {$data["kingdom_name"]}!$arrival_text";
                    $sup_body = "{$data["count"]} feindliche Angriffswellen im Anmarsch auf {$data["kingdom_name"]} ({$data["owner_name"]})!$arrival_text";
                }

                send_user_push($data["user_id"], $push_title, $push_body, "combat", "overview.php");

                foreach (($data["supporters"] ?? []) as $sup) {
                    send_user_push((int)$sup["id"], "⚠️ Wachturm (Hilfe): " . $data["kingdom_name"], $sup_body, "combat", "overview.php");
                }

                $this->db->execute_query("UPDATE kingdoms SET last_watchtower_push = ? WHERE id = ?", [$current_time, $kid]);
            }
        }

        $this->check_fortress_watchtower_notifications($specific_user_id);
    }

    private function check_fortress_watchtower_notifications(?int $specific_user_id = null): void
    {
        $now = time();
        $guild_filter_sql = "";
        $params = [$now];

        if ($specific_user_id !== null && $specific_user_id > 0) {
            $user_gid = (int)($this->db->execute_query(
                "SELECT guildid FROM users WHERE id = ?",
                [$specific_user_id]
            )->fetch_column() ?? -1);
            if ($user_gid <= 0) {
                return;
            }
            $guild_filter_sql = " AND gf.guild_id = ?";
            $params[] = $user_gid;
        }

        $query = "
            SELECT e.eventid, e.arrivaltime, e.targetid, e.source_fortress_id,
                   gf.id AS fortress_id, gf.guild_id,
                   CONCAT(gf.name, ' (Gildenfestung)') AS kingdomname,
                   gf.name AS raw_fortress_name, gf.last_watchtower_push,
                   IFNULL(gft_intel.techlevel, 0) AS intel_level
            FROM events e
            JOIN guild_fortresses gf ON e.targetid = gf.id AND gf.is_built = 1
            JOIN guild_fortress_buildings gfb_wt
                 ON gfb_wt.fortress_id = gf.id
                AND gfb_wt.buildingid = " . BuildingTypes::BUILDING_WATCHTOWER . "
                AND gfb_wt.buildinglevel > 0
            LEFT JOIN guild_fortress_techs gft_intel
                 ON gft_intel.fortress_id = gf.id
                AND gft_intel.techid = " . TechTypes::TECH_TYPE_ARCANE_INTEL . "
            WHERE e.actionid = " . ActionTypes::ACTION_FORTRESS_SEND_TROOPS . "
              AND e.notification_sent = 0
              AND e.is_processing = 0
              AND e.arrivaltime <= (? + (gfb_wt.buildinglevel * " . WATCHTOWER_DETECTION_PER_LEVEL . "))
              AND EXISTS (
                  SELECT 1 FROM guild_fortress_march_troops gfmt
                  WHERE gfmt.eventid = e.eventid
                  HAVING MAX(gfmt.soldierid NOT IN (" . Soldiers::SOLDIER_SCOUT . ", " . Soldiers::SOLDIER_THIEF . ")) = 1
                      OR COUNT(DISTINCT gfmt.soldierid) > 1
              )
              $guild_filter_sql
        ";

        $results = $this->db->execute_query($query, $params);
        $push_queue = [];

        foreach ($results as $row) {
            $this->db->execute_query(
                "UPDATE events SET notification_sent = 1 WHERE eventid = ? AND notification_sent = 0",
                [$row["eventid"]]
            );
            if ($this->db->affected_rows !== 1) {
                continue;
            }

            $wt_json = Conquest::build_watchtower_alert_data($row, $now, true);
            $fid = (int)$row["fortress_id"];
            $def_gid = (int)$row["guild_id"];

            $members = $this->db->execute_query(
                "SELECT id, username FROM users WHERE guildid = ?",
                [$def_gid]
            )->fetch_all(MYSQLI_ASSOC);

            foreach ($members as $m) {
                Messages::send_server_message((int)$m["id"], $m["username"], MessageCategories::CATEGORY_PVP, $wt_json);
            }

            if (!isset($push_queue[$fid])) {
                $push_queue[$fid] = [
                    "name" => $row["raw_fortress_name"],
                    "last_push" => (int)$row["last_watchtower_push"],
                    "has_time_intel" => ($wt_json["intel_level"] >= 1),
                    "earliest_arrival" => convert_sec_to_str($wt_json["arrival_seconds"]),
                    "members" => $members,
                    "count" => 0,
                ];
            }
            $push_queue[$fid]["count"]++;
        }

        foreach ($push_queue as $fid => $data) {
            if (($now - $data["last_push"]) >= WATCHTOWER_PUSH_COOLDOWN) {
                $arrival_txt = $data["has_time_intel"] ? " Ankunft in ca. {$data["earliest_arrival"]}." : "";
                $title = ($data["count"] === 1)
                    ? "⚠️ Festungs-Wachturm: {$data["name"]}"
                    : "🚨 Festungs-Alarm: {$data["name"]}";
                $body = ($data["count"] === 1)
                    ? "Feindliche Truppen vor eurer Gildenfestung {$data["name"]} gesichtet!$arrival_txt"
                    : "{$data["count"]} feindliche Wellen im Anmarsch auf {$data["name"]}!$arrival_txt";
                foreach ($data["members"] as $m) {
                    send_user_push((int)$m["id"], $title, $body, "combat", "overview.php");
                }
                $this->db->execute_query("UPDATE guild_fortresses SET last_watchtower_push = ? WHERE id = ?", [$now, $fid]);
            }
        }
    }

    private function load_soldier_data(): array
    {
        if (self::$cached_soldiers !== null) {
            return self::$cached_soldiers;
        }

        $soldiers = [];
        $res = $this->db->execute_query("SELECT * FROM soldier_list");

        foreach ($res as $row) {
            $s = new Soldier();
            $s->fill_from_row($row);
            $soldiers[$row["id"]] = $s;
        }

        self::$cached_soldiers = $soldiers;

        return $soldiers;
    }

    public function handle_event(array $row): void
    {
        switch ($row["actionid"]) {
            case ActionTypes::ACTION_RESEARCH_TECH:
                if ($row["guild_id"] !== null) {
                    $this->handle_guild_research($row);
                } else {
                    $this->handle_research($row);
                }
                break;
            case ActionTypes::ACTION_SMITHY_UPGRADE:
                $this->handle_research($row);
                break;
            case ActionTypes::ACTION_BUILD_BUILDING:
                $this->handle_building($row);
                break;
            case ActionTypes::ACTION_BUILD_TROOPS:
                $this->handle_recruitment($row);
                break;
            case ActionTypes::ACTION_SEND_TROOPS:
                $this->handle_combat($row);
                break;
            case ActionTypes::ACTION_RETURN_TROOPS:
            case ActionTypes::ACTION_SUPPORT_RETURN:
                $this->handle_troop_return($row);
                break;
            case ActionTypes::ACTION_RECEIVE_RESOURCES:
                $this->handle_resource_transfer($row);
                break;
            case ActionTypes::ACTION_RETURN_RESOURCES:
                $owner_id = (int)$row["userid"];
                $origin_kingdom_id = (int)$row["kingdomid"];

                $current_owner = (int)($this->db->execute_query("SELECT userid FROM kingdoms WHERE id = ?",
                    [$origin_kingdom_id]
                )->fetch_column() ?? 0);

                if ($current_owner !== $owner_id) {
                    $main_kid = (int)($this->db->execute_query("SELECT mainkingdom FROM users WHERE id = ?",
                        [$owner_id]
                    )->fetch_column() ?? 0);

                    if ($main_kid > 0 && $main_kid !== $origin_kingdom_id) {
                        $origin_kingdom_id = $main_kid;
                    } else {
                        $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);
                        break;
                    }
                }

                $kingdom = new Kingdom($origin_kingdom_id);
                $returned_resources = [];

                // Classic Trade
                if ($row["buildinglevel"] > 0) {
                    $res_type = (int)$row["buildingid"];
                    $amount = (int)$row["buildinglevel"];
                    $kingdom->modify_resource($res_type, $amount);
                    $returned_resources[$res_type] = $amount;
                }

                // Multi Resources
                $multi_res_map = [
                    ResourceTypes::RESOURCE_TYPE_FOOD => (int)$row["loot_food"],
                    ResourceTypes::RESOURCE_TYPE_WOOD => (int)$row["loot_wood"],
                    ResourceTypes::RESOURCE_TYPE_STONE => (int)$row["loot_stone"],
                    ResourceTypes::RESOURCE_TYPE_GOLD => (int)$row["loot_gold"]
                ];

                foreach ($multi_res_map as $type => $amount) {
                    if ($amount > 0) {
                        $kingdom->modify_resource($type, $amount);
                        $returned_resources[$type] = ($returned_resources[$type] ?? 0) + $amount;
                    }
                }

                if (!empty($returned_resources)) {
                    Logger::get_instance()->log_game("TRADE", "TRANSPORT_RETURNED", [
                        "event_id" => (int)$row["eventid"],
                        "resources" => $returned_resources
                    ], $origin_kingdom_id);
                }

                $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);
                break;
            case ActionTypes::ACTION_UPGRADE_TROOPS:
                $this->handle_upgrade_finish($row);
                break;
            case ActionTypes::ACTION_STATION_TROOPS:
                $this->handle_support_arrival($row);
                break;
            case ActionTypes::ACTION_FORTRESS_BUILD_BUILDING:
            case ActionTypes::ACTION_FORTRESS_RESEARCH_TECH:
            case ActionTypes::ACTION_FORTRESS_SMITHY_UPGRADE:
            case ActionTypes::ACTION_FORTRESS_BUILD_TROOPS:
            case ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS:
            case ActionTypes::ACTION_FORTRESS_SEND_TROOPS:
            case ActionTypes::ACTION_FORTRESS_RETURN_TROOPS:
            case ActionTypes::ACTION_FORTRESS_RECEIVE_RESOURCES:
                new GuildFortress()->handle_event($row);
                break;
        }
    }

    private function handle_guild_research(array $row): void
    {
        $guild_id = $row["guild_id"];
        $tech_id = $row["buildingid"];

        $this->db->execute_query(
            "INSERT INTO guild_techs (guild_id, tech_id, level) VALUES (?, ?, 1) 
                    ON DUPLICATE KEY UPDATE level = level + 1",
            [$guild_id, $tech_id]
        );

        $this->db->execute_query("DELETE FROM guild_member_contributions WHERE guild_id = ?", [$guild_id]);
        $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);

        // Notify guild members
        $tech_name = $row["buildingname"];
        $new_lvl = (int)$this->db->execute_query("SELECT level FROM guild_techs WHERE guild_id = ? AND tech_id = ?", [$guild_id, $tech_id])->fetch_column();

        new Guild($this->user, $guild_id)->notify_guild("guild_research_completed", ["tech" => $tech_name, "level" => $new_lvl]);
        Guild::clear_tech_cache();
    }

    private function handle_research(array $row): void
    {
        if ($row["buildingtime"] > time()) return;

        $kingdom_id = $row["kingdomid"];

        $res_check = $this->db->execute_query("SELECT userid FROM kingdoms WHERE id = ?", [$kingdom_id]);
        $current_owner = $res_check->fetch_column();

        if ($current_owner != $row["userid"]) {
            // Kingdom was conquered! Delete research action
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);
            return;
        }

        $tech_id = $row["buildingid"];

        if ($row["buildinglevel"] == 0) {
            $this->db->execute_query("INSERT INTO techs (kingdomid, techid, techname, techlevel) VALUES (?, ?, ?, ?)",
                [$kingdom_id, $tech_id, $row["buildingname"], 1]);
        } else {
            $this->db->execute_query("UPDATE techs SET techlevel = techlevel + 1 WHERE kingdomid = ? AND techid = ?",
                [$kingdom_id, $tech_id]);
        }

        switch ($tech_id) {
            case TechTypes::TECH_TYPE_WOOD_INC:
                $this->db->execute_query(
                    "UPDATE kingdoms SET base_wood_rate = base_wood_rate + ? WHERE id = ?",
                    [RESEARCH_WOOD_INC, $kingdom_id]
                );
                new Kingdom($kingdom_id)->recalculate_production();
                break;
            case TechTypes::TECH_TYPE_FOOD_INC:
                $this->db->execute_query(
                    "UPDATE kingdoms SET base_food_rate = base_food_rate + ? WHERE id = ?",
                    [RESEARCH_FOOD_INC, $kingdom_id]
                );
                new Kingdom($kingdom_id)->recalculate_production();
                break;
            case TechTypes::TECH_TYPE_STONE_INC:
                $this->db->execute_query(
                    "UPDATE kingdoms SET base_stone_rate = base_stone_rate + ? WHERE id = ?",
                    [RESEARCH_STONE_INC, $kingdom_id]
                );
                new Kingdom($kingdom_id)->recalculate_production();
                break;
            case TechTypes::TECH_TYPE_GOLD_INC:
                $this->db->execute_query(
                    "UPDATE kingdoms SET base_gold_rate = base_gold_rate + ? WHERE id = ?",
                    [RESEARCH_GOLD_INC, $kingdom_id]
                );
                new Kingdom($kingdom_id)->recalculate_production();
                break;
            case TechTypes::TECH_TYPE_STORAGE_INC:
                new Kingdom($kingdom_id)->recalculate_storage_capacity();
                break;
            case TechTypes::TECH_TYPE_WALL_HP_INC:
                $kingdom = new Kingdom($kingdom_id);
                $new_wall_hp = min($kingdom->get_wall_max_hp(), $kingdom->get_wall_hp() + RESEARCH_WALL_HP_INC);
                $kingdom->set_wall_hp($new_wall_hp);
                break;
            case TechTypes::TECH_TYPE_ANCESTRAL_RITES:
                new Kingdom($kingdom_id)->recalculate_production();
                break;
            case TechTypes::TECH_TYPE_WEIGHT:
                $res_recruit = $this->db->execute_query(
                    "SELECT eventid, actionid, soldierid, buildingtime, recruittime, soldiergoal FROM events WHERE kingdomid = ? AND actionid IN (?, ?) LIMIT 1 FOR UPDATE",
                    [$kingdom_id, ActionTypes::ACTION_BUILD_TROOPS, ActionTypes::ACTION_UPGRADE_TROOPS]
                );

                if ($rec_ev = $res_recruit->fetch_assoc()) {
                    $soldiers_stats = $this->load_soldier_data();
                    $s_id = (int)$rec_ev["soldierid"];

                    if (isset($soldiers_stats[$s_id])) {
                        $new_weight_lvl = (int)$row["buildinglevel"] + 1;
                        $new_unit_time = EconomyFormulas::calculate_unit_recruit_time($soldiers_stats[$s_id]->get_soldier_time(), $new_weight_lvl);

                        $base_start = (int)$rec_ev["buildingtime"];
                        if ($base_start <= 0) {
                            $old_unit_time = EconomyFormulas::calculate_unit_recruit_time($soldiers_stats[$s_id]->get_soldier_time(), (int)$row["buildinglevel"]);
                            $base_start = (int)$rec_ev["recruittime"] - ((int)$rec_ev["soldiergoal"] * $old_unit_time);
                        }

                        $new_recruittime = $base_start + ((int)$rec_ev["soldiergoal"] * $new_unit_time);
                        $this->db->execute_query(
                            "UPDATE events SET buildingtime = ?, recruittime = ? WHERE eventid = ?",
                            [$base_start, $new_recruittime, $rec_ev["eventid"]]
                        );
                    }
                }
                break;
        }

        // Calculate score
        $res = $this->db->execute_query("SELECT techscore FROM tech_list WHERE id = ?", [$tech_id]);
        $score_gain = $res->fetch_assoc()["techscore"] * ($row["buildinglevel"] + 1);

        $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);

        $origin_building = ((int)$row["actionid"] === ActionTypes::ACTION_SMITHY_UPGRADE)
            ? BuildingTypes::BUILDING_SMITHY
            : BuildingTypes::BUILDING_UNIVERSITY;

        $this->user->set_last_researched_tech($kingdom_id, $row["buildingname"], $row["buildinglevel"], $origin_building);
        $this->update_user_score((int)$score_gain, $this->user);

        Achievement::check((int)$row["userid"], [
            AchievementTypes::ACHIEVEMENT_MAX_UNI_TECH,
            AchievementTypes::ACHIEVEMENT_MAX_SMITHY_TECH,
            AchievementTypes::ACHIEVEMENT_ANCESTRAL_RITES
        ]);

        Logger::get_instance()->log_game("ECONOMY", "RESEARCH_FINISH", [
            "tech_id" => $tech_id,
            "level" => (int)$row["buildinglevel"] + 1
        ], $kingdom_id);

        // Send push msg
        $k_name = $this->db->execute_query("SELECT kingdomname FROM kingdoms WHERE id = ?", [$kingdom_id])->fetch_column() ?: "Dein Königreich";

        send_user_push(
            (int)$row["userid"],
            "📜 Forschung fertig: $k_name",
            "{$row["buildingname"]} (" . ($row["buildinglevel"] + 1) . ") wurde in $k_name erfolgreich erforscht.",
            "building",
            $origin_building == BuildingTypes::BUILDING_UNIVERSITY ? "university.php" : "blacksmith.php"
        );
    }

    private function update_user_score(int $add, User $target_user): void
    {
        if ($add == 0) return;
        $uid = $target_user->get_user_id();

        $this->db->execute_query("SELECT id FROM users WHERE id = ? FOR UPDATE", [$uid]);
        $this->db->execute_query("UPDATE users SET score = score + ? WHERE id = ?", [$add, $uid]);

        if ($add > 0) {
            Achievement::check($uid, AchievementTypes::ACHIEVEMENT_SCORE);
        }
    }

    private function handle_building(array $row): void
    {
        if ($row["buildingtime"] > time()) return;

        $res_check = $this->db->execute_query("SELECT userid FROM kingdoms WHERE id = ?", [$row["kingdomid"]]);
        $current_owner = $res_check->fetch_column();

        if ($current_owner != $row["userid"]) {
            // Kingdom was conquered! Delete building action
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);
            return;
        }

        $res = $this->db->execute_query("SELECT buildingscore FROM building_list WHERE id = ?", [$row["buildingid"]]);
        $score_gain = $res->fetch_assoc()["buildingscore"] * ($row["buildinglevel"] + 1);

        $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);

        if ($row["buildinglevel"] == 0) {
            $this->db->execute_query("INSERT INTO buildings (kingdomid, buildingid, buildingname, buildinglevel) VALUES (?, ?, ?, ?)",
                [$row["kingdomid"], $row["buildingid"], $row["buildingname"], 1]);
        } else {
            $this->db->execute_query("UPDATE buildings SET buildinglevel = buildinglevel + 1 WHERE kingdomid = ? AND buildingid = ?",
                [$row["kingdomid"], $row["buildingid"]]);
        }

        $this->user->set_last_built_building($row["kingdomid"], $row["buildingname"], $row["buildinglevel"]);
        $this->update_user_score((int)$score_gain, $this->user);
        Stats::update_player_stat((int)$row["userid"], "buildings_upgraded");

        // Special effects for a building after construction
        $this->apply_building_effects($row["buildingid"], $row["buildinglevel"], $row["kingdomid"]);

        // Invalidate coin cache (rare bug occasion)
        if (in_array((int)$row["buildingid"], [
            BuildingTypes::BUILDING_MILL,
            BuildingTypes::BUILDING_SAWMILL,
            BuildingTypes::BUILDING_STONEMINE,
            BuildingTypes::BUILDING_GOLDMINE
        ], true)) {
            $this->user->invalidate_coin_limit_cache();
        }

        Logger::get_instance()->log_game("ECONOMY", "BUILDING_UPGRADE", [
            "building_id" => (int)$row["buildingid"],
            "level" => (int)$row["buildinglevel"] + 1
        ], $row["kingdomid"]);

        // Send push msg
        $k_name = $this->db->execute_query("SELECT kingdomname FROM kingdoms WHERE id = ?", [$row["kingdomid"]])->fetch_column() ?: "Dein Königreich";
        $new_lvl = (int)$row["buildinglevel"] + 1;

        if ($new_lvl >= MAX_BUILDING_LEVEL) {
            Achievement::unlock((int)$row["userid"], AchievementTypes::ACHIEVEMENT_MAX_BUILDING);
        }

        send_user_push(
            (int)$row["userid"],
            "🏰 Bau fertig: $k_name",
            "{$row["buildingname"]} ($new_lvl) in $k_name wurde fertiggestellt.",
            "building",
            "towncenter.php"
        );
    }

    private function apply_building_effects(int $bid, int $lvl, int $kid): void
    {
        switch ($bid) {
            case BuildingTypes::BUILDING_WALL:
                $hp = EconomyFormulas::calculate_wall_max_hp(
                    $lvl + 1,
                    new Kingdom($kid)->get_kingdom_tech_level(TechTypes::TECH_TYPE_WALL_HP_INC)
                );
                $this->db->execute_query("UPDATE kingdoms SET wallhp = ? WHERE id = ?", [$hp, $kid]);
                break;
            case BuildingTypes::BUILDING_STORAGE:
                new Kingdom($kid)->recalculate_storage_capacity();
                break;
            case BuildingTypes::BUILDING_MILL:
                $this->update_production($kid, "foodrate", BASE_FOOD_GAIN, "foodperhour");
                break;
            case BuildingTypes::BUILDING_SAWMILL:
                $this->update_production($kid, "woodrate", BASE_WOOD_GAIN, "woodperhour");
                break;
            case BuildingTypes::BUILDING_STONEMINE:
                $this->update_production($kid, "stonerate", BASE_STONE_GAIN, "stoneperhour");
                break;
            case BuildingTypes::BUILDING_GOLDMINE:
                $this->update_production($kid, "goldrate", BASE_GOLD_GAIN, "goldperhour");
                break;
            case BuildingTypes::BUILDING_ESTATE:
                $estate = EconomyFormulas::calculate_estate_upgrade($lvl + 1);
                $this->db->execute_query(
                    "UPDATE kingdoms SET maxvillager = maxvillager + ?, villagerperhour = villagerperhour + ? WHERE id = ?",
                    [$estate["max_villager_inc"], $estate["growth_inc"], $kid]
                );
                break;
        }
    }

    private function update_production(int $kid, string $rate_field, int $base, string $target_field): void
    {
        $res = $this->db->execute_query("SELECT ft.$rate_field FROM map m JOIN field_types ft ON m.fieldtype = ft.fieldid WHERE m.kingdomid = ?", [$kid]);
        $rate = $res->fetch_assoc()[$rate_field];

        $base_field = "base_" . str_replace("perhour", "_rate", $target_field);
        $increase = $base * $rate;

        $this->db->execute_query("UPDATE kingdoms SET $base_field = $base_field + ? WHERE id = ?", [$increase, $kid]);

        $kingdom = new Kingdom($kid);
        $kingdom->recalculate_production();
    }

    private function handle_recruitment(array $row): void
    {
        $soldiers = $this->load_soldier_data();
        $s_id = $row["soldierid"];

        $kingdom = new Kingdom($row["kingdomid"]);
        $weight_lvl = $kingdom->get_kingdom_tech_level(TechTypes::TECH_TYPE_WEIGHT);
        $unit_time = EconomyFormulas::calculate_unit_recruit_time($soldiers[$s_id]->get_soldier_time(), $weight_lvl);

        $now = time();
        $start_time = $row["buildingtime"];
        $elapsed = $now - $start_time;
        $total_finished_since_start = floor($elapsed / $unit_time);

        if ($total_finished_since_start > 0) {
            $units_to_deliver = min((int)$total_finished_since_start, $row["soldiergoal"]);

            if ($units_to_deliver > 0) {
                $soldier_name = $soldiers[$s_id]->get_soldier_name();

                $this->db->execute_query(
                    "INSERT INTO soldiers (kingdomid, soldierid, soldiername, soldiercount) 
                 VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE soldiercount = soldiercount + ?",
                    [$row["kingdomid"], $s_id, $soldier_name, $units_to_deliver, $units_to_deliver]
                );

                $vill_total = $units_to_deliver * $soldiers[$s_id]->get_soldier_villager_cost();
                $this->db->execute_query("UPDATE kingdoms SET villager = GREATEST(0, villager - ?) WHERE id = ?",
                    [$vill_total, $row["kingdomid"]]);

                $this->db->execute_query(
                    "UPDATE events SET soldiergoal = soldiergoal - ?, buildingtime = buildingtime + (? * ?) WHERE eventid = ?",
                    [$units_to_deliver, $units_to_deliver, $unit_time, $row["eventid"]]
                );

                $this->user->set_last_recruited_soldier($row["kingdomid"], $soldier_name, $units_to_deliver, (int)$soldiers[$s_id]->get_soldier_category());
                $this->update_user_score((int)($units_to_deliver * $soldiers[$s_id]->get_soldier_score_gain()), $this->user);

                Stats::update_player_stat((int)$row["userid"], "units_produced", $units_to_deliver);

                $soldier_cat = (int)$soldiers[$s_id]->get_soldier_category();
                if (in_array($soldier_cat, [
                    SoldierTypes::SOLDIER_TYPE_INFANTRY,
                    SoldierTypes::SOLDIER_TYPE_CAVALRY,
                    SoldierTypes::SOLDIER_TYPE_ARCHERS
                ])) {
                    Stats::update_player_stat((int)$row["userid"], "military_units_produced", $units_to_deliver);
                }
            }
        }

        $res = $this->db->execute_query("SELECT soldiergoal FROM events WHERE eventid = ?", [$row["eventid"]]);
        $check = $res->fetch_assoc();

        if (!$check || $check["soldiergoal"] <= 0) {
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);

            $k_name = $this->db->execute_query("SELECT kingdomname FROM kingdoms WHERE id = ?", [$row["kingdomid"]])->fetch_column() ?: "Dein Königreich";
            $s_name = $soldiers[$s_id]->get_soldier_name();

            send_user_push(
                (int)$row["userid"],
                "⚔️ Rekrutierung fertig: $k_name",
                "Die Ausbildung von $s_name in $k_name ist abgeschlossen.",
                "building",
                "barracks.php"
            );
        } else {
            $this->db->execute_query("UPDATE events SET is_processing = 0 WHERE eventid = ?", [$row["eventid"]]);
        }
    }

    public function handle_troop_return(array $row): void
    {
        $owner_id = (int)$row["userid"];
        $home_id = (int)$row["kingdomid"];

        $home_row = $this->db->execute_query("SELECT userid, kingdomname, mapx, mapy FROM kingdoms WHERE id = ?",
            [$home_id]
        )->fetch_assoc();
        $current_home_owner = $home_row ? (int)$home_row["userid"] : null;

        if ($current_home_owner !== $owner_id) {
            $main_res = $this->db->execute_query("SELECT mainkingdom, username FROM users WHERE id = ?", [$owner_id]);
            $user_data = $main_res->fetch_assoc();
            $main_k_id = (int)($user_data["mainkingdom"] ?? 0);
            $u_name = $user_data["username"] ?? "Spieler";

            $main_k = ($main_k_id > 0 && $main_k_id !== $home_id)
                ? $this->db->execute_query("SELECT kingdomname, mapx, mapy FROM kingdoms WHERE id = ? AND userid = ?",
                    [$main_k_id, $owner_id]
                )->fetch_assoc()
                : null;

            if ($main_k) {
                $old_k_name = $home_row["kingdomname"] ?? "Unbekannt";
                $main_k_name = $main_k["kingdomname"] ?? "Hauptstadt";

                $is_support_return = ((int)$row["actionid"] === ActionTypes::ACTION_SUPPORT_RETURN);
                $is_pure_scout = false;
                if (!$is_support_return) {
                    $res_scouts = $this->db->execute_query(
                        "SELECT COUNT(*) AS total, SUM(IF(soldierid = ?, 1, 0)) AS scouts FROM sent_troops WHERE eventid = ?",
                        [Soldiers::SOLDIER_SCOUT, $row["eventid"]]
                    )->fetch_assoc();
                    $total_rows = (int)($res_scouts["total"] ?? 0);
                    $is_pure_scout = ($total_rows > 0 && $total_rows === (int)($res_scouts["scouts"] ?? 0));
                }

                $redirect_delay = CONQUERED_HOME_REDIRECT_DELAY;
                if ($home_row) {
                    $map_helper = new Map(new User($owner_id, $u_name));
                    $calc_delay = $map_helper->get_arrival_time(
                        (int)$home_row["mapx"],
                        (int)$home_row["mapy"],
                        (int)$main_k["mapx"],
                        (int)$main_k["mapy"],
                        $main_k_id,
                        $main_k_id,
                        $is_pure_scout,
                        false,
                        $is_support_return
                    );
                    if ($calc_delay > 0) {
                        $redirect_delay = $calc_delay;
                    }
                }

                $base_arrival = ((int)$row["arrivaltime"] > 0) ? (int)$row["arrivaltime"] : time();
                $new_arrival = $base_arrival + $redirect_delay;

                $this->db->execute_query(
                    "UPDATE events SET kingdomid = ?, buildingtime = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                    [$main_k_id, $base_arrival, $new_arrival, $row["eventid"]]
                );
                $this->db->execute_query(
                    "UPDATE sent_troops SET source_kingdom_id = ? WHERE eventid = ?",
                    [$main_k_id, $row["eventid"]]
                );

                $redirect_json = [
                    "template" => "home_kingdom_lost",
                    "old_k_name" => $old_k_name,
                    "main_k_name" => $main_k_name,
                    "delay_seconds" => $redirect_delay
                ];
                Messages::send_server_message($owner_id, $u_name, MessageCategories::CATEGORY_DEFAULT, $redirect_json);

                Logger::get_instance()->log_game("COMBAT", "TROOP_REDIRECTED", [
                    "from" => $home_id,
                    "to" => $main_k_id,
                    "delay_seconds" => $redirect_delay
                ], $main_k_id);
            } else {
                $this->db->execute_query("DELETE FROM sent_troops WHERE eventid = ?", [$row["eventid"]]);
                $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);
            }
            return;
        }

        $target_x = $row["targetx"];
        $target_y = $row["targety"];

        $res_owner = $this->db->execute_query("SELECT username, guildid FROM users WHERE id = ?", [$owner_id])->fetch_assoc();
        $u_name = $res_owner["username"] ?? "Spieler";
        $user_gid = (int)($res_owner["guildid"] ?? -1);

        $target_id_int = (int)$row["targetid"];
        if ($target_id_int <= -1) {
            $field_name = match ($target_id_int) {
                MapFieldTypes::MAP_FIELD_MONSTER_CAMP => "Monstercamp",
                MapFieldTypes::MAP_FIELD_WORLD_EVENT => "Auge des Sturms",
                MapFieldTypes::MAP_FIELD_MINE => "Erzmine",
                MapFieldTypes::MAP_FIELD_RESOURCE_TILE => "Vorratslager",
                MapFieldTypes::MAP_FIELD_ABANDONED_KINGDOM => "Ruine",
                MapFieldTypes::MAP_FIELD_GIFT => "Advents-Geschenk",
                MapFieldTypes::MAP_FIELD_GUILD_FORTRESS => "Gildenfestung",
                default => (string)($this->db->execute_query(
                    "SELECT ft.fieldname FROM map m JOIN field_types ft ON m.fieldtype = ft.fieldid WHERE m.mapx = ? AND m.mapy = ?",
                    [$target_x, $target_y]
                )->fetch_column() ?: "Unbekannt"),
            };
        } else {
            $enemy_k = new Kingdom($row["targetid"]);
            $field_name = " {$enemy_k->get_kingdom_owner_name()} ({$enemy_k->get_kingdom_name()})";
        }

        // Prepare loot
        $loot = [];
        if ($row["loot_food"] > 0) $loot[ResourceTypes::RESOURCE_TYPE_FOOD] = $row["loot_food"];
        if ($row["loot_wood"] > 0) $loot[ResourceTypes::RESOURCE_TYPE_WOOD] = $row["loot_wood"];
        if ($row["loot_stone"] > 0) $loot[ResourceTypes::RESOURCE_TYPE_STONE] = $row["loot_stone"];
        if ($row["loot_gold"] > 0) $loot[ResourceTypes::RESOURCE_TYPE_GOLD] = $row["loot_gold"];
        if ($row["loot_coins"] > 0) $loot[ResourceTypes::RESOURCE_TYPE_COINS] = $row["loot_coins"];
        $loot_coins = (int)($row["loot_coins"] ?? 0);

        // Special Loot
        $loot_coal = (int)($row["loot_coal"] ?? 0);
        $loot_iron = (int)($row["loot_iron"] ?? 0);
        $loot_sapphire = (int)($row["loot_sapphire"] ?? 0);
        $loot_diamond = (int)($row["loot_diamond"] ?? 0);

        if ($loot_coal > 0) $loot[ResourceTypes::RESOURCE_TYPE_COAL] = $loot_coal;
        if ($loot_iron > 0) $loot[ResourceTypes::RESOURCE_TYPE_IRON] = $loot_iron;
        if ($loot_sapphire > 0) $loot[ResourceTypes::RESOURCE_TYPE_SAPPHIRE] = $loot_sapphire;
        if ($loot_diamond > 0) $loot[ResourceTypes::RESOURCE_TYPE_DIAMOND] = $loot_diamond;

        // Generate troop cards
        $res_troops = $this->db->execute_query(
            "SELECT soldierid, 
                    SUM(soldiercount) AS soldiercount, 
                    SUM(initial_count) AS initial_count 
             FROM sent_troops 
             WHERE eventid = ?
             GROUP BY soldierid
             ORDER BY soldierid",
            [$row["eventid"]]
        );

        $units_data = [];
        while ($t = $res_troops->fetch_assoc()) {
            $initial = (int)$t["initial_count"];
            $survivors = (int)$t["soldiercount"];
            $units_data[] = [
                "id" => (int)$t["soldierid"],
                "initial" => $initial,
                "losses" => max(0, $initial - $survivors)
            ];
        }

        $home_k = new Kingdom($row["kingdomid"]);
        $home_name = $home_k->get_kingdom_name();

        $return_json = [
            "template" => "troop_return",
            "home_name" => $home_name,
            "target_name" => $field_name,
            "target_x" => $target_x,
            "target_y" => $target_y,
            "loot" => $loot,
            "units" => $units_data
        ];

        // Set troops back to kingdom
        $res_update = $this->db->execute_query(
            "SELECT st.soldierid, st.soldiercount, st.source_kingdom_id, sl.soldiername 
             FROM sent_troops st 
             JOIN soldier_list sl ON st.soldierid = sl.id 
             WHERE st.eventid = ?",
            [$row["eventid"]]
        );

        $my_kids_res = $this->db->execute_query("SELECT id FROM kingdoms WHERE userid = ?", [$owner_id]);
        $owned_kingdoms = array_flip(array_column($my_kids_res->fetch_all(MYSQLI_ASSOC), "id"));

        $insert_rows = [];
        $params = [];
        $types = "";

        while ($sol = $res_update->fetch_assoc()) {
            $src_kid = (int)$sol["source_kingdom_id"];

            // Does the source kingdom still belong to me?
            $target_kid = isset($owned_kingdoms[$src_kid]) ? $src_kid : (int)$row["kingdomid"];

            $insert_rows[] = "(?, ?, ?, ?)";
            $params[] = $target_kid;
            $params[] = (int)$sol["soldierid"];
            $params[] = $sol["soldiername"];
            $params[] = (int)$sol["soldiercount"];
            $types .= "iisi";
        }

        if (!empty($insert_rows)) {
            $sql = "INSERT INTO soldiers (kingdomid, soldierid, soldiername, soldiercount) 
                    VALUES " . implode(', ', $insert_rows) . " 
                    ON DUPLICATE KEY UPDATE soldiercount = soldiercount + VALUES(soldiercount)";
            $stmt = $this->db->prepare($sql);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
        }

        // Give looted resources to kingdom
        if (!empty($loot)) {
            foreach ($loot as $type => $amount) {
                $home_k->modify_resource((int)$type, (int)$amount);
            }
        }

        // Coins
        if ($loot_coins > 0) {
            $coin_recipient = ($owner_id === $this->user->get_user_id())
                ? $this->user
                : new User($owner_id, $u_name);
            $coin_recipient->give_user_coins($loot_coins);
        }

        // Special Resources for guild
        if ($user_gid > 0 && ($loot_coal > 0 || $loot_iron > 0 || $loot_sapphire > 0 || $loot_diamond > 0)) {
            $owner_user_obj = new User($owner_id, $u_name);
            $guild_logic = new Guild($owner_user_obj, $user_gid);

            if ($loot_coal > 0) $guild_logic->modify_storage_resource("coal", $loot_coal);
            if ($loot_iron > 0) $guild_logic->modify_storage_resource("iron", $loot_iron);
            if ($loot_sapphire > 0) $guild_logic->modify_storage_resource("sapphire", $loot_sapphire);
            if ($loot_diamond > 0) $guild_logic->modify_storage_resource("diamond", $loot_diamond);

            $this->db->execute_query(
                "INSERT INTO guild_storage_logs (guild_id, user_id, username, coal, iron, sapphire, diamond, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                [$user_gid, $owner_id, $u_name, $loot_coal, $loot_iron, $loot_sapphire, $loot_diamond, time()]
            );

            $total_special_loot = $loot_coal + $loot_iron + $loot_sapphire + $loot_diamond;

            if ($total_special_loot > 0) {
                Stats::update_player_stat($owner_id, "special_resources_mined", $total_special_loot);

                $this->db->execute_query(
                    "UPDATE guilds SET total_special_mined = total_special_mined + ? WHERE id = ?",
                    [$total_special_loot, $user_gid]
                );
            }
        }

        // Send server message to owner
        $should_send_message = true;

        if ((int)$row["targetid"] === MapFieldTypes::MAP_FIELD_WORLD_EVENT) {
            $is_hp_event = false;

            if (!empty($row["buildingname"]) && in_array($row["buildingname"], ["BOSS_HP", "DAMAGE"])) {
                $is_hp_event = ($row["buildingname"] === "BOSS_HP");
            }

            $should_send_message = $is_hp_event;
        }

        if ($should_send_message) {
            Messages::send_server_message($owner_id, $u_name, MessageCategories::CATEGORY_DEFAULT, $return_json);
        }

        // Send push message
        if ((int)$row["targetid"] === MapFieldTypes::MAP_FIELD_WORLD_EVENT) {
            send_user_push(
                $owner_id,
                "👹 Weltevent: Truppen zurückgekehrt",
                "Deine Truppen sind aus dem Auge des Sturms zurückgekehrt und stehen für einen weiteren Angriff bereit!",
                "events",
                "events.php"
            );
        } else {
            $has_loot = !empty($loot);
            $return_text = $has_loot
                ? "Deine Truppen sind mit Beute nach $home_name zurückgekehrt!"
                : "Deine Einheiten sind wohlbehalten nach $home_name zurückgekehrt.";

            send_user_push(
                $owner_id,
                "🛡️ Heimkehr: $home_name",
                $return_text,
                "troops",
                "overview.php"
            );
        }

        // Cleanup
        $this->db->execute_query("DELETE FROM sent_troops WHERE eventid = ?", [$row["eventid"]]);
        $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);
    }

    private function handle_resource_transfer(array $row): void
    {
        if ($row["arrivaltime"] > time()) return;

        $original_recipient_id = (int)$row["userid"];
        $target_kingdom_id = (int)$row["kingdomid"];

        $res_check = $this->db->execute_query("SELECT userid, kingdomname FROM kingdoms WHERE id = ?", [$target_kingdom_id]);
        $k_data = $res_check->fetch_assoc();

        if (!$k_data) {
            $res_user = $this->db->execute_query("SELECT mainkingdom, username FROM users WHERE id = ?", [$original_recipient_id]);
            $u_data = $res_user->fetch_assoc();

            if ($u_data && $u_data["mainkingdom"] > 0) {
                $this->db->execute_query(
                    "UPDATE events SET actionid = ?, arrivaltime = UNIX_TIMESTAMP() + ?, is_processing = 0, buildingname = 'Transport-Fehlgeschlagen' WHERE eventid = ?",
                    [ActionTypes::ACTION_RETURN_RESOURCES, TRADE_REROUTE_DELAY, $row["eventid"]]
                );

                $abort_json = [
                    "template" => "trade_aborted_target_lost",
                    "reason" => "deleted"
                ];

                Messages::send_server_message($original_recipient_id, $u_data["username"], MessageCategories::CATEGORY_TRADE, $abort_json);
            } else {
                $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);
            }
            return;
        }

        $current_owner_id = (int)$k_data["userid"];

        if ($current_owner_id !== $original_recipient_id) {
            $res_user = $this->db->execute_query("SELECT mainkingdom, username FROM users WHERE id = ?", [$original_recipient_id]);
            $u_data = $res_user->fetch_assoc();
            $new_target_id = $u_data["mainkingdom"] ?? -1;

            if ($new_target_id != -1 && $new_target_id != $target_kingdom_id) {
                $this->db->execute_query(
                    "UPDATE events SET kingdomid = ?, arrivaltime = arrivaltime + ?, is_processing = 0, buildingname = 'Umgeleiteter Transport' WHERE eventid = ?",
                    [$new_target_id, TRADE_REROUTE_DELAY, $row["eventid"]]
                );

                $reroute_json = [
                    "template" => "trade_rerouted_main_kingdom"
                ];

                Messages::send_server_message($original_recipient_id, $u_data["username"], MessageCategories::CATEGORY_TRADE, $reroute_json);
            } else {
                $lost_json = [
                    "template" => "trade_lost_no_kingdoms"
                ];

                Messages::send_server_message($original_recipient_id, $u_data["username"] ?? "Spieler", MessageCategories::CATEGORY_TRADE, $lost_json);

                $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);
            }
            return;
        }

        $target_k = new Kingdom($target_kingdom_id);
        $loot_received = [];

        // Normal Trading
        if ($row["buildinglevel"] > 0) {
            $res_type = (int)$row["buildingid"];
            $amount = (int)$row["buildinglevel"];

            $target_k->modify_resource($res_type, $amount);

            $loot_received[$res_type] = $amount;
        }

        // Internal Multi Transport
        $multi_res = [
            ResourceTypes::RESOURCE_TYPE_FOOD => $row["loot_food"],
            ResourceTypes::RESOURCE_TYPE_WOOD => $row["loot_wood"],
            ResourceTypes::RESOURCE_TYPE_STONE => $row["loot_stone"],
            ResourceTypes::RESOURCE_TYPE_GOLD => $row["loot_gold"]
        ];

        foreach ($multi_res as $type => $amount) {
            if ($amount > 0) {
                $target_k->modify_resource($type, $amount);

                $loot_received[$type] = ($loot_received[$type] ?? 0) + $amount;
            }
        }

        $delivery_json = [
            "template" => "trade_delivery",
            "target_name" => $target_k->get_kingdom_name(),
            "loot" => $loot_received
        ];

        $res_u = $this->db->execute_query("SELECT username FROM users WHERE id = ?", [$original_recipient_id]);
        $u_name = $res_u->fetch_column() ?: "Spieler";

        Messages::send_server_message($original_recipient_id, $u_name, MessageCategories::CATEGORY_TRADE, $delivery_json);

        $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);
    }

    private function handle_upgrade_finish(array $row): void
    {
        $now = time();
        $fresh_res = $this->db->execute_query(
            "SELECT * FROM events WHERE eventid = ? FOR UPDATE",
            [$row["eventid"]]
        );

        $fresh_row = $fresh_res->fetch_assoc();
        if (!$fresh_row) {
            return;
        }
        $row = $fresh_row;

        $kingdom_id = (int)$row["kingdomid"];
        $from_id = (int)$row["buildingid"];
        $to_id = (int)$row["soldierid"];
        $goal = (int)$row["soldiergoal"];

        $res_to = $this->db->execute_query("SELECT soldiername, requiredtime, scoregain, category FROM soldier_list WHERE id = ?", [$to_id]);
        $target_data = $res_to->fetch_assoc();

        $res_from = $this->db->execute_query("SELECT scoregain FROM soldier_list WHERE id = ?", [$from_id]);
        $source_score = $res_from->fetch_assoc()["scoregain"];

        $kingdom = new Kingdom($kingdom_id);
        $weight_lvl = $kingdom->get_kingdom_tech_level(TechTypes::TECH_TYPE_WEIGHT);
        $unit_time = EconomyFormulas::calculate_unit_recruit_time((int)$target_data["requiredtime"], $weight_lvl);

        $s_name = $target_data["soldiername"];
        $target_score = $target_data["scoregain"];

        $start_time = ((int)$row["buildingtime"] > 0)
            ? (int)$row["buildingtime"]
            : ((int)$row["recruittime"] - ($goal * $unit_time));

        $elapsed = max(0, $now - $start_time);
        $units_finished_total = (int)floor($elapsed / $unit_time);
        $units_to_add = min($goal, $units_finished_total);

        if ($units_to_add > 0) {
            $this->db->execute_query(
                "INSERT INTO soldiers (kingdomid, soldierid, soldiername, soldiercount) 
                 VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE soldiercount = soldiercount + ?",
                [$kingdom_id, $to_id, $s_name, $units_to_add, $units_to_add]
            );

            if ($units_to_add < $goal) {
                $new_buildingtime = $start_time + ($units_to_add * $unit_time);
                $this->db->execute_query(
                    "UPDATE events SET soldiergoal = soldiergoal - ?, buildingtime = ? WHERE eventid = ?",
                    [$units_to_add, $new_buildingtime, $row["eventid"]]
                );
            }
            $this->user->set_last_upgraded_soldier($kingdom_id, $s_name, $units_to_add, $target_data["category"]);

            $score_difference = ($target_score - $source_score) * $units_to_add;
            if ($score_difference != 0) {
                $this->update_user_score((int)$score_difference, $this->user);
            }

            Stats::update_player_stat((int)$row["userid"], "units_upgraded", $units_to_add);
        }

        if ($units_to_add >= $goal) {
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$row["eventid"]]);
        } else if ((int)$row["buildingtime"] <= 0) {
            $this->db->execute_query(
                "UPDATE events SET buildingtime = ?, is_processing = 0 WHERE eventid = ?",
                [$start_time, $row["eventid"]]
            );
        } else {
            $this->db->execute_query("UPDATE events SET is_processing = 0 WHERE eventid = ?", [$row["eventid"]]);
        }
    }

    private function handle_support_arrival(array $row): void
    {
        $event_id = (int)$row["eventid"];
        $sender_id = (int)$row["userid"];
        $target_kid = (int)$row["targetid"];

        $this->db->execute_query("SELECT id FROM kingdoms WHERE id = ? FOR UPDATE", [$target_kid]);

        $query = "
            SELECT k.userid AS recipient_id, k.username AS recipient_name, k.kingdomname AS target_name,
                   u_send.guildid AS sender_gid, u_recv.guildid AS recipient_gid, u_send.username AS sender_name
            FROM kingdoms k
            JOIN users u_send ON u_send.id = ?
            JOIN users u_recv ON u_recv.id = k.userid
            WHERE k.id = ?
        ";
        $data = $this->db->execute_query($query, [$sender_id, $target_kid])->fetch_assoc();

        if (!$data) {
            $this->turn_back_support($row, "target_lost", $row["targetx"] . ":" . $row["targety"]);
            return;
        }

        $is_still_ally = ($data["sender_gid"] > 0 && $data["sender_gid"] === $data["recipient_gid"]);

        if (!$is_still_ally) {
            $this->turn_back_support($row, "no_alliance", $data["target_name"]);
            return;
        }

        $support_limit = new Kingdom($target_kid)->get_support_limit();
        $current_support = Soldier::get_target_support_count($target_kid, include_incoming: false);

        $res_incoming = $this->db->execute_query("SELECT soldierid, soldiercount, initial_count FROM sent_troops WHERE eventid = ?", [$event_id]);
        $incoming_troops = $res_incoming->fetch_all(MYSQLI_ASSOC);
        $incoming_count = array_sum(array_column($incoming_troops, 'soldiercount'));

        if (($current_support + $incoming_count) > $support_limit) {
            $this->turn_back_support($row, "storage_full", $data["target_name"]);
            return;
        }

        foreach ($incoming_troops as $t) {
            $this->db->execute_query("
                INSERT INTO stationed_troops (owner_id, source_kingdom_id, target_kingdom_id, soldier_id, soldiercount)
                VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE soldiercount = soldiercount + VALUES(soldiercount)",
                [$sender_id, $row["kingdomid"], $target_kid, $t["soldierid"], $t["soldiercount"]]
            );
        }

        $units_data = [];
        foreach ($incoming_troops as $t) {
            $units_data[] = [
                "id" => (int)$t["soldierid"],
                "count" => (int)$t["soldiercount"]
            ];
        }

        $base_data = [
            "template" => "support_arrival",
            "sender_name" => $data["sender_name"],
            "recipient_name" => $data["recipient_name"],
            "target_name" => $data["target_name"],
            "target_x" => (int)$row["targetx"],
            "target_y" => (int)$row["targety"],
            "units" => $units_data
        ];

        $recv_json = array_merge($base_data, ["role" => "recipient"]);
        $send_json = array_merge($base_data, ["role" => "sender"]);

        Messages::send_server_message((int)$data["recipient_id"], $data["recipient_name"], MessageCategories::CATEGORY_GUILD, $recv_json);
        Messages::send_server_message($sender_id, $data["sender_name"], MessageCategories::CATEGORY_GUILD, $send_json);

        $this->db->execute_query("DELETE FROM sent_troops WHERE eventid = ?", [$event_id]);
        $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
    }

    private function turn_back_support(array $row, string $reason_short, string $target_name): void
    {
        $now = time();
        $duration = max(60, (int)($row["arrivaltime"] - $row["buildingtime"]));

        $this->db->execute_query("
            UPDATE events SET 
                actionid = ?, 
                arrivaltime = ?, 
                buildingtime = ?, 
                is_processing = 0 
            WHERE eventid = ?",
            [ActionTypes::ACTION_SUPPORT_RETURN, $now + $duration, $now, $row["eventid"]]
        );

        $res_sender = $this->db->execute_query("SELECT username FROM users WHERE id = ?", [$row["userid"]]);
        $s_name = $res_sender->fetch_column();

        $turn_back_json = [
            "template" => "support_turned_back",
            "reason" => $reason_short,
            "target_name" => $target_name
        ];

        Messages::send_server_message((int)$row["userid"], $s_name, MessageCategories::CATEGORY_GUILD, $turn_back_json);
    }

    private function get_action_name(int $id): string
    {
        return match ($id) {
            ActionTypes::ACTION_BUILD_BUILDING => "Gebäudebau",
            ActionTypes::ACTION_BUILD_TROOPS => "Rekrutierung",
            ActionTypes::ACTION_SEND_TROOPS => "Truppenversand (Angriff/Stationierung)",
            ActionTypes::ACTION_RETURN_TROOPS => "Truppenrückkehr",
            ActionTypes::ACTION_RESEARCH_TECH => "Forschung",
            ActionTypes::ACTION_RECEIVE_RESOURCES => "Ressourcen-Eingang",
            ActionTypes::ACTION_RETURN_RESOURCES => "Ressourcen-Rückkehr",
            ActionTypes::ACTION_UPGRADE_TROOPS => "Truppen-Upgrade",
            ActionTypes::ACTION_SMITHY_UPGRADE => "Schmiede-Verbesserung",
            ActionTypes::ACTION_STATION_TROOPS => "Stationierung",
            ActionTypes::ACTION_SUPPORT_RETURN => "Support-Rückzug",
            ActionTypes::ACTION_FORTRESS_BUILD_BUILDING => "Festungs-Gebäudebau",
            ActionTypes::ACTION_FORTRESS_RESEARCH_TECH => "Festungs-Forschung",
            ActionTypes::ACTION_FORTRESS_SMITHY_UPGRADE => "Festungs-Schmiede",
            ActionTypes::ACTION_FORTRESS_BUILD_TROOPS => "Festungs-Rekrutierung",
            ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS => "Festungs-Truppen-Upgrade",
            ActionTypes::ACTION_FORTRESS_SEND_TROOPS => "Festungs-Angriff/Spionage",
            ActionTypes::ACTION_FORTRESS_RETURN_TROOPS => "Festungs-Rückkehr",
            ActionTypes::ACTION_FORTRESS_RECEIVE_RESOURCES => "Festungs-Warenlieferung",
            default => "Unbekannt"
        };
    }

    public function cleanup_marketplace(): void
    {
        $now = time();
        // Find all expired offers
        $result = $this->db->execute_query("SELECT * FROM marketplace WHERE expires_at <= ?", [$now]);

        while ($row = $result->fetch_assoc()) {
            $offer_id = $row["offerid"];
            $k_id = $row["kingdomid"];
            $res_type = $row["supply"];
            $amount = $row["supplyvalue"];
            $u_id = $row["userid"];
            $u_name = $row["username"];

            // Give the resources back to the original kingdom
            $res_field = match ($res_type) {
                ResourceTypes::RESOURCE_TYPE_FOOD => "food",
                ResourceTypes::RESOURCE_TYPE_WOOD => "wood",
                ResourceTypes::RESOURCE_TYPE_STONE => "stone",
                ResourceTypes::RESOURCE_TYPE_GOLD => "gold",
                default => null
            };

            if ($res_field) {
                $this->db->execute_query("UPDATE kingdoms SET $res_field = $res_field + ? WHERE id = ?",
                    [$amount, $k_id]
                );
            }

            $listing_fee = Marketplace::calculate_listing_fee((int)$amount);
            $user_obj = new User($u_id, $u_name);
            $user_obj->give_user_coins($listing_fee);

            $loot = [
                $res_type => $amount,
                ResourceTypes::RESOURCE_TYPE_COINS => $listing_fee
            ];

            $expired_json = [
                "template" => "market_offer_expired",
                "listing_fee" => $listing_fee,
                "loot" => $loot
            ];

            Messages::send_server_message($u_id, $u_name, MessageCategories::CATEGORY_TRADE, $expired_json);

            // Delete offer
            $this->db->execute_query("DELETE FROM marketplace WHERE offerid = ?", [$offer_id]);
        }

        new GuildFortress()->cleanup_marketplace();
    }

    public function process_orphaned_support(): void
    {
        $query = "
            SELECT st.*, u.username as owner_name, sl.soldiername, sl.icon
            FROM stationed_troops st
            LEFT JOIN kingdoms k ON st.target_kingdom_id = k.id
            JOIN users u ON st.owner_id = u.id
            JOIN soldier_list sl ON st.soldier_id = sl.id
            WHERE k.id IS NULL
        ";
        $res = $this->db->query($query);

        $orphans = [];
        while ($row = $res->fetch_assoc()) {
            $key = $row["owner_id"] . '_' . $row["source_kingdom_id"];
            $orphans[$key][] = $row;
        }

        foreach ($orphans as $troops) {
            $first = $troops[0];
            $owner_id = (int)$first["owner_id"];
            $source_id = (int)$first["source_kingdom_id"];
            $owner_name = $first["owner_name"];

            $units_data = [];
            foreach ($troops as $t) {
                $this->db->execute_query("
                    INSERT INTO soldiers (kingdomid, soldierid, soldiername, soldiercount)
                    VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE soldiercount = soldiercount + VALUES(soldiercount)
                ", [
                    $source_id,
                    $t["soldier_id"],
                    $t["soldiername"],
                    $t["soldiercount"]
                ]);

                $units_data[] = [
                    "id" => (int)$t["soldier_id"],
                    "count" => (int)$t["soldiercount"]
                ];

                $this->db->execute_query("DELETE FROM stationed_troops WHERE id = ?", [$t["id"]]);
            }

            $orphaned_json = [
                "template" => "support_orphaned",
                "units" => $units_data
            ];

            Messages::send_server_message($owner_id, $owner_name, MessageCategories::CATEGORY_GUILD, $orphaned_json);

            Logger::get_instance()->log_game("COMBAT", "SUPPORT_ORPHANED_RETURN", [
                "source_kingdom" => $source_id,
                "message" => "Truppen wurden wegen Zielverlust sofort gutgeschrieben"
            ], $source_id);
        }
    }

    private function handle_gift_collection(array $row): void
    {
        $user_id = (int)$row["userid"];
        $event_id = (int)$row["eventid"];
        $tx = (int)$row["targetx"];
        $ty = (int)$row["targety"];
        $home_kid = (int)$row["kingdomid"];
        $home_k = new Kingdom($home_kid);
        $return_time = max(30, (int)($row["arrivaltime"] - $row["buildingtime"]));

        $gift_res = $this->db->execute_query(
            "SELECT * FROM advent_calendar_gifts WHERE user_id = ? AND mapx = ? AND mapy = ? AND is_collected = 0 FOR UPDATE",
            [$user_id, $tx, $ty]
        );
        $gift = $gift_res->fetch_assoc();

        if (!$gift) {
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]
            );
            return;
        }

        $day = (int)$gift["day"];
        $this->db->execute_query(
            "UPDATE advent_calendar_gifts SET is_collected = 1, collected_at = ? WHERE id = ?",
            [time(), $gift["id"]]
        );

        $collected_days = (int)$this->db->execute_query(
            "SELECT COUNT(DISTINCT day) FROM advent_calendar_gifts WHERE user_id = ? AND is_collected = 1",
            [$user_id]
        )->fetch_column();

        if ($collected_days >= ADVENT_CALENDAR_TOTAL_DAYS) {
            Achievement::unlock($user_id, AchievementTypes::ACHIEVEMENT_SECRET_WINTER_THEME);
        }

        $cal = new AdventCalendar();
        $loot = $cal->generate_gift_loot($user_id, $day);

        $redirects = [];
        if (!empty($loot["troops"])) {
            $delivery = Kingdom::deliver_reward_troops($user_id, $home_kid, $loot["troops"]);
            $redirects = $delivery["redirects"];

            if ($delivery["score_gain"] > 0) {
                $this->db->execute_query("UPDATE users SET score = score + ? WHERE id = ?", [$delivery["score_gain"], $user_id]);

                Achievement::check($user_id, AchievementTypes::ACHIEVEMENT_SCORE);
            }
        }

        $res = $loot["resources"];
        $this->db->execute_query(
            "UPDATE events SET actionid = ?, arrivaltime = ?, loot_food = ?, loot_wood = ?, loot_stone = ?, loot_gold = ?, loot_coins = ?, buildingname = ?, is_processing = 0 WHERE eventid = ?",
            [
                ActionTypes::ACTION_RETURN_TROOPS,
                time() + $return_time,
                $res[ResourceTypes::RESOURCE_TYPE_FOOD],
                $res[ResourceTypes::RESOURCE_TYPE_WOOD],
                $res[ResourceTypes::RESOURCE_TYPE_STONE],
                $res[ResourceTypes::RESOURCE_TYPE_GOLD],
                $loot["coins"],
                "Advents-Geschenk (Tag $day)",
                $event_id
            ]
        );

        $advent_json = [
            "template" => "advent_gift_collected",
            "day" => $day,
            "target_x" => $tx,
            "target_y" => $ty,
            "home_name" => $home_k->get_kingdom_name(),
            "coins" => $loot["coins"],
            "resources" => $loot["resources"],
            "troops" => $loot["troops"],
            "redirected_units" => $redirects
        ];
        Messages::send_server_message($user_id, $this->user->get_user_name(), MessageCategories::CATEGORY_EVENT, $advent_json);

        send_user_push(
            $user_id,
            "🎁 Geschenk geborgen!",
            "Dein Bote hat das Advents-Geschenk von Tag $day geborgen und kehrt mit reicher Beute heim!",
            "troops",
            "overview.php"
        );

        Logger::get_instance()->log_game("EVENT", "ADVENT_GIFT_COLLECTED", [
            "day" => $day,
            "coords" => "$tx:$ty",
            "coins" => $loot["coins"],
            "troops" => $loot["troops"]
        ], $home_kid);
    }

    private function steal_kingdom_resources(
        Kingdom $home_kingdom,
        Kingdom $enemy_kingdom,
        int     $surviving_thieves,
        int     $event_id,
        int     $attacker_id
    ): array
    {
        if ($surviving_thieves <= 0) {
            return [];
        }

        $plunder_lvl = $home_kingdom->get_kingdom_tech_level(TechTypes::TECH_TYPE_PLUNDER);
        $capacity_per_thief = (int)floor(THIEF_BASE_CAPACITY * (1 + ($plunder_lvl * PLUNDER_CAPACITY_BONUS)));
        $total_capacity = $surviving_thieves * $capacity_per_thief;

        $enemy_storage_lvl = $enemy_kingdom->get_kingdom_building_level(BuildingTypes::BUILDING_STORAGE);
        $secure_factor = $enemy_storage_lvl * STORAGE_SECURE_PERCENT_STEP;

        $available = [];
        $resource_keys = ["food", "wood", "stone", "gold"];
        $resource_ids = [
            "food" => ResourceTypes::RESOURCE_TYPE_FOOD,
            "wood" => ResourceTypes::RESOURCE_TYPE_WOOD,
            "stone" => ResourceTypes::RESOURCE_TYPE_STONE,
            "gold" => ResourceTypes::RESOURCE_TYPE_GOLD
        ];

        foreach ($resource_keys as $key) {
            $current_stock = match ($key) {
                "food" => $enemy_kingdom->get_kingdom_food(),
                "wood" => $enemy_kingdom->get_kingdom_wood(),
                "stone" => $enemy_kingdom->get_kingdom_stone(),
                "gold" => $enemy_kingdom->get_kingdom_gold(),
            };
            $max_capacity = match ($key) {
                "food" => $enemy_kingdom->get_kingdom_max_food(),
                "wood" => $enemy_kingdom->get_kingdom_max_wood(),
                "stone" => $enemy_kingdom->get_kingdom_max_stone(),
                "gold" => $enemy_kingdom->get_kingdom_max_gold(),
            };

            $secure_amount = (int)floor($max_capacity * $secure_factor);
            $stealable = max(0, $current_stock - $secure_amount);

            if ($stealable > 0) {
                $available[$key] = $stealable;
            }
        }

        if (empty($available)) {
            return [];
        }

        $stolen_total = $this->distribute_plunder_capacity($available, $total_capacity);
        $actual_carried = array_sum($stolen_total);

        if ($actual_carried <= 0) {
            return [];
        }

        foreach ($stolen_total as $key => $to_take) {
            if ($to_take > 0) {
                $enemy_kingdom->modify_resource($resource_ids[$key], -$to_take);
            }
        }

        $this->db->execute_query(
            "UPDATE events SET loot_food = ?, loot_wood = ?, loot_stone = ?, loot_gold = ? WHERE eventid = ?",
            [$stolen_total["food"], $stolen_total["wood"], $stolen_total["stone"], $stolen_total["gold"], $event_id]
        );

        Stats::update_player_stat($attacker_id, "resources_stolen", $actual_carried);

        return $stolen_total;
    }

    private function distribute_plunder_capacity(array $available, int $total_capacity): array
    {
        $loot = array_fill_keys(["food", "wood", "stone", "gold"], 0);
        $available = array_filter($available, fn($amount) => (int)$amount > 0);

        if (empty($available) || $total_capacity <= 0) {
            return $loot;
        }

        $total_available = array_sum($available);

        if ($total_capacity >= $total_available) {
            foreach ($available as $res => $stock) {
                $loot[$res] = (int)$stock;
            }
            return $loot;
        }

        $targeted = $available;
        if (count($available) > 1) {
            $res_keys = array_keys($available);
            shuffle($res_keys);

            foreach ($res_keys as $rk) {
                if (mt_rand(1, 100) <= RAIDER_RESOURCE_IGNORE_CHANCE) {
                    $test_candidates = $targeted;
                    unset($test_candidates[$rk]);

                    if (!empty($test_candidates) && array_sum($test_candidates) >= $total_capacity) {
                        $targeted = $test_candidates;
                    }
                }
            }
        }

        $weights = [];
        $targeted_total_stock = array_sum($targeted);
        foreach ($targeted as $res => $stock) {
            $stock_ratio = $stock / $targeted_total_stock;
            $random_bias = mt_rand(RAIDER_MIN_RESOURCE_VARIANCE, RAIDER_MAX_RESOURCE_VARIANCE) / 100;
            $weights[$res] = $stock_ratio * $random_bias;
        }

        $weight_sum = array_sum($weights);
        $allocated_sum = 0;

        foreach ($targeted as $res => $stock) {
            $share = $weights[$res] / $weight_sum;
            $amount = (int)floor($total_capacity * $share);
            $amount = min($amount, (int)$stock);
            $loot[$res] = $amount;
            $allocated_sum += $amount;
        }

        $remaining_space = $total_capacity - $allocated_sum;
        while ($remaining_space > 0) {
            $can_take_more = [];

            foreach ($targeted as $res => $stock) {
                if ($loot[$res] < $stock) {
                    $can_take_more[] = $res;
                }
            }

            if (empty($can_take_more)) {
                foreach ($available as $res => $stock) {
                    if ($loot[$res] < $stock) {
                        $can_take_more[] = $res;
                    }
                }
                if (empty($can_take_more)) {
                    break;
                }
            }

            $pick = $can_take_more[array_rand($can_take_more)];
            $space_left_in_stock = $available[$pick] - $loot[$pick];
            $add_amount = min($remaining_space, $space_left_in_stock);
            $loot[$pick] += $add_amount;
            $remaining_space -= $add_amount;
        }

        return $loot;
    }

    private function process_thief_mission(
        array   $row,
        int     $atk_thieves,
        Kingdom $home_k,
        Kingdom $enemy_k,
        User    $attacker_user,
        int     $return_time
    ): void
    {
        $enemy_owner_id = $enemy_k->get_kingdom_owner_id();
        $enemy_owner_name = $enemy_k->get_kingdom_owner_name();
        $attacker_id = $attacker_user->get_user_id();
        $attacker_name = $attacker_user->get_user_name();
        $event_id = (int)$row["eventid"];

        $this->db->execute_query("SELECT id FROM kingdoms WHERE id = ? FOR UPDATE", [$enemy_k->get_kingdom_id()]);

        $enemy_user_obj = new User($enemy_owner_id, $enemy_owner_name);

        if (Conquest::has_noob_protection($attacker_user->get_user_score(), $enemy_user_obj->get_user_score())) {
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]
            );
            Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, [
                "template" => "thief_aborted_protection",
                "reason" => "noob",
                "target_kname" => $enemy_k->get_kingdom_name(),
                "target_x" => (int)$row["targetx"],
                "target_y" => (int)$row["targety"]
            ]);
            return;
        }

        if ($enemy_k->has_new_kingdom_protection()) {
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]
            );
            Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, [
                "template" => "thief_aborted_protection",
                "reason" => "new_kingdom",
                "target_kname" => $enemy_k->get_kingdom_name(),
                "target_x" => (int)$row["targetx"],
                "target_y" => (int)$row["targety"]
            ]);
            return;
        }

        $attacker_gid = $attacker_user->get_user_guild_id();
        $enemy_gid = $enemy_user_obj->get_user_guild_id();
        if ($attacker_gid > 0 && $attacker_gid === $enemy_gid) {
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]
            );
            Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, [
                "template" => "thief_aborted_guild",
                "opponent_name" => $enemy_owner_name,
                "target_kname" => $enemy_k->get_kingdom_name(),
                "target_x" => (int)$row["targetx"],
                "target_y" => (int)$row["targety"]
            ]);
            return;
        }

        // Thiefs vs scouts
        $combat = $this->execute_stealth_combat(
            $event_id,
            Soldiers::SOLDIER_THIEF,
            $atk_thieves,
            $attacker_id,
            $enemy_k
        );

        $thief_losses = $combat["atk_losses"];
        $def_scouts = $combat["def_scouts"];
        $def_losses = $combat["def_losses"];
        $survivors = $combat["survivors"];

        $loot = [];
        if ($survivors > 0) {
            $loot = $this->steal_kingdom_resources($home_k, $enemy_k, $survivors, $event_id, $attacker_id);
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, time() + $return_time, $event_id]
            );
        } else {
            $this->db->execute_query("DELETE FROM sent_troops WHERE eventid = ?", [$event_id]);
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
        }

        $attacker_json = [
            "template" => "thief_report",
            "success" => ($survivors > 0),
            "attacker_name" => $attacker_name,
            "target_kname" => $enemy_k->get_kingdom_name(),
            "opp_name" => $enemy_owner_name,
            "target_x" => $enemy_k->get_kingdom_map_x(),
            "target_y" => $enemy_k->get_kingdom_map_y(),
            "home_kname" => $home_k->get_kingdom_name(),
            "home_x" => $home_k->get_kingdom_map_x(),
            "home_y" => $home_k->get_kingdom_map_y(),
            "atk_thieves" => $atk_thieves,
            "thief_losses" => $thief_losses,
            "def_scouts" => $def_scouts,
            "def_losses" => $def_losses,
            "loot" => $loot
        ];

        $defender_json = [
            "template" => "thief_detected",
            "attacker_name" => $attacker_name,
            "home_kname" => $home_k->get_kingdom_name(),
            "home_x" => $home_k->get_kingdom_map_x(),
            "home_y" => $home_k->get_kingdom_map_y(),
            "target_kname" => $enemy_k->get_kingdom_name(),
            "target_x" => $enemy_k->get_kingdom_map_x(),
            "target_y" => $enemy_k->get_kingdom_map_y(),
            "atk_thieves" => $atk_thieves,
            "thief_losses" => $thief_losses,
            "def_scouts" => $def_scouts,
            "def_losses" => $def_losses,
            "all_eliminated" => ($survivors === 0),
            "loot" => $loot
        ];

        Messages::send_server_message($attacker_id, $attacker_name, MessageCategories::CATEGORY_PVP, $attacker_json);
        Messages::send_server_message($enemy_owner_id, $enemy_owner_name, MessageCategories::CATEGORY_PVP, $defender_json);

        send_user_push(
            $enemy_owner_id,
            "🗡️ Diebe in " . $enemy_k->get_kingdom_name() . "!",
            ($survivors === 0)
                ? "Deine Späher haben Diebe von $attacker_name in {$enemy_k->get_kingdom_name()} abgefangen!"
                : "Diebe von $attacker_name sind in {$enemy_k->get_kingdom_name()} eingedrungen!",
            "combat",
            "messages.php?servermsgs"
        );

        Logger::get_instance()->log_game("COMBAT", "THIEF_MISSION", [
            "attacker_id" => $attacker_id,
            "defender_id" => $enemy_owner_id,
            "target_coords" => $row["targetx"] . ":" . $row["targety"],
            "thieves_sent" => $atk_thieves,
            "thieves_lost" => $thief_losses,
            "loot" => $loot
        ], $home_k->get_kingdom_id());
    }

    private function execute_stealth_combat(
        int     $event_id,
        int     $atk_unit_id,
        int     $atk_count,
        int     $attacker_id,
        Kingdom $enemy_k
    ): array
    {
        $enemy_owner_id = $enemy_k->get_kingdom_owner_id();

        $soldiers_meta = $this->load_soldier_data();
        $atk_soldier = $soldiers_meta[$atk_unit_id] ?? null;
        $def_soldier = $soldiers_meta[Soldiers::SOLDIER_SCOUT] ?? null;

        $atk_u_atk = $atk_soldier ? $atk_soldier->get_soldier_attack() : 0;
        $atk_u_def = $atk_soldier ? max(1, $atk_soldier->get_soldier_defense()) : 1;
        $atk_score_val = $atk_soldier ? $atk_soldier->get_soldier_score_gain() : 1;

        $def_u_atk = $def_soldier ? $def_soldier->get_soldier_attack() : 0;
        $def_u_def = $def_soldier ? max(1, $def_soldier->get_soldier_defense()) : 1;
        $def_score_val = $def_soldier ? $def_soldier->get_soldier_score_gain() : 1;

        $res_def = $this->db->execute_query(
            "SELECT soldiercount FROM soldiers WHERE kingdomid = ? AND soldierid = ?",
            [$enemy_k->get_kingdom_id(), Soldiers::SOLDIER_SCOUT]
        );
        $def_scouts = ($res_def->num_rows > 0) ? (int)$res_def->fetch_column() : 0;
        $wt_level = $enemy_k->get_kingdom_building_level(BuildingTypes::BUILDING_WATCHTOWER);

        $result = CombatEngine::calculate_stealth(
            $atk_count,
            $def_scouts,
            $atk_u_atk,
            $atk_u_def,
            $wt_level,
            $def_u_atk,
            $def_u_def
        );

        $atk_losses = $result["atk_losses"];
        $def_losses = $result["def_losses"];

        if ($atk_losses > 0) {
            $this->db->execute_query(
                "UPDATE sent_troops SET soldiercount = GREATEST(0, soldiercount - ?) WHERE eventid = ? AND soldierid = ?",
                [$atk_losses, $event_id, $atk_unit_id]
            );
            $this->db->execute_query(
                "UPDATE users SET score = GREATEST(0, score - ?) WHERE id = ?",
                [$atk_losses * $atk_score_val, $attacker_id]
            );

            Stats::update_player_stat($attacker_id, "units_fallen_pvp", $atk_losses);
            Stats::update_player_stat($enemy_owner_id, "units_defeated_pvp", $atk_losses);
        }

        if ($def_losses > 0) {
            $this->db->execute_query(
                "UPDATE soldiers SET soldiercount = GREATEST(0, soldiercount - ?) WHERE kingdomid = ? AND soldierid = ?",
                [$def_losses, $enemy_k->get_kingdom_id(), Soldiers::SOLDIER_SCOUT]
            );
            $this->db->execute_query(
                "UPDATE users SET score = GREATEST(0, score - ?) WHERE id = ?",
                [$def_losses * $def_score_val, $enemy_owner_id]
            );

            Stats::update_player_stat($enemy_owner_id, "units_fallen_pvp", $def_losses);
            Stats::update_player_stat($attacker_id, "units_defeated_pvp", $def_losses);
        }

        if ($atk_losses + $def_losses > 0) {
            Stats::update_global_stat("total_fallen_soldiers", ($atk_losses + $def_losses));
        }

        return [
            "atk_losses" => $atk_losses,
            "def_scouts" => $def_scouts,
            "def_losses" => $def_losses,
            "survivors" => $result["survivors"]
        ];
    }

    private function handle_fortress_arrival(array $row, User $sender_user, Kingdom $home_k, int $return_time): void
    {
        $event_id = (int)$row["eventid"];
        $sender_id = $sender_user->get_user_id();
        $sender_name = $sender_user->get_user_name();
        $sender_gid = $sender_user->get_user_guild_id();
        $tx = (int)$row["targetx"];
        $ty = (int)$row["targety"];
        $now = time();

        $fortress_logic = new GuildFortress();
        $span = FORTRESS_GRID_SIZE - 1;
        $fortress = $this->db->execute_query(
            "SELECT * FROM guild_fortresses
         WHERE ? BETWEEN mapx AND (mapx + ?)
           AND ? BETWEEN mapy AND (mapy + ?)
         LIMIT 1 FOR UPDATE",
            [$tx, $span, $ty, $span]
        )->fetch_assoc();

        if (!$fortress || $sender_gid <= 0 || (int)$fortress["guild_id"] !== $sender_gid) {
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, $now + $return_time, $event_id]
            );

            Messages::send_server_message($sender_id, $sender_name, MessageCategories::CATEGORY_GUILD, [
                "template" => "fortress_arrival_result",
                "status" => !$fortress ? "not_found" : "no_alliance",
                "target_x" => $tx,
                "target_y" => $ty
            ]);
            return;
        }

        $fortress_id = (int)$fortress["id"];
        $fx = (int)$fortress["mapx"];
        $fy = (int)$fortress["mapy"];

        // Laufenden Baufortschritt synchronisieren bevor neue Truppen dazustoßen
        if (!$fortress["is_built"]) {
            $progress = $fortress_logic->sync_build_progress($fortress, $now);
            if ($progress["is_completed"]) {
                $fortress_logic->complete_construction($fortress_id, false);
                $fortress["is_built"] = 1;
            }
        }

        $max_capacity = (int)$fortress["max_troops"];
        $current_count = (int)$this->db->execute_query(
            "SELECT IFNULL(SUM(soldiercount), 0) FROM guild_fortress_troops WHERE fortress_id = ?",
            [$fortress_id]
        )->fetch_column();
        $free_space = max(0, $max_capacity - $current_count);

        $incoming_troops = $this->db->execute_query(
            "SELECT st.soldierid, st.soldiercount, sl.attack, sl.defense, sl.category
         FROM sent_troops st
         JOIN soldier_list sl ON st.soldierid = sl.id
         WHERE st.eventid = ?",
            [$event_id]
        )->fetch_all(MYSQLI_ASSOC);

        if ($free_space <= 0) {
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, $now + $return_time, $event_id]
            );
            $units_data = array_map(fn($u) => ["id" => (int)$u["soldierid"], "count" => (int)$u["soldiercount"]], $incoming_troops);

            Messages::send_server_message($sender_id, $sender_name, MessageCategories::CATEGORY_GUILD, [
                "template" => "fortress_arrival_result",
                "status" => "full",
                "fortress_name" => $fortress["name"],
                "target_x" => $fx,
                "target_y" => $fy,
                "max_capacity" => $max_capacity,
                "units" => $units_data
            ]);
            return;
        }

        $modifiers = $home_k->get_combat_modifiers();
        $to_station = [];
        $to_return = [];
        $remaining = $free_space;

        foreach ($incoming_troops as $t) {
            $sid = (int)$t["soldierid"];
            $cnt = (int)$t["soldiercount"];
            $eff_atk = CombatEngine::calculate_unit_stats((int)$t["attack"], (int)$t["defense"], (int)$t["category"], $modifiers)["atk"];

            if ($remaining > 0) {
                $take = min($cnt, $remaining);
                $overflow = $cnt - $take;
                $to_station[] = ["id" => $sid, "count" => $take, "atk" => $eff_atk];
                $remaining -= $take;

                if ($overflow > 0) {
                    $to_return[] = ["id" => $sid, "count" => $overflow];
                }
            } else {
                $to_return[] = ["id" => $sid, "count" => $cnt];
            }
        }

        $src_kid = (int)$row["kingdomid"];
        foreach ($to_station as $ts) {
            $this->db->execute_query(
                "INSERT INTO guild_fortress_troops (fortress_id, user_id, kingdom_id, soldier_id, soldiercount, unit_atk, arrived_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                soldiercount = soldiercount + VALUES(soldiercount),
                unit_atk = GREATEST(unit_atk, VALUES(unit_atk))",
                [$fortress_id, $sender_id, $src_kid, $ts["id"], $ts["count"], $ts["atk"], $now]
            );
        }

        if (!$fortress["is_built"] && $current_count === 0) {
            $this->db->execute_query(
                "UPDATE guild_fortresses SET last_update = ? WHERE id = ?",
                [$now, $fortress_id]
            );
        }

        $this->db->execute_query("DELETE FROM sent_troops WHERE eventid = ?", [$event_id]);

        if (empty($to_return)) {
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);

            Messages::send_server_message($sender_id, $sender_name, MessageCategories::CATEGORY_GUILD, [
                "template" => "fortress_arrival_result",
                "status" => "arrived",
                "is_built" => (bool)$fortress["is_built"],
                "fortress_name" => $fortress["name"],
                "target_x" => $fx,
                "target_y" => $fy,
                "units" => array_map(fn($u) => ["id" => $u["id"], "count" => $u["count"]], $to_station)
            ]);
        } else {
            $ret_batch = [];

            foreach ($to_return as $tr) {
                $ret_batch[] = "($event_id, {$tr["id"]}, {$tr["count"]}, {$tr["count"]}, $src_kid)";
            }

            $this->db->query(
                "INSERT INTO sent_troops (eventid, soldierid, soldiercount, initial_count, source_kingdom_id) VALUES " . implode(',', $ret_batch)
            );
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, $now + $return_time, $event_id]
            );

            Messages::send_server_message($sender_id, $sender_name, MessageCategories::CATEGORY_GUILD, [
                "template" => "fortress_arrival_result",
                "status" => "partial",
                "fortress_name" => $fortress["name"],
                "target_x" => $fx,
                "target_y" => $fy,
                "stationed_units" => array_map(fn($u) => ["id" => $u["id"], "count" => $u["count"]], $to_station),
                "returned_units" => $to_return
            ]);
        }
    }
}