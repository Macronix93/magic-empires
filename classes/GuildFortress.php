<?php

class GuildFortress
{
    private mysqli $db;

    public function __construct()
    {
        $this->db = Database::get_instance()->get_connection();
    }

    public static function normalize_anchor(int $x, int $y): array
    {
        $max_anchor_x = MAX_X - FORTRESS_GRID_SIZE + 1;
        $max_anchor_y = MAX_Y - FORTRESS_GRID_SIZE + 1;
        $ax = max(1, min($x, $max_anchor_x));
        $ay = max(1, min($y, $max_anchor_y));
        return ["x" => $ax, "y" => $ay];
    }

    public static function get_footprint_coords(int $anchor_x, int $anchor_y): array
    {
        $coords = [];
        for ($dy = 0; $dy < FORTRESS_GRID_SIZE; $dy++) {
            for ($dx = 0; $dx < FORTRESS_GRID_SIZE; $dx++) {
                $coords[] = ["x" => $anchor_x + $dx, "y" => $anchor_y + $dy];
            }
        }
        return $coords;
    }

    public function get_by_guild_id(int $guild_id): ?array
    {
        if ($guild_id <= 0) return null;

        return $this->db->execute_query("SELECT * FROM guild_fortresses WHERE guild_id = ? LIMIT 1",
            [$guild_id])->fetch_assoc() ?: null;
    }

    public function get_by_id(int $fortress_id): ?array
    {
        if ($fortress_id <= 0) return null;

        return $this->db->execute_query("SELECT * FROM guild_fortresses WHERE id = ? LIMIT 1",
            [$fortress_id])->fetch_assoc() ?: null;
    }

    public function get_by_coords(int $x, int $y): ?array
    {
        $span = FORTRESS_GRID_SIZE - 1;

        return $this->db->execute_query(
            "SELECT gf.*, g.name AS guild_name, g.tag AS guild_tag
             FROM guild_fortresses gf
             JOIN guilds g ON gf.guild_id = g.id
             WHERE ? BETWEEN gf.mapx AND (gf.mapx + ?)
               AND ? BETWEEN gf.mapy AND (gf.mapy + ?)
             LIMIT 1",
            [$x, $span, $y, $span]
        )->fetch_assoc() ?: null;
    }

    public function has_fortress(int $guild_id): bool
    {
        if ($guild_id <= 0) return false;

        return (bool)$this->db->execute_query("SELECT 1 FROM guild_fortresses WHERE guild_id = ? LIMIT 1",
            [$guild_id])->fetch_column();
    }

    public function validate_placement(int $click_x, int $click_y, bool $for_update = false): array
    {
        return new GuildFortressLifecycle($this)->validate_placement($click_x, $click_y, $for_update);
    }

    public function calculate_base_rates(int $anchor_x, int $anchor_y): array
    {
        $end_x = $anchor_x + FORTRESS_GRID_SIZE - 1;
        $end_y = $anchor_y + FORTRESS_GRID_SIZE - 1;
        $tile_count = FORTRESS_GRID_SIZE * FORTRESS_GRID_SIZE;

        $res = $this->db->execute_query(
            "SELECT m.mapx, m.mapy, ft.fieldname, ft.foodrate, ft.woodrate, ft.stonerate, ft.goldrate
             FROM map m
             JOIN field_types ft ON m.fieldtype = ft.fieldid
             WHERE m.mapx BETWEEN ? AND ? AND m.mapy BETWEEN ? AND ?
             ORDER BY m.mapy, m.mapx",
            [$anchor_x, $end_x, $anchor_y, $end_y]
        );
        $tiles = $res->fetch_all(MYSQLI_ASSOC);

        $food_sum = 0.0;
        $wood_sum = 0.0;
        $stone_sum = 0.0;
        $gold_sum = 0.0;

        $food_rate_sum = 0.0;
        $wood_rate_sum = 0.0;
        $stone_rate_sum = 0.0;
        $gold_rate_sum = 0.0;

        foreach ($tiles as $t) {
            $f_rate = (float)$t["foodrate"];
            $w_rate = (float)$t["woodrate"];
            $s_rate = (float)$t["stonerate"];
            $g_rate = (float)$t["goldrate"];

            $food_sum += (BASE_FOOD_GAIN * $f_rate) / $tile_count;
            $wood_sum += (BASE_WOOD_GAIN * $w_rate) / $tile_count;
            $stone_sum += (BASE_STONE_GAIN * $s_rate) / $tile_count;
            $gold_sum += (BASE_GOLD_GAIN * $g_rate) / $tile_count;

            $food_rate_sum += $f_rate;
            $wood_rate_sum += $w_rate;
            $stone_rate_sum += $s_rate;
            $gold_rate_sum += $g_rate;
        }

        return [
            "food" => (int)round($food_sum),
            "wood" => (int)round($wood_sum),
            "stone" => (int)round($stone_sum),
            "gold" => (int)round($gold_sum),
            "avg_rates" => [
                "food" => $food_rate_sum / $tile_count,
                "wood" => $wood_rate_sum / $tile_count,
                "stone" => $stone_rate_sum / $tile_count,
                "gold" => $gold_rate_sum / $tile_count,
            ],
            "tiles" => $tiles,
        ];
    }

