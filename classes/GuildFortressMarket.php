<?php

class GuildFortressMarket
{
    private mysqli $db;
    private GuildFortress $fortress;

    public function __construct(?GuildFortress $fortress = null)
    {
        $this->db = Database::get_instance()->get_connection();
        $this->fortress = $fortress ?? new GuildFortress();
    }

    public function get_market_capacity(int $fortress_id): int
    {
        return $this->fortress->get_building_level($fortress_id, BuildingTypes::BUILDING_MARKETPLACE) * FORTRESS_MARKET_CAPACITY_PER_LEVEL;
    }

    public function get_daily_trades_info(int $fortress_id): array
    {
        $row = $this->db->execute_query(
            "SELECT daily_trades_count, last_trade_reset FROM guild_fortresses WHERE id = ?",
            [$fortress_id]
        )->fetch_assoc();
        $cur = (int)($row["daily_trades_count"] ?? 0);
        $today_start = strtotime("today midnight");

        if ((int)($row["last_trade_reset"] ?? 0) < $today_start) {
            $cur = 0;
            $this->db->execute_query(
                "UPDATE guild_fortresses SET daily_trades_count = 0, last_trade_reset = ? WHERE id = ?",
                [time(), $fortress_id]
            );
        }

        $mkt_lvl = $this->fortress->get_building_level($fortress_id, BuildingTypes::BUILDING_MARKETPLACE);
        $max = FORTRESS_MARKET_DAILY_TRADES_BASE + ($mkt_lvl * FORTRESS_MARKET_TRADES_PER_LEVEL);
        return [
            "current" => $cur,
            "max" => $max,
            "is_full" => ($cur >= $max),
        ];
    }

    public function cleanup_marketplace(): void
    {
        $now = time();
        $expired = $this->db->execute_query("SELECT offerid FROM guild_fortress_marketplace WHERE expires_at <= ?",
            [$now]
        )->fetch_all(MYSQLI_ASSOC);

        foreach ($expired as $item) {
            $oid = (int)$item["offerid"];
            $notify = null;
            $this->db->begin_transaction();
            try {
                $row = $this->db->execute_query(
                    "SELECT * FROM guild_fortress_marketplace WHERE offerid = ? FOR UPDATE",
                    [$oid]
                )->fetch_assoc();

                if (!$row) {
                    $this->db->commit();
                    continue;
                }

                $this->db->execute_query("DELETE FROM guild_fortress_marketplace WHERE offerid = ?", [$oid]);
                $cost_key = resource_to_cost_key((int)$row["supply"]);
                if ($cost_key !== null) {
                    $this->fortress->refund_costs((int)$row["fortress_id"], [$cost_key => (int)$row["supplyvalue"]]);
                }

                $fees = self::calculate_market_fees(
                    (int)$row["supply"],
                    (int)$row["supplyvalue"],
                    (int)$row["demand"],
                    (int)$row["demandvalue"]
                );
                $loot_notify = [(int)$row["supply"] => (int)$row["supplyvalue"]];
                $ore_to_res_type = [
                    "coal" => ResourceTypes::RESOURCE_TYPE_COAL,
                    "iron" => ResourceTypes::RESOURCE_TYPE_IRON,
                    "sapphire" => ResourceTypes::RESOURCE_TYPE_SAPPHIRE,
                    "diamond" => ResourceTypes::RESOURCE_TYPE_DIAMOND,
                ];

                $guild_obj = new Guild(new User(-1, "System"), (int)$row["guild_id"]);
                foreach ($fees["listing"] as $ore => $amt) {
                    if ($amt > 0) {
                        $actual = $guild_obj->modify_storage_resource($ore, $amt);
                        if ($actual > 0) {
                            $loot_notify[$ore_to_res_type[$ore]] = $actual;
                        }
                    }
                }

                $notify = [
                    "guild_id" => (int)$row["guild_id"],
                    "loot" => $loot_notify,
                ];
                $this->db->commit();
            } catch (Throwable $e) {
                $this->db->rollback();
                Logger::get_instance()->error("GuildFortressMarket::cleanup_marketplace error: " . $e->getMessage());
            }

            if ($notify !== null) {
                new Guild(new User(-1, "System"), $notify["guild_id"])->notify_guild(
                    "fortress_market_offer_expired",
                    ["loot" => $notify["loot"]]
                );
            }
        }
    }

