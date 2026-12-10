<?php

class GuildFortressLifecycle
{
    private mysqli $db;
    private GuildFortress $fortress;

    public function __construct(?GuildFortress $fortress = null)
    {
        $this->db = Database::get_instance()->get_connection();
        $this->fortress = $fortress ?? new GuildFortress();
    }

    public function validate_placement(int $click_x, int $click_y, bool $for_update = false): array
    {
        if ($click_x < 1 || $click_x > MAX_X || $click_y < 1 || $click_y > MAX_Y) {
            return ["valid" => false, "error" => "Ungültige Koordinaten!"];
        }

        $anchor = GuildFortress::normalize_anchor($click_x, $click_y);
        $ax = $anchor["x"];
        $ay = $anchor["y"];
        $end_x = $ax + FORTRESS_GRID_SIZE - 1;
        $end_y = $ay + FORTRESS_GRID_SIZE - 1;
        $expected_tiles = FORTRESS_GRID_SIZE * FORTRESS_GRID_SIZE;

        // Exclude event center
        $ev_min_x = WORLD_EVENT_CENTER_X - 1;
        $ev_max_x = WORLD_EVENT_CENTER_X + 1;
        $ev_min_y = WORLD_EVENT_CENTER_Y - 1;
        $ev_max_y = WORLD_EVENT_CENTER_Y + 1;
        if (!($end_x < $ev_min_x || $ax > $ev_max_x || $end_y < $ev_min_y || $ay > $ev_max_y)) {
            return [
                "valid" => false,
                "anchor_x" => $ax,
                "anchor_y" => $ay,
                "error" => "Eine Gildenfestung kann nicht im Auge des Sturms errichtet werden!"
            ];
        }

        $lock_sql = $for_update ? " FOR UPDATE" : "";
        $res_tiles = $this->db->execute_query(
            "SELECT mapx, mapy, fieldtype, kingdomid
             FROM map
             WHERE mapx BETWEEN ? AND ? AND mapy BETWEEN ? AND ?
             ORDER BY mapy, mapx$lock_sql",
            [$ax, $end_x, $ay, $end_y]
        );
        $tiles = $res_tiles->fetch_all(MYSQLI_ASSOC);

        if (count($tiles) !== $expected_tiles) {
            return [
                "valid" => false,
                "anchor_x" => $ax,
                "anchor_y" => $ay,
                "error" => "Das 2x2-Gebiet liegt nicht vollständig auf der Karte."
            ];
        }

        if (array_any($tiles, fn($t) => (int)$t["kingdomid"] !== MapFieldTypes::MAP_FIELD_EMPTY)) {
            return [
                "valid" => false,
                "anchor_x" => $ax,
                "anchor_y" => $ay,
                "error" => "Mindestens eines der 4 benötigten Felder ist bereits belegt!"
            ];
        }

        // Check if settler wagons are underway
        $has_settler = (bool)$this->db->execute_query(
            "SELECT 1 FROM events
             WHERE targetid = ?
               AND actionid = ?
               AND targetx BETWEEN ? AND ?
               AND targety BETWEEN ? AND ?
             LIMIT 1",
            [MapFieldTypes::MAP_FIELD_EMPTY, ActionTypes::ACTION_SEND_TROOPS, $ax, $end_x, $ay, $end_y]
        )->fetch_column();

        if ($has_settler) {
            return [
                "valid" => false,
                "anchor_x" => $ax,
                "anchor_y" => $ay,
                "error" => "Eines der 4 Felder ist aktuell Ziel einer laufenden Gründung!"
            ];
        }

        return [
            "valid" => true,
            "anchor_x" => $ax,
            "anchor_y" => $ay,
            "coords" => GuildFortress::get_footprint_coords($ax, $ay),
            "error" => null
        ];
    }