    public function place_fortress(User $actor, int $click_x, int $click_y): array
    {
        return new GuildFortressLifecycle($this)->place_fortress($actor, $click_x, $click_y);
    }

    public static function calculate_build_progress(float $work_done, float $work_total, float $current_atk,
                                                    int   $last_update = 0, ?int $now = null): array
    {
        return EconomyFormulas::calculate_work_progress(
            $work_done,
            $work_total,
            $current_atk,
            FORTRESS_BUILD_RATE_FACTOR,
            FORTRESS_BUILD_MIN_DURATION_SECONDS,
            FORTRESS_BUILD_MAX_DURATION_SECONDS,
            $last_update,
            $now
        );
    }

    public function sync_build_progress(array $fortress, ?int $now = null, ?float $current_atk = null,
                                        bool  $update_row = true): array
    {
        return new GuildFortressLifecycle($this)->sync_build_progress($fortress, $now, $current_atk, $update_row);
    }

    public function complete_construction(int $fortress_id, bool $manage_transaction = true): bool
    {
        return new GuildFortressLifecycle($this)->complete_construction($fortress_id, $manage_transaction);
    }

    public function process_constructions(?int $guild_id = null): void
    {
        new GuildFortressLifecycle($this)->process_constructions($guild_id);
    }

    public function recall_user_troops(int  $fortress_id, int $target_user_id, ?int $specific_kingdom_id = null,
                                       bool $is_kick = false, ?string $kicked_by = null, bool $manage_transaction = true,
                                       bool $skip_build_sync = false, ?string $custom_label = null): array
    {
        $now = time();

        if ($manage_transaction) {
            $this->db->begin_transaction();
        }

        try {
            $fortress = $this->db->execute_query(
                "SELECT * FROM guild_fortresses WHERE id = ? FOR UPDATE",
                [$fortress_id]
            )->fetch_assoc();

            if (!$fortress) {
                throw new RuntimeException("Diese Gildenfestung existiert nicht mehr.");
            }

            if (!$skip_build_sync && !$fortress["is_built"]) {
                $progress = $this->sync_build_progress($fortress, $now);

                if ($progress["is_completed"]) {
                    $this->complete_construction($fortress_id, false);
                    $fortress["is_built"] = 1;
                }
            }

            $sql = "SELECT gft.id, gft.kingdom_id, gft.soldier_id, gft.soldiercount,
                       k.userid AS k_owner_id, k.mapx AS k_x, k.mapy AS k_y, k.kingdomname,
                       u.username, u.mainkingdom
                FROM guild_fortress_troops gft
                JOIN users u ON gft.user_id = u.id
                LEFT JOIN kingdoms k ON gft.kingdom_id = k.id
                WHERE gft.fortress_id = ? AND gft.user_id = ?";
            $params = [$fortress_id, $target_user_id];

            if ($specific_kingdom_id !== null && $specific_kingdom_id > 0) {
                $sql .= " AND gft.kingdom_id = ?";
                $params[] = $specific_kingdom_id;
            }
            $sql .= " FOR UPDATE";

            $rows = $this->db->execute_query($sql, $params)->fetch_all(MYSQLI_ASSOC);
            if (empty($rows)) {
                if ($manage_transaction) $this->db->rollback();

                return ["success" => false, "error" => "Keine stationierten Truppen zum Zurückrufen gefunden."];
            }

            $fx = (int)$fortress["mapx"];
            $fy = (int)$fortress["mapy"];
            $target_username = $rows[0]["username"];
            $main_kid = (int)$rows[0]["mainkingdom"];

            $by_dest_kingdom = [];
            $all_kicked_units = [];
            foreach ($rows as $r) {
                $orig_kid = (int)$r["kingdom_id"];
                $still_owns = ((int)($r["k_owner_id"] ?? 0) === $target_user_id);
                $dest_kid = $still_owns ? $orig_kid : $main_kid;

                if ($dest_kid <= 0) continue;

                if (!isset($by_dest_kingdom[$dest_kid])) {
                    if ($still_owns) {
                        $dx = (int)$r["k_x"];
                        $dy = (int)$r["k_y"];
                    } else {
                        $mk = $this->db->execute_query(
                            "SELECT mapx, mapy FROM kingdoms WHERE id = ? AND userid = ?",
                            [$dest_kid, $target_user_id]
                        )->fetch_assoc();

                        if (!$mk) continue;

                        $dx = (int)$mk["mapx"];
                        $dy = (int)$mk["mapy"];
                    }

                    $by_dest_kingdom[$dest_kid] = ["x" => $dx, "y" => $dy, "units" => []];
                }

                $sid = (int)$r["soldier_id"];
                $cnt = (int)$r["soldiercount"];
                $by_dest_kingdom[$dest_kid]["units"][$sid] = ($by_dest_kingdom[$dest_kid]["units"][$sid] ?? 0) + $cnt;
                $all_kicked_units[$sid] = ($all_kicked_units[$sid] ?? 0) + $cnt;
            }

            $map_helper = new Map(new User($target_user_id, $target_username));
            $event_label = $custom_label ?? ($is_kick ? "Festungs-Entlassung" : "Festungs-Rückzug");

            foreach ($by_dest_kingdom as $dest_kid => $dest_data) {
                $travel_time = $map_helper->get_arrival_time(
                    $dest_data["x"],
                    $dest_data["y"],
                    $fx,
                    $fy,
                    $dest_kid,
                    MapFieldTypes::MAP_FIELD_GUILD_FORTRESS
                );

                $this->db->execute_query(
                    "INSERT INTO events (actionid, userid, kingdomid, targetid, targetx, targety, arrivaltime, buildingtime, buildingname)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        ActionTypes::ACTION_RETURN_TROOPS,
                        $target_user_id,
                        $dest_kid,
                        MapFieldTypes::MAP_FIELD_GUILD_FORTRESS,
                        $fx,
                        $fy,
                        $now + $travel_time,
                        $now,
                        $event_label
                    ]
                );
                $ret_eid = (int)$this->db->insert_id;

                $insert_vals = [];
                foreach ($dest_data["units"] as $sid => $scnt) {
                    $insert_vals[] = "($ret_eid, $sid, $scnt, $scnt, $dest_kid)";
                }

                if (!empty($insert_vals)) {
                    $this->db->query(
                        "INSERT INTO sent_troops (eventid, soldierid, soldiercount, initial_count, source_kingdom_id) VALUES " . implode(',', $insert_vals)
                    );
                }
            }

            if ($specific_kingdom_id !== null && $specific_kingdom_id > 0) {
                $this->db->execute_query(
                    "DELETE FROM guild_fortress_troops WHERE fortress_id = ? AND user_id = ? AND kingdom_id = ?",
                    [$fortress_id, $target_user_id, $specific_kingdom_id]
                );
            } else {
                $this->db->execute_query(
                    "DELETE FROM guild_fortress_troops WHERE fortress_id = ? AND user_id = ?",
                    [$fortress_id, $target_user_id]
                );
            }

            if (!$skip_build_sync && !$fortress["is_built"]) {
                $this->db->execute_query(
                    "UPDATE guild_fortresses SET last_update = ? WHERE id = ?",
                    [$now, $fortress_id]
                );
            }

            if ($manage_transaction) {
                $this->db->commit();
            }

            if ($is_kick) {
                $units_payload = [];
                foreach ($all_kicked_units as $sid => $cnt) {
                    $units_payload[] = ["id" => $sid, "count" => $cnt];
                }

                Messages::send_server_message($target_user_id, $target_username, MessageCategories::CATEGORY_GUILD, [
                    "template" => "fortress_troops_kicked",
                    "fortress_name" => $fortress["name"],
                    "kicked_by" => $kicked_by ?? "Die Gildenführung",
                    "x" => $fx,
                    "y" => $fy,
                    "units" => $units_payload
                ]);

                send_user_push(
                    $target_user_id,
                    "🏯 Truppen aus Festung entlassen",
                    "Deine Truppen wurden aus {$fortress["name"]} entlassen und befinden sich auf dem Heimweg.",
                    "troops",
                    "overview.php"
                );
            }

            Logger::get_instance()->log_game("COMBAT", $is_kick ? "FORTRESS_TROOPS_KICK" : "FORTRESS_TROOPS_RECALL", [
                "fortress_id" => $fortress_id,
                "target_user_id" => $target_user_id,
                "coords" => "$fx:$fy"
            ]);

            return ["success" => true];
        } catch (RuntimeException $e) {
            if ($manage_transaction) $this->db->rollback();

            return ["success" => false, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            if ($manage_transaction) $this->db->rollback();

            Logger::get_instance()->error("GuildFortress::recall_user_troops error: " . $e->getMessage());
            return ["success" => false, "error" => "Interner Fehler beim Zurückrufen der Truppen."];
        }
    }

