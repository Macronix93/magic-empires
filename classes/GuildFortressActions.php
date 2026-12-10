<?php

class GuildFortressActions
{
    private mysqli $db;
    private GuildFortress $fortress;

    public function __construct(?GuildFortress $fortress = null)
    {
        $this->db = Database::get_instance()->get_connection();
        $this->fortress = $fortress ?? new GuildFortress();
    }

    public function handle_post_action(User $actor, int $guild_id, array $perms): ?array
    {
        $action = post_str("fortress_action");
        if ($action === "") return null;

        $fsub = post_str("fsub", "buildings");
        if (!in_array($fsub, ["garrison", "buildings", "university", "smithy", "barracks", "wall", "watchtower", "marketplace", "shrine"], true)) {
            $fsub = "buildings";
        }
        $redir = "guild.php?tab=fortress&fsub=" . urlencode($fsub);

        if (empty($perms["can_edit_settings"])) {
            return ["redirect" => $redir, "error" => "Nur Leader und Ratgeber können die Gildenfestung ausbauen!"];
        }

        $fortress = $this->fortress->get_by_guild_id($guild_id);
        if (!$fortress || !$fortress["is_built"]) {
            return ["redirect" => "guild.php?tab=fortress", "error" => "Die Gildenfestung muss zuerst vollständig aufgebaut sein!"];
        }

        $fid = (int)$fortress["id"];
        $uid = $actor->get_user_id();

        return match ($action) {
            "build" => $this->post_build_building($fid, $guild_id, $uid, post_int("bid", -1), $redir),
            "cancel_build" => $this->post_cancel_building($fid, $guild_id, post_int("bid", -1), $redir),
            "research" => $this->post_start_research($fid, $guild_id, $uid, post_int("tid", -1), $fsub === "smithy" ? BuildingTypes::BUILDING_SMITHY : BuildingTypes::BUILDING_UNIVERSITY, $redir),
            "cancel_research" => $this->post_cancel_research($fid, $guild_id, post_int("tid", -1), $fsub === "smithy" ? BuildingTypes::BUILDING_SMITHY : BuildingTypes::BUILDING_UNIVERSITY, $redir),
            "train" => $this->post_train_or_upgrade($fid, $guild_id, $uid, $redir),
            "cancel_train" => $this->post_cancel_train($fid, $guild_id, post_int("recruit", -1), $redir),
            "repair_wall" => $this->post_repair_wall($fid, post_int("repair_percent"), $redir),
            "choose_align" => $this->post_choose_alignment($fid, post_int("alignment_id", -1), $redir),
            "reset_align" => $this->post_reset_alignment($fid, $redir),
            "market_create" => new GuildFortressMarket($this->fortress)->post_market_create($fid, $guild_id, $redir),
            "market_cancel" => new GuildFortressMarket($this->fortress)->post_market_cancel($fid, $guild_id, post_int("offer_id"), $redir),
            "market_accept" => new GuildFortressMarket($this->fortress)->post_market_accept($actor, $fid, $guild_id, post_int("offer_id"), $redir),
            default => ["redirect" => $redir, "error" => "Unbekannte Festungs-Aktion."],
        };
    }

    public function handle_internal_event(array $row): void
    {
        $action = (int)$row["actionid"];
        $fid = (int)$row["targetid"];
        $fortress = $this->fortress->get_by_id($fid);

        if (!$fortress) {
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [(int)$row["eventid"]]);
            return;
        }

        switch ($action) {
            case ActionTypes::ACTION_FORTRESS_BUILD_BUILDING:
                if ((int)$row["buildingtime"] > time()) return;

                $bid = (int)$row["buildingid"];
                $old_lvl = (int)$row["buildinglevel"];
                $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [(int)$row["eventid"]]);
                $this->db->execute_query(
                    "INSERT INTO guild_fortress_buildings (fortress_id, buildingid, buildinglevel) VALUES (?, ?, 1)
                     ON DUPLICATE KEY UPDATE buildinglevel = buildinglevel + 1",
                    [$fid, $bid]
                );
                $this->apply_building_effect($fortress, $bid, $old_lvl);
                break;
            case ActionTypes::ACTION_FORTRESS_RESEARCH_TECH:
            case ActionTypes::ACTION_FORTRESS_SMITHY_UPGRADE:
                if ((int)$row["buildingtime"] > time()) return;

