<?php

class GuildFortressCombat
{
    private mysqli $db;
    private GuildFortress $fortress;

    public function __construct(?GuildFortress $fortress = null)
    {
        $this->db = Database::get_instance()->get_connection();
        $this->fortress = $fortress ?? new GuildFortress();
    }

    public function get_outgoing_marches(int $fortress_id): array
    {
        $res = $this->db->execute_query(
            "SELECT e.eventid, e.actionid, e.targetid, e.targetx, e.targety, e.arrivaltime, e.is_processing,
                gf_tgt.name AS target_name, g_tgt.tag AS target_guild_tag,
                gfmt.soldierid, SUM(gfmt.soldiercount) AS cnt, sl.soldiername, sl.icon
             FROM events e
             JOIN guild_fortress_march_troops gfmt ON gfmt.eventid = e.eventid
             JOIN soldier_list sl ON sl.id = gfmt.soldierid
             LEFT JOIN guild_fortresses gf_tgt ON gf_tgt.id = e.targetid
             LEFT JOIN guilds g_tgt ON g_tgt.id = gf_tgt.guild_id
             WHERE e.source_fortress_id = ? AND e.actionid IN (?, ?)
             GROUP BY e.eventid, e.actionid, e.targetid, e.targetx, e.targety, e.arrivaltime, e.is_processing,
                      gf_tgt.name, g_tgt.tag, gfmt.soldierid, sl.soldiername, sl.icon, sl.category, sl.id
             ORDER BY e.arrivaltime, e.eventid, sl.category, sl.id",
            [$fortress_id, ActionTypes::ACTION_FORTRESS_SEND_TROOPS, ActionTypes::ACTION_FORTRESS_RETURN_TROOPS]
        );
        $marches = [];
        while ($r = $res->fetch_assoc()) {
            $eid = (int)$r["eventid"];

            if (!isset($marches[$eid])) {
                $marches[$eid] = [
                    "eventid" => $eid,
                    "actionid" => (int)$r["actionid"],
                    "targetid" => (int)$r["targetid"],
                    "targetx" => (int)$r["targetx"],
                    "targety" => (int)$r["targety"],
                    "arrivaltime" => (int)$r["arrivaltime"],
                    "is_processing" => (int)$r["is_processing"],
                    "target_name" => $r["target_name"] ?: "Gildenfestung",
                    "target_guild_tag" => $r["target_guild_tag"] ?? "",
                    "is_pure_scout" => true,
                    "is_pure_thief" => true,
                    "units" => [],
                ];
            }

            $sid = (int)$r["soldierid"];
            if ($sid !== Soldiers::SOLDIER_SCOUT) $marches[$eid]["is_pure_scout"] = false;
            if ($sid !== Soldiers::SOLDIER_THIEF) $marches[$eid]["is_pure_thief"] = false;

            $marches[$eid]["units"][] = [
                "id" => $sid,
                "soldiername" => $r["soldiername"],
                "icon" => $r["icon"],
                "count" => (int)$r["cnt"],
            ];
        }
        return array_values($marches);
    }

    public function launch_fortress_march(User $actor, int $target_fortress_id, array $clean_soldiers): array
    {
        $uid = $actor->get_user_id();
        $my_gid = $actor->get_user_guild_id();
        if ($my_gid <= 0) {
            return ["success" => false, "error" => "Du bist in keiner Gilde!"];
        }

        $perms = new Guild($actor, $my_gid)->get_user_permissions($uid);
        if (!$perms["can_edit_settings"]) {
            return ["success" => false, "error" => "Nur Leader und Ratgeber können Festungs-Truppen entsenden!"];
        }

        if (empty($clean_soldiers)) {
            return ["success" => false, "error" => "Du musst mindestens eine Einheit auswählen!"];
        }

        $now = time();
        $this->db->begin_transaction();
        try {
            $my_f = $this->db->execute_query(
                "SELECT * FROM guild_fortresses WHERE guild_id = ? FOR UPDATE",
                [$my_gid]
            )->fetch_assoc();

            if (!$my_f || empty($my_f["is_built"])) {
                throw new RuntimeException("Deine Gilde besitzt noch keine fertiggestellte Festung!");
            }

            $my_fid = (int)$my_f["id"];
            if ($target_fortress_id <= 0 || $target_fortress_id === $my_fid) {
                throw new RuntimeException("Ungültige Ziel-Festung!");
            }

            $target_f = $this->db->execute_query(
                "SELECT gf.*, g.name AS guild_name, g.tag AS guild_tag
                 FROM guild_fortresses gf
                 JOIN guilds g ON g.id = gf.guild_id
                 WHERE gf.id = ? FOR UPDATE",
                [$target_fortress_id]
            )->fetch_assoc();
            if (!$target_f || empty($target_f["is_built"])) {
                throw new RuntimeException("Die Ziel-Festung existiert nicht mehr oder befindet sich noch im Bau!");
            }

            if ((int)$target_f["guild_id"] === $my_gid) {
                throw new RuntimeException("Du kannst deine eigene Gildenfestung nicht angreifen!");
            }

            $cmd_stats = $this->fortress->get_command_stats($my_fid);
            if ($cmd_stats["is_full"]) {
                throw new RuntimeException("Befehlslimit der Festung erreicht ({$cmd_stats["occupied"]}/{$cmd_stats["max"]})!");
            }

            $already_sent = (int)$this->db->execute_query(
                "SELECT COUNT(*) FROM events WHERE source_fortress_id = ? AND targetid = ? AND actionid = ?",
                [$my_fid, $target_fortress_id, ActionTypes::ACTION_FORTRESS_SEND_TROOPS]
            )->fetch_column();
            if ($already_sent > 0) {
                throw new RuntimeException("Deine Festung hat bereits einen laufenden Marsch zu dieser Ziel-Festung!");
            }

            $own_rows = [];
            $res_own = $this->db->execute_query(
                "SELECT soldierid, soldiercount FROM guild_fortress_soldiers WHERE fortress_id = ? FOR UPDATE",
                [$my_fid]
            );
            while ($r = $res_own->fetch_assoc()) {
                $own_rows[(int)$r["soldierid"]] = (int)$r["soldiercount"];
            }

            $player_rows_by_sid = [];
            $res_pl = $this->db->execute_query(
                "SELECT id, user_id, kingdom_id, soldier_id, soldiercount
                 FROM guild_fortress_troops
                 WHERE fortress_id = ? AND soldiercount > 0
                 ORDER BY id FOR UPDATE",
                [$my_fid]
            );
            while ($r = $res_pl->fetch_assoc()) {
                $player_rows_by_sid[(int)$r["soldier_id"]][] = $r;
            }

            $is_pure_scout = (count($clean_soldiers) === 1 && isset($clean_soldiers[Soldiers::SOLDIER_SCOUT]));
            $tx = (int)$target_f["mapx"];
            $ty = (int)$target_f["mapy"];
            $travel_time = new Map($actor)->get_fortress_arrival_time(
                (int)$my_f["mapx"],
                (int)$my_f["mapy"],
                $tx,
                $ty,
                $my_fid,
                $is_pure_scout
            );

            $this->db->execute_query(
                "INSERT INTO events (actionid, userid, kingdomid, guild_id, source_fortress_id, buildingtime, targetid, targetx, targety, arrivaltime, buildingname)
                 VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    ActionTypes::ACTION_FORTRESS_SEND_TROOPS,
                    $uid,
                    $my_gid,
                    $my_fid,
                    $now,
                    $target_fortress_id,
                    $tx,
                    $ty,
                    $now + $travel_time,
                    $is_pure_scout ? "Festungs-Spionage" : "Festungs-Angriff"
                ]
            );
            $event_id = (int)$this->db->insert_id;

            foreach ($clean_soldiers as $sid => $want_cnt) {
                if (!GuildFortress::is_soldier_allowed($sid)) {
                    throw new RuntimeException("Ungültige Einheit gewählt!");
                }
                $pools = [];
                $own_avail = $own_rows[$sid] ?? 0;
                if ($own_avail > 0) {
                    $pools[] = ["type" => "own", "available" => $own_avail];
                }
                foreach (($player_rows_by_sid[$sid] ?? []) as $pr) {
                    $pools[] = [
                        "type" => "player",
                        "row_id" => (int)$pr["id"],
                        "user_id" => (int)$pr["user_id"],
                        "kingdom_id" => (int)$pr["kingdom_id"],
                        "available" => (int)$pr["soldiercount"],
                    ];
                }
                if ($want_cnt > array_sum(array_column($pools, "available"))) {
                    throw new RuntimeException("Nicht genügend Truppen dieses Typs in der Festung vorhanden!");
                }

                $alloc = CombatEngine::distribute_proportional($pools, $want_cnt);
                foreach ($pools as $idx => $pool) {
                    $take = (int)($alloc[$idx] ?? 0);
                    if ($take <= 0) continue;

                    if ($pool["type"] === "own") {
                        $this->db->execute_query(
                            "UPDATE guild_fortress_soldiers SET soldiercount = soldiercount - ? WHERE fortress_id = ? AND soldierid = ? AND soldiercount >= ?",
                            [$take, $my_fid, $sid, $take]
                        );

                        if ($this->db->affected_rows !== 1) {
                            throw new RuntimeException("Truppenbestand der Festung hat sich geändert.");
                        }

                        $this->db->execute_query(
                            "INSERT INTO guild_fortress_march_troops (eventid, soldierid, soldiercount, initial_count, owner_user_id, source_kingdom_id)
                             VALUES (?, ?, ?, ?, NULL, NULL)",
                            [$event_id, $sid, $take, $take]
                        );
                    } else {
                        if ($take >= $pool["available"]) {
                            $this->db->execute_query("DELETE FROM guild_fortress_troops WHERE id = ?", [$pool["row_id"]]);
                        } else {
                            $this->db->execute_query(
                                "UPDATE guild_fortress_troops SET soldiercount = soldiercount - ? WHERE id = ? AND soldiercount >= ?",
                                [$take, $pool["row_id"], $take]
                            );
                        }

                        $this->db->execute_query(
                            "INSERT INTO guild_fortress_march_troops (eventid, soldierid, soldiercount, initial_count, owner_user_id, source_kingdom_id)
                             VALUES (?, ?, ?, ?, ?, ?)",
                            [$event_id, $sid, $take, $take, $pool["user_id"], $pool["kingdom_id"]]
                        );
                    }
                }
            }

            $this->db->commit();

            Logger::get_instance()->log_game("COMBAT", "FORTRESS_ATTACK_SEND", [
                "fortress_id" => $my_fid,
                "target_coords" => "$tx:$ty",
                "arrival_in" => $travel_time,
                "troops" => $clean_soldiers
            ]);

            return [
                "success" => true,
                "message" => ($is_pure_scout ? "Festungs-Späher" : "Festungs-Streitmacht") . " entsandt! Ankunft in " . convert_sec_to_str($travel_time) . ".",
            ];
        } catch (RuntimeException $e) {
            $this->db->rollback();
            return ["success" => false, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            $this->db->rollback();
            Logger::get_instance()->error("GuildFortressCombat::launch_fortress_march error: " . $e->getMessage());
            return ["success" => false, "error" => "Interner Fehler beim Entsenden der Festungs-Truppen."];
        }
    }