    public function place_fortress(User $actor, int $click_x, int $click_y): array
    {
        $uid = $actor->get_user_id();
        $guild_id = $actor->get_user_guild_id();
        if ($guild_id <= 0) {
            return ["success" => false, "error" => "Du bist in keiner Gilde!"];
        }

        $guild_logic = new Guild($actor, $guild_id);
        $perms = $guild_logic->get_user_permissions($uid);
        if (!$perms["can_edit_settings"]) {
            return ["success" => false, "error" => "Nur Leader und Ratgeber können eine Gildenfestung errichten!"];
        }

        $now = time();
        $costs = GuildFortress::get_placement_costs();

        $this->db->begin_transaction();
        try {
            $g_row = $this->db->execute_query(
                "SELECT id, name, tag, coal, iron, sapphire, diamond, fortress_cooldown_until FROM guilds WHERE id = ? FOR UPDATE",
                [$guild_id]
            )->fetch_assoc();
            if (!$g_row) {
                throw new RuntimeException("Gilde nicht gefunden.");
            }

            if ($this->fortress->has_fortress($guild_id)) {
                throw new RuntimeException("Deine Gilde besitzt bereits eine Festung (oder Baustelle)!");
            }

            $cd_left = max(0, (int)($g_row["fortress_cooldown_until"] ?? 0) - $now);
            if ($cd_left > 0) {
                throw new RuntimeException("Deine Gilde kann erst in " . convert_sec_to_str($cd_left) . " wieder eine Gildenfestung errichten!");
            }

            $ore_labels = ["coal" => "Kohle", "iron" => "Eisen", "sapphire" => "Saphir", "diamond" => "Diamant"];
            $missing = [];
            foreach ($costs as $ore => $need) {
                $have = (int)($g_row[$ore] ?? 0);
                if ($need > 0 && $have < $need) {
                    $missing[] = $ore_labels[$ore] . " (" . fnum($have, true) . " / " . fnum($need, true) . ")";
                }
            }
            if (!empty($missing)) {
                throw new RuntimeException("Nicht genügend Spezialerze in der Gilden-Schatzkammer! Es fehlen: " . implode(", ", $missing));
            }

            $check = $this->validate_placement($click_x, $click_y, true);
            if (!$check["valid"]) {
                throw new RuntimeException($check["error"] ?? "An dieser Position kann keine Festung platziert werden!");
            }

            if (array_sum($costs) > 0) {
                $this->db->execute_query(
                    "UPDATE guilds
                     SET coal = coal - ?, iron = iron - ?, sapphire = sapphire - ?, diamond = diamond - ?
                     WHERE id = ? AND coal >= ? AND iron >= ? AND sapphire >= ? AND diamond >= ?",
                    [
                        $costs["coal"], $costs["iron"], $costs["sapphire"], $costs["diamond"],
                        $guild_id,
                        $costs["coal"], $costs["iron"], $costs["sapphire"], $costs["diamond"]
                    ]
                );
                if ($this->db->affected_rows !== 1) {
                    throw new RuntimeException("Nicht genügend Spezialerze in der Gilden-Schatzkammer!");
                }
            }

            $ax = (int)$check["anchor_x"];
            $ay = (int)$check["anchor_y"];
            $end_x = $ax + FORTRESS_GRID_SIZE - 1;
            $end_y = $ay + FORTRESS_GRID_SIZE - 1;

            $rates = $this->fortress->calculate_base_rates($ax, $ay);
            $start_max_storage = STORAGE_STARTING_VALUE * FORTRESS_STORAGE_MULTIPLIER;
            $fortress_name = mb_substr($g_row["name"], 0, 32, "UTF-8");

            $this->db->execute_query(
                "INSERT INTO guild_fortresses (
                    guild_id, name, mapx, mapy, is_built, max_troops, work_total, work_done, last_update,
                    food, maxfood, foodperhour, base_food_rate,
                    wood, maxwood, woodperhour, base_wood_rate,
                    stone, maxstone, stoneperhour, base_stone_rate,
                    gold, maxgold, goldperhour, base_gold_rate,
                    villager, maxvillager, villagerperhour, wallhp, alignment, created_at
                ) VALUES (
                    ?, ?, ?, ?, 0, ?, ?, 0, NULL,
                    0, ?, ?, ?,
                    0, ?, ?, ?,
                    0, ?, ?, ?,
                    0, ?, ?, ?,
                    10, 10, 1, ?, 0, ?
                )",
                [
                    $guild_id, $fortress_name, $ax, $ay, FORTRESS_MAX_TROOPS_BASE, FORTRESS_BUILD_WORK_TOTAL,
                    $start_max_storage, $rates["food"], $rates["food"],
                    $start_max_storage, $rates["wood"], $rates["wood"],
                    $start_max_storage, $rates["stone"], $rates["stone"],
                    $start_max_storage, $rates["gold"], $rates["gold"],
                    FORTRESS_WALL_HP_PER_LEVEL, $now
                ]
            );
            $fortress_id = (int)$this->db->insert_id;

            $this->db->execute_query("UPDATE map SET kingdomid = ? WHERE mapx BETWEEN ? AND ? AND mapy BETWEEN ? AND ?",
                [MapFieldTypes::MAP_FIELD_GUILD_FORTRESS, $ax, $end_x, $ay, $end_y]
            );

            $res_gifts = $this->db->execute_query(
                "SELECT id, user_id FROM advent_calendar_gifts
                 WHERE is_collected = 0 AND mapx BETWEEN ? AND ? AND mapy BETWEEN ? AND ?",
                [$ax, $end_x, $ay, $end_y]
            );

            if ($res_gifts->num_rows > 0) {
                $cal = new AdventCalendar();

                while ($g = $res_gifts->fetch_assoc()) {
                    $new_coords = $cal->find_free_coordinates((int)$g["user_id"]);

                    if (!empty($new_coords)) {
                        $this->db->execute_query("UPDATE advent_calendar_gifts SET mapx = ?, mapy = ? WHERE id = ?",
                            [$new_coords[0]["x"], $new_coords[0]["y"], (int)$g["id"]]
                        );
                    }
                }
            }

            $this->db->commit();
            GuildFortress::clear_map_caches();

            $guild_logic->notify_guild("fortress_placed", [
                "name" => $fortress_name,
                "by" => $actor->get_user_name(),
                "x" => $ax,
                "y" => $ay
            ], [$uid]);

            Logger::get_instance()->log_game("ECONOMY", "FORTRESS_PLACED", [
                "fortress_id" => $fortress_id,
                "coords" => "$ax:$ay",
                "resources" => $costs
            ]);

            return [
                "success" => true,
                "fortress_id" => $fortress_id,
                "anchor_x" => $ax,
                "anchor_y" => $ay,
                "rates" => $rates
            ];
        } catch (RuntimeException $e) {
            $this->db->rollback();
            return ["success" => false, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            $this->db->rollback();
            Logger::get_instance()->error("GuildFortressLifecycle::place_fortress error: " . $e->getMessage());
            return ["success" => false, "error" => "Interner Fehler beim Platzieren der Festung."];
        }
    }