    public function destroy_fortress(int  $guild_id, ?User $actor = null, string $mode = "cancel",
                                     bool $manage_transaction = true): array
    {
        return new GuildFortressLifecycle($this)->destroy_fortress($guild_id, $actor, $mode, $manage_transaction);
    }

    public function remove_user_troops_on_wipe(int $user_id): void
    {
        $res = $this->db->execute_query(
            "SELECT DISTINCT fortress_id FROM guild_fortress_troops WHERE user_id = ?",
            [$user_id]
        );

        $now = time();
        while ($r = $res->fetch_assoc()) {
            $fid = (int)$r["fortress_id"];

            $f = $this->db->execute_query(
                "SELECT * FROM guild_fortresses WHERE id = ? AND is_built = 0 FOR UPDATE",
                [$fid]
            )->fetch_assoc();

            if ($f) {
                $progress = $this->sync_build_progress($f, $now);

                if ($progress["is_completed"]) {
                    $this->complete_construction($fid, false);
                }
            }
        }

        $this->db->execute_query("DELETE FROM guild_fortress_troops WHERE user_id = ?", [$user_id]);
    }

    public function recall_all_for_user(int $user_id, int $guild_id, bool $manage_transaction = false): void
    {
        $fortress = $this->get_by_guild_id($guild_id);
        if (!$fortress) return;

        $has_troops = (bool)$this->db->execute_query(
            "SELECT 1 FROM guild_fortress_troops WHERE fortress_id = ? AND user_id = ? LIMIT 1",
            [(int)$fortress["id"], $user_id]
        )->fetch_column();

        if ($has_troops) {
            $this->recall_user_troops((int)$fortress["id"], $user_id, null, false, null, $manage_transaction);
        }
    }

