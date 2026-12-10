<?php
require_once("../includes/ajax_core.php");

$building_id = isset($_GET["bid"]) ? get_int("bid", -1) : null;
$tech_id = isset($_GET["tid"]) ? get_int("tid", -1) : null;
$soldier_id = isset($_GET["sid"]) ? get_int("sid", -1) : null;
$guild_tech_id = isset($_GET["gtid"]) ? get_int("gtid", -1) : null;
$is_fortress = (get_int("fortress") === 1 && $user->get_user_guild_id() > 0);

$row = null;
$current_level_value = 0;
$max_lvl_to_show = 0;
$time_key = "";
$time_icon_type = 0;
$is_soldier = false;
$is_guild_tech = false;

$kingdom = new Kingdom($user->get_current_kingdom());
$fortress_logic = null;
$fortress_data = null;
$fortress_id = 0;

if ($is_fortress) {
    $fortress_logic = new GuildFortress();
    $fortress_data = $fortress_logic->get_by_guild_id($user->get_user_guild_id());
    $fortress_id = ($fortress_data && !empty($fortress_data["is_built"])) ? (int)$fortress_data["id"] : 0;
}

// Get table data
if ($building_id !== null) {
    if (!$is_fortress || GuildFortress::is_building_allowed($building_id)) {
        $row = $db_instance->execute_query("SELECT * FROM building_list WHERE id = ?", [$building_id])->fetch_assoc();
    }

    if ($row) {
        if ($is_fortress) {
            $current_level_value = ($fortress_id > 0) ? $fortress_logic->get_building_level($fortress_id, $building_id) : 0;
        } else {
            $building = $kingdom->fetch_kingdom_building($building_id);
            $current_level_value = $building ? $building->get_building_level() : 0;
        }

        $max_lvl_to_show = Building::get_max_building_level($building_id);
        $time_key = "timetobuild";
        $time_icon_type = ResourceTypes::RESOURCE_TYPE_TIME;
    }
} else if ($tech_id !== null) {
    if (!$is_fortress || GuildFortress::is_tech_allowed($tech_id)) {
        $row = $db_instance->execute_query("SELECT * FROM tech_list WHERE id = ?", [$tech_id])->fetch_assoc();
    }

    if ($row) {
        if ($is_fortress) {
            $current_level_value = ($fortress_id > 0) ? $fortress_logic->get_tech_level($fortress_id, $tech_id) : 0;
        } else {
            $tech = $kingdom->fetch_kingdom_tech($tech_id);
            $current_level_value = $tech ? $tech->get_tech_level() : 0;
        }

        $max_lvl_to_show = ($tech_id === TechTypes::TECH_TYPE_IMPERIAL)
            ? max(0, GLOBAL_SETTLEMENT_MAX - BASE_SETTLEMENT_LIMIT)
            : $row["maxlevel"];
        $time_key = "timetoresearch";
        $time_icon_type = ResourceTypes::RESOURCE_TYPE_RECRUIT_TIME;
    }
} else if ($soldier_id !== null) {
    if (!$is_fortress || GuildFortress::is_soldier_allowed($soldier_id)) {
        $row = $db_instance->execute_query("SELECT * FROM soldier_list WHERE id = ?", [$soldier_id])->fetch_assoc();
    }

    if ($row) {
        $is_soldier = true;
    }
} else if ($guild_tech_id !== null) {
    $row = $db_instance->execute_query("SELECT * FROM guild_tech_list WHERE id = ?", [$guild_tech_id])->fetch_assoc();

    if ($row) {
        $is_guild_tech = true;
        $my_gid = $user->get_user_guild_id();
        $guild_logic = new Guild($user, $my_gid);
        $current_level_value = ($my_gid > 0) ? $guild_logic->get_tech_level($guild_tech_id) : 0;
        $max_lvl_to_show = (int)$row["max_level"];
        $time_key = "base_time";
        $time_icon_type = ResourceTypes::RESOURCE_TYPE_RECRUIT_TIME;
    }
}