    public function sync_build_progress(array $fortress, ?int $now = null, ?float $current_atk = null,
                                        bool  $update_row = true): array
    {
        $now = $now ?? time();
        $fortress_id = (int)$fortress["id"];
        $raw_last_update = (int)($fortress["last_update"] ?? 0);
        $last_update = ($raw_last_update > 0) ? $raw_last_update : $now;
        $elapsed = max(0, $now - $last_update);

        if ($current_atk === null) {
            $current_atk = ($elapsed > 0) ? $this->fortress->get_stationed_total_atk($fortress_id) : 0.0;
        }

        $progress = GuildFortress::calculate_build_progress(
            (float)$fortress["work_done"],
            (float)$fortress["work_total"],
            $current_atk,
            $last_update,
            $now
        );

        if ($progress["work_delta"] > 0 && $current_atk > 0) {
            $this->db->execute_query(
                "UPDATE guild_fortress_troops
                 SET work_contributed = work_contributed + (? * ((soldiercount * unit_atk) / ?))
                 WHERE fortress_id = ?",
                [$progress["work_delta"], $current_atk, $fortress_id]
            );

            if ($update_row) {
                $this->db->execute_query("UPDATE guild_fortresses SET work_done = ?, last_update = ? WHERE id = ?",
                    [$progress["work_done"], $now, $fortress_id]
                );
            }
        } else if ($update_row && $raw_last_update === 0 && $current_atk > 0) {
            $this->db->execute_query("UPDATE guild_fortresses SET last_update = ? WHERE id = ?",
                [$now, $fortress_id]
            );
        }

        $progress["current_atk"] = $current_atk;
        return $progress;
    }