    public function get_stationed_total_atk(int $fortress_id): float
    {
        return (float)$this->db->execute_query(
            "SELECT IFNULL(SUM(soldiercount * unit_atk), 0) FROM guild_fortress_troops WHERE fortress_id = ?",
            [$fortress_id]
        )->fetch_column();
    }

    public static function is_building_allowed(int $building_id): bool
    {
        return !in_array($building_id, FORTRESS_EXCLUDED_BUILDINGS, true);
    }

    public static function is_tech_allowed(int $tech_id): bool
    {
        return !in_array($tech_id, FORTRESS_EXCLUDED_TECHS, true);
    }

    public static function is_soldier_allowed(int $soldier_id): bool
    {
        return !in_array($soldier_id, FORTRESS_EXCLUDED_SOLDIERS, true);
    }

    public static function scale_costs(array $costs): array
    {
        $mult = FORTRESS_COST_MULTIPLIER;
        foreach ($costs as $k => $v) {
            $costs[$k] = (int)$v * $mult;
        }
        return $costs;
    }

    public function get_garrison_grouped(int $fortress_id): array
    {
        $res = $this->db->execute_query(
            "SELECT gft.user_id, u.username,
                gft.kingdom_id, k.kingdomname, k.mapx, k.mapy,
                gft.soldier_id, gft.soldiercount, gft.unit_atk, gft.work_contributed,
                sl.soldiername, sl.icon, sl.category
         FROM guild_fortress_troops gft
         JOIN users u ON gft.user_id = u.id
         JOIN kingdoms k ON gft.kingdom_id = k.id
         JOIN soldier_list sl ON gft.soldier_id = sl.id
         WHERE gft.fortress_id = ? AND gft.soldiercount > 0
         ORDER BY u.username, k.created_at, k.id, sl.category, sl.id",
            [$fortress_id]
        );

        $grouped = [];
        while ($row = $res->fetch_assoc()) {
            $uid = (int)$row["user_id"];
            $kid = (int)$row["kingdom_id"];
            $cnt = (int)$row["soldiercount"];
            $atk = $cnt * (int)$row["unit_atk"];

            if (!isset($grouped[$uid])) {
                $grouped[$uid] = [
                    "user_id" => $uid,
                    "username" => $row["username"],
                    "total_units" => 0,
                    "total_atk" => 0,
                    "work_contributed" => 0.0,
                    "kingdoms" => []
                ];
            }

            if (!isset($grouped[$uid]["kingdoms"][$kid])) {
                $grouped[$uid]["kingdoms"][$kid] = [
                    "kingdom_id" => $kid,
                    "kingdomname" => $row["kingdomname"],
                    "mapx" => (int)$row["mapx"],
                    "mapy" => (int)$row["mapy"],
                    "total_units" => 0,
                    "units" => []
                ];
            }

            $grouped[$uid]["total_units"] += $cnt;
            $grouped[$uid]["total_atk"] += $atk;
            $grouped[$uid]["work_contributed"] += (float)$row["work_contributed"];

            $grouped[$uid]["kingdoms"][$kid]["total_units"] += $cnt;
            $grouped[$uid]["kingdoms"][$kid]["units"][] = [
                "soldier_id" => (int)$row["soldier_id"],
                "soldiername" => $row["soldiername"],
                "icon" => $row["icon"],
                "count" => $cnt
            ];
        }

        uasort($grouped, fn($a, $b) => $b["total_units"] <=> $a["total_units"]);

        return $grouped;
    }

    public function get_incoming_troops(array $fortress): array
    {
        $fx = (int)$fortress["mapx"];
        $fy = (int)$fortress["mapy"];
        $end_x = $fx + FORTRESS_GRID_SIZE - 1;
        $end_y = $fy + FORTRESS_GRID_SIZE - 1;

        $res = $this->db->execute_query(
            "SELECT e.eventid, e.userid, u.username, e.kingdomid, k.kingdomname, e.arrivaltime,
                st.soldierid, st.soldiercount, sl.soldiername, sl.icon
         FROM events e
         JOIN users u ON e.userid = u.id
         JOIN kingdoms k ON e.kingdomid = k.id
         JOIN sent_troops st ON e.eventid = st.eventid
         JOIN soldier_list sl ON st.soldierid = sl.id
         WHERE e.targetid = ?
           AND e.actionid = ?
           AND e.targetx BETWEEN ? AND ?
           AND e.targety BETWEEN ? AND ?
         ORDER BY e.arrivaltime, e.eventid, sl.category, sl.id",
            [MapFieldTypes::MAP_FIELD_GUILD_FORTRESS, ActionTypes::ACTION_SEND_TROOPS, $fx, $end_x, $fy, $end_y]
        );

        $incoming = [];
        while ($row = $res->fetch_assoc()) {
            $eid = (int)$row["eventid"];

            if (!isset($incoming[$eid])) {
                $incoming[$eid] = [
                    "eventid" => $eid,
                    "user_id" => (int)$row["userid"],
                    "username" => $row["username"],
                    "kingdomname" => $row["kingdomname"],
                    "arrivaltime" => (int)$row["arrivaltime"],
                    "units" => []
                ];
            }

            $incoming[$eid]["units"][] = [
                "icon" => $row["icon"],
                "soldiername" => $row["soldiername"],
                "count" => (int)$row["soldiercount"]
            ];
        }

        return array_values($incoming);
    }