// Display logic
if ($row) {
    if ($is_soldier) {
        $is_hero = ($row["id"] == Soldiers::SOLDIER_HERO);
        $is_raider = ($row["id"] == Soldiers::SOLDIER_RAIDER);
        $is_thief = ($row["id"] == Soldiers::SOLDIER_THIEF);
        $is_fortress_unit = !empty($row["is_fortress_only"]);
        $cost_mult = ($is_fortress || $is_fortress_unit) ? FORTRESS_COST_MULTIPLIER : 1;

        $attack_val = (int)($row["attack"] ?? 0);
        $soldier_cat = (int)($row["category"] ?? 0);
        $mining_rate_per_sec = $attack_val * MINE_WORK_RATE_FACTOR;
        $mining_rate_formatted = fdec($mining_rate_per_sec, 3);

        $mining_info_html = "";
        if (!$is_fortress && $attack_val > 0 && $soldier_cat !== SoldierTypes::SOLDIER_TYPE_SPECIAL) {
            $mining_info_html = "
            <div class='tech-info-box' style='margin-top: 15px;'>
                <b>Bergbau-Effizienz:</b><br>
                Arbeitsleistung in Minen: <span class='passed'>$mining_rate_formatted Arbeitspunkte / Sekunde</span>.
            </div>";
        }

        if ($is_fortress_unit) {
            $mining_info_html = "<div class='tech-info-box' style='margin-top: 15px;'>
                <b style='color: var(--link-color);'>Festungs-Elite-Einheit:</b><br>
                Kann ausschließlich in der Kaserne einer fertigen <b>Gildenfestung</b> ausgebildet oder aufgewertet werden.
            </div>";
        } else if ($is_fortress) {
            $mining_info_html = "<div class='tech-info-box' style='margin-top: 15px;'>
                <b style='color: var(--link-color);'>Gildenfestung:</b><br>
                Ausbildungskosten in der Festungskaserne betragen das <b>" . FORTRESS_COST_MULTIPLIER . "-Fache</b> eines regulären Königreichs (Rekrutierungszeit unverändert).
            </div>";
        }

        $chance_info = "";
        if ($soldier_id === Soldiers::SOLDIER_CONQUEROR) {
            $base = BASE_CONQUEST_CHANCE * 100;
            $step = MIN_CONQUEST_CHANCE * 100;
            $max = MAX_CONQUEST_CHANCE * 100;
            $chance_info = "Ein Eroberer hat eine Erfolgschance von <b>$base%</b>. " .
                "Jeder weitere im Trupp erhöht diese um <b>$step%</b> (maximal <b>$max%</b>).";
        } else if ($soldier_id === Soldiers::SOLDIER_SETTLER_WAGON) {
            $res_founded = $db_instance->execute_query(
                "SELECT COUNT(*) FROM kingdoms WHERE userid = ? AND creation_method != " . KingdomCreationTypes::KINGDOM_CREATION_CONQUEST,
                [$user->get_user_id()]
            );
            $curr_founded = (int)$res_founded->fetch_row()[0];

            $res_imp = $db_instance->execute_query(
                "SELECT IFNULL(MAX(t.techlevel), 0) FROM techs t JOIN kingdoms k ON t.kingdomid = k.id WHERE k.userid = ? AND t.techid = ? AND t.techlevel > 0",
                [$user->get_user_id(), TechTypes::TECH_TYPE_IMPERIAL]
            );
            $imp_bonus = (int)$res_imp->fetch_row()[0];
            $limit = min(GLOBAL_SETTLEMENT_MAX, BASE_SETTLEMENT_LIMIT + $imp_bonus);

            $base = BASE_SETTLER_CHANCE * 100;
            $step = SETTLER_CHANCE_STEP * 100;
            $max = MAX_SETTLER_CHANCE * 100;

            $chance_info = "Ein Karren hat eine Erfolgschance von <b>$base%</b>. Jeder weitere erhöht diese um <b>$step%</b> (max. <b>$max%</b>).<br><br>";
            $chance_info .= "<b>Globaler Siedlungs-Status:</b><br>";
            $chance_info .= "Belegte Siedlungs-Slots: <b>$curr_founded / $limit</b><br>";
            $chance_info .= "Aktuelles Limit: <b>$limit</b> (Maximal: " . GLOBAL_SETTLEMENT_MAX . ")<br>";
            $chance_info .= "<i style='opacity: 0.7;'>Eroberte Dörfer zählen nicht gegen dieses Limit.</i>";
        } else if ($soldier_id === Soldiers::SOLDIER_RAM) {
            $siege_lvl = $is_fortress
                ? ($fortress_id > 0 ? $fortress_logic->get_tech_level($fortress_id, TechTypes::TECH_TYPE_SIEGE) : 0)
                : $kingdom->get_kingdom_tech_level(TechTypes::TECH_TYPE_SIEGE);
            $current_ram_dmg = RAM_FLAT_DAMAGE * (1 + ($siege_lvl * SMITHY_SIEGE_BONUS));
            $siege_step_perc = fdec(SMITHY_SIEGE_BONUS * 100);

            $chance_info = "<br>Der Rammbock richtet vor dem Kampf einen Basisschaden von <b>" . fnum(RAM_FLAT_DAMAGE) . " HP</b> pro Einheit an der gegnerischen Mauer an. "
                . "Durch die Schmiede-Verbesserung <i>„Belagerung“</i> steigt dieser Schaden um <b>+$siege_step_perc%</b> pro Stufe.";

            if ($siege_lvl > 0) {
                $chance_info .= "<br><br><b>Aktueller Mauerschaden:</b> <span class='passed'>" . fdec($current_ram_dmg) . " HP / Einheit</span> "
                    . "<small>(Stufe $siege_lvl: +" . fdec($siege_lvl * SMITHY_SIEGE_BONUS * 100) . "%)</small>";
            }
        }

        $active_res = [];
        if ($row["food"] > 0) $active_res["food"] = ResourceTypes::RESOURCE_TYPE_FOOD;
        if ($row["wood"] > 0) $active_res["wood"] = ResourceTypes::RESOURCE_TYPE_WOOD;
        if ($row["stone"] > 0) $active_res["stone"] = ResourceTypes::RESOURCE_TYPE_STONE;
        if ($row["gold"] > 0) $active_res["gold"] = ResourceTypes::RESOURCE_TYPE_GOLD;

        $soldier_icon = "images/icons/" . e($row["icon"] ?? "icon_error") . ".png";

        $view .= "<div class='big-box-container tech-info-page'>
                    <div class='big-box-header tech-info-header'>
                        <img src='$soldier_icon' class='header-icon' alt=''> {$row["soldiername"]}
                    </div> 
                    <div class='big-box-content tech-info-page'>
                        <p style='font-style: italic; margin-top: 0;'>" . e($row["description"]) .
            ($is_raider ? "<br>Der Räuber hat eine Plünderkapazität von maximal " . RAIDER_BASE_CAPACITY . " Ressourcen." : "") .
            ($is_thief ? "<br>Der Dieb hat eine Tragekapazität von maximal " . THIEF_BASE_CAPACITY . " Ressourcen pro Einheit." : "") . " " . $chance_info . "</p>
                        $mining_info_html
                        <table class='table' style='width: 100%;'>
                            <tr>";
        if ($row["attack"] > 0) {
            $view .= "<td class='td-center td-gradient' title='Angriff'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_ATTACK) . "</td>";
        }
        $view .= "<td class='td-center td-gradient' title='Verteidigung'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_DEFENSE) . "</td>";

        if ($row["villager"] > 0) {
            $view .= "<td class='td-center td-gradient' title='Dorfbewohner'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_VILLAGER) . "</td>";
        }

        foreach ($active_res as $res_id) {
            $view .= "<td class='td-center td-gradient'>" . get_resource_icon($res_id) . "</td>";
        }

        $view .= "<td class='td-center td-gradient'>" . ($is_hero ? "Status" : get_resource_icon(ResourceTypes::RESOURCE_TYPE_RECRUIT_TIME)) . "</td>
                </tr>
                <tr>";
        if ($row["attack"] > 0) {
            $view .= "<td class='td-center'>" . fnum($row["attack"]) . "</td>";
        }
        $view .= "<td class='td-center'>" . fnum($row["defense"]) . "</td>";

        if ($row["villager"] > 0) {
            $view .= "<td class='td-center'>{$row["villager"]}</td>";
        }

        foreach ($active_res as $key => $res_id) {
            $view .= "<td class='td-center'>" . fnum((int)$row[$key] * $cost_mult) . "</td>";
        }

        $time_display = $is_hero ? "<i class='passed'>Einzigartig</i>" : convert_sec_to_str($row["requiredtime"]);
        $view .= "<td class='td-center'>$time_display</td>
                     </tr>
                      </table>
                       <p style='font-size: 18px; margin-top: 15px;'>";

        if ($is_hero) {
            $view .= "Helden können nicht ausgebildet werden. Sie werden alle 24 Stunden zufällig an einen Herrscher verteilt.";
        } else if (!$is_fortress) {
            $score_gain = $row["scoregain"];

            if ($score_gain > 0) {
                $view .= "Punktzuwachs pro Einheit: <b class='passed'>" . $score_gain . "</b>";
            }
        }

        $view .= "</p>
                </div>
              </div>";
    } else if ($is_guild_tech) {
        $m = $row["multiplicator"];
        $calc_cost = fn($base, $lvl) => ($base <= 0) ? 0 : (int)round($base * pow($m, $lvl));
        $tech_table_class = ($guild_tech_id === GuildTechTypes::GUILD_TECH_ALLY_TRADE_DISCOUNT
            || $guild_tech_id === GuildTechTypes::GUILD_TECH_ALLY_TRADE_SPEED)
            ? "tech-ally-trade"
            : "";

        $active_res = [];
        $res_fields = [
            "food_cost" => ResourceTypes::RESOURCE_TYPE_FOOD,
            "wood_cost" => ResourceTypes::RESOURCE_TYPE_WOOD,
            "stone_cost" => ResourceTypes::RESOURCE_TYPE_STONE,
            "gold_cost" => ResourceTypes::RESOURCE_TYPE_GOLD,
            "coal_cost" => ResourceTypes::RESOURCE_TYPE_COAL,
            "iron_cost" => ResourceTypes::RESOURCE_TYPE_IRON,
            "sapphire_cost" => ResourceTypes::RESOURCE_TYPE_SAPPHIRE,
            "diamond_cost" => ResourceTypes::RESOURCE_TYPE_DIAMOND
        ];

        foreach ($res_fields as $col => $icon_id) {
            if (($row[$col] ?? 0) > 0) {
                $active_res[$col] = $icon_id;
            }
        }

        $guild_storage_res = [
            "coal" => ["icon" => ResourceTypes::RESOURCE_TYPE_COAL, "base" => GUILD_STORAGE_BASE_COAL],
            "iron" => ["icon" => ResourceTypes::RESOURCE_TYPE_IRON, "base" => GUILD_STORAGE_BASE_IRON],
            "sapphire" => ["icon" => ResourceTypes::RESOURCE_TYPE_SAPPHIRE, "base" => GUILD_STORAGE_BASE_SAPPHIRE],
            "diamond" => ["icon" => ResourceTypes::RESOURCE_TYPE_DIAMOND, "base" => GUILD_STORAGE_BASE_DIAMOND]
        ];

        $res = match ($guild_tech_id) {
            GuildTechTypes::GUILD_TECH_TYPE_STORAGE => ["", "Erhöht die max. Lagerkapazität der Gilden-Schatzkammer"],
            GuildTechTypes::GUILD_TECH_EVENT_GOLD => ["+" . fdec(GUILD_BONUS_EVENT_GOLD_PER_LVL * 100) . "%", "Gold-Belohnung bei Welt-Events"],
            GuildTechTypes::GUILD_TECH_ALLY_TRADE_SPEED => ["-" . fdec(GUILD_BONUS_ALLY_TRADE_SPEED_PER_LVL * 100) . "%", "Laufzeit für Karawanen zu Verbündeten"],
            GuildTechTypes::GUILD_TECH_SUPPORT_CAPACITY => ["+" . fnum(GUILD_BONUS_SUPPORT_CAP_PER_LVL), "zusätzliche Unterstützungstruppen"],
            GuildTechTypes::GUILD_TECH_SUPPORT_SPEED => ["-" . fdec(GUILD_BONUS_SUPPORT_SPEED_PER_LVL * 100) . "%", "Marschzeit für Unterstützungstruppen"],
            GuildTechTypes::GUILD_TECH_MEMBER_LIMIT => ["+" . GUILD_BONUS_MEMBER_LIMIT_PER_LVL, "maximale Gilden-Mitglieder"],
            GuildTechTypes::GUILD_TECH_ALLY_TRADE_DISCOUNT => ["-" . fdec(GUILD_BONUS_ALLY_TRADE_DISCOUNT_PER_LVL * 100) . "%", "Münzkosten für Handel zwischen Verbündeten"],
            default => null
        };

        $guild_tech_bonus_info = "";
        if ($res) {
            $value = $res[0];
            $text = $res[1];

            $formatted_value = !empty($value) ? "<span class='passed'>$value</span> " : "";
            $suffix = ($guild_tech_id === GuildTechTypes::GUILD_TECH_TYPE_STORAGE) ? "." : " pro Stufe.";

            $guild_tech_bonus_info = "<div class='tech-info-box'>";
            $guild_tech_bonus_info .= "<b>Forschungs-Effekt:</b><br>";
            $guild_tech_bonus_info .= "$formatted_value$text$suffix";
            $guild_tech_bonus_info .= "</div>";
        }

        $gt_icon = "images/icons/" . e($row["icon"] ?? "icon_error") . ".png";

        $view .= "<div class='big-box-container tech-info-page'>
                    <div class='big-box-header tech-info-header'>
                        <img src='$gt_icon' class='header-icon' alt=''> " . e($row["name"]) . "
                    </div> 
                    <div class='big-box-content tech-info-page'>
                        <p style='font-style: italic; margin-top: 0;'>
                            " . e($row["description"]) . "
                        </p>
                        $guild_tech_bonus_info
                        <table class='table guild-tech-table $tech_table_class' style='width: 100%;'>
                            <tr>
                                <td class='td-center td-gradient col-gt-level'>Lvl</td>";

        if ($guild_tech_id === GuildTechTypes::GUILD_TECH_TYPE_STORAGE) {
            $view .= "<td class='td-center td-gradient col-gt-capacity'>Kapazität</td>";
        }

        foreach ($active_res as $icon_id) {
            $view .= "<td class='td-center td-gradient col-gt-res'>" . get_resource_icon($icon_id) . "</td>";
        }

        $view .= "<td class='td-center td-gradient col-gt-time'>" . get_resource_icon($time_icon_type) . "</td>
                </tr>";

        for ($i = 0; $i < $max_lvl_to_show; $i++) {
            $style = ($i == $current_level_value) ? "style='background-color: rgba(11, 218, 81, 0.2);'" : "";
            $time_val = convert_sec_to_str((int)round($row[$time_key] * pow($m, $i)));

            $view .= "<tr><td class='td-center' $style>$i &rarr; " . ($i + 1) . "</td>";

            if ($guild_tech_id === GuildTechTypes::GUILD_TECH_TYPE_STORAGE) {
                $target_lvl = $i + 1;
                $cells = "";

                foreach ($guild_storage_res as $info) {
                    $cap = (int)round($info["base"] * pow(GUILD_STORAGE_INC_FACTOR, $target_lvl));

                    $cells .= "<div style='display: flex; align-items: center; justify-content: flex-start; gap: 4px; white-space: nowrap;'>" .
                        get_resource_icon($info["icon"]) . " <span>" . fnum($cap) . "</span>" .
                        "</div>";
                }

                $view .= "<td class='td-center' $style>" .
                    "<div style='display: grid; grid-template-columns: 1fr 1fr; gap: 4px 4px; max-width: 200px; margin: 0 auto;'>" .
                    $cells .
                    "</div>" .
                    "</td>";
            }

            foreach ($active_res as $col => $icon_id) {
                $view .= "<td class='td-center' $style>" . fnum($calc_cost($row[$col], $i)) . "</td>";
            }

            $view .= "<td class='td-center' $style>$time_val</td></tr>";
        }
        $view .= "</table>";
        $view .= "</div></div>";
    } else {
        $m = $row["multiplicator"];
        $cost_mult = $is_fortress ? FORTRESS_COST_MULTIPLIER : 1;
        $calc_cost = ($building_id !== null)
            ? fn(int $base, int $lvl) => Building::calculate_cost($building_id, $base, $lvl, $m) * $cost_mult
            : fn(int $base, int $lvl) => ($base <= 0) ? 0 : (int)round($base * pow($m, $lvl)) * $cost_mult;

        $biome_info = "";
        $is_prod_building = in_array($building_id, [
            BuildingTypes::BUILDING_MILL,
            BuildingTypes::BUILDING_SAWMILL,
            BuildingTypes::BUILDING_STONEMINE,
            BuildingTypes::BUILDING_GOLDMINE
        ]);

        if ($building_id !== null && $is_prod_building) {
            $res_map = [
                BuildingTypes::BUILDING_MILL => ["field" => "foodrate", "base" => BASE_FOOD_GAIN],
                BuildingTypes::BUILDING_SAWMILL => ["field" => "woodrate", "base" => BASE_WOOD_GAIN],
                BuildingTypes::BUILDING_STONEMINE => ["field" => "stonerate", "base" => BASE_STONE_GAIN],
                BuildingTypes::BUILDING_GOLDMINE => ["field" => "goldrate", "base" => BASE_GOLD_GAIN]
            ];

            $config = $res_map[$building_id];
            $ft_res = $db_instance->query("SELECT fieldname, {$config["field"]} as rate FROM field_types");

            $biome_info = "<div class='tech-info-box'>";
            $biome_info .= "<b>Ertrag pro Stunde nach Gelände:</b><br>";

            while ($ft = $ft_res->fetch_assoc()) {
                $biome_info .= e($ft["fieldname"]) . ": <span class='passed'>+" . fnum((int)($config["base"] * $ft["rate"])) . "</span><br>";
            }

            if ($is_fortress) {
                $biome_info .= "<small style='opacity: 0.8; display: block; margin-top: 6px;'>In der Gildenfestung wird der Durchschnitt der 4 Geländefelder unter der Festung berechnet.</small>";
            }

            $biome_info .= "</div>";
        }

        switch ($building_id) {
            case BuildingTypes::BUILDING_ALCHEMY_LAB:
                $w = ALCHEMY_RESOURCE_WEIGHTS;
                $w_food = fdec($w[ResourceTypes::RESOURCE_TYPE_FOOD]);
                $w_wood = fdec($w[ResourceTypes::RESOURCE_TYPE_WOOD]);
                $w_stone = fdec($w[ResourceTypes::RESOURCE_TYPE_STONE]);
                $w_gold = fdec($w[ResourceTypes::RESOURCE_TYPE_GOLD]);

                $biome_info = "<div class='tech-info-box'>";
                $biome_info .= "<b>Kessel-Werte nach Ausbaustufe:</b><br>";
                $biome_info .= "<div style='margin: 5px auto 10px; max-width: fit-content; text-align: left;'>";

                for ($lvl = 1; $lvl <= ALCHEMY_MAX_LEVEL; $lvl++) {
                    $cap = fnum(Alchemy::get_capacity($lvl), true);
                    $spd = fnum(Alchemy::get_speed_per_hour($lvl), true);

                    $biome_info .= "<span class='passed'>Stufe $lvl:</span> Kessel: <b>$cap</b> | Tempo: <b>$spd Res./Std.</b><br>";
                }

                $biome_info .= "</div><b>Ressourcen-Wertigkeiten:</b><br>";
                $biome_info .= "<div style='display: flex; justify-content: center; align-items: center; gap: 15px; flex-wrap: wrap; margin-top: 4px;'>";
                $biome_info .= "<span>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_FOOD) . " <b>$w_food</b></span>";
                $biome_info .= "<span>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_WOOD) . " <b>$w_wood</b></span>";
                $biome_info .= "<span>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_STONE) . " <b>$w_stone</b></span>";
                $biome_info .= "<span>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_GOLD) . " <b>$w_gold</b></span>";
                $biome_info .= "</div>";
                $biome_info .= "</div>";
                break;
            case BuildingTypes::BUILDING_WATCHTOWER:
                $time_bonus = convert_sec_to_str(WATCHTOWER_DETECTION_PER_LEVEL);

                $biome_info = "<div class='tech-info-box'>";
                $biome_info .= "<b>Wachturm-Effekt:</b><br>";
                $biome_info .= "Jede Stufe erhöht die Sichtweite für herannahende Truppen dauerhaft um <span class='passed'>+" . $time_bonus . "</span>.";
                $biome_info .= "</div>";
                break;
            case BuildingTypes::BUILDING_SHRINE:
                $res_aligns = $db_instance->query("SELECT name, required_level, bonus_text, malus_text, base_bonus, base_malus FROM shrine_alignments ORDER BY required_level");

                $biome_info = "<div class='tech-info-box'>";
                $biome_info .= "<b>Freischaltungen nach Stufe:</b>";
                $biome_info .= "<div style='margin: 5px auto 10px; max-width: fit-content; text-align: left;'>";

                while ($sa = $res_aligns->fetch_assoc()) {
                    $b_val = (int)($sa["base_bonus"] * 100);
                    $m_val = (int)($sa["base_malus"] * 100);

                    $biome_info .= "<span class='passed'>Stufe {$sa["required_level"]}:</span> <b>" . e($sa["name"]) . "</b>";
                    $biome_info .= "<small style='opacity:0.8; margin-left: 10px;'>" .
                        "(<span class='passed'>+$b_val% " . e($sa["bonus_text"]) . "</span> / " .
                        "<span class='error'>-$m_val% " . e($sa["malus_text"]) . "</span>)" .
                        "</small><br>";
                }

                $biome_info .= "</div></div>";
                break;
            case BuildingTypes::BUILDING_MARKETPLACE:
                if ($is_fortress) {
                    $biome_info = "<div class='tech-info-box'>";
                    $biome_info .= "<b>Festungs-Marktplatz:</b><br>";
                    $biome_info .= "Handelskapazität pro Angebot: <span class='passed'>+" . fnum(FORTRESS_MARKET_CAPACITY_PER_LEVEL) . "</span> pro Stufe.<br>";
                    $biome_info .= "Tägliche Handelsaktionen: Basis <b>" . FORTRESS_MARKET_DAILY_TRADES_BASE . "</b> + <span class='passed'>+" . FORTRESS_MARKET_TRADES_PER_LEVEL . "</span> pro Stufe.";
                } else {
                    $trade_per_upg = MARKET_TRADES_PER_UPGRADE;
                    $max_mkt_lvl = MARKET_UPGRADE_LIMIT;

                    $biome_info = "<div class='tech-info-box'>";
                    $biome_info .= "<b>Tägliche Handelsaktionen:</b><br>";
                    $biome_info .= "Jede Ausbaustufe eines Marktplatzes (bis max. Stufe $max_mkt_lvl) aller deiner Königreiche 
                        erhöht dein tägliches globales Handelslimit dauerhaft um <span class='passed'>+" . fdec($trade_per_upg) . " Aktionen</span>.<br>";
                }
                $biome_info .= "</div>";
                break;
        }

        $tech_bonus_info = "";
        $res_techs = [
            TechTypes::TECH_TYPE_FOOD_INC => ["name" => "Nahrung", "val" => RESEARCH_FOOD_INC],
            TechTypes::TECH_TYPE_WOOD_INC => ["name" => "Holz", "val" => RESEARCH_WOOD_INC],
            TechTypes::TECH_TYPE_STONE_INC => ["name" => "Stein", "val" => RESEARCH_STONE_INC],
            TechTypes::TECH_TYPE_GOLD_INC => ["name" => "Gold", "val" => RESEARCH_GOLD_INC]
        ];

        if ($tech_id !== null && isset($res_techs[$tech_id])) {
            $t_cfg = $res_techs[$tech_id];
            $tech_bonus_info = "<div class='tech-info-box'>";
            $tech_bonus_info .= "<b>Forschungs-Effekt:</b><br>";
            $tech_bonus_info .= "Jede Stufe erhöht den Basis-Ertrag von {$t_cfg["name"]} dauerhaft um <span class='passed'>+" . fnum($t_cfg["val"]) . "</span> pro Stunde.";
            $tech_bonus_info .= "</div>";
        }

        $active_res = [];
        $res_map = [
            "food" => "foodcost",
            "wood" => 'woodcost',
            "stone" => "stonecost",
            "gold" => "goldcost"
        ];
        $res_icons = [
            ResourceTypes::RESOURCE_TYPE_FOOD,
            ResourceTypes::RESOURCE_TYPE_WOOD,
            ResourceTypes::RESOURCE_TYPE_STONE,
            ResourceTypes::RESOURCE_TYPE_GOLD
        ];

        $idx = 0;
        foreach ($res_map as $key => $db_col) {
            if ($row[$db_col] > 0) $active_res[$key] = $res_icons[$idx];

            $idx++;
        }

        $name = $row["buildingname"] ?? $row["techname"];

        if ($tech_id !== null) {
            $res = match ($tech_id) {
                TechTypes::TECH_TYPE_ARCHITECTURE => [fdec(ARCHITECTURE_TIME_REDUCTION * 100) . "%", "Reduktion der Bauzeit"],
                TechTypes::TECH_TYPE_CARTOGRAPHY => [fdec(CARTOGRAPHY_SPEED_BONUS * 100) . "%", "höhere Marschgeschwindigkeit"],
                TechTypes::TECH_TYPE_MAINTENANCE => [fdec(MAINTENANCE_REPAIR_REDUCTION * 100) . "%", "Reduktion der Reparaturkosten"],
                TechTypes::TECH_TYPE_PLUNDER => [fdec(PLUNDER_CAPACITY_BONUS * 100) . "%", "mehr Beute-Kapazität"],
                TechTypes::TECH_TYPE_ANCESTRAL_RITES => [fdec(SHRINE_TECH_STEP * 100) . "%", "stärkerer Schrein-Effekt"],
                TechTypes::TECH_TYPE_WALL_HP_INC => [fnum($is_fortress ? FORTRESS_WALL_TECH_HP_INC : RESEARCH_WALL_HP_INC), "zusätzliche HP"],
                TechTypes::TECH_TYPE_STORAGE_INC => [fnum($is_fortress ? (RESEARCH_STORAGE_INC * FORTRESS_STORAGE_MULTIPLIER) : RESEARCH_STORAGE_INC), "zusätzliche Kapazität pro Ressource"],
                TechTypes::TECH_TYPE_IMPERIAL => ["", "Ermöglicht die Gründung einer weiteren Siedlung (nur im Hauptkönigreich forschbar)."],
                TechTypes::TECH_TYPE_ARCANE_INTEL => ["", "Erweitert die Informationen herannahender Truppen im Wachturm:<br>" .
                    "<div style='margin: 5px auto 0; max-width: fit-content; text-align: left;'>" .
                    "<span class='passed'>Stufe 1:</span> Anzeige der verbleibenden Ankunftszeit<br>" .
                    "<span class='passed'>Stufe 2:</span> Name & Herkunft des Angreifers<br>" .
                    "<span class='passed'>Stufe 3:</span> Grobe Schätzung der Truppenzahl<br>" .
                    "<span class='passed'>Stufe 4:</span> Exakte Einheitenliste & Anzahl<br>" .
                    "<span class='passed'>Stufe 5:</span> Berechnung der gegnerischen Kampfkraft" .
                    "</div>"
                ],
                TechTypes::TECH_TYPE_BARRACKS_EXPANSION => ["+" . fnum(BARRACKS_EXPANSION_CAPACITY_PER_LEVEL), "Truppenkapazität der Kaserne"],
                TechTypes::TECH_TYPE_SCHOLARSHIP => [fdec(SCHOLARSHIP_RESEARCH_REDUCTION * 100) . "%", "Reduktion der Forschungszeit in der Universität"],

                TechTypes::TECH_TYPE_BLADES => ["+" . SMITHY_INF_ATK_BONUS, "Angriff für Infanterie-Einheiten"],
                TechTypes::TECH_TYPE_SHIELDWALL => ["+" . SMITHY_INF_DEF_BONUS, "Verteidigung für Infanterie-Einheiten"],
                TechTypes::TECH_TYPE_LANCE_RIDING => ["+" . SMITHY_CAV_ATK_BONUS, "Angriff für Kavallerie-Einheiten"],
                TechTypes::TECH_TYPE_CUIRASS => ["+" . SMITHY_CAV_DEF_BONUS, "Verteidigung für Kavallerie-Einheiten"],
                TechTypes::TECH_TYPE_ARROWHEADS => ["+" . SMITHY_ARC_ATK_BONUS, "Angriff für Schützen-Einheiten"],
                TechTypes::TECH_TYPE_DOUBLET => ["+" . SMITHY_ARC_DEF_BONUS, "Verteidigung für Schützen-Einheiten"],
                TechTypes::TECH_TYPE_WEIGHT => [fdec(SMITHY_WEIGHT_REDUCTION * 100) . "%", "Reduktion der Rekrutierungszeit"],
                TechTypes::TECH_TYPE_SIEGE => ["+" . fdec(SMITHY_SIEGE_BONUS * 100) . "%", "zusätzlicher Schaden an Mauern"],
                TechTypes::TECH_TYPE_METALLURGY => [fdec(METALLURGY_RESEARCH_REDUCTION * 100) . "%", "Reduktion der Forschungszeit in der Schmiede"],

                default => null
            };

            if ($res) {
                $value = $res[0];
                $text = $res[1];

                $formatted_value = !empty($value) ? "<span class='passed'>$value</span> " : "";
                $suffix = ($tech_id === TechTypes::TECH_TYPE_ARCANE_INTEL || $tech_id === TechTypes::TECH_TYPE_IMPERIAL) ? "" : " pro Stufe.";

                $tech_bonus_info = "<div class='tech-info-box'>";
                $tech_bonus_info .= "<b>Forschungs-Effekt:</b><br>";
                $tech_bonus_info .= "$formatted_value$text$suffix";
                $tech_bonus_info .= "</div>";
            }
        }

        $is_uni_tech = ($tech_id !== null && (int)($row["origin_building"] ?? 0) === BuildingTypes::BUILDING_UNIVERSITY);
        $is_smithy_tech = ($tech_id !== null && (int)($row["origin_building"] ?? 0) === BuildingTypes::BUILDING_SMITHY);

        $cur_uni_lvl = 0;
        $cur_smithy_lvl = 0;
        $cur_wt_lvl = 0;
        $cur_wall_lvl = 0;
        $cur_barracks_lvl = 0;

        $icon_filename = ($building_id !== null) ? "icon_building$building_id.png" : "icon_tech$tech_id.png";

        $view .= "<div class='big-box-container tech-info-page'>
            <div class='big-box-header tech-info-header'>
                <img src='images/icons/$icon_filename' class='header-icon' alt=''> $name
            </div> 
            <div class='big-box-content tech-info-page'>
                <p style='font-style: italic; margin-top: 0;'>
                    " . e($row["description"]) . "
                </p>
                $biome_info
                $tech_bonus_info
                <table class='table' style='width: 100%;'>
                    <tr>
                        <td class='td-center td-gradient' style='width: 15%;'>Lvl</td>";

        if ($is_uni_tech || $is_smithy_tech) {
            if ($is_fortress) {
                $cur_uni_lvl = ($fortress_id > 0) ? $fortress_logic->get_building_level($fortress_id, BuildingTypes::BUILDING_UNIVERSITY) : 0;
                $cur_smithy_lvl = ($fortress_id > 0) ? $fortress_logic->get_building_level($fortress_id, BuildingTypes::BUILDING_SMITHY) : 0;
                $cur_wt_lvl = ($fortress_id > 0) ? $fortress_logic->get_building_level($fortress_id, BuildingTypes::BUILDING_WATCHTOWER) : 0;
                $cur_wall_lvl = ($fortress_id > 0) ? $fortress_logic->get_building_level($fortress_id, BuildingTypes::BUILDING_WALL) : 0;
                $cur_barracks_lvl = ($fortress_id > 0) ? $fortress_logic->get_building_level($fortress_id, BuildingTypes::BUILDING_BARRACKS) : 0;
            } else {
                $cur_uni_lvl = $kingdom->get_kingdom_building_level(BuildingTypes::BUILDING_UNIVERSITY);
                $cur_smithy_lvl = $kingdom->get_kingdom_building_level(BuildingTypes::BUILDING_SMITHY);
                $cur_wt_lvl = $kingdom->get_kingdom_building_level(BuildingTypes::BUILDING_WATCHTOWER);
                $cur_wall_lvl = $kingdom->get_kingdom_building_level(BuildingTypes::BUILDING_WALL);
                $cur_barracks_lvl = $kingdom->get_kingdom_building_level(BuildingTypes::BUILDING_BARRACKS);
            }

            $uni_icon = "<img src='images/icons/icon_building" . BuildingTypes::BUILDING_UNIVERSITY . ".png' class='ressource-icons' alt='Universität' title='Universität'>";
            $smithy_icon = "<img src='images/icons/icon_building" . BuildingTypes::BUILDING_SMITHY . ".png' class='ressource-icons' alt='Schmiede' title='Schmiede'>";
            $wt_icon = "<img src='images/icons/icon_building" . BuildingTypes::BUILDING_WATCHTOWER . ".png' class='ressource-icons' alt='Wachturm' title='Wachturm'>";
            $wall_icon = "<img src='images/icons/icon_building" . BuildingTypes::BUILDING_WALL . ".png' class='ressource-icons' alt='Mauer' title='Mauer'>";
            $barracks_icon = "<img src='images/icons/icon_building" . BuildingTypes::BUILDING_BARRACKS . ".png' class='ressource-icons' alt='Kaserne' title='Kaserne'>";

            $view .= "<td class='td-center td-gradient' style='width: 15%;'>Gebäude</td>";
        }

        if ($building_id === BuildingTypes::BUILDING_STORAGE) {
            $view .= "<td class='td-center td-gradient'>Kapazität</td>";
        } else if ($building_id === BuildingTypes::BUILDING_WALL) {
            $view .= "<td class='td-center td-gradient' style='width: 22%;'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_HEALTH) . " / " . get_resource_icon(ResourceTypes::RESOURCE_TYPE_DEFENSE) . "</td>";
        }

        foreach ($active_res as $res_id) {
            $view .= "<td class='td-center td-gradient'>" . get_resource_icon($res_id) . "</td>";
        }

        $view .= "<td class='td-center td-gradient' style='width: 30%;'>" . get_resource_icon($time_icon_type) . "</td>
                </tr>";

        for ($i = 0; $i < $max_lvl_to_show; $i++) {
            $target_lvl = $i + 1;
            $style = ($i == $current_level_value) ? "style='background-color: rgba(11, 218, 81, 0.2);'" : "";
            $time_val = convert_sec_to_str((int)round($row[$time_key] * pow($m, $i)));

            $view .= "<tr><td class='td-center' $style>$i &rarr; " . ($i + 1) . "</td>";

            if ($is_uni_tech) {
                $req_uni = Tech::get_required_university_level($tech_id, $target_lvl);
                $p_uni = "req_u_{$tech_id}_$target_lvl";

                $is_current_row = ($i == $current_level_value);
                $uni_lvl_display = $is_current_row
                    ? "<span class='" . ($cur_uni_lvl >= $req_uni ? "passed" : "error") . "'>($req_uni)</span>"
                    : "($req_uni)";

                $req_display = "<span class='popup' id='$p_uni' style='display: flex; align-items: center; gap: 3px;'>$uni_icon $uni_lvl_display<div id='{$p_uni}_box' class='popupbox'>Universität</div></span>";

                $extra_reqs = Tech::get_extra_building_requirements($tech_id, $target_lvl);
                if (isset($extra_reqs[BuildingTypes::BUILDING_WATCHTOWER])) {
                    $req_wt = $extra_reqs[BuildingTypes::BUILDING_WATCHTOWER];
                    $p_wt = "req_wt_{$tech_id}_$target_lvl";
                    $wt_lvl_display = $is_current_row ? "<span class='" . ($cur_wt_lvl >= $req_wt ? "passed" : "error") . "'>($req_wt)</span>" : "($req_wt)";
                    $req_display .= "<span class='popup' id='$p_wt' style='display: flex; align-items: center; gap: 3px;'>$wt_icon $wt_lvl_display<div id='{$p_wt}_box' class='popupbox'>Wachturm</div></span>";
                } else if ($tech_id === TechTypes::TECH_TYPE_MAINTENANCE) {
                    $p_wall = "req_wall_{$tech_id}_$target_lvl";
                    $wall_lvl_display = $is_current_row ? "<span class='" . ($cur_wall_lvl >= 2 ? "passed" : "error") . "'>(2)</span>" : "(2)";
                    $req_display .= "<span class='popup' id='$p_wall' style='display: flex; align-items: center; gap: 3px;'>$wall_icon $wall_lvl_display<div id='{$p_wall}_box' class='popupbox'>Mauer</div></span>";
                } else if (isset($extra_reqs[BuildingTypes::BUILDING_BARRACKS])) {
                    $req_barracks = $extra_reqs[BuildingTypes::BUILDING_BARRACKS];
                    $p_barracks = "req_barracks_{$tech_id}_$target_lvl";
                    $barracks_lvl_display = $is_current_row ? "<span class='" . ($cur_barracks_lvl >= $req_barracks ? "passed" : "error") . "'>($req_barracks)</span>" : "($req_barracks)";
                    $req_display .= "<span class='popup' id='$p_barracks' style='display: flex; align-items: center; gap: 3px;'>$barracks_icon $barracks_lvl_display<div id='{$p_barracks}_box' class='popupbox'>Kaserne</div></span>";
                }

                $view .= "<td class='td-center' $style>
                            <div style='display: flex; align-items: center; justify-content: center; gap: 6px; flex-wrap: wrap;'>
                                $req_display
                            </div>
                          </td>";
            } else if ($is_smithy_tech) {
                $req_sm = Tech::get_required_smithy_level($tech_id, $target_lvl);
                $p_sm = "req_sm_{$tech_id}_$target_lvl";
                $is_current_row = ($i == $current_level_value);

                $sm_lvl_display = $is_current_row
                    ? "<span class='" . ($cur_smithy_lvl >= $req_sm ? "passed" : "error") . "'>($req_sm)</span>"
                    : "($req_sm)";

                $req_display = "<span class='popup' id='$p_sm' style='display: flex; align-items: center; gap: 3px;'>$smithy_icon $sm_lvl_display<div id='{$p_sm}_box' class='popupbox'>Schmiede</div></span>";

                $view .= "<td class='td-center' $style>
                            <div style='display: flex; align-items: center; justify-content: center;'>
                                $req_display
                            </div>
                          </td>";
            }

            if ($building_id === BuildingTypes::BUILDING_STORAGE) {
                $cap = (int)round(STORAGE_STARTING_VALUE * pow(STORAGE_INC_FACTOR, $i))
                    * ($is_fortress ? FORTRESS_STORAGE_MULTIPLIER : 1);
                $view .= "<td class='td-center' $style>" . fnum($cap) . "</td>";
            } else if ($building_id === BuildingTypes::BUILDING_WALL) {
                $wall_hp_per_lvl = $is_fortress ? FORTRESS_WALL_HP_PER_LEVEL : DEFAULT_WALL_HP;
                $w_hp = $target_lvl * $wall_hp_per_lvl;
                $w_def = (int)round($w_hp * WALL_DEF_FACTOR * pow(WALL_DEF_GROWTH, $w_hp / max(1, $wall_hp_per_lvl)));

                $view .= "<td class='td-center' $style>
                            <div style='display: grid; grid-template-columns: 1fr auto 1fr; align-items: baseline; gap: 5px;'>
                                <span style='text-align: right;'>" . fnum($w_hp) . "</span>/<small style='text-align: left;'>" . fnum($w_def) . "</small>
                            </div>
                        </td>";
            }

            foreach ($active_res as $col => $res_id) {
                $view .= "<td class='td-center' $style>" . fnum($calc_cost($row[$col . "cost"], $i)) . "</td>";
            }

            $view .= "<td class='td-center' $style>$time_val</td></tr>";
        }
        $view .= "</table>";

        if (!$is_fortress) {
            $score_val = ($building_id !== null) ? $row["buildingscore"] : $row["techscore"];

            $view .= "<p style='font-size: 18px; margin-top: 15px;'>
                Punktzuwachs pro Stufe: <b class='passed'>$score_val</b>
              </p>";
        }

        $view .= "</div></div>";
    }
} else {
    $view = show_error_box("Nichts zum Anzeigen gefunden!");
}
echo $view;