    public function complete_construction(int $fortress_id, bool $manage_transaction = true): bool
    {
        $now = time();

        if ($manage_transaction) {
            $this->db->begin_transaction();
        }

        try {
            $f = $this->db->execute_query(
                "SELECT * FROM guild_fortresses WHERE id = ? AND is_built = 0 FOR UPDATE",
                [$fortress_id]
            )->fetch_assoc();

            if (!$f) {
                if ($manage_transaction) $this->db->rollback();
                return false;
            }

            $start_res = STARTING_FOOD * FORTRESS_STORAGE_MULTIPLIER;
            $this->db->execute_query(
                "UPDATE guild_fortresses
                 SET is_built = 1, work_done = work_total, built_at = ?, last_update = ?,
                     food = ?, wood = ?, stone = ?, gold = ?,
                     maxfood = ?, maxwood = ?, maxstone = ?, maxgold = ?, wallhp = ?
                 WHERE id = ?",
                [
                    $now, $now,
                    $start_res, $start_res, $start_res, $start_res,
                    $start_res, $start_res, $start_res, $start_res,
                    FORTRESS_WALL_HP_PER_LEVEL, $fortress_id
                ]
            );

            $this->db->execute_query(
                "INSERT IGNORE INTO guild_fortress_buildings (fortress_id, buildingid, buildinglevel)
                 VALUES (?, ?, 1), (?, ?, 1), (?, ?, 1)",
                [
                    $fortress_id, BuildingTypes::BUILDING_TOWNCENTER,
                    $fortress_id, BuildingTypes::BUILDING_WALL,
                    $fortress_id, BuildingTypes::BUILDING_STORAGE
                ]
            );

            if ($manage_transaction) {
                $this->db->commit();
                GuildFortress::clear_map_caches();
            }

            $guild_id = (int)$f["guild_id"];
            $sys_user = new User(-1, "System");
            new Guild($sys_user, $guild_id)->notify_guild("fortress_completed", [
                "name" => $f["name"],
                "x" => (int)$f["mapx"],
                "y" => (int)$f["mapy"]
            ]);

            return true;
        } catch (Throwable $e) {
            if ($manage_transaction) {
                $this->db->rollback();
            }

            Logger::get_instance()->error("GuildFortressLifecycle::complete_construction error: " . $e->getMessage());
            return false;
        }
    }

    public function process_constructions(?int $guild_id = null): void
    {
        $now = time();

        if ($guild_id !== null && $guild_id > 0) {
            $res = $this->db->execute_query("SELECT id FROM guild_fortresses WHERE is_built = 0 AND guild_id = ?",
                [$guild_id]
            );
        } else {
            $res = $this->db->query("SELECT id FROM guild_fortresses WHERE is_built = 0");
        }

        $ids = array_column($res->fetch_all(MYSQLI_ASSOC), "id");
        foreach ($ids as $fid_raw) {
            $fid = (int)$fid_raw;
            $completed = false;

            $this->db->begin_transaction();
            try {
                $f = $this->db->execute_query(
                    "SELECT * FROM guild_fortresses WHERE id = ? AND is_built = 0 FOR UPDATE",
                    [$fid]
                )->fetch_assoc();
                if (!$f) {
                    $this->db->commit();
                    continue;
                }

                $atk = $this->fortress->get_stationed_total_atk($fid);
                if ($atk <= 0 && (float)$f["work_done"] < (float)$f["work_total"]) {
                    $this->db->commit();
                    continue;
                }

                $progress = $this->sync_build_progress($f, $now, $atk);
                if ($progress["is_completed"]) {
                    $completed = $this->complete_construction($fid, false);
                }
                $this->db->commit();
            } catch (Throwable $e) {
                $this->db->rollback();
                Logger::get_instance()->error("GuildFortressLifecycle::process_constructions error (FID $fid): " . $e->getMessage());
            }

            if ($completed) {
                GuildFortress::clear_map_caches();
            }
        }
    }