    public function get_shrine_data(int $alignment): ?array
    {
        if ($alignment <= 0) return null;

        return $this->db->execute_query("SELECT * FROM shrine_alignments WHERE id = ?", [$alignment])->fetch_assoc() ?: null;
    }

    public function get_tech_level(int $fortress_id, int $tech_id): int
    {
        return (int)($this->db->execute_query("SELECT techlevel FROM guild_fortress_techs WHERE fortress_id = ? AND techid = ?",
            [$fortress_id, $tech_id])->fetch_column() ?? 0);
    }

    public function get_building_level(int $fortress_id, int $building_id): int
    {
        return (int)($this->db->execute_query("SELECT buildinglevel FROM guild_fortress_buildings WHERE fortress_id = ? AND buildingid = ?",
            [$fortress_id, $building_id])->fetch_column() ?? 0);
    }

    public function get_all_tech_levels(int $fortress_id): array
    {
        $levels = [];
        $res = $this->db->execute_query("SELECT techid, techlevel FROM guild_fortress_techs WHERE fortress_id = ?",
            [$fortress_id]
        );

        while ($r = $res->fetch_assoc()) {
            $levels[(int)$r["techid"]] = (int)$r["techlevel"];
        }
        return $levels;
    }

    public function fetch_all_buildings(int $fortress_id): array
    {
        $buildings = [];
        $res = $this->db->execute_query(
            "SELECT b.*, gfb.buildinglevel
         FROM building_list b
         LEFT JOIN guild_fortress_buildings gfb ON gfb.buildingid = b.id AND gfb.fortress_id = ?
         ORDER BY b.id",
            [$fortress_id]
        );

        foreach ($res as $row) {
            $bid = (int)$row["id"];
            if (!self::is_building_allowed($bid)) continue;
            $b = new Building();
            $b->fill_from_row($row, $bid, $fortress_id);
            $buildings[$bid] = $b;
        }

        $res_deps = $this->db->execute_query("SELECT buildingid, dependencyid, dependencylevel FROM building_deps");
        while ($d = $res_deps->fetch_assoc()) {
            $bid = (int)$d["buildingid"];
            if (isset($buildings[$bid])) {
                $buildings[$bid]->add_building_dependency((int)$d["dependencyid"], (int)$d["dependencylevel"]);
            }
        }
        return $buildings;
    }

    public function fetch_all_techs(int $fortress_id): array
    {
        $techs = [];
        $res = $this->db->execute_query(
            "SELECT t.*, gft.techlevel
         FROM tech_list t
         LEFT JOIN guild_fortress_techs gft ON gft.techid = t.id AND gft.fortress_id = ?",
            [$fortress_id]
        );

        foreach ($res as $row) {
            $tid = (int)$row["id"];
            if (!self::is_tech_allowed($tid)) continue;
            $t = new Tech();
            $techs[$tid] = $t->create_tech($row);
            $techs[$tid]->set_tech_kingdom_id($fortress_id);
        }

        $res_bdeps = $this->db->execute_query("SELECT * FROM tech_building_deps");
        foreach ($res_bdeps as $row) {
            $tid = (int)$row["techid"];
            if (isset($techs[$tid])) {
                $techs[$tid]->add_tech_dependency((int)$row["dependencyid"], (int)$row["dependencylevel"], -1, 0);
            }
        }

        $res_tdeps = $this->db->execute_query("SELECT * FROM tech_deps");
        foreach ($res_tdeps as $row) {
            $tid = (int)$row["techid"];
            if (isset($techs[$tid])) {
                $techs[$tid]->add_tech_dependency(-1, 0, (int)$row["dependencyid"], (int)$row["dependencylevel"]);
            }
        }

        Tech::sort_tech_array($techs);
        return $techs;
    }

    public function fetch_allowed_soldiers(): array
    {
        $soldiers = [];

        $res = $this->db->execute_query("SELECT * FROM soldier_list ORDER BY category, is_fortress_only, requiredlevel, id");
        foreach ($res as $row) {
            $sid = (int)$row["id"];

            if (!self::is_soldier_allowed($sid)) continue;

            $s = new Soldier();
            $s->fill_from_row($row);
            $soldiers[$sid] = [
                "obj" => $s,
                "is_fortress_only" => !empty($row["is_fortress_only"])
            ];
        }
        return $soldiers;
    }