    public function post_market_create(int $fid, int $guild_id, string $redir): array
    {
        $mkt_lvl = $this->fortress->get_building_level($fid, BuildingTypes::BUILDING_MARKETPLACE);
        if ($mkt_lvl <= 0) {
            return ["redirect" => $redir, "error" => "Die Festung besitzt noch keinen Marktplatz!"];
        }

        $supply = post_int("s", -1);
        $demand = post_int("d", -1);
        $raw_sv = str_replace(['.', ','], '', trim(post_str("sv", "0")));
        $raw_dv = str_replace(['.', ','], '', trim(post_str("dv", "0")));
        $sv = ctype_digit($raw_sv) ? (int)$raw_sv : 0;
        $dv = ctype_digit($raw_dv) ? (int)$raw_dv : 0;

        $supply_key = resource_to_cost_key($supply);
        if ($supply_key === null || resource_to_cost_key($demand) === null) {
            return ["redirect" => $redir, "error" => "Ungültige Ressource gewählt!"];
        }

        if ($supply === $demand) {
            return ["redirect" => $redir, "error" => "Angebot und Nachfrage dürfen nicht identisch sein!"];
        }

        if ($sv <= 0 || $dv <= 0) {
            return ["redirect" => $redir, "error" => "Bitte gültige Mengen größer als 0 angeben!"];
        }

        $max_cap = $this->get_market_capacity($fid);
        if ($sv > $max_cap || $dv > $max_cap) {
            return ["redirect" => $redir, "error" => "Der Festungs-Marktplatz erlaubt maximal " . fnum($max_cap, true) . " Ressourcen pro Angebot!"];
        }

        if (($sv / $dv) > (MAX_MARKET_RATIO + 0.01) || ($dv / $sv) > (MAX_MARKET_RATIO + 0.01)) {
            return ["redirect" => $redir, "error" => "Das Handelsverhältnis ist zu extrem (max. 1:" . MAX_MARKET_RATIO . ")!"];
        }

        $this->db->begin_transaction();
        try {
            $this->db->execute_query("SELECT id FROM guild_fortresses WHERE id = ? FOR UPDATE", [$fid]);
            $daily = $this->get_daily_trades_info($fid);
            if ($daily["is_full"]) {
                throw new RuntimeException("Die Festung hat heute bereits alle {$daily["max"]} Handelsaktionen verbraucht!");
            }

            $existing = (int)$this->db->execute_query(
                "SELECT COUNT(*) FROM guild_fortress_marketplace WHERE fortress_id = ?",
                [$fid]
            )->fetch_column();
            if ($existing > 0) {
                throw new RuntimeException("Eure Festung hat bereits ein aktives Angebot am Laufen!");
            }

            $fees = self::calculate_market_fees($supply, $sv, $demand, $dv);
            $listing_fee = $fees["listing"];

            $this->db->execute_query("SELECT id FROM guilds WHERE id = ? FOR UPDATE", [$guild_id]);
            if (!$this->pay_guild_special_ores($guild_id, $listing_fee)) {
                throw new RuntimeException("Nicht genügend Spezialerze in der Gilden-Schatzkammer für die Einstellgebühr!");
            }

            if (!$this->fortress->pay_costs($fid, [$supply_key => $sv])) {
                throw new RuntimeException("Nicht genügend Ressourcen in der Festung vorhanden!");
            }

            $this->db->execute_query(
                "INSERT INTO guild_fortress_marketplace (fortress_id, guild_id, supply, supplyvalue, demand, demandvalue, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)",
                [$fid, $guild_id, $supply, $sv, $demand, $dv, time() + FORTRESS_MARKET_OFFER_DURATION]
            );
            $this->db->execute_query(
                "UPDATE guild_fortresses SET daily_trades_count = daily_trades_count + 1 WHERE id = ?",
                [$fid]
            );
            $this->db->commit();

            Logger::get_instance()->log_game("TRADE", "FORTRESS_OFFER_CREATE", [
                "fortress_id" => $fid,
                "supply_res" => $supply,
                "supply_amount" => $sv,
                "demand_res" => $demand,
                "demand_amount" => $dv,
            ]);

            return ["redirect" => $redir, "success" => "Festungs-Handelsangebot erfolgreich eingestellt!"];
        } catch (RuntimeException $e) {
            $this->db->rollback();
            return ["redirect" => $redir, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            $this->db->rollback();
            Logger::get_instance()->error("Fortress market_create error: " . $e->getMessage());
            return ["redirect" => $redir, "error" => "Interner Fehler beim Einstellen des Angebots."];
        }
    }

    public function post_market_cancel(int $fid, int $guild_id, int $offer_id, string $redir): array
    {
        $this->db->begin_transaction();
        try {
            $this->db->execute_query("SELECT id FROM guild_fortresses WHERE id = ? FOR UPDATE", [$fid]);
            $row = $this->db->execute_query(
                "SELECT * FROM guild_fortress_marketplace WHERE offerid = ? AND fortress_id = ? AND guild_id = ? FOR UPDATE",
                [$offer_id, $fid, $guild_id]
            )->fetch_assoc();
            if (!$row) {
                throw new RuntimeException("Dieses Angebot existiert nicht mehr oder wurde bereits angenommen!");
            }

            $this->db->execute_query("DELETE FROM guild_fortress_marketplace WHERE offerid = ?", [$offer_id]);
            $created_est = (int)$row["expires_at"] - FORTRESS_MARKET_OFFER_DURATION;
            if ($created_est >= strtotime("today midnight")) {
                $this->db->execute_query(
                    "UPDATE guild_fortresses SET daily_trades_count = GREATEST(0, daily_trades_count - 1) WHERE id = ?",
                    [$fid]
                );
            }

            $cost_key = resource_to_cost_key((int)$row["supply"]);
            if ($cost_key !== null) {
                $this->fortress->refund_costs($fid, [$cost_key => (int)$row["supplyvalue"]]);
            }

            $this->db->commit();
            return ["redirect" => $redir, "success" => "Angebot gelöscht. Die Ressourcen wurden der Festung erstattet."];
        } catch (RuntimeException $e) {
            $this->db->rollback();
            return ["redirect" => $redir, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            $this->db->rollback();
            Logger::get_instance()->error("Fortress market_cancel error: " . $e->getMessage());
            return ["redirect" => $redir, "error" => "Fehler beim Löschen des Angebots."];
        }
    }

    public function post_market_accept(User $actor, int $buyer_fid, int $buyer_gid, int $offer_id, string $redir): array
    {
        if ($this->fortress->get_building_level($buyer_fid, BuildingTypes::BUILDING_MARKETPLACE) <= 0) {
            return ["redirect" => $redir, "error" => "Deine Festung besitzt keinen Marktplatz!"];
        }

        $now = time();
        $this->db->begin_transaction();
        try {
            $offer = $this->db->execute_query(
                "SELECT m.*, gf.mapx AS seller_x, gf.mapy AS seller_y, gf.name AS seller_name, g.founder_id AS seller_founder_id
                 FROM guild_fortress_marketplace m
                 JOIN guild_fortresses gf ON gf.id = m.fortress_id
                 JOIN guilds g ON g.id = m.guild_id
                 WHERE m.offerid = ? FOR UPDATE",
                [$offer_id]
            )->fetch_assoc();
            if (!$offer) {
                throw new RuntimeException("Dieses Angebot existiert nicht mehr oder wurde bereits angenommen!");
            }

            $seller_fid = (int)$offer["fortress_id"];
            $seller_gid = (int)$offer["guild_id"];
            if ($seller_fid === $buyer_fid || $seller_gid === $buyer_gid) {
                throw new RuntimeException("Du kannst dein eigenes Festungs-Angebot nicht annehmen!");
            }

            $buyer_f = $this->db->execute_query(
                "SELECT gf.*, g.tag AS guild_tag, g.name AS guild_name
                 FROM guild_fortresses gf
                 JOIN guilds g ON g.id = gf.guild_id
                 WHERE gf.id = ? FOR UPDATE",
                [$buyer_fid]
            )->fetch_assoc();
            if (!$buyer_f) {
                throw new RuntimeException("Festung nicht gefunden.");
            }

            $daily = $this->get_daily_trades_info($buyer_fid);
            if ($daily["is_full"]) {
                throw new RuntimeException("Die Festung hat heute bereits alle {$daily["max"]} Handelsaktionen verbraucht!");
            }

            $supply = (int)$offer["supply"];
            $supply_val = (int)$offer["supplyvalue"];
            $demand = (int)$offer["demand"];
            $demand_val = (int)$offer["demandvalue"];
            $demand_key = resource_to_cost_key($demand);
            if ($demand_key === null) {
                throw new RuntimeException("Ungültige Handelsressource!");
            }

            $fees = self::calculate_market_fees($supply, $supply_val, $demand, $demand_val);
            $buyer_fee = $fees["buyer"];

            $this->db->execute_query("SELECT id FROM guilds WHERE id = ? FOR UPDATE", [$buyer_gid]);
            if (!$this->pay_guild_special_ores($buyer_gid, $buyer_fee)) {
                throw new RuntimeException("Nicht genügend Spezialerze in der Gilden-Schatzkammer für die Handelsgebühr!");
            }

            if (!$this->fortress->pay_costs($buyer_fid, [$demand_key => $demand_val])) {
                throw new RuntimeException("Nicht genügend Ressourcen in der Festung vorhanden!");
            }

            $this->db->execute_query("DELETE FROM guild_fortress_marketplace WHERE offerid = ?", [$offer_id]);

            $map = new Map($actor);
            $bx = (int)$buyer_f["mapx"];
            $by = (int)$buyer_f["mapy"];
            $sx = (int)$offer["seller_x"];
            $sy = (int)$offer["seller_y"];
            $buyer_sec = $map->get_fortress_caravan_time($sx, $sy, $bx, $by, $buyer_fid);
            $seller_sec = $map->get_fortress_caravan_time($bx, $by, $sx, $sy, $seller_fid);

            $make_loot = static fn(int $res_type, int $val): array => [
                $res_type === ResourceTypes::RESOURCE_TYPE_FOOD ? $val : 0,
                $res_type === ResourceTypes::RESOURCE_TYPE_WOOD ? $val : 0,
                $res_type === ResourceTypes::RESOURCE_TYPE_STONE ? $val : 0,
                $res_type === ResourceTypes::RESOURCE_TYPE_GOLD ? $val : 0,
            ];

            // Send to buyer fortress
            [$bf, $bw, $bs, $bg] = $make_loot($supply, $supply_val);
            $this->db->execute_query(
                "INSERT INTO events (actionid, userid, kingdomid, guild_id, source_fortress_id, targetid, targetx, targety, buildingtime, arrivaltime, buildingname, loot_food, loot_wood, loot_stone, loot_gold)
                 VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    ActionTypes::ACTION_FORTRESS_RECEIVE_RESOURCES,
                    $actor->get_user_id(),
                    $buyer_gid,
                    $seller_fid,
                    $buyer_fid,
                    $bx, $by,
                    $now, $now + $buyer_sec,
                    TransportTypes::TRANSPORT_TYPE_FORTRESS_TRADE,
                    $bf, $bw, $bs, $bg
                ]
            );

            // Send to seller fortress
            [$sf, $sw, $ss, $sg] = $make_loot($demand, $demand_val);
            $this->db->execute_query(
                "INSERT INTO events (actionid, userid, kingdomid, guild_id, source_fortress_id, targetid, targetx, targety, buildingtime, arrivaltime, buildingname, loot_food, loot_wood, loot_stone, loot_gold)
                 VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    ActionTypes::ACTION_FORTRESS_RECEIVE_RESOURCES,
                    (int)$offer["seller_founder_id"],
                    $seller_gid,
                    $buyer_fid,
                    $seller_fid,
                    $sx, $sy,
                    $now, $now + $seller_sec,
                    TransportTypes::TRANSPORT_TYPE_FORTRESS_TRADE,
                    $sf, $sw, $ss, $sg
                ]
            );

            $this->db->execute_query(
                "UPDATE guild_fortresses SET daily_trades_count = daily_trades_count + 1 WHERE id = ?",
                [$buyer_fid]
            );
            $this->db->commit();

            new Guild(new User(-1, "System"), $seller_gid)->notify_guild("fortress_trade_accepted", [
                "buyer_tag" => $buyer_f["guild_tag"],
                "buyer_name" => $buyer_f["name"],
                "arrival_time" => $seller_sec,
                "loot" => [$demand => $demand_val],
            ]);

            Logger::get_instance()->log_game("TRADE", "FORTRESS_OFFER_ACCEPT", [
                "offer_id" => $offer_id,
                "fortress_id" => $buyer_fid,
                "resource" => $supply,
                "amount" => $supply_val,
                "cost_res" => $demand,
                "cost_amount" => $demand_val,
            ]);

            return ["redirect" => $redir, "success" => "Festungs-Handel akzeptiert! Karawane trifft in " . convert_sec_to_str($buyer_sec) . " ein."];
        } catch (RuntimeException $e) {
            $this->db->rollback();
            return ["redirect" => $redir, "error" => $e->getMessage()];
        } catch (Throwable $e) {
            $this->db->rollback();
            Logger::get_instance()->error("Fortress market_accept error: " . $e->getMessage());
            return ["redirect" => $redir, "error" => "Interner Fehler beim Annehmen des Angebots."];
        }
    }