                $tid = (int)$row["buildingid"];
                $old_lvl = (int)$row["buildinglevel"];
                $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [(int)$row["eventid"]]);
                $this->db->execute_query(
                    "INSERT INTO guild_fortress_techs (fortress_id, techid, techlevel) VALUES (?, ?, 1)
                     ON DUPLICATE KEY UPDATE techlevel = techlevel + 1",
                    [$fid, $tid]
                );
                $this->apply_tech_effect($fortress, $tid, $old_lvl);
                break;
            case ActionTypes::ACTION_FORTRESS_BUILD_TROOPS:
                $this->handle_fortress_recruitment($row, $fid);
                break;
            case ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS:
                $this->handle_fortress_upgrade($row, $fid);
                break;
        }
    }

    private function post_build_building(int $fid, int $guild_id, int $uid, int $bid, string $redir): array
    {
        $buildings = $this->fortress->fetch_all_buildings($fid);
        if (!isset($buildings[$bid])) {
            return ["redirect" => $redir, "error" => "Dieses Gebäude ist in der Festung nicht verfügbar!"];
        }

        $b_obj = $buildings[$bid];
        $cur_lvl = $b_obj->get_building_level();
        if ($cur_lvl >= Building::get_max_building_level($bid)) {
            return ["redirect" => $redir, "error" => "Das Gebäude ist bereits maximal ausgebaut!"];
        }

        $tc_lvl = $buildings[BuildingTypes::BUILDING_TOWNCENTER]->get_building_level();
        $target_lvl = $cur_lvl + 1;
        $max_by_tc = ($bid === BuildingTypes::BUILDING_STORAGE) ? ($tc_lvl + 1) : $tc_lvl;
        if ($bid !== BuildingTypes::BUILDING_TOWNCENTER && $target_lvl > $max_by_tc) {
            $needed_tc = ($bid === BuildingTypes::BUILDING_STORAGE) ? $target_lvl - 1 : $target_lvl;
            return ["redirect" => $redir, "error" => "Dorfzentrum Stufe $needed_tc in der Festung benötigt!"];
        }

        foreach ($b_obj->get_building_dependencies() as $dep) {
            $dep_id = (int)$dep["dependencyid"];

            if (isset($buildings[$dep_id]) && (int)$dep["dependencylevel"] > $buildings[$dep_id]->get_building_level()) {
                return ["redirect" => $redir, "error" => $b_obj->get_building_name() . " setzt " . $buildings[$dep_id]->get_building_name() . " Stufe " . $dep["dependencylevel"] . " voraus!"];
            }
        }

        $costs = GuildFortress::scale_costs($b_obj->calculate_building_cost());
        $arch_lvl = $this->fortress->get_tech_level($fid, TechTypes::TECH_TYPE_ARCHITECTURE);
        $reduction = EconomyFormulas::calculate_construction_time_multiplier($arch_lvl);
        $base_time = round($b_obj->get_building_time() * pow($b_obj->get_building_mult(), $cur_lvl));
        $finish_at = time() + (int)round($base_time * $reduction);

        $this->db->begin_transaction();
        try {
            $this->db->execute_query("SELECT id FROM guild_fortresses WHERE id = ? FOR UPDATE", [$fid]);
            $busy = (int)$this->db->execute_query(
                "SELECT COUNT(*) FROM events WHERE guild_id = ? AND targetid = ? AND actionid = ?",
                [$guild_id, $fid, ActionTypes::ACTION_FORTRESS_BUILD_BUILDING]
            )->fetch_column();

            if ($busy > 0) throw new RuntimeException("In der Festung wird bereits ein Gebäude gebaut!");
            if ($this->fortress->get_building_level($fid, $bid) !== $cur_lvl) throw new RuntimeException("Die Gebäudestufe hat sich gerade geändert.");
            if (!$this->fortress->pay_costs($fid, $costs)) throw new RuntimeException("Nicht genügend Ressourcen in der Festung!");

            $this->db->execute_query(
                "INSERT INTO events (actionid, userid, kingdomid, guild_id, targetid, buildingid, buildingtime, buildinglevel, buildingname)
                 VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?)",
                [ActionTypes::ACTION_FORTRESS_BUILD_BUILDING, $uid, $guild_id, $fid, $bid, $finish_at, $cur_lvl, $b_obj->get_building_name()]
            );
            $this->db->commit();
            return ["redirect" => $redir];
        } catch (RuntimeException $e) {
            $this->db->rollback();
            return ["redirect" => $redir, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            $this->db->rollback();
            Logger::get_instance()->error("Fortress build error: " . $e->getMessage());
            return ["redirect" => $redir, "error" => "Interner Fehler beim Starten des Baus."];
        }
    }

    private function post_cancel_building(int $fid, int $guild_id, int $bid, string $redir): array
    {
        $buildings = $this->fortress->fetch_all_buildings($fid);

        if (!isset($buildings[$bid])) return ["redirect" => $redir, "error" => "Ungültiges Gebäude."];

        $costs = GuildFortress::scale_costs($buildings[$bid]->calculate_building_cost());

        $this->db->begin_transaction();
        try {
            $this->db->execute_query("SELECT id FROM guild_fortresses WHERE id = ? FOR UPDATE", [$fid]);
            $this->db->execute_query(
                "DELETE FROM events WHERE guild_id = ? AND targetid = ? AND buildingid = ? AND actionid = ? AND is_processing = 0",
                [$guild_id, $fid, $bid, ActionTypes::ACTION_FORTRESS_BUILD_BUILDING]
            );

            if ($this->db->affected_rows !== 1) throw new RuntimeException("Der Bau wurde bereits abgeschlossen oder abgebrochen.");

            $this->fortress->refund_costs($fid, $costs);
            $this->db->commit();
            return ["redirect" => $redir];
        } catch (RuntimeException $e) {
            $this->db->rollback();
            return ["redirect" => $redir, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            $this->db->rollback();
            Logger::get_instance()->error("Fortress cancel_build error: " . $e->getMessage());
            return ["redirect" => $redir, "error" => "Fehler beim Abbrechen."];
        }
    }

    private function post_start_research(int $fid, int $guild_id, int $uid, int $tid, int $origin, string $redir): array
    {
        $all_techs = $this->fortress->fetch_all_techs($fid);
        $buildings = $this->fortress->fetch_all_buildings($fid);
        if (!isset($all_techs[$tid]) || $all_techs[$tid]->get_origin_building() !== $origin) {
            return ["redirect" => $redir, "error" => "Diese Forschung existiert in diesem Gebäude nicht!"];
        }

        $tech = $all_techs[$tid];
        if ($tech->is_max_level()) return ["redirect" => $redir, "error" => "Diese Forschung ist bereits maximal erforscht!"];

        $cur_lvl = $tech->get_tech_level();
        $target_lvl = $cur_lvl + 1;

        if ($origin === BuildingTypes::BUILDING_UNIVERSITY) {
            $req_uni = Tech::get_required_university_level($tid, $target_lvl);
            if ($buildings[BuildingTypes::BUILDING_UNIVERSITY]->get_building_level() < $req_uni) {
                return ["redirect" => $redir, "error" => "Für Stufe $target_lvl wird Universität Stufe $req_uni benötigt!"];
            }

            foreach (Tech::get_extra_building_requirements($tid, $target_lvl) as $req_bid => $req_lvl) {
                if (!isset($buildings[$req_bid]) || $buildings[$req_bid]->get_building_level() < $req_lvl) {
                    return ["redirect" => $redir, "error" => "Für Stufe $target_lvl wird " . $buildings[$req_bid]->get_building_name() . " Stufe $req_lvl benötigt!"];
                }
            }

            $action_id = ActionTypes::ACTION_FORTRESS_RESEARCH_TECH;
            $speed_mult = (float)max(0.1, 1.0 - ($this->fortress->get_tech_level($fid, TechTypes::TECH_TYPE_SCHOLARSHIP) * SCHOLARSHIP_RESEARCH_REDUCTION));
        } else {
            $req_sm = Tech::get_required_smithy_level($tid, $target_lvl);

            if ($buildings[BuildingTypes::BUILDING_SMITHY]->get_building_level() < $req_sm) {
                return ["redirect" => $redir, "error" => "Für Stufe $target_lvl wird Schmiede Stufe $req_sm benötigt!"];
            }

            $action_id = ActionTypes::ACTION_FORTRESS_SMITHY_UPGRADE;
            $speed_mult = (float)max(0.1, 1.0 - ($this->fortress->get_tech_level($fid, TechTypes::TECH_TYPE_METALLURGY) * METALLURGY_RESEARCH_REDUCTION));
        }

        $dep_err = $tech->check_dependencies($buildings, $all_techs);
        if ($dep_err !== "") return ["redirect" => $redir, "error" => $dep_err];

        $costs = GuildFortress::scale_costs($tech->calculate_tech_cost());
        $finish_at = time() + $tech->calculate_research_seconds($cur_lvl, $speed_mult);

        $this->db->begin_transaction();
        try {
            $this->db->execute_query("SELECT id FROM guild_fortresses WHERE id = ? FOR UPDATE", [$fid]);
            $busy = (int)$this->db->execute_query(
                "SELECT COUNT(*) FROM events WHERE guild_id = ? AND targetid = ? AND actionid = ?",
                [$guild_id, $fid, $action_id]
            )->fetch_column();

            if ($busy > 0) throw new RuntimeException("In diesem Gebäude läuft bereits eine Forschung!");
            if ($this->fortress->get_tech_level($fid, $tid) !== $cur_lvl) throw new RuntimeException("Die Forschungsstufe hat sich gerade geändert.");
            if (!$this->fortress->pay_costs($fid, $costs)) throw new RuntimeException("Nicht genügend Ressourcen in der Festung!");

            $this->db->execute_query(
                "INSERT INTO events (actionid, userid, kingdomid, guild_id, targetid, buildingid, buildingtime, buildinglevel, buildingname)
                 VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?)",
                [$action_id, $uid, $guild_id, $fid, $tid, $finish_at, $cur_lvl, $tech->get_tech_name()]
            );
            $this->db->commit();
            return ["redirect" => $redir];
        } catch (RuntimeException $e) {
            $this->db->rollback();
            return ["redirect" => $redir, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            $this->db->rollback();
            Logger::get_instance()->error("Fortress research error: " . $e->getMessage());
            return ["redirect" => $redir, "error" => "Interner Fehler beim Starten der Forschung."];
        }
    }

    private function post_cancel_research(int $fid, int $guild_id, int $tid, int $origin, string $redir): array
    {
        $all_techs = $this->fortress->fetch_all_techs($fid);

        if (!isset($all_techs[$tid])) return ["redirect" => $redir, "error" => "Ungültige Forschung."];

        $action_id = ($origin === BuildingTypes::BUILDING_SMITHY)
            ? ActionTypes::ACTION_FORTRESS_SMITHY_UPGRADE
            : ActionTypes::ACTION_FORTRESS_RESEARCH_TECH;
        $costs = GuildFortress::scale_costs($all_techs[$tid]->calculate_tech_cost());

        $this->db->begin_transaction();
        try {
            $this->db->execute_query("SELECT id FROM guild_fortresses WHERE id = ? FOR UPDATE", [$fid]);
            $this->db->execute_query(
                "DELETE FROM events WHERE guild_id = ? AND targetid = ? AND buildingid = ? AND actionid = ? AND is_processing = 0",
                [$guild_id, $fid, $tid, $action_id]
            );

            if ($this->db->affected_rows !== 1) throw new RuntimeException("Die Forschung ist bereits abgeschlossen oder abgebrochen.");

            $this->fortress->refund_costs($fid, $costs);
            $this->db->commit();
            return ["redirect" => $redir];
        } catch (RuntimeException $e) {
            $this->db->rollback();
            return ["redirect" => $redir, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            $this->db->rollback();
            Logger::get_instance()->error("Fortress cancel_research error: " . $e->getMessage());
            return ["redirect" => $redir, "error" => "Fehler beim Abbrechen."];
        }
    }

    private function post_train_or_upgrade(int $fid, int $guild_id, int $uid, string $redir): array
    {
        $barracks_lvl = $this->fortress->get_building_level($fid, BuildingTypes::BUILDING_BARRACKS);
        if ($barracks_lvl <= 0) return ["redirect" => $redir, "error" => "Die Festung besitzt noch keine Kaserne!"];

        $s_id = post_int("recruit", -1);
        $raw_count = trim(post_str("count"));
        if (!ctype_digit($raw_count) || (int)$raw_count < 1) {
            return ["redirect" => $redir, "error" => "Keine gültige Anzahl angegeben!"];
        }

        $count = (int)$raw_count;
        $dynamic_limit = max(MIN_SOLDIERS_RECRUIT_INPUT, (int)floor(($barracks_lvl / MAX_BUILDING_LEVEL) * MAX_SOLDIERS_RECRUIT_INPUT));
        if ($count > $dynamic_limit) {
            return ["redirect" => $redir, "error" => "Die Festungskaserne erlaubt aktuell maximal $dynamic_limit Einheiten gleichzeitig!"];
        }

        $soldiers_map = $this->fortress->fetch_allowed_soldiers();
        if (!isset($soldiers_map[$s_id])) {
            return ["redirect" => $redir, "error" => "Diese Einheit kann in der Festung nicht ausgebildet werden!"];
        }
        $src_s = $soldiers_map[$s_id]["obj"];
        if ($src_s->get_soldier_required_level() > $barracks_lvl) {
            return ["redirect" => $redir, "error" => "Die Festungskaserne hat eine zu niedrige Stufe für diese Einheit!"];
        }

        $upgrade_to = post_int("upgrade_to") > 0 ? post_int("upgrade_to") : null;
        $weight_lvl = $this->fortress->get_tech_level($fid, TechTypes::TECH_TYPE_WEIGHT);
        $mult = FORTRESS_COST_MULTIPLIER;

        $this->db->begin_transaction();
        try {
            $f_locked = $this->db->execute_query(
                "SELECT food, wood, stone, gold, villager FROM guild_fortresses WHERE id = ? FOR UPDATE",
                [$fid]
            )->fetch_assoc();

            $busy = (int)$this->db->execute_query(
                "SELECT COUNT(*) FROM events WHERE guild_id = ? AND targetid = ? AND actionid IN (?, ?)",
                [$guild_id, $fid, ActionTypes::ACTION_FORTRESS_BUILD_TROOPS, ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS]
            )->fetch_column();

            if ($busy > 0) throw new RuntimeException("Die Festungskaserne ist bereits mit einer Ausbildung oder Aufwertung beschäftigt!");

            $now = time();
            if ($upgrade_to !== null) {
                if ($upgrade_to === $s_id || !isset($soldiers_map[$upgrade_to])) {
                    throw new RuntimeException("Ungültiges Upgrade-Ziel!");
                }

                $tgt_s = $soldiers_map[$upgrade_to]["obj"];
                if ($src_s->get_soldier_category() !== $tgt_s->get_soldier_category() || $tgt_s->get_soldier_category() === SoldierTypes::SOLDIER_TYPE_SPECIAL) {
                    throw new RuntimeException("Upgrades sind nur innerhalb derselben regulären Truppengattung möglich!");
                }

                if ($tgt_s->get_soldier_required_level() <= $src_s->get_soldier_required_level() && empty($soldiers_map[$upgrade_to]["is_fortress_only"])) {
                    throw new RuntimeException("Upgrades sind nur zu höheren Rängen möglich!");
                }

                if ($tgt_s->get_soldier_required_level() > $barracks_lvl) {
                    throw new RuntimeException("Die Festungskaserne hat eine zu niedrige Stufe für diese Einheit!");
                }

                $costs = [
                    "cost_food" => max(0, ($tgt_s->get_soldier_food_cost() - $src_s->get_soldier_food_cost()) * $count * $mult),
                    "cost_wood" => max(0, ($tgt_s->get_soldier_wood_cost() - $src_s->get_soldier_wood_cost()) * $count * $mult),
                    "cost_stone" => max(0, ($tgt_s->get_soldier_stone_cost() - $src_s->get_soldier_stone_cost()) * $count * $mult),
                    "cost_gold" => max(0, ($tgt_s->get_soldier_gold_cost() - $src_s->get_soldier_gold_cost()) * $count * $mult),
                ];

                $this->db->execute_query(
                    "UPDATE guild_fortress_soldiers SET soldiercount = soldiercount - ? WHERE fortress_id = ? AND soldierid = ? AND soldiercount >= ?",
                    [$count, $fid, $s_id, $count]
                );

                if ($this->db->affected_rows !== 1) throw new RuntimeException("Nicht genügend Einheiten dieses Typs vorhanden!");
                if (!$this->fortress->pay_costs($fid, $costs)) throw new RuntimeException("Nicht genügend Ressourcen in der Festung!");

                $single_time = EconomyFormulas::calculate_unit_recruit_time($tgt_s->get_soldier_time(), $weight_lvl);
                $this->db->execute_query(
                    "INSERT INTO events (actionid, userid, kingdomid, guild_id, targetid, buildingid, buildingtime, soldierid, recruittime, soldiergoal, buildingname)
                     VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, 'Festungs-Upgrade')",
                    [ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS, $uid, $guild_id, $fid, $s_id, $now, $upgrade_to, $now + ($single_time * $count), $count]
                );
                $this->db->commit();
                return ["redirect" => $redir, "success" => "Aufwertung zu {$tgt_s->get_soldier_name()} gestartet!"];
            }

            $space_left = max(0, $this->fortress->get_fortress_troop_limit($fid) - $this->fortress->get_fortress_troop_count($fid, $guild_id));
            if ($count > $space_left) {
                throw new RuntimeException("Nicht genug Platz! Frei: " . fnum($space_left, true) . " Einheiten.");
            }

            $costs = [
                "cost_food" => $src_s->get_soldier_food_cost() * $count * $mult,
                "cost_wood" => $src_s->get_soldier_wood_cost() * $count * $mult,
                "cost_stone" => $src_s->get_soldier_stone_cost() * $count * $mult,
                "cost_gold" => $src_s->get_soldier_gold_cost() * $count * $mult,
            ];

            if (($src_s->get_soldier_villager_cost() * $count) > (int)$f_locked["villager"]) {
                throw new RuntimeException("Nicht genügend Dorfbewohner in der Festung!");
            }

            if (!$this->fortress->pay_costs($fid, $costs)) {
                throw new RuntimeException("Nicht genügend Ressourcen in der Festung!");
            }

            $single_time = EconomyFormulas::calculate_unit_recruit_time($src_s->get_soldier_time(), $weight_lvl);
            $this->db->execute_query(
                "INSERT INTO events (actionid, userid, kingdomid, guild_id, targetid, buildingid, buildingtime, buildinglevel, buildingname, soldierid, recruittime, soldiergoal)
                 VALUES (?, ?, NULL, ?, ?, 0, ?, 0, ?, ?, ?, ?)",
                [ActionTypes::ACTION_FORTRESS_BUILD_TROOPS, $uid, $guild_id, $fid, $now, $src_s->get_soldier_name(), $s_id, $now + ($single_time * $count), $count]
            );
            $this->db->commit();
            return ["redirect" => $redir, "success" => "Ausbildung von {$count}x {$src_s->get_soldier_name()} gestartet!"];
        } catch (RuntimeException $e) {
            $this->db->rollback();
            return ["redirect" => $redir, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            $this->db->rollback();
            Logger::get_instance()->error("Fortress train error: " . $e->getMessage());
            return ["redirect" => $redir, "error" => "Interner Fehler beim Starten der Ausbildung."];
        }
    }

    private function post_cancel_train(int $fid, int $guild_id, int $s_id, string $redir): array
    {
        $soldiers_map = $this->fortress->fetch_allowed_soldiers();
        $mult = FORTRESS_COST_MULTIPLIER;

        $this->db->begin_transaction();
        try {
            $this->db->execute_query("SELECT id FROM guild_fortresses WHERE id = ? FOR UPDATE", [$fid]);

            $rec_ev = $this->db->execute_query(
                "SELECT eventid, soldierid, soldiergoal FROM events
                 WHERE guild_id = ? AND targetid = ? AND actionid = ? AND soldierid = ? AND is_processing = 0 FOR UPDATE",
                [$guild_id, $fid, ActionTypes::ACTION_FORTRESS_BUILD_TROOPS, $s_id]
            )->fetch_assoc();

            if ($rec_ev && isset($soldiers_map[$s_id])) {
                $s = $soldiers_map[$s_id]["obj"];
                $goal = (int)$rec_ev["soldiergoal"];
                $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [(int)$rec_ev["eventid"]]);
                $this->fortress->refund_costs($fid, [
                    "cost_food" => $goal * $s->get_soldier_food_cost() * $mult,
                    "cost_wood" => $goal * $s->get_soldier_wood_cost() * $mult,
                    "cost_stone" => $goal * $s->get_soldier_stone_cost() * $mult,
                    "cost_gold" => $goal * $s->get_soldier_gold_cost() * $mult,
                ]);
                $this->db->commit();
                return ["redirect" => $redir, "success" => "Ausbildung abgebrochen. Ressourcen wurden erstattet."];
            }

            $upg_ev = $this->db->execute_query(
                "SELECT eventid, buildingid, soldierid, soldiergoal FROM events
                 WHERE guild_id = ? AND targetid = ? AND actionid = ? AND buildingid = ? AND is_processing = 0 FOR UPDATE",
                [$guild_id, $fid, ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS, $s_id]
            )->fetch_assoc();

            if ($upg_ev && isset($soldiers_map[(int)$upg_ev["buildingid"]], $soldiers_map[(int)$upg_ev["soldierid"]])) {
                $from_id = (int)$upg_ev["buildingid"];
                $to_id = (int)$upg_ev["soldierid"];
                $cnt = (int)$upg_ev["soldiergoal"];
                $from_s = $soldiers_map[$from_id]["obj"];
                $to_s = $soldiers_map[$to_id]["obj"];

                $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [(int)$upg_ev["eventid"]]);
                $this->fortress->refund_costs($fid, [
                    "cost_food" => max(0, ($to_s->get_soldier_food_cost() - $from_s->get_soldier_food_cost()) * $cnt * $mult),
                    "cost_wood" => max(0, ($to_s->get_soldier_wood_cost() - $from_s->get_soldier_wood_cost()) * $cnt * $mult),
                    "cost_stone" => max(0, ($to_s->get_soldier_stone_cost() - $from_s->get_soldier_stone_cost()) * $cnt * $mult),
                    "cost_gold" => max(0, ($to_s->get_soldier_gold_cost() - $from_s->get_soldier_gold_cost()) * $cnt * $mult),
                ]);
                $this->db->execute_query(
                    "INSERT INTO guild_fortress_soldiers (fortress_id, soldierid, soldiercount) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE soldiercount = soldiercount + VALUES(soldiercount)",
                    [$fid, $from_id, $cnt]
                );
                $this->db->commit();
                return ["redirect" => $redir, "success" => "Aufwertung abgebrochen. Truppen und Ressourcen wurden erstattet."];
            }

            throw new RuntimeException("Es läuft keine passende Ausbildung oder Aufwertung mehr.");
        } catch (RuntimeException $e) {
            $this->db->rollback();
            return ["redirect" => $redir, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            $this->db->rollback();
            Logger::get_instance()->error("Fortress cancel_train error: " . $e->getMessage());
            return ["redirect" => $redir, "error" => "Fehler beim Abbrechen."];
        }
    }

    private function post_repair_wall(int $fid, int $step_percent, string $redir): array
    {
        if (!in_array($step_percent, [10, 25, 100], true)) {
            return ["redirect" => $redir, "error" => "Ungültige Reparatur-Option!"];
        }

        $wall_max_hp = $this->fortress->get_wall_max_hp($fid);
        $maint_lvl = $this->fortress->get_tech_level($fid, TechTypes::TECH_TYPE_MAINTENANCE);
        $maint_mult = EconomyFormulas::calculate_repair_cost_multiplier($maint_lvl);

        $this->db->begin_transaction();
        try {
            $locked = $this->db->execute_query("SELECT wallhp, stone FROM guild_fortresses WHERE id = ? FOR UPDATE", [$fid])->fetch_assoc();
            $cur_hp = (int)($locked["wallhp"] ?? 0);
            $cur_stone = (int)($locked["stone"] ?? 0);
            $diff = max(0, $wall_max_hp - $cur_hp);
            $want = ($step_percent === 100) ? $diff : (int)($wall_max_hp * ($step_percent / 100));
            $actual = min($want, $diff);
            $cost = (int)round($actual * BASE_WALL_REPAIR_COST * $maint_mult);

            if ($actual <= 0) throw new RuntimeException("Die Festungsmauer ist bereits vollständig repariert!");
            if ($cur_stone < $cost) throw new RuntimeException("Nicht genügend Stein in der Festung vorhanden!");

            $this->db->execute_query(
                "UPDATE guild_fortresses SET stone = stone - ?, wallhp = LEAST(?, wallhp + ?) WHERE id = ?",
                [$cost, $wall_max_hp, $actual, $fid]
            );
            $this->db->commit();
            return ["redirect" => $redir, "success" => "Die Festungsmauer wurde um " . fnum($actual) . " HP repariert."];
        } catch (RuntimeException $e) {
            $this->db->rollback();
            return ["redirect" => $redir, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            $this->db->rollback();
            Logger::get_instance()->error("Fortress repair_wall error: " . $e->getMessage());
            return ["redirect" => $redir, "error" => "Fehler bei der Mauer-Reparatur."];
        }
    }

    private function post_choose_alignment(int $fid, int $choice, string $redir): array
    {
        $shrine_lvl = $this->fortress->get_building_level($fid, BuildingTypes::BUILDING_SHRINE);
        $req_lvl = $this->db->execute_query("SELECT required_level FROM shrine_alignments WHERE id = ?", [$choice])->fetch_column();

        if ($req_lvl === false || $req_lvl === null) return ["redirect" => $redir, "error" => "Ungültige Gesinnung gewählt!"];
        if ($shrine_lvl < (int)$req_lvl) return ["redirect" => $redir, "error" => "Der Festungs-Schrein hat eine zu niedrige Stufe!"];

        $cost = SHRINE_CHANGE_COST * FORTRESS_COST_MULTIPLIER;
        $this->db->begin_transaction();
        try {
            $locked = $this->db->execute_query("SELECT alignment, gold FROM guild_fortresses WHERE id = ? FOR UPDATE", [$fid])->fetch_assoc();

            if ((int)$locked["alignment"] === $choice) throw new RuntimeException("Diese Gesinnung ist bereits aktiv!");
            if ((int)$locked["gold"] < $cost) throw new RuntimeException("Nicht genug Gold in der Festung!");

            $this->db->execute_query("UPDATE guild_fortresses SET alignment = ?, gold = gold - ? WHERE id = ?", [$choice, $cost, $fid]);
            $this->fortress->recalculate_production($fid);
            $this->db->commit();
            return ["redirect" => $redir, "success" => "Gesinnung der Gildenfestung erfolgreich geändert!"];
        } catch (RuntimeException $e) {
            $this->db->rollback();
            return ["redirect" => $redir, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            $this->db->rollback();
            Logger::get_instance()->error("Fortress choose_align error: " . $e->getMessage());
            return ["redirect" => $redir, "error" => "Interner Fehler beim Schrein-Ritual."];
        }
    }

    private function post_reset_alignment(int $fid, string $redir): array
    {
        $this->db->begin_transaction();
        try {
            $locked = $this->db->execute_query("SELECT alignment FROM guild_fortresses WHERE id = ? FOR UPDATE", [$fid])->fetch_assoc();

            if ((int)($locked["alignment"] ?? 0) === AlignmentTypes::ALIGN_NONE) {
                throw new RuntimeException("Derzeit ist keine Gesinnung aktiv!");
            }

            $this->db->execute_query("UPDATE guild_fortresses SET alignment = 0 WHERE id = ?", [$fid]);
            $this->fortress->recalculate_production($fid);
            $this->db->commit();
            return ["redirect" => $redir, "success" => "Die Gesinnung der Festung wurde abgelegt."];
        } catch (RuntimeException $e) {
            $this->db->rollback();
            return ["redirect" => $redir, "error" => $e->getMessage()];
        } catch (Throwable) {
            $this->db->rollback();
            return ["redirect" => $redir, "error" => "Interner Fehler beim Ablegen der Gesinnung."];
        }
    }

    private function apply_building_effect(array $fortress, int $bid, int $old_lvl): void
    {
        $fid = (int)$fortress["id"];
        $new_lvl = $old_lvl + 1;

        switch ($bid) {
            case BuildingTypes::BUILDING_WALL:
                $hp = EconomyFormulas::calculate_wall_max_hp(
                    $new_lvl,
                    $this->fortress->get_tech_level($fid, TechTypes::TECH_TYPE_WALL_HP_INC),
                    FORTRESS_WALL_HP_PER_LEVEL,
                    FORTRESS_WALL_TECH_HP_INC
                );
                $this->db->execute_query("UPDATE guild_fortresses SET wallhp = ? WHERE id = ?", [$hp, $fid]);
                break;
            case BuildingTypes::BUILDING_STORAGE:
                $this->fortress->recalculate_storage_capacity($fid);
                break;
            case BuildingTypes::BUILDING_MILL:
            case BuildingTypes::BUILDING_SAWMILL:
            case BuildingTypes::BUILDING_STONEMINE:
            case BuildingTypes::BUILDING_GOLDMINE:
                $rates = $this->fortress->calculate_base_rates((int)$fortress["mapx"], (int)$fortress["mapy"]);
                [$col, $inc] = match ($bid) {
                    BuildingTypes::BUILDING_MILL => ["base_food_rate", $rates["food"]],
                    BuildingTypes::BUILDING_SAWMILL => ["base_wood_rate", $rates["wood"]],
                    BuildingTypes::BUILDING_STONEMINE => ["base_stone_rate", $rates["stone"]],
                    BuildingTypes::BUILDING_GOLDMINE => ["base_gold_rate", $rates["gold"]],
                };
                $this->db->execute_query("UPDATE guild_fortresses SET $col = $col + ? WHERE id = ?", [$inc, $fid]);
                $this->fortress->recalculate_production($fid);
                break;
            case BuildingTypes::BUILDING_ESTATE:
                $estate = EconomyFormulas::calculate_estate_upgrade($new_lvl);
                $this->db->execute_query(
                    "UPDATE guild_fortresses SET maxvillager = maxvillager + ?, villagerperhour = villagerperhour + ? WHERE id = ?",
                    [$estate["max_villager_inc"], $estate["growth_inc"], $fid]
                );
                break;
        }
    }

    private function apply_tech_effect(array $fortress, int $tid, int $old_lvl): void
    {
        $fid = (int)$fortress["id"];
        switch ($tid) {
            case TechTypes::TECH_TYPE_FOOD_INC:
                $this->db->execute_query("UPDATE guild_fortresses SET base_food_rate = base_food_rate + ? WHERE id = ?", [RESEARCH_FOOD_INC, $fid]);
                $this->fortress->recalculate_production($fid);
                break;
            case TechTypes::TECH_TYPE_WOOD_INC:
                $this->db->execute_query("UPDATE guild_fortresses SET base_wood_rate = base_wood_rate + ? WHERE id = ?", [RESEARCH_WOOD_INC, $fid]);
                $this->fortress->recalculate_production($fid);
                break;
            case TechTypes::TECH_TYPE_STONE_INC:
                $this->db->execute_query("UPDATE guild_fortresses SET base_stone_rate = base_stone_rate + ? WHERE id = ?", [RESEARCH_STONE_INC, $fid]);
                $this->fortress->recalculate_production($fid);
                break;
            case TechTypes::TECH_TYPE_GOLD_INC:
                $this->db->execute_query("UPDATE guild_fortresses SET base_gold_rate = base_gold_rate + ? WHERE id = ?", [RESEARCH_GOLD_INC, $fid]);
                $this->fortress->recalculate_production($fid);
                break;
            case TechTypes::TECH_TYPE_STORAGE_INC:
                $this->fortress->recalculate_storage_capacity($fid);
                break;
            case TechTypes::TECH_TYPE_WALL_HP_INC:
                $max_hp = $this->fortress->get_wall_max_hp($fid);
                $this->db->execute_query(
                    "UPDATE guild_fortresses SET wallhp = LEAST(?, wallhp + ?) WHERE id = ?",
                    [$max_hp, FORTRESS_WALL_TECH_HP_INC, $fid]
                );
                break;
            case TechTypes::TECH_TYPE_ANCESTRAL_RITES:
                $this->fortress->recalculate_production($fid);
                break;
            case TechTypes::TECH_TYPE_WEIGHT:
                $rec_ev = $this->db->execute_query(
                    "SELECT eventid, soldierid, buildingtime, recruittime, soldiergoal FROM events
                     WHERE guild_id = ? AND targetid = ? AND actionid IN (?, ?) LIMIT 1 FOR UPDATE",
                    [(int)$fortress["guild_id"], $fid, ActionTypes::ACTION_FORTRESS_BUILD_TROOPS, ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS]
                )->fetch_assoc();

                if ($rec_ev) {
                    $base_t = (int)$this->db->execute_query(
                        "SELECT requiredtime FROM soldier_list WHERE id = ?",
                        [(int)$rec_ev["soldierid"]]
                    )->fetch_column();

                    if ($base_t > 0) {
                        $new_unit_time = EconomyFormulas::calculate_unit_recruit_time($base_t, $old_lvl + 1);
                        $new_finish = (int)$rec_ev["buildingtime"] + ((int)$rec_ev["soldiergoal"] * $new_unit_time);
                        $this->db->execute_query("UPDATE events SET recruittime = ? WHERE eventid = ?", [$new_finish, (int)$rec_ev["eventid"]]);
                    }
                }
                break;
        }
    }

    private function handle_fortress_recruitment(array $row, int $fid): void
    {
        $sid = (int)$row["soldierid"];
        $s_meta = $this->db->execute_query("SELECT requiredtime, villager FROM soldier_list WHERE id = ?", [$sid])->fetch_assoc();
        if (!$s_meta) {
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [(int)$row["eventid"]]);
            return;
        }

        $weight_lvl = $this->fortress->get_tech_level($fid, TechTypes::TECH_TYPE_WEIGHT);
        $unit_time = EconomyFormulas::calculate_unit_recruit_time((int)$s_meta["requiredtime"], $weight_lvl);
        $elapsed = max(0, time() - (int)$row["buildingtime"]);
        $done = min((int)$row["soldiergoal"], (int)floor($elapsed / $unit_time));

        if ($done > 0) {
            $this->db->execute_query(
                "INSERT INTO guild_fortress_soldiers (fortress_id, soldierid, soldiercount) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE soldiercount = soldiercount + VALUES(soldiercount)",
                [$fid, $sid, $done]
            );
            $vill_cost = $done * (int)$s_meta["villager"];
            $this->db->execute_query("UPDATE guild_fortresses SET villager = GREATEST(0, villager - ?) WHERE id = ?", [$vill_cost, $fid]);
            $this->db->execute_query(
                "UPDATE events SET soldiergoal = soldiergoal - ?, buildingtime = buildingtime + (? * ?) WHERE eventid = ?",
                [$done, $done, $unit_time, (int)$row["eventid"]]
            );
        }

        $rem_goal = (int)($this->db->execute_query("SELECT soldiergoal FROM events WHERE eventid = ?", [(int)$row["eventid"]])->fetch_column() ?? 0);
        if ($rem_goal <= 0) {
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [(int)$row["eventid"]]);
        } else {
            $this->db->execute_query("UPDATE events SET is_processing = 0 WHERE eventid = ?", [(int)$row["eventid"]]);
        }
    }

    private function handle_fortress_upgrade(array $row, int $fid): void
    {
        $to_id = (int)$row["soldierid"];
        $goal = (int)$row["soldiergoal"];
        $base_t = (int)($this->db->execute_query("SELECT requiredtime FROM soldier_list WHERE id = ?", [$to_id])->fetch_column() ?? 60);
        $weight_lvl = $this->fortress->get_tech_level($fid, TechTypes::TECH_TYPE_WEIGHT);
        $unit_time = EconomyFormulas::calculate_unit_recruit_time($base_t, $weight_lvl);
        $elapsed = max(0, time() - (int)$row["buildingtime"]);
        $done = min($goal, (int)floor($elapsed / $unit_time));

        if ($done > 0) {
            $this->db->execute_query(
                "INSERT INTO guild_fortress_soldiers (fortress_id, soldierid, soldiercount) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE soldiercount = soldiercount + VALUES(soldiercount)",
                [$fid, $to_id, $done]
            );
            if ($done < $goal) {
                $this->db->execute_query(
                    "UPDATE events SET soldiergoal = soldiergoal - ?, buildingtime = buildingtime + (? * ?) WHERE eventid = ?",
                    [$done, $done, $unit_time, (int)$row["eventid"]]
                );
            }
        }

        if ($done >= $goal) {
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [(int)$row["eventid"]]);
        } else {
            $this->db->execute_query("UPDATE events SET is_processing = 0 WHERE eventid = ?", [(int)$row["eventid"]]);
        }
    }
}