    public function get_fortress_soldiers(int $fortress_id): array
    {
        $counts = [];
        $res = $this->db->execute_query("SELECT soldierid, soldiercount FROM guild_fortress_soldiers WHERE fortress_id = ?",
            [$fortress_id]
        );
        while ($r = $res->fetch_assoc()) {
            $counts[(int)$r["soldierid"]] = (int)$r["soldiercount"];
        }
        return $counts;
    }

    public function get_fortress_troop_limit(int $fortress_id): int
    {
        return EconomyFormulas::calculate_troop_limit(
            $this->get_building_level($fortress_id, BuildingTypes::BUILDING_BARRACKS),
            $this->get_tech_level($fortress_id, TechTypes::TECH_TYPE_BARRACKS_EXPANSION)
        );
    }

    public function get_fortress_troop_count(int $fortress_id, int $guild_id, bool $include_queue = true): int
    {
        $own = (int)$this->db->execute_query(
            "SELECT IFNULL(SUM(soldiercount), 0) FROM guild_fortress_soldiers WHERE fortress_id = ?",
            [$fortress_id]
        )->fetch_column();

        $upgrading = (int)$this->db->execute_query(
            "SELECT IFNULL(SUM(soldiergoal), 0) FROM events WHERE guild_id = ? AND targetid = ? AND actionid = ?",
            [$guild_id, $fortress_id, ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS]
        )->fetch_column();

        $queue = 0;
        if ($include_queue) {
            $queue = (int)$this->db->execute_query(
                "SELECT IFNULL(SUM(soldiergoal), 0) FROM events WHERE guild_id = ? AND targetid = ? AND actionid = ?",
                [$guild_id, $fortress_id, ActionTypes::ACTION_FORTRESS_BUILD_TROOPS]
            )->fetch_column();
        }

        return $own + $upgrading + $queue;
    }

    public function get_wall_max_hp(int $fortress_id): int
    {
        return EconomyFormulas::calculate_wall_max_hp(
            $this->get_building_level($fortress_id, BuildingTypes::BUILDING_WALL),
            $this->get_tech_level($fortress_id, TechTypes::TECH_TYPE_WALL_HP_INC),
            FORTRESS_WALL_HP_PER_LEVEL,
            FORTRESS_WALL_TECH_HP_INC
        );
    }

    public static function calculate_wall_defense(int $wall_hp, int $wall_level = 1): int
    {
        return EconomyFormulas::calculate_wall_defense($wall_hp, $wall_level, FORTRESS_WALL_HP_PER_LEVEL);
    }

    public function can_afford_costs(array $fortress, array $costs): bool
    {
        return (int)$fortress["food"] >= (int)($costs["cost_food"] ?? 0)
            && (int)$fortress["wood"] >= (int)($costs["cost_wood"] ?? 0)
            && (int)$fortress["stone"] >= (int)($costs["cost_stone"] ?? 0)
            && (int)$fortress["gold"] >= (int)($costs["cost_gold"] ?? 0);
    }

    public function pay_costs(int $fortress_id, array $costs): bool
    {
        $f = max(0, (int)($costs["cost_food"] ?? 0));
        $w = max(0, (int)($costs["cost_wood"] ?? 0));
        $s = max(0, (int)($costs["cost_stone"] ?? 0));
        $g = max(0, (int)($costs["cost_gold"] ?? 0));
        if ($f === 0 && $w === 0 && $s === 0 && $g === 0) return true;

        $this->db->execute_query(
            "UPDATE guild_fortresses
         SET food = food - ?, wood = wood - ?, stone = stone - ?, gold = gold - ?
         WHERE id = ? AND food >= ? AND wood >= ? AND stone >= ? AND gold >= ?",
            [$f, $w, $s, $g, $fortress_id, $f, $w, $s, $g]
        );
        return $this->db->affected_rows === 1;
    }

    public function refund_costs(int $fortress_id, array $costs): void
    {
        $f = max(0, (int)($costs["cost_food"] ?? 0));
        $w = max(0, (int)($costs["cost_wood"] ?? 0));
        $s = max(0, (int)($costs["cost_stone"] ?? 0));
        $g = max(0, (int)($costs["cost_gold"] ?? 0));
        $this->db->execute_query(
            "UPDATE guild_fortresses
         SET food  = IF(food  >= maxfood,  food,  LEAST(maxfood,  food  + ?)),
             wood  = IF(wood  >= maxwood,  wood,  LEAST(maxwood,  wood  + ?)),
             stone = IF(stone >= maxstone, stone, LEAST(maxstone, stone + ?)),
             gold  = IF(gold  >= maxgold,  gold,  LEAST(maxgold,  gold  + ?))
         WHERE id = ?",
            [$f, $w, $s, $g, $fortress_id]
        );
    }

    public function render_cost_legend(array $fortress, array $costs): string
    {
        $map = [
            ResourceTypes::RESOURCE_TYPE_FOOD => ["cost" => (int)($costs["cost_food"] ?? 0), "cur" => (int)$fortress["food"]],
            ResourceTypes::RESOURCE_TYPE_WOOD => ["cost" => (int)($costs["cost_wood"] ?? 0), "cur" => (int)$fortress["wood"]],
            ResourceTypes::RESOURCE_TYPE_STONE => ["cost" => (int)($costs["cost_stone"] ?? 0), "cur" => (int)$fortress["stone"]],
            ResourceTypes::RESOURCE_TYPE_GOLD => ["cost" => (int)($costs["cost_gold"] ?? 0), "cur" => (int)$fortress["gold"]],
        ];
        $html = "";
        foreach ($map as $type => $d) {
            if ($d["cost"] > 0) {
                $html .= "<div class='legend-item'>" . get_resource_icon($type) . " " . get_resource_text($d["cost"], $d["cur"]) . "</div>";
            }
        }
        return $html;
    }