    public function handle_resource_delivery(array $row): void
    {
        $event_id = (int)$row["eventid"];
        $target_fid = (int)$row["targetid"];
        $now = time();

        $fortress = $this->db->execute_query(
            "SELECT * FROM guild_fortresses WHERE id = ? AND is_built = 1 FOR UPDATE",
            [$target_fid]
        )->fetch_assoc();

        if ($row["source_fortress_id"] === null && !empty($row["kingdomid"])) {
            $sender_uid = (int)$row["userid"];
            $sender_gid = (int)($this->db->execute_query("SELECT guildid FROM users WHERE id = ?", [$sender_uid])->fetch_column() ?? -1);

            if (!$fortress || $sender_gid !== (int)$fortress["guild_id"]) {
                $dur = max(30, (int)$row["arrivaltime"] - (int)$row["buildingtime"]);
                $this->db->execute_query(
                    "UPDATE events
                     SET actionid = ?, guild_id = NULL, targetid = -1, arrivaltime = ?, buildingtime = ?, buildingname = ?, is_processing = 0
                     WHERE eventid = ?",
                    [ActionTypes::ACTION_RETURN_RESOURCES, $now + $dur, $now, TransportTypes::TRANSPORT_TYPE_TRADE_RETURN, $event_id]
                );
                return;
            }
        } else if (!$fortress) {
            $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);
            return;
        }