    public function cancel_fortress_march(int $event_id, int $guild_id): array
    {
        $now = time();
        $this->db->begin_transaction();
        try {
            $ev = $this->db->execute_query(
                "SELECT * FROM events WHERE eventid = ? AND guild_id = ? AND actionid = ? FOR UPDATE",
                [$event_id, $guild_id, ActionTypes::ACTION_FORTRESS_SEND_TROOPS]
            )->fetch_assoc();
            if (!$ev) {
                throw new RuntimeException("Dieser Marsch existiert nicht mehr.");
            }

            if ((int)$ev["is_processing"] > 0) {
                throw new RuntimeException("Die Truppen sind bereits eingetroffen oder im Gefecht!");
            }

            $total_dur = max(1, (int)$ev["arrivaltime"] - (int)$ev["buildingtime"]);
            $already_marched = max(0, min($now - (int)$ev["buildingtime"], $total_dur));
            $this->db->execute_query(
                "UPDATE events
                 SET actionid = ?, arrivaltime = ?, buildingtime = ?, loot_food = 0, loot_wood = 0, loot_stone = 0, loot_gold = 0, is_processing = 0
                 WHERE eventid = ? AND is_processing = 0",
                [ActionTypes::ACTION_FORTRESS_RETURN_TROOPS, $now + $already_marched, $now, $event_id]
            );

            if ($this->db->affected_rows !== 1) {
                throw new RuntimeException("Marsch konnte nicht mehr abgebrochen werden.");
            }

            $this->db->commit();
            Logger::get_instance()->log_game("COMBAT", "FORTRESS_MARCH_CANCEL", ["event_id" => $event_id]);
            return ["success" => true];
        } catch (RuntimeException $e) {
            $this->db->rollback();
            return ["success" => false, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            $this->db->rollback();
            Logger::get_instance()->error("GuildFortressCombat::cancel_fortress_march error: " . $e->getMessage());
            return ["success" => false, "error" => "Interner Fehler beim Abbrechen des Marsches."];
        }
    }

    public function return_march_player_stacks_to_kingdoms(int    $event_id, int $origin_x, int $origin_y, int $now,
                                                           string $event_label, array &$post_commit_messages, string $fortress_name,
                                                           ?array $only_user_ids = null): void
    {
        $sql = "SELECT gfmt.owner_user_id, gfmt.source_kingdom_id, gfmt.soldierid, gfmt.soldiercount,
                   u.username, u.mainkingdom, k.userid AS k_owner, k.mapx AS k_x, k.mapy AS k_y
                FROM guild_fortress_march_troops gfmt
                JOIN users u ON u.id = gfmt.owner_user_id
                LEFT JOIN kingdoms k ON k.id = gfmt.source_kingdom_id
                WHERE gfmt.eventid = ? AND gfmt.owner_user_id IS NOT NULL AND gfmt.soldiercount > 0";
        $params = [$event_id];

        if ($only_user_ids !== null) {
            if (empty($only_user_ids)) return;

            $ph = implode(',', array_fill(0, count($only_user_ids), '?'));
            $sql .= " AND gfmt.owner_user_id IN ($ph)";
            array_push($params, ...$only_user_ids);
        }

        $rows = $this->db->execute_query($sql, $params)->fetch_all(MYSQLI_ASSOC);
        if (empty($rows)) return;

        $grouped = [];
        foreach ($rows as $r) {
            $ouid = (int)$r["owner_user_id"];
            $still_owns = ($r["source_kingdom_id"] !== null && (int)$r["k_owner"] === $ouid);
            $dest_kid = $still_owns ? (int)$r["source_kingdom_id"] : (int)$r["mainkingdom"];

            if ($dest_kid <= 0) continue;

            $key = $ouid . "_" . $dest_kid;
            if (!isset($grouped[$key])) {
                if ($still_owns) {
                    $dx = (int)$r["k_x"];
                    $dy = (int)$r["k_y"];
                } else {
                    $mk = $this->db->execute_query("SELECT mapx, mapy FROM kingdoms WHERE id = ? AND userid = ?", [$dest_kid, $ouid])->fetch_assoc();
                    if (!$mk) continue;

                    $dx = (int)$mk["mapx"];
                    $dy = (int)$mk["mapy"];
                }
                $grouped[$key] = [
                    "uid" => $ouid,
                    "username" => $r["username"],
                    "dest_kid" => $dest_kid,
                    "x" => $dx,
                    "y" => $dy,
                    "units" => [],
                ];
            }

            $sid = (int)$r["soldierid"];
            $grouped[$key]["units"][$sid] = ($grouped[$key]["units"][$sid] ?? 0) + (int)$r["soldiercount"];
        }

        foreach ($grouped as $g) {
            $travel = new Map(new User($g["uid"], $g["username"]))->get_arrival_time(
                $g["x"], $g["y"], $origin_x, $origin_y, $g["dest_kid"], MapFieldTypes::MAP_FIELD_GUILD_FORTRESS
            );
            $this->db->execute_query(
                "INSERT INTO events (actionid, userid, kingdomid, targetid, targetx, targety, arrivaltime, buildingtime, buildingname)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [ActionTypes::ACTION_RETURN_TROOPS, $g["uid"], $g["dest_kid"], MapFieldTypes::MAP_FIELD_GUILD_FORTRESS, $origin_x, $origin_y, $now + $travel, $now, $event_label]
            );
            $ret_eid = (int)$this->db->insert_id;
            $vals = [];
            $units_payload = [];

            foreach ($g["units"] as $sid => $cnt) {
                $vals[] = "($ret_eid, $sid, $cnt, $cnt, {$g["dest_kid"]})";
                $units_payload[] = ["id" => $sid, "count" => $cnt];
            }

            if (!empty($vals)) {
                $this->db->query("INSERT INTO sent_troops (eventid, soldierid, soldiercount, initial_count, source_kingdom_id) VALUES " . implode(',', $vals));
            }

            $post_commit_messages[] = [
                "uid" => $g["uid"],
                "username" => $g["username"],
                "category" => MessageCategories::CATEGORY_GUILD,
                "payload" => [
                    "template" => "fortress_march_return_former_member",
                    "fortress_name" => $fortress_name,
                    "x" => $origin_x,
                    "y" => $origin_y,
                    "travel_time" => $travel,
                    "units" => $units_payload,
                ],
            ];
        }
    }

    public function handle_march_return(array $row): void
    {
        $event_id = (int)$row["eventid"];
        $source_fid = (int)($row["source_fortress_id"] ?? 0);
        $guild_id = (int)$row["guild_id"];
        $now = time();

        $source_f = ($source_fid > 0) ? $this->db->execute_query("SELECT * FROM guild_fortresses WHERE id = ? AND guild_id = ? FOR UPDATE",
            [$source_fid, $guild_id]
        )->fetch_assoc() : null;

        $stacks = $this->db->execute_query(
            "SELECT gfmt.*, u.guildid AS current_guild_id, u.mainkingdom, k.userid AS k_owner
             FROM guild_fortress_march_troops gfmt
             LEFT JOIN users u ON u.id = gfmt.owner_user_id
             LEFT JOIN kingdoms k ON k.id = gfmt.source_kingdom_id
             WHERE gfmt.eventid = ? AND gfmt.soldiercount > 0",
            [$event_id]
        )->fetch_all(MYSQLI_ASSOC);

        $extra_msgs = [];
        if (!$source_f) {
            $this->return_march_player_stacks_to_kingdoms(
                $event_id, (int)$row["targetx"], (int)$row["targety"], $now, "Festung aufgelöst", $extra_msgs, "Gildenfestung"
            );

            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
            foreach ($extra_msgs as $m) {
                Messages::send_server_message($m["uid"], $m["username"], $m["category"], $m["payload"]);
            }
            return;
        }

        $fx = (int)$source_f["mapx"];
        $fy = (int)$source_f["mapy"];

        $lf = (int)$row["loot_food"];
        $lw = (int)$row["loot_wood"];
        $ls = (int)$row["loot_stone"];
        $lg = (int)$row["loot_gold"];
        if ($lf > 0 || $lw > 0 || $ls > 0 || $lg > 0) {
            $this->fortress->refund_costs($source_fid, [
                "cost_food" => $lf,
                "cost_wood" => $lw,
                "cost_stone" => $ls,
                "cost_gold" => $lg,
            ]);
        }

        $former_member_uids = [];
        $soldier_atk_map = [];
        $res_atk = $this->db->query("SELECT id, attack FROM soldier_list");
        while ($sa = $res_atk->fetch_assoc()) {
            $soldier_atk_map[(int)$sa["id"]] = (int)$sa["attack"];
        }

        foreach ($stacks as $s) {
            $sid = (int)$s["soldierid"];
            $cnt = (int)$s["soldiercount"];
            if ($s["owner_user_id"] === null) {
                $this->db->execute_query(
                    "INSERT INTO guild_fortress_soldiers (fortress_id, soldierid, soldiercount)
                     VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE soldiercount = soldiercount + VALUES(soldiercount)",
                    [$source_fid, $sid, $cnt]
                );
                continue;
            }

            $ouid = (int)$s["owner_user_id"];
            if ((int)$s["current_guild_id"] !== $guild_id) {
                $former_member_uids[$ouid] = true;
                continue;
            }

            $still_owns_k = ($s["source_kingdom_id"] !== null && (int)$s["k_owner"] === $ouid);
            $dest_kid = $still_owns_k ? (int)$s["source_kingdom_id"] : (int)$s["mainkingdom"];
            if ($dest_kid <= 0) continue;

            $this->db->execute_query(
                "INSERT INTO guild_fortress_troops (fortress_id, user_id, kingdom_id, soldier_id, soldiercount, unit_atk, arrived_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE soldiercount = soldiercount + VALUES(soldiercount)",
                [$source_fid, $ouid, $dest_kid, $sid, $cnt, $soldier_atk_map[$sid] ?? 0, $now]
            );
        }

        if (!empty($former_member_uids)) {
            $this->return_march_player_stacks_to_kingdoms(
                $event_id, $fx, $fy, $now, "Gildenaustritt-Rückkehr", $extra_msgs, $source_f["name"], array_keys($former_member_uids)
            );
        }

        $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);

        foreach ($extra_msgs as $m) {
            Messages::send_server_message($m["uid"], $m["username"], $m["category"], $m["payload"]);
        }
    }