    public function destroy_fortress(int  $guild_id, ?User $actor = null, string $mode = "cancel",
                                     bool $manage_transaction = true): array
    {
        $now = time();
        $post_commit_messages = [];
        $refunded_ores = [];
        $post_commit_guild_notifs = [];

        if ($manage_transaction) {
            $this->db->begin_transaction();
        }
        try {
            $fortress = $this->db->execute_query(
                "SELECT * FROM guild_fortresses WHERE guild_id = ? FOR UPDATE",
                [$guild_id]
            )->fetch_assoc();

            if (!$fortress) {
                if ($manage_transaction) $this->db->commit();
                if ($mode === "guild_dissolved") {
                    return ["success" => true];
                }
                return ["success" => false, "error" => "Deine Gilde besitzt keine Festung."];
            }

            $is_built = !empty($fortress["is_built"]);
            if ($mode === "cancel" && $is_built) {
                throw new RuntimeException("Die Festung ist bereits fertiggestellt und kann nicht mehr als Baustelle abgebrochen werden.");
            }

            if ($mode === "demolish" && !$is_built) {
                throw new RuntimeException("Die Festung befindet sich noch im Bau.");
            }

            $has_build_progress = ((float)$fortress["work_done"] > 0.0);
            if (!$is_built && !$has_build_progress) {
                $cur_atk = $this->fortress->get_stationed_total_atk((int)$fortress["id"]);
                $live_prog = GuildFortress::calculate_build_progress(
                    (float)$fortress["work_done"],
                    (float)$fortress["work_total"],
                    $cur_atk,
                    (int)($fortress["last_update"] ?? 0),
                    $now
                );
                $has_build_progress = ($live_prog["work_done"] > 0.0);
            }

            $fid = (int)$fortress["id"];
            $fx = (int)$fortress["mapx"];
            $fy = (int)$fortress["mapy"];
            $end_x = $fx + FORTRESS_GRID_SIZE - 1;
            $end_y = $fy + FORTRESS_GRID_SIZE - 1;
            $fortress_meta = [
                "id" => $fid,
                "name" => $fortress["name"],
                "x" => $fx,
                "y" => $fy
            ];

            $return_label = match ($mode) {
                "cancel" => "Festungsbau abgebrochen",
                "demolish" => "Festung abgerissen",
                default => "Gilde aufgelöst"
            };

            // Send all stationed troops from users back
            $res_users = $this->db->execute_query(
                "SELECT DISTINCT user_id FROM guild_fortress_troops WHERE fortress_id = ?",
                [$fid]
            );
            while ($u_row = $res_users->fetch_assoc()) {
                $this->fortress->recall_user_troops(
                    $fid,
                    (int)$u_row["user_id"],
                    null,
                    false,
                    null,
                    false,
                    true,
                    $return_label
                );
            }

            // Send all incoming marches back
            $res_inc = $this->db->execute_query(
                "SELECT e.eventid, e.userid, e.buildingtime, u.username, k.kingdomname AS home_name
                 FROM events e
                 JOIN users u ON e.userid = u.id
                 LEFT JOIN kingdoms k ON e.kingdomid = k.id
                 WHERE e.targetid = ?
                   AND e.actionid = ?
                   AND e.targetx BETWEEN ? AND ?
                   AND e.targety BETWEEN ? AND ?
                 FOR UPDATE",
                [MapFieldTypes::MAP_FIELD_GUILD_FORTRESS, ActionTypes::ACTION_SEND_TROOPS, $fx, $end_x, $fy, $end_y]
            );
            while ($inc = $res_inc->fetch_assoc()) {
                $inc_eid = (int)$inc["eventid"];
                $already_marched = max(5, $now - (int)$inc["buildingtime"]);
                $this->db->execute_query(
                    "UPDATE events
                     SET actionid = ?, arrivaltime = ?, buildingtime = ?, buildingname = ?, is_processing = 0
                     WHERE eventid = ?",
                    [ActionTypes::ACTION_RETURN_TROOPS, $now + $already_marched, $now, $return_label, $inc_eid]
                );

                $units_res = $this->db->execute_query(
                    "SELECT soldierid, soldiercount FROM sent_troops WHERE eventid = ?",
                    [$inc_eid]
                );
                $units_data = [];
                while ($u = $units_res->fetch_assoc()) {
                    $units_data[] = ["id" => (int)$u["soldierid"], "count" => (int)$u["soldiercount"]];
                }

                $post_commit_messages[] = [
                    "uid" => (int)$inc["userid"],
                    "username" => $inc["username"],
                    "category" => MessageCategories::CATEGORY_GUILD,
                    "payload" => [
                        "template" => "fortress_destroyed_early_return",
                        "fortress_name" => $fortress["name"],
                        "mode" => $mode,
                        "target_x" => $fx,
                        "target_y" => $fy,
                        "home_name" => $inc["home_name"] ?? "dein Königreich",
                        "units" => $units_data,
                    ],
                ];
            }

            // Sent all enemy marches back
            $res_enemy_fm = $this->db->execute_query(
                "SELECT e.eventid, e.guild_id, e.buildingtime, gf_src.name AS src_name
                 FROM events e
                 LEFT JOIN guild_fortresses gf_src ON gf_src.id = e.source_fortress_id
                 WHERE e.targetid = ? AND e.actionid = ?
                 FOR UPDATE",
                [$fid, ActionTypes::ACTION_FORTRESS_SEND_TROOPS]
            );
            while ($efm = $res_enemy_fm->fetch_assoc()) {
                $efm_eid = (int)$efm["eventid"];
                $already_marched = max(5, $now - (int)$efm["buildingtime"]);
                $this->db->execute_query(
                    "UPDATE events
                     SET actionid = ?, arrivaltime = ?, buildingtime = ?, buildingname = 'Zielfestung abgerissen', is_processing = 0
                     WHERE eventid = ?",
                    [ActionTypes::ACTION_FORTRESS_RETURN_TROOPS, $now + $already_marched, $now, $efm_eid]
                );
                $enemy_gid = (int)$efm["guild_id"];
                if ($enemy_gid > 0) {
                    $post_commit_guild_notifs[] = [
                        "guild_id" => $enemy_gid,
                        "template" => "fortress_target_destroyed_return",
                        "params" => [
                            "target_name" => $fortress["name"],
                            "source_name" => $efm["src_name"] ?? "Eure Gildenfestung",
                            "target_x" => $fx,
                            "target_y" => $fy,
                        ]
                    ];
                }
            }

            // Send all incoming player marches/guild marches back
            $res_own_fm = $this->db->execute_query(
                "SELECT eventid
                 FROM events
                 WHERE source_fortress_id = ? AND actionid IN (?, ?)
                 FOR UPDATE",
                [$fid, ActionTypes::ACTION_FORTRESS_SEND_TROOPS, ActionTypes::ACTION_FORTRESS_RETURN_TROOPS]
            );
            while ($ofm = $res_own_fm->fetch_assoc()) {
                $ofm_eid = (int)$ofm["eventid"];
                new GuildFortressCombat($this->fortress)->return_march_player_stacks_to_kingdoms(
                    $ofm_eid,
                    $fx,
                    $fy,
                    $now,
                    $return_label,
                    $post_commit_messages,
                    $fortress["name"]
                );
                $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$ofm_eid]);
            }