        $lf = (int)$row["loot_food"];
        $lw = (int)$row["loot_wood"];
        $ls = (int)$row["loot_stone"];
        $lg = (int)$row["loot_gold"];

        $this->fortress->refund_costs($target_fid, [
            "cost_food" => $lf,
            "cost_wood" => $lw,
            "cost_stone" => $ls,
            "cost_gold" => $lg,
        ]);
        $this->db->execute_query("DELETE FROM events WHERE eventid = ?", [$event_id]);

        $loot = [];
        if ($lf > 0) $loot[ResourceTypes::RESOURCE_TYPE_FOOD] = $lf;
        if ($lw > 0) $loot[ResourceTypes::RESOURCE_TYPE_WOOD] = $lw;
        if ($ls > 0) $loot[ResourceTypes::RESOURCE_TYPE_STONE] = $ls;
        if ($lg > 0) $loot[ResourceTypes::RESOURCE_TYPE_GOLD] = $lg;

        if (!empty($loot)) {
            $is_member_delivery = ($row["source_fortress_id"] === null && !empty($row["kingdomid"]));

            if ($is_member_delivery) {
                $sender_name = $this->db->execute_query("SELECT username FROM users WHERE id = ?", [(int)$row["userid"]])->fetch_column() ?: "Ein Mitglied";

                Messages::send_server_message((int)$row["userid"], (string)$sender_name, MessageCategories::CATEGORY_TRADE, [
                    "template" => "fortress_resource_delivered",
                    "fortress_name" => $fortress["name"],
                    "sender_name" => $sender_name,
                    "is_member_delivery" => true,
                    "loot" => $loot,
                ]);
            } else {
                new Guild(new User(-1, "System"), (int)$fortress["guild_id"])->notify_guild("fortress_resource_delivered", [
                    "fortress_name" => $fortress["name"],
                    "is_member_delivery" => false,
                    "loot" => $loot,
                ]);
            }
        }
    }

    public static function calculate_market_fees(int $supply, int $supply_val, int $demand, int $demand_val): array
    {
        $ores = ["coal", "iron", "sapphire", "diamond"];
        $s_cfg = FORTRESS_MARKET_ORE_FEES[$supply] ?? [];
        $d_cfg = FORTRESS_MARKET_ORE_FEES[$demand] ?? [];
        $step = max(1, FORTRESS_MARKET_FEE_STEP);

        $buyer = [];
        $listing = [];
        foreach ($ores as $ore) {
            $s_rate = (float)($s_cfg[$ore] ?? 0);
            $d_rate = (float)($d_cfg[$ore] ?? 0);
            $s_fee = ($s_rate > 0 && $supply_val > 0) ? max(1, (int)ceil(($supply_val / $step) * $s_rate)) : 0;
            $d_fee = ($d_rate > 0 && $demand_val > 0) ? max(1, (int)ceil(($demand_val / $step) * $d_rate)) : 0;
            $b_fee = max($s_fee, $d_fee);
            $buyer[$ore] = $b_fee;
            $listing[$ore] = ($b_fee > 0) ? max(1, (int)ceil($b_fee * FORTRESS_MARKET_LISTING_FEE_MULT)) : 0;
        }

        return [
            "buyer" => $buyer,
            "listing" => $listing,
        ];
    }

    private function pay_guild_special_ores(int $guild_id, array $ores): bool
    {
        $c = max(0, (int)($ores["coal"] ?? 0));
        $i = max(0, (int)($ores["iron"] ?? 0));
        $s = max(0, (int)($ores["sapphire"] ?? 0));
        $d = max(0, (int)($ores["diamond"] ?? 0));
        if ($c === 0 && $i === 0 && $s === 0 && $d === 0) {
            return true;
        }
        $this->db->execute_query(
            "UPDATE guilds
             SET coal = coal - ?, iron = iron - ?, sapphire = sapphire - ?, diamond = diamond - ?
             WHERE id = ? AND coal >= ? AND iron >= ? AND sapphire >= ? AND diamond >= ?",
            [$c, $i, $s, $d, $guild_id, $c, $i, $s, $d]
        );
        return $this->db->affected_rows === 1;
    }
}