    public function recalculate_production(int $fortress_id): void
    {
        $f = $this->get_by_id($fortress_id);
        if (!$f) return;

        $alignment = (int)$f["alignment"];
        $shrine = $this->get_shrine_data($alignment);
        $shrine_lvl = $this->get_building_level($fortress_id, BuildingTypes::BUILDING_SHRINE);
        $rites_lvl = $this->get_tech_level($fortress_id, TechTypes::TECH_TYPE_ANCESTRAL_RITES);

        $bonus = $shrine ? EconomyFormulas::calculate_shrine_effect((float)$shrine["base_bonus"], $shrine_lvl, $rites_lvl) : 0.0;
        $malus = $shrine ? EconomyFormulas::calculate_shrine_effect((float)$shrine["base_malus"], $shrine_lvl, $rites_lvl) : 0.0;

        $prod = EconomyFormulas::calculate_production(
            (float)$f["base_food_rate"],
            (float)$f["base_wood_rate"],
            (float)$f["base_stone_rate"],
            (float)$f["base_gold_rate"],
            $alignment,
            $bonus,
            $malus
        );

        $this->db->execute_query("UPDATE guild_fortresses SET foodperhour = ?, woodperhour = ?, stoneperhour = ?, goldperhour = ? WHERE id = ?",
            [$prod["food"], $prod["wood"], $prod["stone"], $prod["gold"], $fortress_id]
        );
    }

    public function recalculate_storage_capacity(int $fortress_id): void
    {
        $new_max = EconomyFormulas::calculate_storage_capacity(
            $this->get_building_level($fortress_id, BuildingTypes::BUILDING_STORAGE),
            $this->get_tech_level($fortress_id, TechTypes::TECH_TYPE_STORAGE_INC),
            FORTRESS_STORAGE_MULTIPLIER
        );

        $this->db->execute_query(
            "UPDATE guild_fortresses SET maxfood = ?, maxwood = ?, maxstone = ?, maxgold = ? WHERE id = ?",
            [$new_max, $new_max, $new_max, $new_max, $fortress_id]
        );
    }

    public function get_active_events(int $guild_id, int $fortress_id): array
    {
        $res = $this->db->execute_query("SELECT * FROM events WHERE guild_id = ? AND targetid = ? AND actionid IN (?, ?, ?, ?, ?)",
            [
                $guild_id, $fortress_id,
                ActionTypes::ACTION_FORTRESS_BUILD_BUILDING,
                ActionTypes::ACTION_FORTRESS_RESEARCH_TECH,
                ActionTypes::ACTION_FORTRESS_SMITHY_UPGRADE,
                ActionTypes::ACTION_FORTRESS_BUILD_TROOPS,
                ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS
            ]
        );

        $map = [];
        while ($r = $res->fetch_assoc()) {
            $map[(int)$r["actionid"]] = $r;
        }
        return $map;
    }

    public function handle_post_action(User $actor, int $guild_id, array $perms): ?array
    {
        return new GuildFortressActions($this)->handle_post_action($actor, $guild_id, $perms);
    }

    public function handle_event(array $row): void
    {
        $action = (int)$row["actionid"];

        if ($action === ActionTypes::ACTION_FORTRESS_SEND_TROOPS) {
            new GuildFortressCombat($this)->handle_march_arrival($row);
            return;
        }
        if ($action === ActionTypes::ACTION_FORTRESS_RETURN_TROOPS) {
            new GuildFortressCombat($this)->handle_march_return($row);
            return;
        }
        if ($action === ActionTypes::ACTION_FORTRESS_RECEIVE_RESOURCES) {
            new GuildFortressMarket($this)->handle_resource_delivery($row);
            return;
        }

        new GuildFortressActions($this)->handle_internal_event($row);
    }

    public static function get_placement_costs(): array
    {
        return [
            "coal" => max(0, FORTRESS_PLACE_COSTS["coal"] ?? 0),
            "iron" => max(0, FORTRESS_PLACE_COSTS["iron"] ?? 0),
            "sapphire" => max(0, FORTRESS_PLACE_COSTS["sapphire"] ?? 0),
            "diamond" => max(0, FORTRESS_PLACE_COSTS["diamond"] ?? 0),
        ];
    }

    public static function clear_map_caches(): void
    {
        $cache_files = glob(sys_get_temp_dir() . "/me_map_cache_*.json");
        if (is_array($cache_files)) {
            foreach ($cache_files as $cf) {
                if (is_file($cf)) {
                    @unlink($cf);
                }
            }
        }
    }