            // Remove marketplace offers
            $this->db->execute_query("DELETE FROM guild_fortress_marketplace WHERE fortress_id = ?", [$fid]);

            $res_inc_res = $this->db->execute_query(
                "SELECT eventid, userid, kingdomid, source_fortress_id, buildingtime, arrivaltime
                 FROM events
                 WHERE targetid = ? AND actionid = ?
                 FOR UPDATE",
                [$fid, ActionTypes::ACTION_FORTRESS_RECEIVE_RESOURCES]
            );
            while ($ir = $res_inc_res->fetch_assoc()) {
                $ir_eid = (int)$ir["eventid"];
                $already_traveled = max(5, $now - (int)$ir["buildingtime"]);

                if ($ir["source_fortress_id"] === null && !empty($ir["kingdomid"])) {
                    $this->db->execute_query(
                        "UPDATE events
                         SET actionid = ?, guild_id = NULL, targetid = -1, arrivaltime = ?, buildingtime = ?, buildingname = ?, is_processing = 0
                         WHERE eventid = ?",
                        [ActionTypes::ACTION_RETURN_RESOURCES, $now + $already_traveled, $now, TransportTypes::TRANSPORT_TYPE_TRADE_RETURN, $ir_eid]
                    );
                } else if (!empty($ir["source_fortress_id"])) {
                    $partner_f = $this->db->execute_query(
                        "SELECT gf.id, gf.guild_id, g.founder_id
                         FROM guild_fortresses gf
                         JOIN guilds g ON g.id = gf.guild_id
                         WHERE gf.id = ?",
                        [(int)$ir["source_fortress_id"]]
                    )->fetch_assoc();

                    if ($partner_f) {
                        $this->db->execute_query(
                            "UPDATE events
                             SET userid = ?, guild_id = ?, source_fortress_id = NULL, targetid = ?, arrivaltime = ?, buildingtime = ?, buildingname = 'Handels-Rückkehr', is_processing = 0
                             WHERE eventid = ?",
                            [(int)$partner_f["founder_id"], (int)$partner_f["guild_id"], (int)$partner_f["id"], $now + $already_traveled, $now, $ir_eid]
                        );
                    } else {
                        $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$ir_eid]);
                    }
                } else {
                    $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$ir_eid]);
                }
            }

            // Remove events
            $this->db->execute_query(
                "DELETE FROM events
                 WHERE guild_id = ? AND targetid = ? AND actionid IN (?, ?, ?, ?, ?)",
                [
                    $guild_id, $fid,
                    ActionTypes::ACTION_FORTRESS_BUILD_BUILDING,
                    ActionTypes::ACTION_FORTRESS_RESEARCH_TECH,
                    ActionTypes::ACTION_FORTRESS_SMITHY_UPGRADE,
                    ActionTypes::ACTION_FORTRESS_BUILD_TROOPS,
                    ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS
                ]
            );

            // Clean up
            $this->db->execute_query("DELETE FROM guild_fortress_troops WHERE fortress_id = ?", [$fid]);
            $this->db->execute_query("DELETE FROM guild_fortress_soldiers WHERE fortress_id = ?", [$fid]);
            $this->db->execute_query("DELETE FROM guild_fortress_techs WHERE fortress_id = ?", [$fid]);
            $this->db->execute_query("DELETE FROM guild_fortress_buildings WHERE fortress_id = ?", [$fid]);
            $this->db->execute_query("DELETE FROM guild_fortresses WHERE id = ?", [$fid]);

            $this->db->execute_query(
                "UPDATE map SET kingdomid = ?
                 WHERE mapx BETWEEN ? AND ? AND mapy BETWEEN ? AND ? AND kingdomid = ?",
                [MapFieldTypes::MAP_FIELD_EMPTY, $fx, $end_x, $fy, $end_y, MapFieldTypes::MAP_FIELD_GUILD_FORTRESS]
            );

            if ($mode === "cancel" && !$has_build_progress) {
                $sys_actor = $actor ?? new User(-1, "System");
                $guild_obj = new Guild($sys_actor, $guild_id);

                foreach (GuildFortress::get_placement_costs() as $ore => $cost) {
                    $want_refund = (int)floor($cost * FORTRESS_CANCEL_REFUND_RATE);

                    if ($want_refund > 0) {
                        $actual = $guild_obj->modify_storage_resource($ore, $want_refund);

                        if ($actual > 0) {
                            $refunded_ores[$ore] = $actual;
                        }
                    }
                }
            }

            if ($mode !== "guild_dissolved") {
                $cd_sec = ($mode === "cancel") ? FORTRESS_CANCEL_COOLDOWN_SECONDS : FORTRESS_DEMOLISH_COOLDOWN_SECONDS;
                $this->db->execute_query(
                    "UPDATE guilds SET fortress_cooldown_until = ? WHERE id = ?",
                    [$now + $cd_sec, $guild_id]
                );
            }

            if ($manage_transaction) {
                $this->db->commit();
            }
        } catch (RuntimeException $e) {
            if ($manage_transaction) $this->db->rollback();
            return ["success" => false, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            if ($manage_transaction) $this->db->rollback();
            Logger::get_instance()->error("GuildFortressLifecycle::destroy_fortress error: " . $e->getMessage());
            return ["success" => false, "error" => "Interner Fehler beim Entfernen der Gildenfestung."];
        }

        if ($manage_transaction) {
            GuildFortress::clear_map_caches();
        }

        foreach ($post_commit_messages as $m) {
            Messages::send_server_message($m["uid"], $m["username"], $m["category"], $m["payload"]);
        }

        foreach ($post_commit_guild_notifs as $gn) {
            new Guild(new User(-1, "System"), $gn["guild_id"])->notify_guild($gn["template"], $gn["params"]);
        }

        if ($mode !== "guild_dissolved") {
            $sys_actor = $actor ?? new User(-1, "System");
            $actor_name = $actor ? $actor->get_user_name() : "Die Gildenführung";
            $exclude = $actor ? [$actor->get_user_id()] : [];
            $template = ($mode === "cancel") ? "fortress_cancelled" : "fortress_demolished";
            new Guild($sys_actor, $guild_id)->notify_guild($template, [
                "name" => $fortress_meta["name"],
                "by" => $actor_name,
                "x" => $fortress_meta["x"],
                "y" => $fortress_meta["y"],
                "refund" => $refunded_ores,
            ], $exclude);

            Logger::get_instance()->log_game(
                "ECONOMY",
                $mode === "cancel" ? "FORTRESS_CANCELLED" : "FORTRESS_DEMOLISHED",
                [
                    "fortress_id" => $fortress_meta["id"],
                    "coords" => "{$fortress_meta["x"]}:{$fortress_meta["y"]}",
                    "refund" => $refunded_ores,
                ]
            );
        }

        return [
            "success" => true,
            "refund" => $refunded_ores,
        ];
    }
}