    public function handle_march_arrival(array $row): void
    {
        $event_id = (int)$row["eventid"];
        $source_fid = (int)($row["source_fortress_id"] ?? 0);
        $target_fid = (int)$row["targetid"];
        $atk_gid = (int)$row["guild_id"];
        $now = time();
        $return_time = max(30, (int)$row["arrivaltime"] - (int)$row["buildingtime"]);

        $lock_ids = array_values(array_unique(array_filter([$source_fid, $target_fid], static fn($v) => $v > 0)));
        sort($lock_ids);
        if (!empty($lock_ids)) {
            $ph = implode(',', array_fill(0, count($lock_ids), '?'));
            $this->db->execute_query("SELECT id FROM guild_fortresses WHERE id IN ($ph) ORDER BY id FOR UPDATE", $lock_ids);
        }

        $target_f = $this->db->execute_query(
            "SELECT gf.*, g.name AS guild_name, g.tag AS guild_tag
             FROM guild_fortresses gf
             JOIN guilds g ON g.id = gf.guild_id
             WHERE gf.id = ?",
            [$target_fid]
        )->fetch_assoc();

        $source_f = ($source_fid > 0) ? $this->db->execute_query(
            "SELECT gf.*, g.name AS guild_name, g.tag AS guild_tag
             FROM guild_fortresses gf
             JOIN guilds g ON g.id = gf.guild_id
             WHERE gf.id = ?",
            [$source_fid]
        )->fetch_assoc() : null;

        if (!$target_f || empty($target_f["is_built"])) {
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_FORTRESS_RETURN_TROOPS, $now + $return_time, $event_id]
            );
            new Guild(new User(-1, "System"), $atk_gid)->notify_guild("target_lost");
            return;
        }

        $march_stacks = $this->db->execute_query(
            "SELECT gfmt.*, sl.soldiername, sl.category, sl.attack, sl.defense, sl.scoregain
             FROM guild_fortress_march_troops gfmt
             JOIN soldier_list sl ON sl.id = gfmt.soldierid
             WHERE gfmt.eventid = ? AND gfmt.soldiercount > 0",
            [$event_id]
        )->fetch_all(MYSQLI_ASSOC);

        if (empty($march_stacks)) {
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
            return;
        }

        $scout_cnt = 0;
        $thief_cnt = 0;
        $other_cnt = 0;
        foreach ($march_stacks as $ms) {
            $sid = (int)$ms["soldierid"];
            $cnt = (int)$ms["soldiercount"];

            if ($sid === Soldiers::SOLDIER_SCOUT) $scout_cnt += $cnt;
            else if ($sid === Soldiers::SOLDIER_THIEF) $thief_cnt += $cnt;
            else $other_cnt += $cnt;
        }

        if ($other_cnt === 0 && $thief_cnt === 0 && $scout_cnt > 0) {
            $this->process_fortress_spy($row, $source_f, $target_f, $march_stacks, $scout_cnt, $return_time);
        } else if ($other_cnt === 0 && $scout_cnt === 0 && $thief_cnt > 0) {
            $this->process_fortress_thief($row, $source_f, $target_f, $march_stacks, $thief_cnt, $return_time);
        } else {
            $this->process_fortress_battle($row, $source_f, $target_f, $march_stacks, $return_time);
        }
    }

    private function apply_losses_to_march_stacks(array $march_stacks, array $losses_by_sid): array
    {
        $stacks_by_sid = [];
        foreach ($march_stacks as $ms) {
            $stacks_by_sid[(int)$ms["soldierid"]][] = $ms;
        }

        $user_summaries = [];
        foreach ($stacks_by_sid as $sid => $stacks) {
            $total_loss = (int)($losses_by_sid[$sid] ?? 0);
            $pools = array_map(static fn(array $s): array => ["available" => (int)$s["soldiercount"]], $stacks);
            $alloc = ($total_loss > 0) ? CombatEngine::distribute_proportional($pools, $total_loss) : array_fill(0, count($stacks), 0);

            foreach ($stacks as $idx => $s) {
                $init = (int)$s["soldiercount"];
                $loss = (int)($alloc[$idx] ?? 0);
                $row_id = (int)$s["id"];
                if ($loss >= $init) {
                    $this->db->execute_query("DELETE FROM guild_fortress_march_troops WHERE id = ?", [$row_id]);
                } else if ($loss > 0) {
                    $this->db->execute_query(
                        "UPDATE guild_fortress_march_troops SET soldiercount = soldiercount - ? WHERE id = ?",
                        [$loss, $row_id]
                    );
                }

                if ($s["owner_user_id"] !== null) {
                    $ouid = (int)$s["owner_user_id"];
                    if ($loss > 0) {
                        $score_loss = $loss * (int)$s["scoregain"];
                        if ($score_loss > 0) {
                            $this->db->execute_query("UPDATE users SET score = GREATEST(0, score - ?) WHERE id = ?", [$score_loss, $ouid]);
                        }
                        Stats::update_player_stat($ouid, "units_fallen_pvp", $loss);
                    }
                    if (!isset($user_summaries[$ouid][$sid])) {
                        $user_summaries[$ouid][$sid] = ["id" => $sid, "initial" => 0, "losses" => 0];
                    }
                    $user_summaries[$ouid][$sid]["initial"] += $init;
                    $user_summaries[$ouid][$sid]["losses"] += $loss;
                }
            }
        }

        return array_map("array_values", $user_summaries);
    }

    private function apply_losses_to_fortress_defenders(int   $fortress_id, array $own_soldiers, array $player_rows,
                                                        array $losses_by_sid, array $soldier_meta): array
    {
        $pl_by_sid = [];
        foreach ($player_rows as $pr) {
            $pl_by_sid[(int)$pr["soldier_id"]][] = $pr;
        }

        $all_sids = array_unique(array_merge(array_keys($own_soldiers), array_keys($pl_by_sid)));
        $user_summaries = [];

        foreach ($all_sids as $sid) {
            $pools = [];
            $own_cnt = (int)($own_soldiers[$sid] ?? 0);

            if ($own_cnt > 0) {
                $pools[] = ["type" => "own", "available" => $own_cnt];
            }

            foreach (($pl_by_sid[$sid] ?? []) as $pr) {
                $pools[] = [
                    "type" => "player",
                    "row_id" => (int)$pr["id"],
                    "user_id" => (int)$pr["user_id"],
                    "available" => (int)$pr["soldiercount"],
                ];
            }

            $total_loss = (int)($losses_by_sid[$sid] ?? 0);
            $alloc = ($total_loss > 0) ? CombatEngine::distribute_proportional($pools, $total_loss) : array_fill(0, count($pools), 0);
            $score_per_unit = (int)($soldier_meta[$sid]["scoregain"] ?? 0);

            foreach ($pools as $idx => $p) {
                $loss = (int)($alloc[$idx] ?? 0);
                if ($p["type"] === "own") {
                    if ($loss > 0) {
                        if ($loss >= $p["available"]) {
                            $this->db->execute_query(
                                "DELETE FROM guild_fortress_soldiers WHERE fortress_id = ? AND soldierid = ?",
                                [$fortress_id, $sid]
                            );
                        } else {
                            $this->db->execute_query(
                                "UPDATE guild_fortress_soldiers SET soldiercount = soldiercount - ? WHERE fortress_id = ? AND soldierid = ?",
                                [$loss, $fortress_id, $sid]
                            );
                        }
                    }
                } else {
                    $ouid = (int)$p["user_id"];
                    if ($loss > 0) {
                        if ($loss >= $p["available"]) {
                            $this->db->execute_query("DELETE FROM guild_fortress_troops WHERE id = ?", [$p["row_id"]]);
                        } else {
                            $this->db->execute_query(
                                "UPDATE guild_fortress_troops SET soldiercount = soldiercount - ? WHERE id = ?",
                                [$loss, $p["row_id"]]
                            );
                        }
                        if ($score_per_unit > 0) {
                            $this->db->execute_query(
                                "UPDATE users SET score = GREATEST(0, score - ?) WHERE id = ?",
                                [$loss * $score_per_unit, $ouid]
                            );
                        }
                        Stats::update_player_stat($ouid, "units_fallen_pvp", $loss);
                    }

                    if (!isset($user_summaries[$ouid][$sid])) {
                        $user_summaries[$ouid][$sid] = ["id" => $sid, "initial" => 0, "losses" => 0];
                    }

                    $user_summaries[$ouid][$sid]["initial"] += (int)$p["available"];
                    $user_summaries[$ouid][$sid]["losses"] += $loss;
                }
            }
        }

        return array_map("array_values", $user_summaries);
    }

    private function send_fortress_report_to_guild(int $guild_id, array $base_payload, array $member_unit_losses = [],
                                                   int $category = MessageCategories::CATEGORY_PVP, ?array $push_cfg = null): void
    {
        $res = $this->db->execute_query("SELECT id, username FROM users WHERE guildid = ?", [$guild_id]);
        $sent_uids = [];
        while ($m = $res->fetch_assoc()) {
            $mid = (int)$m["id"];
            $sent_uids[$mid] = true;
            $payload = $base_payload;

            if (!empty($member_unit_losses[$mid])) {
                $payload["my_fortress_units"] = $member_unit_losses[$mid];
            }

            Messages::send_server_message($mid, $m["username"], $category, $payload);

            if ($push_cfg !== null) {
                send_user_push($mid, $push_cfg["title"], $push_cfg["body"], $push_cfg["cat"] ?? "combat", $push_cfg["url"] ?? "messages.php?servermsgs");
            }
        }

        foreach ($member_unit_losses as $ouid => $units) {
            if (isset($sent_uids[$ouid])) continue;

            $uname = $this->db->execute_query("SELECT username FROM users WHERE id = ?", [$ouid])->fetch_column();
            if ($uname) {
                $payload = $base_payload;
                $payload["my_fortress_units"] = $units;
                Messages::send_server_message((int)$ouid, (string)$uname, $category, $payload);
            }
        }
    }

    private function process_fortress_spy(array $row, ?array $source_f, array $target_f, array $march_stacks,
                                          int   $atk_scouts, int $return_time): void
    {
        $event_id = (int)$row["eventid"];
        $atk_gid = (int)$row["guild_id"];
        $def_gid = (int)$target_f["guild_id"];
        $target_fid = (int)$target_f["id"];

        $scout_meta = $this->db->execute_query(
            "SELECT id, attack, defense, scoregain FROM soldier_list WHERE id = ?",
            [Soldiers::SOLDIER_SCOUT]
        )->fetch_assoc() ?: ["id" => Soldiers::SOLDIER_SCOUT, "attack" => 0, "defense" => 1, "scoregain" => 1];

        $own_scouts = (int)($this->db->execute_query(
            "SELECT soldiercount FROM guild_fortress_soldiers WHERE fortress_id = ? AND soldierid = ?",
            [$target_fid, Soldiers::SOLDIER_SCOUT]
        )->fetch_column() ?? 0);

        $def_player_scouts = $this->db->execute_query(
            "SELECT id, user_id, soldier_id, soldiercount FROM guild_fortress_troops WHERE fortress_id = ? AND soldier_id = ? AND soldiercount > 0",
            [$target_fid, Soldiers::SOLDIER_SCOUT]
        )->fetch_all(MYSQLI_ASSOC);

        $def_scouts = $own_scouts + (int)array_sum(array_column($def_player_scouts, "soldiercount"));

        $wt_lvl = $this->fortress->get_building_level($target_fid, BuildingTypes::BUILDING_WATCHTOWER);
        $combat = CombatEngine::calculate_stealth($atk_scouts, $def_scouts, (int)$scout_meta["attack"], max(1, (int)$scout_meta["defense"]), $wt_lvl);
        $atk_losses = $combat["atk_losses"];
        $def_losses = $combat["def_losses"];
        $survivors = $combat["survivors"];

        $atk_member_losses = $this->apply_losses_to_march_stacks($march_stacks, [Soldiers::SOLDIER_SCOUT => $atk_losses]);
        $def_member_losses = $this->apply_losses_to_fortress_defenders(
            $target_fid,
            $own_scouts > 0 ? [Soldiers::SOLDIER_SCOUT => $own_scouts] : [],
            $def_player_scouts,
            [Soldiers::SOLDIER_SCOUT => $def_losses],
            [Soldiers::SOLDIER_SCOUT => $scout_meta]
        );

        if (($atk_losses + $def_losses) > 0) {
            Stats::update_global_stat("total_fallen_soldiers", $atk_losses + $def_losses);
        }

        $src_name = $source_f["name"] ?? "Eure Gildenfestung";
        $src_tag = $source_f["guild_tag"] ?? "";
        $sx = (int)($source_f["mapx"] ?? 0);
        $sy = (int)($source_f["mapy"] ?? 0);
        $tx = (int)$target_f["mapx"];
        $ty = (int)$target_f["mapy"];

        $atk_payload = [
            "template" => "fortress_spy_report",
            "success" => ($survivors > 0),
            "target_name" => $target_f["name"],
            "target_guild_tag" => $target_f["guild_tag"],
            "target_x" => $tx,
            "target_y" => $ty,
            "source_name" => $src_name,
            "source_x" => $sx,
            "source_y" => $sy,
            "atk_scouts" => $atk_scouts,
            "atk_losses" => $atk_losses,
            "intel" => ($survivors > 0) ? $this->get_scouted_fortress_intel($target_f, $survivors, true) : null,
        ];
        $def_payload = [
            "template" => "fortress_spy_detected",
            "attacker_guild_tag" => $src_tag,
            "source_name" => $src_name,
            "source_x" => $sx,
            "source_y" => $sy,
            "target_name" => $target_f["name"],
            "target_x" => $tx,
            "target_y" => $ty,
            "atk_scouts" => $atk_scouts,
            "atk_losses" => $atk_losses,
            "def_scouts" => $def_scouts,
            "def_losses" => $def_losses,
            "all_eliminated" => ($survivors === 0),
        ];

        if ($survivors > 0) {
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_FORTRESS_RETURN_TROOPS, time() + $return_time, $event_id]
            );
        } else {
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
        }

        $this->send_fortress_report_to_guild($atk_gid, $atk_payload, $atk_member_losses);
        $this->send_fortress_report_to_guild($def_gid, $def_payload, $def_member_losses, MessageCategories::CATEGORY_PVP, [
            "title" => "🕵️ Späher in Festung: " . $target_f["name"],
            "body" => "Späher aus $src_name wurden in eurer Gildenfestung entdeckt!",
            "cat" => "combat",
            "url" => "messages.php?servermsgs",
        ]);

        Logger::get_instance()->log_game("COMBAT", "FORTRESS_SPY", [
            "fortress_id" => $target_fid,
            "target_coords" => "$tx:$ty",
            "scouts_sent" => $atk_scouts,
            "scouts_lost" => $atk_losses,
            "success" => ($survivors > 0),
        ]);
    }

    private function process_fortress_thief(array $row, ?array $source_f, array $target_f, array $march_stacks,
                                            int   $atk_thieves, int $return_time): void
    {
        $event_id = (int)$row["eventid"];
        $atk_gid = (int)$row["guild_id"];
        $def_gid = (int)$target_f["guild_id"];
        $target_fid = (int)$target_f["id"];

        $meta_res = $this->db->execute_query(
            "SELECT id, attack, defense, scoregain FROM soldier_list WHERE id IN (?, ?)",
            [Soldiers::SOLDIER_THIEF, Soldiers::SOLDIER_SCOUT]
        );
        $meta = [];
        while ($m = $meta_res->fetch_assoc()) {
            $meta[(int)$m["id"]] = $m;
        }
        $thief_m = $meta[Soldiers::SOLDIER_THIEF] ?? ["attack" => 0, "defense" => 1, "scoregain" => 1];
        $scout_m = $meta[Soldiers::SOLDIER_SCOUT] ?? ["attack" => 0, "defense" => 1, "scoregain" => 1];

        $own_scouts = (int)($this->db->execute_query(
            "SELECT soldiercount FROM guild_fortress_soldiers WHERE fortress_id = ? AND soldierid = ?",
            [$target_fid, Soldiers::SOLDIER_SCOUT]
        )->fetch_column() ?? 0);

        $def_player_scouts = $this->db->execute_query(
            "SELECT id, user_id, soldier_id, soldiercount FROM guild_fortress_troops WHERE fortress_id = ? AND soldier_id = ? AND soldiercount > 0",
            [$target_fid, Soldiers::SOLDIER_SCOUT]
        )->fetch_all(MYSQLI_ASSOC);

        $def_scouts = $own_scouts + (int)array_sum(array_column($def_player_scouts, "soldiercount"));

        $wt_lvl = $this->fortress->get_building_level($target_fid, BuildingTypes::BUILDING_WATCHTOWER);
        $combat = CombatEngine::calculate_stealth(
            $atk_thieves,
            $def_scouts,
            (int)$thief_m["attack"],
            max(1, (int)$thief_m["defense"]),
            $wt_lvl,
            (int)$scout_m["attack"],
            max(1, (int)$scout_m["defense"])
        );
        $thief_losses = $combat["atk_losses"];
        $def_losses = $combat["def_losses"];
        $survivors = $combat["survivors"];

        $atk_member_losses = $this->apply_losses_to_march_stacks($march_stacks, [Soldiers::SOLDIER_THIEF => $thief_losses]);
        $def_member_losses = $this->apply_losses_to_fortress_defenders(
            $target_fid,
            $own_scouts > 0 ? [Soldiers::SOLDIER_SCOUT => $own_scouts] : [],
            $def_player_scouts,
            [Soldiers::SOLDIER_SCOUT => $def_losses],
            [Soldiers::SOLDIER_SCOUT => $scout_m]
        );
        if (($thief_losses + $def_losses) > 0) {
            Stats::update_global_stat("total_fallen_soldiers", $thief_losses + $def_losses);
        }

        $loot = [];
        if ($survivors > 0) {
            $loot = $this->steal_fortress_resources($target_f, $survivors, $event_id);
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_FORTRESS_RETURN_TROOPS, time() + $return_time, $event_id]
            );
        } else {
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
        }

        $src_name = $source_f["name"] ?? "Eure Gildenfestung";
        $src_tag = $source_f["guild_tag"] ?? "";
        $sx = (int)($source_f["mapx"] ?? 0);
        $sy = (int)($source_f["mapy"] ?? 0);
        $tx = (int)$target_f["mapx"];
        $ty = (int)$target_f["mapy"];

        $atk_payload = [
            "template" => "fortress_thief_report",
            "success" => ($survivors > 0),
            "source_name" => $src_name,
            "source_guild_tag" => $src_tag,
            "source_x" => $sx,
            "source_y" => $sy,
            "target_name" => $target_f["name"],
            "target_guild_tag" => $target_f["guild_tag"],
            "target_x" => $tx,
            "target_y" => $ty,
            "atk_thieves" => $atk_thieves,
            "thief_losses" => $thief_losses,
            "def_scouts" => $def_scouts,
            "def_losses" => $def_losses,
            "loot" => $loot,
        ];
        $def_payload = [
            "template" => "fortress_thief_detected",
            "attacker_guild_tag" => $src_tag,
            "source_name" => $src_name,
            "source_x" => $sx,
            "source_y" => $sy,
            "target_name" => $target_f["name"],
            "target_x" => $tx,
            "target_y" => $ty,
            "atk_thieves" => $atk_thieves,
            "thief_losses" => $thief_losses,
            "def_scouts" => $def_scouts,
            "def_losses" => $def_losses,
            "all_eliminated" => ($survivors === 0),
            "loot" => $loot,
        ];

        $this->send_fortress_report_to_guild($atk_gid, $atk_payload, $atk_member_losses);
        $this->send_fortress_report_to_guild($def_gid, $def_payload, $def_member_losses, MessageCategories::CATEGORY_PVP, [
            "title" => "🗡️ Diebe in Festung: " . $target_f["name"],
            "body" => ($survivors === 0)
                ? "Eure Späher haben feindliche Diebe aus $src_name abgefangen!"
                : "Diebe aus $src_name sind in eure Gildenfestung eingedrungen!",
            "cat" => "combat",
            "url" => "messages.php?servermsgs",
        ]);

        Logger::get_instance()->log_game("COMBAT", "FORTRESS_THIEF", [
            "fortress_id" => $target_fid,
            "target_coords" => "$tx:$ty",
            "thieves_sent" => $atk_thieves,
            "thieves_lost" => $thief_losses,
            "loot" => $loot,
        ]);
    }

    private function process_fortress_battle(array $row, ?array $source_f, array $target_f, array $march_stacks,
                                             int   $return_time): void
    {
        $event_id = (int)$row["eventid"];
        $atk_gid = (int)$row["guild_id"];
        $def_gid = (int)$target_f["guild_id"];
        $source_fid = (int)($row["source_fortress_id"] ?? 0);
        $target_fid = (int)$target_f["id"];

        $soldier_meta = [];
        $res_sl = $this->db->query("SELECT id, soldiername, category, attack, defense, scoregain FROM soldier_list");
        while ($s = $res_sl->fetch_assoc()) {
            $soldier_meta[(int)$s["id"]] = $s;
        }

        $atk_modifiers = ($source_fid > 0) ? $this->fortress->get_combat_modifiers($source_fid) : CombatEngine::build_combat_modifiers([]);
        $def_modifiers = $this->fortress->get_combat_modifiers($target_fid);

        $atk_counts = [];
        foreach ($march_stacks as $ms) {
            $sid = (int)$ms["soldierid"];
            $atk_counts[$sid] = ($atk_counts[$sid] ?? 0) + (int)$ms["soldiercount"];
        }

        $own_def_soldiers = $this->fortress->get_fortress_soldiers($target_fid);
        $def_player_rows = $this->db->execute_query(
            "SELECT id, user_id, soldier_id, soldiercount FROM guild_fortress_troops WHERE fortress_id = ? AND soldiercount > 0 ORDER BY id FOR UPDATE",
            [$target_fid]
        )->fetch_all(MYSQLI_ASSOC);

        $def_counts = $own_def_soldiers;
        foreach ($def_player_rows as $pr) {
            $sid = (int)$pr["soldier_id"];
            $def_counts[$sid] = ($def_counts[$sid] ?? 0) + (int)$pr["soldiercount"];
        }

        $atk_prepared = [];
        foreach ($atk_counts as $sid => $cnt) {
            if ($cnt <= 0 || !isset($soldier_meta[$sid])) continue;
            $sm = $soldier_meta[$sid];
            $st = CombatEngine::calculate_unit_stats((int)$sm["attack"], (int)$sm["defense"], (int)$sm["category"], $atk_modifiers);
            $atk_prepared[] = ["id" => $sid, "count" => $cnt, "category" => (int)$sm["category"], "atk" => $st["atk"], "def" => $st["def"]];
        }

        $def_prepared = [];
        foreach ($def_counts as $sid => $cnt) {
            if ($cnt <= 0 || !isset($soldier_meta[$sid])) continue;
            $sm = $soldier_meta[$sid];
            $st = CombatEngine::calculate_unit_stats((int)$sm["attack"], (int)$sm["defense"], (int)$sm["category"], $def_modifiers);
            $def_prepared[] = ["id" => $sid, "count" => $cnt, "category" => (int)$sm["category"], "atk" => $st["atk"], "def" => $st["def"]];
        }

        $wall_before = (int)$target_f["wallhp"];
        $wall_lvl = $this->fortress->get_building_level($target_fid, BuildingTypes::BUILDING_WALL);
        $wall_max_hp = $this->fortress->get_wall_max_hp($target_fid);
        $siege_lvl = ($source_fid > 0) ? $this->fortress->get_tech_level($source_fid, TechTypes::TECH_TYPE_SIEGE) : 0;
        $ram_count = (int)($atk_counts[Soldiers::SOLDIER_RAM] ?? 0);

        $hp_after_rams = CombatEngine::calculate_wall_hp_after_rams($wall_before, $ram_count, $siege_lvl);
        $wall_def_bonus = ($wall_lvl > 0) ? GuildFortress::calculate_wall_defense($hp_after_rams, $wall_lvl) : 0;

        $combat = CombatEngine::calculate_pvp($atk_prepared, $def_prepared, $wall_def_bonus);

        $wall_after = CombatEngine::calculate_wall_hp_after_battle(
            $hp_after_rams,
            $wall_lvl,
            $wall_max_hp,
            (float)$combat["attacker_raw_atk"],
            (float)$combat["defender_def_no_wall"]
        );
        $this->db->execute_query("UPDATE guild_fortresses SET wallhp = ? WHERE id = ?", [$wall_after, $target_fid]);

        $atk_member_losses = $this->apply_losses_to_march_stacks($march_stacks, $combat["attacker_losses"]);
        $def_member_losses = $this->apply_losses_to_fortress_defenders(
            $target_fid, $own_def_soldiers, $def_player_rows, $combat["defender_losses"], $soldier_meta
        );

        $total_fallen = $combat["total_atk_losses"] + $combat["total_def_losses"];
        if ($total_fallen > 0) {
            Stats::update_global_stat("total_fallen_soldiers", $total_fallen);
        }
        Stats::update_global_stat("total_battles");

        $atk_units = array_map(static fn(array $u): array => [
            "id" => $u["id"],
            "initial" => $u["count"],
            "losses" => (int)($combat["attacker_losses"][$u["id"]] ?? 0),
            "atk" => $u["atk"],
            "def" => $u["def"],
        ], $atk_prepared);

        $def_units = array_map(static fn(array $u): array => [
            "id" => $u["id"],
            "initial" => $u["count"],
            "losses" => (int)($combat["defender_losses"][$u["id"]] ?? 0),
            "atk" => $u["atk"],
            "def" => $u["def"],
        ], $def_prepared);

        $no_defenders = ($combat["total_def_units"] === 0);
        $atk_total_loss = ($combat["total_atk_losses"] >= $combat["total_atk_units"]);
        $victory = ($combat["total_def_losses"] >= $combat["total_def_units"]);
        $is_mutual = (!$no_defenders && $victory && $atk_total_loss);

        $surviving_scouts = max(0, ($atk_counts[Soldiers::SOLDIER_SCOUT] ?? 0) - (int)($combat["attacker_losses"][Soldiers::SOLDIER_SCOUT] ?? 0));
        $surviving_thieves = max(0, ($atk_counts[Soldiers::SOLDIER_THIEF] ?? 0) - (int)($combat["attacker_losses"][Soldiers::SOLDIER_THIEF] ?? 0));

        $def_units_for_atk = $atk_total_loss ? [] : CombatEngine::censor_defender_units($atk_units, $def_units);

        if ($no_defenders) {
            $outcome_atk = "unhindered";
        } else if ($atk_total_loss && $surviving_scouts <= 0) {
            $outcome_atk = "total_defeat";
        } else if ($victory) {
            $outcome_atk = "victory";
        } else {
            $outcome_atk = "repelled";
        }
        $outcome_def = $is_mutual ? "mutual_annihilation" : $outcome_atk;

        $loot = ($surviving_thieves > 0) ? $this->steal_fortress_resources($target_f, $surviving_thieves, $event_id) : [];
        $scout_intel = ($surviving_scouts > 0) ? $this->get_scouted_fortress_intel($this->fortress->get_by_id($target_fid) ?: $target_f, $surviving_scouts) : null;

        if ($atk_total_loss) {
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
        } else {
            $this->db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = ?, is_processing = 0 WHERE eventid = ?",
                [ActionTypes::ACTION_FORTRESS_RETURN_TROOPS, time() + $return_time, $event_id]
            );
        }

        $src_name = $source_f["name"] ?? "Gildenfestung";
        $src_tag = $source_f["guild_tag"] ?? "";
        $sx = (int)($source_f["mapx"] ?? 0);
        $sy = (int)($source_f["mapy"] ?? 0);
        $tx = (int)$target_f["mapx"];
        $ty = (int)$target_f["mapy"];
        $tgt_name = $target_f["name"];
        $tgt_tag = $target_f["guild_tag"] ?? "";

        $common = [
            "template" => "battle_fortress",
            "attacker_guild_tag" => $src_tag,
            "defender_guild_tag" => $tgt_tag,
            "source_name" => $src_name,
            "target_name" => $tgt_name,
            "source_x" => $sx,
            "source_y" => $sy,
            "target_x" => $tx,
            "target_y" => $ty,
            "wall_before" => $wall_before,
            "wall_after" => $wall_after,
            "wall_defense" => $wall_def_bonus,
            "loot" => $loot,
        ];

        $atk_payload = array_merge($common, [
            "role" => "attacker",
            "atk_units" => $atk_units,
            "def_units" => $def_units_for_atk,
            "outcome" => $outcome_atk,
            "scout_intel" => $scout_intel,
        ]);
        $def_payload = array_merge($common, [
            "role" => "defender",
            "atk_units" => $def_units,
            "def_units" => $atk_units,
            "outcome" => $outcome_def,
        ]);

        $push_title = $is_mutual
            ? "⚔️ Festungskampf (Vernichtung): $tgt_name"
            : ($victory ? "🚨 Festung überrannt: $tgt_name" : "🛡️ Festung verteidigt: $tgt_name");
        $push_body = $is_mutual
            ? "In $tgt_name fielen alle Verteidiger sowie die gesamte Streitmacht von [$src_tag]!"
            : ($victory
                ? "Eure Gildenfestung $tgt_name wurde von [$src_tag] überrannt!"
                : "Eure Gildenfestung $tgt_name hat den Angriff von [$src_tag] erfolgreich abgewehrt!");

        $this->send_fortress_report_to_guild($atk_gid, $atk_payload, $atk_member_losses);
        $this->send_fortress_report_to_guild($def_gid, $def_payload, $def_member_losses, MessageCategories::CATEGORY_PVP, [
            "title" => $push_title,
            "body" => $push_body,
            "cat" => "combat",
            "url" => "messages.php?servermsgs",
        ]);

        Logger::get_instance()->log_game("COMBAT", "FORTRESS_BATTLE", [
            "fortress_id" => $target_fid,
            "target_coords" => "$tx:$ty",
            "troops_sent" => $atk_counts,
            "troops_defender" => $def_counts,
            "losses_attacker" => array_filter($combat["attacker_losses"], static fn($v) => $v > 0),
            "losses_defender" => array_filter($combat["defender_losses"], static fn($v) => $v > 0),
            "wall_before" => $wall_before,
            "wall_after" => $wall_after,
        ]);
    }

    private function steal_fortress_resources(array $target_f, int $surviving_thieves, int $event_id): array
    {
        if ($surviving_thieves <= 0) return [];

        $target_fid = (int)$target_f["id"];
        $total_capacity = $surviving_thieves * THIEF_BASE_CAPACITY;
        $storage_lvl = $this->fortress->get_building_level($target_fid, BuildingTypes::BUILDING_STORAGE);
        $secure_factor = $storage_lvl * STORAGE_SECURE_PERCENT_STEP;

        $pools = [];
        foreach (["food", "wood", "stone", "gold"] as $key) {
            $stealable = max(0, (int)$target_f[$key] - (int)floor((int)$target_f["max" . $key] * $secure_factor));
            if ($stealable > 0) {
                $pools[$key] = ["available" => $stealable];
            }
        }

        if (empty($pools)) return [];

        $stolen = array_merge(["food" => 0, "wood" => 0, "stone" => 0, "gold" => 0], CombatEngine::distribute_proportional($pools, $total_capacity));
        if (array_sum($stolen) <= 0) return [];

        $this->db->execute_query(
            "UPDATE guild_fortresses
             SET food = GREATEST(0, food - ?), wood = GREATEST(0, wood - ?),
                 stone = GREATEST(0, stone - ?), gold = GREATEST(0, gold - ?)
             WHERE id = ?",
            [$stolen["food"], $stolen["wood"], $stolen["stone"], $stolen["gold"], $target_fid]
        );

        $this->db->execute_query(
            "UPDATE events SET loot_food = ?, loot_wood = ?, loot_stone = ?, loot_gold = ? WHERE eventid = ?",
            [$stolen["food"], $stolen["wood"], $stolen["stone"], $stolen["gold"], $event_id]
        );
        return $stolen;
    }

    private function get_scouted_fortress_intel(array $target_f, int $survivors, bool $include_garrison = false): array
    {
        $fid = (int)$target_f["id"];
        $intel = [
            "resources" => [
                "food" => (int)$target_f["food"],
                "wood" => (int)$target_f["wood"],
                "stone" => (int)$target_f["stone"],
                "gold" => (int)$target_f["gold"],
                "villager" => (int)$target_f["villager"],
            ],
            "production" => [
                "food" => (int)$target_f["foodperhour"],
                "wood" => (int)$target_f["woodperhour"],
                "stone" => (int)$target_f["stoneperhour"],
                "gold" => (int)$target_f["goldperhour"],
                "villager" => (int)$target_f["villagerperhour"],
            ],
        ];

        $wall_lvl = $this->fortress->get_building_level($fid, BuildingTypes::BUILDING_WALL);
        $wall_hp = (int)$target_f["wallhp"];
        $intel["wall"] = [
            "level" => $wall_lvl,
            "hp" => $wall_hp,
            "max_hp" => $this->fortress->get_wall_max_hp($fid),
            "def" => GuildFortress::calculate_wall_defense($wall_hp, $wall_lvl),
        ];

        if ($survivors >= SPY_INTEL_THRESHOLD_BUILDINGS) {
            $buildings = [];
            $b_res = $this->db->execute_query(
                "SELECT gfb.buildingid, bl.buildingname, gfb.buildinglevel
                 FROM guild_fortress_buildings gfb
                 JOIN building_list bl ON bl.id = gfb.buildingid
                 WHERE gfb.fortress_id = ? AND gfb.buildinglevel > 0
                 ORDER BY gfb.buildinglevel DESC",
                [$fid]
            );

            while ($b = $b_res->fetch_assoc()) {
                $bid = (int)$b["buildingid"];
                if ($survivors < SPY_INTEL_THRESHOLD_TROOPS && !in_array($bid, [BuildingTypes::BUILDING_TOWNCENTER, BuildingTypes::BUILDING_WALL, BuildingTypes::BUILDING_STORAGE], true)) {
                    continue;
                }
                $buildings[] = ["id" => $bid, "name" => $b["buildingname"], "level" => (int)$b["buildinglevel"]];
            }
            $intel["buildings"] = $buildings;
        }

        if ($include_garrison && $survivors >= SPY_INTEL_THRESHOLD_TROOPS) {
            $intel["garrison_scouted"] = true;
            $def_modifiers = $this->fortress->get_combat_modifiers($fid);
            $sol_meta = [];

            $res_sm = $this->db->query("SELECT id, attack, defense, category FROM soldier_list");
            while ($sm = $res_sm->fetch_assoc()) {
                $sol_meta[(int)$sm["id"]] = $sm;
            }

            $calc_p = static function (int $sid) use ($sol_meta, $def_modifiers): array {
                if (!isset($sol_meta[$sid])) return ["atk" => 0, "def" => 0];
                $sm = $sol_meta[$sid];
                return CombatEngine::calculate_unit_stats((int)$sm["attack"], (int)$sm["defense"], (int)$sm["category"], $def_modifiers);
            };

            $own_troops = [];
            $own_atk = 0;
            $own_def = 0;

            foreach ($this->fortress->get_fortress_soldiers($fid) as $sid => $cnt) {
                if ($cnt <= 0) continue;
                $p = $calc_p($sid);
                $own_atk += $cnt * $p["atk"];
                $own_def += $cnt * $p["def"];
                $own_troops[] = ["id" => $sid, "count" => $cnt];
            }

            $intel["troops"] = $own_troops;
            $intel["total_atk"] = $own_atk;
            $intel["total_def"] = $own_def;

            $sup_troops = [];
            $sup_atk = 0;
            $sup_def = 0;
            $res_st = $this->db->execute_query(
                "SELECT soldier_id, SUM(soldiercount) AS cnt FROM guild_fortress_troops WHERE fortress_id = ? GROUP BY soldier_id HAVING cnt > 0 ORDER BY soldier_id",
                [$fid]
            );

            while ($st = $res_st->fetch_assoc()) {
                $sid = (int)$st["soldier_id"];
                $cnt = (int)$st["cnt"];
                $p = $calc_p($sid);
                $sup_atk += $cnt * $p["atk"];
                $sup_def += $cnt * $p["def"];
                $sup_troops[] = ["id" => $sid, "count" => $cnt];
            }

            if (!empty($sup_troops)) {
                $intel["support_troops"] = $sup_troops;
                $intel["support_atk"] = $sup_atk;
                $intel["support_def"] = $sup_def;
            }
        }

        if ($survivors >= SPY_INTEL_THRESHOLD_TECHS) {
            $techs = [];
            $t_res = $this->db->execute_query(
                "SELECT gft.techid, tl.techname, gft.techlevel, tl.origin_building
                 FROM guild_fortress_techs gft
                 JOIN tech_list tl ON tl.id = gft.techid
                 WHERE gft.fortress_id = ? AND gft.techlevel > 0
                 ORDER BY tl.origin_building, gft.techlevel DESC, gft.techid",
                [$fid]
            );

            while ($t = $t_res->fetch_assoc()) {
                $techs[] = [
                    "id" => (int)$t["techid"],
                    "name" => $t["techname"],
                    "level" => (int)$t["techlevel"],
                    "origin_building" => (int)$t["origin_building"],
                ];
            }

            $intel["techs"] = $techs;
        }

        return $intel;
    }
}