    public function get_placement_cooldown_left(int $guild_id): int
    {
        if ($guild_id <= 0) return 0;
        $until = (int)($this->db->execute_query(
            "SELECT fortress_cooldown_until FROM guilds WHERE id = ?",
            [$guild_id]
        )->fetch_column() ?? 0);
        return max(0, $until - time());
    }

    public function check_placement_resources(int $guild_id): array
    {
        $costs = self::get_placement_costs();
        $g_row = $this->db->execute_query("SELECT coal, iron, sapphire, diamond FROM guilds WHERE id = ?",
            [$guild_id]
        )->fetch_assoc();

        $ore_labels = [
            "coal" => "Kohle",
            "iron" => "Eisen",
            "sapphire" => "Saphir",
            "diamond" => "Diamant",
        ];

        $missing = [];
        foreach ($costs as $ore => $need) {
            $have = (int)($g_row[$ore] ?? 0);

            if ($need > 0 && $have < $need) {
                $missing[] = $ore_labels[$ore] . " (" . fnum($have, true) . " / " . fnum($need, true) . ")";
            }
        }

        return [
            "can_afford" => empty($missing),
            "missing" => $missing,
            "costs" => $costs,
        ];
    }

    public function get_combat_modifiers(int $fortress_id): array
    {
        $f = $this->get_by_id($fortress_id);
        if (!$f) {
            return CombatEngine::build_combat_modifiers([]);
        }

        $techs = $this->get_all_tech_levels($fortress_id);
        $alignment = (int)$f["alignment"];
        $shrine_lvl = $this->get_building_level($fortress_id, BuildingTypes::BUILDING_SHRINE);
        $shrine_data = $this->get_shrine_data($alignment);
        $shrine_mult = CombatEngine::calculate_war_shrine_multiplier(
            $alignment,
            $shrine_lvl,
            (int)($techs[TechTypes::TECH_TYPE_ANCESTRAL_RITES] ?? 0),
            (float)($shrine_data["base_bonus"] ?? SHRINE_WAR_DEFAULT_BONUS)
        );
        return CombatEngine::build_combat_modifiers($techs, $shrine_mult);
    }

    public function get_march_speed_multiplier(int $fortress_id): float
    {
        return EconomyFormulas::calculate_march_speed_multiplier(
            $this->get_tech_level($fortress_id, TechTypes::TECH_TYPE_CARTOGRAPHY)
        );
    }

    public function get_command_stats(int $fortress_id): array
    {
        $tc_lvl = $this->get_building_level($fortress_id, BuildingTypes::BUILDING_TOWNCENTER);
        $max = FORTRESS_BASE_COMMANDS + $tc_lvl;
        $occupied = (int)$this->db->execute_query(
            "SELECT COUNT(*) FROM events WHERE source_fortress_id = ? AND actionid IN (?, ?)",
            [$fortress_id, ActionTypes::ACTION_FORTRESS_SEND_TROOPS, ActionTypes::ACTION_FORTRESS_RETURN_TROOPS]
        )->fetch_column();

        return [
            "occupied" => $occupied,
            "max" => $max,
            "is_full" => ($occupied >= $max),
        ];
    }

    public function get_combined_available_troops(int $fortress_id): array
    {
        $own = $this->get_fortress_soldiers($fortress_id);
        $stationed = [];
        $res = $this->db->execute_query(
            "SELECT soldier_id, SUM(soldiercount) AS cnt FROM guild_fortress_troops WHERE fortress_id = ? GROUP BY soldier_id",
            [$fortress_id]
        );

        while ($r = $res->fetch_assoc()) {
            $stationed[(int)$r["soldier_id"]] = (int)$r["cnt"];
        }

        $all_ids = array_unique(array_merge(array_keys($own), array_keys($stationed)));
        $combined = [];
        foreach ($all_ids as $sid) {
            $o = $own[$sid] ?? 0;
            $s = $stationed[$sid] ?? 0;

            if (($o + $s) > 0) {
                $combined[$sid] = ["own" => $o, "stationed" => $s, "total" => $o + $s];
            }
        }
        return $combined;
    }

    public function get_outgoing_marches(int $fortress_id): array
    {
        return new GuildFortressCombat($this)->get_outgoing_marches($fortress_id);
    }

    public function launch_fortress_march(User $actor, int $target_fortress_id, array $clean_soldiers): array
    {
        return new GuildFortressCombat($this)->launch_fortress_march($actor, $target_fortress_id, $clean_soldiers);
    }

    public function cancel_fortress_march(int $event_id, int $guild_id): array
    {
        return new GuildFortressCombat($this)->cancel_fortress_march($event_id, $guild_id);
    }

    public function get_market_capacity(int $fortress_id): int
    {
        return new GuildFortressMarket($this)->get_market_capacity($fortress_id);
    }

    public function get_daily_trades_info(int $fortress_id): array
    {
        return new GuildFortressMarket($this)->get_daily_trades_info($fortress_id);
    }

    public function cleanup_marketplace(): void
    {
        new GuildFortressMarket($this)->cleanup_marketplace();
    }

    public static function calculate_market_fees(int $supply, int $supply_val, int $demand, int $demand_val): array
    {
        return GuildFortressMarket::calculate_market_fees($supply, $supply_val, $demand, $demand_val);
    }
}