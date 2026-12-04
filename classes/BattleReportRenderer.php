<?php

class BattleReportRenderer
{
    private static ?array $soldier_cache = null;
    private static ?array $monster_cache = null;

    public static function render_vs_grid(
        array  $attacker_units,
        array  $defender_units,
        string $atk_label = "Deine Truppen",
        string $def_label = "Gegner",
        int    $left_wall_def = 0,
        int    $right_wall_def = 0,
        string $def_empty_msg = "<i>Keine Truppen stationiert.</i>"
    ): string
    {
        $atk_column = self::render_side_column($attacker_units, $atk_label, $left_wall_def, "<i>Wir haben keine Truppen!</i>");
        $def_column = self::render_side_column($defender_units, $def_label, $right_wall_def, $def_empty_msg);

        return "
        <div class='battle-vs-wrapper'>
            $atk_column
            <div class='battle-vs-divider'>VS</div>
            $def_column
        </div>";
    }

    private static function render_side_column(array $units, string $label, int $wall_def = 0, string $empty_msg = ""): string
    {
        $sum_atk = 0;
        $sum_def = $wall_def;
        $total_losses = 0;
        $is_fictional = false;
        $cards_html = "";

        if (empty($units)) {
            $cards_html = $empty_msg;
        } else {
            foreach ($units as $u) {
                $initial = (int)($u["initial"] ?? $u["count"] ?? 0);
                $losses = (int)($u["losses"] ?? 0);
                $sum_atk += $initial * (int)($u["atk"] ?? 0);
                $sum_def += $initial * (int)($u["def"] ?? 0);
                $total_losses += $losses;

                if (!empty($u["is_fictional"])) {
                    $is_fictional = true;
                }

                $cards_html .= self::render_unit_card($u);
            }
        }

        $summary_html = "";
        if ($total_losses > 0) {
            $loss_display = fnum($total_losses) . ($is_fictional ? " <small>(fiktiv)</small>" : "");

            $summary_html = "
                <div class='battle-report-losses'>
                    Verluste:
                    <b>$loss_display</b>
                </div>";
        }

        return "
        <div class='battle-column'>
            <div class='report-section-title'>$label</div>
            <div class='battle-strength'>
                <span>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_ATTACK) . " " . fnum($sum_atk) . "</span>
                <span>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_DEFENSE) . " " . fnum($sum_def) . "</span>
            </div>
            $cards_html
            $summary_html
        </div>";
    }

    public static function render_unit_card(
        string|array $name_or_unit,
        int          $initial = 0,
        int          $losses = 0,
        string       $icon_name = "",
        bool         $is_scouting = false
    ): string
    {
        $is_fictional = false;

        if (is_array($name_or_unit)) {
            $u = $name_or_unit;
            self::enrich_unit_data($u);

            $name = $u["name"] ?? "Einheit";
            $initial = (int)($u["initial"] ?? $u["count"] ?? 0);
            $losses = (int)($u["losses"] ?? 0);
            $icon_name = $u["icon"] ?? "icon_error";

            if (isset($u["is_scouting"])) $is_scouting = (bool)$u["is_scouting"];
            if (!empty($u["is_fictional"])) $is_fictional = true;
        } else {
            $name = $name_or_unit;
        }

        $survivors = $is_fictional ? $initial : max(0, $initial - $losses);

        $loss_class = $is_fictional ? "loss-gray" : "loss-red";
        $loss_text = ($losses > 0) ? "<span class='$loss_class'>(-" . fnum($losses, true) . ")</span>" : "";

        $survivor_color = ($survivors > 0) ? "survivor-green" : "loss-red";
        $icon_path = "images/icons/" . ($icon_name ?: "icon_error") . ".png";
        $troop_count_text = "<span style='color: #ccc;'> von " . fnum($initial, true) . "</span>";

        if ($is_scouting) {
            $survivor_color = "";
            $troop_count_text = "";
        }

        return "
        <div class='battle-unit-card'>
            <img src='$icon_path' style='vertical-align: middle;' alt=''>
            <div class='battle-unit-info'>
                <span class='battle-unit-name'>$name</span>
                <span class='battle-unit-count'><small><span class='$survivor_color'>" . fnum($survivors, true) . "</span>$troop_count_text $loss_text</small></span>
            </div>
        </div>";
    }

    private static function enrich_unit_data(array &$unit): void
    {
        $db_instance = Database::get_instance()->get_connection();
        $id = $unit["id"] ?? null;

        if (is_string($id) && str_starts_with($id, 'm')) {
            $m_id = (int)substr($id, 1);

            if (self::$monster_cache === null) {
                $res = $db_instance->query("SELECT id, monster_name, icon FROM monster_list");

                while ($row = $res->fetch_assoc()) {
                    self::$monster_cache[(int)$row["id"]] = $row;
                }
            }

            if (empty($unit["name"]) && isset(self::$monster_cache[$m_id])) {
                $unit["name"] = self::$monster_cache[$m_id]["monster_name"];
            }

            if (empty($unit["icon"]) && isset(self::$monster_cache[$m_id])) {
                $unit["icon"] = self::$monster_cache[$m_id]["icon"];
            }
        } else if (is_string($id) && str_starts_with($id, "hero")) {
            $unit["icon"] = "icon_hero";

            if (empty($unit["name"])) {
                $lvl = $unit["h_lvl"] ?? null;
                $skill_id = $unit["s_id"] ?? null;

                if ($lvl && $skill_id && isset(ARENA_HERO_SKILLS[$skill_id])) {
                    $skill_name = ARENA_HERO_SKILLS[$skill_id]["name"];

                    $unit["name"] = "Held (St. $lvl - $skill_name)";
                } else {
                    $unit["name"] = "Held";
                }
            }
        } else if ($id !== null) {
            $s_id = (int)$id;

            if (self::$soldier_cache === null) {
                $res = $db_instance->query("SELECT id, soldiername, icon FROM soldier_list");

                while ($row = $res->fetch_assoc()) {
                    self::$soldier_cache[(int)$row["id"]] = $row;
                }
            }

            if (empty($unit["name"]) && isset(self::$soldier_cache[$s_id])) {
                $unit["name"] = self::$soldier_cache[$s_id]["soldiername"];
            }

            if (empty($unit["icon"]) && isset(self::$soldier_cache[$s_id])) {
                $unit["icon"] = self::$soldier_cache[$s_id]["icon"];
            }
        }
    }

    public static function render_resource_box(array $res, string $title, string $color_class = "passed",
                                               bool  $is_negative = false): string
    {
        $items = [];
        $is_neg = $is_negative || ($color_class === "error") || str_contains($title, "Gestohlene");
        $sign = $is_neg ? "-" : "";

        $food = $res["food"] ?? $res[ResourceTypes::RESOURCE_TYPE_FOOD] ?? 0;
        $wood = $res["wood"] ?? $res[ResourceTypes::RESOURCE_TYPE_WOOD] ?? 0;
        $stone = $res["stone"] ?? $res[ResourceTypes::RESOURCE_TYPE_STONE] ?? 0;
        $gold = $res["gold"] ?? $res[ResourceTypes::RESOURCE_TYPE_GOLD] ?? 0;

        if ($food > 0) $items[] = get_resource_icon(ResourceTypes::RESOURCE_TYPE_FOOD) . " " . $sign . fnum($food);
        if ($wood > 0) $items[] = get_resource_icon(ResourceTypes::RESOURCE_TYPE_WOOD) . " " . $sign . fnum($wood);
        if ($stone > 0) $items[] = get_resource_icon(ResourceTypes::RESOURCE_TYPE_STONE) . " " . $sign . fnum($stone);
        if ($gold > 0) $items[] = get_resource_icon(ResourceTypes::RESOURCE_TYPE_GOLD) . " " . $sign . fnum($gold);

        if (empty($items)) return "";

        $html = "<div class='battle-column'>";
        $html .= "<div class='report-section-title'>$title</div>";
        $html .= "<div style='display: flex; gap: 20px; justify-content: center; flex-wrap: wrap;'>";

        foreach ($items as $item) {
            $html .= "<div class='$color_class'>$item</div>";
        }
        $html .= "</div></div>";

        return $html;
    }

    public static function render_own_scout_status(int $initial, int $losses, bool $is_shared = false): string {
        $survivors = $initial - $losses;
        $icon_path = "images/icons/icon_scout.png";
        $losses_text = ($losses > 0) ? "<span class='loss-red'>(-$losses)</span>" : "";
        $label = $is_shared ? "Späher" : "Eigene Späher";

        return "<div class='battle-unit-card' style='border-left: 3px solid #3498db; background: rgba(52, 152, 219, 0.2);'>
            <img src='$icon_path' style='width: 24px; height: 24px; vertical-align: middle;' alt=''>
            <div class='battle-unit-info'>
                <span class='battle-unit-name' style='color:#3498db;'>$label</span>
                <span class='battle-unit-count'>$survivors $losses_text</span>
            </div>
        </div>";
    }

    public static function render_outcome_box(string $title, string $main_text, int $wall_before = 0, int $wall_after = 0, string $sub_text = "", string $type = "neutral",
                                              array  $resources = []): string
    {
        $styles = [
            "success" => ["bg" => "rgba(46, 204, 113, 0.2)", "border" => "#2ecc71"],
            "error" => ["bg" => "rgba(231, 76, 60, 0.2)", "border" => "#e74c3c"],
            "neutral" => ["bg" => "rgba(212, 175, 55, 0.1)", "border" => "rgb(165, 124, 0)"],
            "normal" => ["bg" => "rgba(255, 255, 255, 0.05)", "border" => "rgba(212, 175, 55, 0.2)"],
            "support" => ["bg" => "rgba(0, 123, 255, 0.15)", "border" => "#3498db"]
        ];

        $style = $styles[$type] ?? $styles["neutral"];

        $html = "<div class='battle-column' style='background: {$style["bg"]}; border-color: {$style["border"]};'>";
        $html .= "<div class='report-section-title' style='border-color: {$style["border"]};'>" . Messages::wrap_emojis($title) . "</div>";
        $html .= "<div class='report-main-text'>" . Messages::wrap_emojis($main_text) . "</div>";

        if ($wall_before > 0 || $wall_after > 0) {
            $wall_icon = get_resource_icon(ResourceTypes::RESOURCE_TYPE_HEALTH);
            $destroyed = ($wall_after <= 0) ? " <span class='error'>(Zerstört)</span>" : "";
            $html .= "<div>$wall_icon Mauer: " . fnum($wall_before) . " &rarr; " . fnum($wall_after) . "$destroyed</div>";
        }

        if (!empty($resources)) {
            $html .= "<div style='display: flex; gap: 15px; justify-content: center; margin: 7px;'>";

            foreach ($resources as $res_id => $amount) {
                if ($amount > 0) {
                    $html .= "<div>" . get_resource_icon($res_id) . " <span class='passed'>+" . fnum($amount) . "</span></div>";
                }
            }

            $html .= "</div>";
        }

        if (!empty($sub_text)) {
            $html .= "<div class='report-sub-text'>$sub_text</div>";
        }

        $html .= "</div>";

        return $html;
    }

    public static function render_resource_list(array $resources, bool $is_negative = false): string
    {
        if (empty($resources)) {
            return "";
        }

        $color_class = $is_negative ? "error" : "passed";
        $sign = $is_negative ? "-" : "+";
        $items_html = "";

        foreach ($resources as $res_id => $amount) {
            if ($amount > 0) {
                $items_html .= "<div style='display: inline-flex; align-items: center; gap: 4px; white-space: nowrap;'>"
                    . get_resource_icon($res_id) . " <span class='$color_class'>$sign" . fnum($amount) . "</span></div>";
            }
        }

        if (empty($items_html)) {
            return "";
        }

        return "<div style='display: flex; gap: 15px; justify-content: center; flex-wrap: wrap; margin-top: 10px;'>
                    $items_html
                </div>";
    }

    public static function render_scout_intel(array $intel): string
    {
        $html = "<div class='report-section-title'>Gelagerte Ressourcen</div>";
        $html .= self::render_scout_resource_bar($intel["resources"] ?? [], $intel["production"] ?? []);

        // Buildings
        if (!empty($intel["buildings"])) {
            $html .= "<div class='report-section-title' style='margin-top: 10px;'>Identifizierte Gebäude</div>";
            $html .= "<div class='scout-grid'>";

            foreach ($intel["buildings"] as $b) {
                $bid = (int)$b["id"];
                $html .= "<div class='scout-item'><img src='images/icons/icon_building$bid.png' class='ressource-icons' alt=''> <span>" . e($b["name"]) . " (" . (int)$b["level"] . ")</span></div>";
            }

            $html .= "</div>";
        }

        // Troops
        if (!empty($intel["garrison_scouted"]) || !empty($intel["troops"])) {
            $html .= "<div class='report-section-title' style='margin-top: 10px;'>Gegnerische Garnison & Mauer</div>";

            $total_atk = (int)($intel["total_atk"] ?? 0);
            $total_def = (int)($intel["total_def"] ?? 0);

            $w = $intel["wall"] ?? null;
            $has_troops = (!empty($intel["troops"]) || !empty($intel["support_troops"]));
            $wall_def = (int)($w["def"] ?? 0);

            $html .= "<div class='all-troops-sum-stats scout-item' style='flex-wrap: wrap; gap: 15px; border: 1px solid #555; background: rgba(0,0,0,0.4); align-items: flex-start;'>";

            if ($total_atk > 0) {
                $html .= "<span style='display: inline-flex; align-items: center; gap: 5px;'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_ATTACK) . " " . fnum($total_atk, true) . "</span>";
            }

            if ($total_def > 0) {
                $wall_bonus_html = "<div style='display: flex; align-items: center; justify-content: center; gap: 5px;'>";
                $wall_bonus_html .= ($has_troops && $wall_def > 0)
                    ? "<img src='images/icons/icon_building" . BuildingTypes::BUILDING_WALL . ".png' class='ressource-icons' alt=''>
                        <small class='passed' style='font-size: 0.78em;' title='Mauer-Bonus'>+" . fnum($wall_def, true) . "</small>"
                    : "";
                $wall_bonus_html .= "</div>";

                $html .= "
                <span style='display: inline-flex; flex-direction: column; align-items: center;'>
                    <span style='display: inline-flex; align-items: center; gap: 5px;'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_DEFENSE) . " " . fnum($total_def, true) . "</span>
                    $wall_bonus_html
                </span>";
            } else if ($has_troops && $wall_def > 0) {
                $html .= "
                <span style='display: inline-flex; align-items: center; gap: 5px;'>
                    <img src='images/icons/icon_building" . BuildingTypes::BUILDING_WALL . ".png' class='ressource-icons' alt=''>
                    <small class='passed' title='Mauer-Bonus'>+" . fnum($wall_def, true) . "</small>
                </span>";
            }

            if ($w !== null && (int)$w["level"] > 0) {
                $html .= "<span style='display: inline-flex; align-items: center; gap: 5px;'>
                        " . get_resource_icon(ResourceTypes::RESOURCE_TYPE_HEALTH) . "
                        <b>Mauer:</b> " . fnum($w["hp"]) . " / " . fnum($w["max_hp"]) . "</span>";
            }

            $html .= "</div>";

            if (!empty($intel["troops"])) {
                $html .= "<div style='display: flex; flex-wrap: wrap; gap: 5px; justify-content: center;'>";

                foreach ($intel["troops"] as $t) {
                    $html .= self::render_unit_card($t, 0, 0, "", true);
                }

                $html .= "</div>";
            }
        }

        if (!empty($intel["support_troops"])) {
            $html .= "<div class='report-section-title' style='margin-top: 10px;'>Unterstützungstruppen</div>";

            $sup_atk = (int)($intel["support_atk"] ?? 0);
            $sup_def = (int)($intel["support_def"] ?? 0);
            if ($sup_atk > 0 || $sup_def > 0) {
                $html .= "<div class='all-troops-sum-stats' style='flex-wrap: wrap; gap: 15px; border: 1px solid #555; background: rgba(0,0,0,0.4); '>";
                $html .= "<span style='display: inline-flex; align-items: center; gap: 5px;'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_ATTACK) . " " . fnum($sup_atk, true) . "</span>";
                $html .= "<span style='display: inline-flex; align-items: center; gap: 5px;'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_DEFENSE) . " " . fnum($sup_def, true) . "</span>";
                $html .= "</div>";
            }

            $html .= "<div style='display: flex; flex-wrap: wrap; gap: 5px; justify-content: center;'>";

            foreach ($intel["support_troops"] as $st) {
                $html .= self::render_unit_card($st, 0, 0, "", true);
            }

            $html .= "</div>";

            // Total battle power
            $own_atk = (int)($intel["total_atk"] ?? 0);
            $own_def = (int)($intel["total_def"] ?? 0);
            $wall_def_val = (int)($intel["wall"]["def"] ?? 0);

            $combined_atk = $own_atk + $sup_atk;
            $combined_def = $own_def + $sup_def + $wall_def_val;

            if ($combined_atk > 0 || $combined_def > 0) {
                $html .= "<div class='report-section-title'>Gesamtstärke</div>";
                $html .= "<div class='all-troops-sum-stats' style='flex-wrap: wrap; gap: 15px; border: 1px solid #555; background: rgba(0,0,0,0.4);'>";
                $html .= "<span style='display: inline-flex; align-items: center; gap: 5px;'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_ATTACK) . " " . fnum($combined_atk, true) . "</span>";
                $html .= "<span style='display: inline-flex; align-items: center; gap: 5px;'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_DEFENSE) . " " . fnum($combined_def, true) . "</span>";
                $html .= "</div>";
            }
        }

        // Techs
        if (!empty($intel["techs"])) {
            $order = array_flip(Tech::DISPLAY_ORDER);

            $get_group = static function (array $t): int {
                $smithy_ids = [
                    TechTypes::TECH_TYPE_BLADES,
                    TechTypes::TECH_TYPE_SHIELDWALL,
                    TechTypes::TECH_TYPE_LANCE_RIDING,
                    TechTypes::TECH_TYPE_CUIRASS,
                    TechTypes::TECH_TYPE_ARROWHEADS,
                    TechTypes::TECH_TYPE_DOUBLET,
                    TechTypes::TECH_TYPE_WEIGHT,
                    TechTypes::TECH_TYPE_METALLURGY,
                    TechTypes::TECH_TYPE_SIEGE,
                ];

                if (isset($t["origin_building"])) {
                    return ((int)$t["origin_building"] === BuildingTypes::BUILDING_SMITHY) ? 1 : 0;
                }

                return in_array((int)$t["id"], $smithy_ids, true) ? 1 : 0;
            };

            $sorted_techs = $intel["techs"];
            usort($sorted_techs, static function ($a, $b) use ($order, $get_group) {
                $group_cmp = $get_group($a) <=> $get_group($b);
                if ($group_cmp !== 0) {
                    return $group_cmp;
                }

                $lvl_cmp = (int)$b["level"] <=> (int)$a["level"];
                if ($lvl_cmp !== 0) {
                    return $lvl_cmp;
                }

                return ($order[(int)$a["id"]] ?? 9999) <=> ($order[(int)$b["id"]] ?? 9999);
            });

            $html .= "<div class='report-section-title' style='margin-top: 10px;'>Erforschte Technologien</div>";
            $html .= "<div class='scout-grid'>";

            foreach ($sorted_techs as $t) {
                $tid = (int)$t["id"];
                $html .= "<div class='scout-item'><img src='images/icons/icon_tech$tid.png' class='ressource-icons' alt=''> <span>" . e($t["name"]) . " (" . (int)$t["level"] . ")</span></div>";
            }

            $html .= "</div>";
        }

        $sim_units = [];
        foreach (($intel["troops"] ?? []) as $t) {
            $sid = (int)($t["id"] ?? 0);
            $cnt = (int)($t["count"] ?? 0);
            if ($cnt > 0) {
                $sim_units[$sid] = ($sim_units[$sid] ?? 0) + $cnt;
            }
        }
        foreach (($intel["support_troops"] ?? []) as $st) {
            $sid = (int)($st["id"] ?? 0);
            $cnt = (int)($st["count"] ?? 0);
            if ($cnt > 0) {
                $sim_units[$sid] = ($sim_units[$sid] ?? 0) + $cnt;
            }
        }

        if (!empty($sim_units)) {
            $allowed_sim_techs = [
                TechTypes::TECH_TYPE_WALL_HP_INC,
                TechTypes::TECH_TYPE_ANCESTRAL_RITES,
                TechTypes::TECH_TYPE_BLADES,
                TechTypes::TECH_TYPE_SHIELDWALL,
                TechTypes::TECH_TYPE_LANCE_RIDING,
                TechTypes::TECH_TYPE_CUIRASS,
                TechTypes::TECH_TYPE_ARROWHEADS,
                TechTypes::TECH_TYPE_DOUBLET,
            ];
            $sim_techs = [];
            foreach (($intel["techs"] ?? []) as $t) {
                $tid = (int)($t["id"] ?? -1);
                if (in_array($tid, $allowed_sim_techs, true)) {
                    $sim_techs[$tid] = (int)($t["level"] ?? 0);
                }
            }

            $sim_payload = [
                "troops" => $sim_units,
                "wall" => [
                    "lvl" => (int)($intel["wall"]["level"] ?? 0),
                    "hp" => (int)($intel["wall"]["hp"] ?? 0),
                ],
                "techs" => $sim_techs,
            ];
            $encoded = urlencode(json_encode($sim_payload));
            $html .= "<div style='text-align: center; margin-top: 15px;'>
                <a href='warsim.php?import_players=$encoded'>
                    <button type='button'>⚔️ Werte in War Simulator übertragen</button>
                </a>
            </div>";
        }

        return $html;
    }

    public static function render_scout_resource_bar(array $stocks, array $production = []): string
    {
        $html = "";
        $types = [
            "food" => ResourceTypes::RESOURCE_TYPE_FOOD,
            "wood" => ResourceTypes::RESOURCE_TYPE_WOOD,
            "stone" => ResourceTypes::RESOURCE_TYPE_STONE,
            "gold" => ResourceTypes::RESOURCE_TYPE_GOLD,
            "villager" => ResourceTypes::RESOURCE_TYPE_VILLAGER,
            "coal" => ResourceTypes::RESOURCE_TYPE_COAL,
            "iron" => ResourceTypes::RESOURCE_TYPE_IRON,
            "sapphire" => ResourceTypes::RESOURCE_TYPE_SAPPHIRE,
            "diamond" => ResourceTypes::RESOURCE_TYPE_DIAMOND
        ];

        $show_production = !empty($production);

        foreach ($types as $key => $constant) {
            if (!array_key_exists($key, $stocks)) {
                continue;
            }

            $raw_stock = $stocks[$key] ?? 0;

            if (!$show_production && $raw_stock <= 0) {
                continue;
            }

            $s_val = fnum($raw_stock);

            $html .= "<div style='display: flex; flex-direction: column; align-items: center;'>
                    <div class='scout-resource-bar' style='gap: 5px;'>
                        " . get_resource_icon($constant) . " <span>$s_val</span>
                    </div>";

            if ($show_production) {
                $p_val = fnum($production[$key] ?? 0);
                $html .= "<div style='font-size: 0.85em; color: #0BDA51; opacity: 0.9;'>$p_val/h</div>";
            }

            $html .= "</div>";
        }

        if (empty($html)) return "";

        return "<div style='display: flex; justify-content: space-evenly; background: rgba(0,0,0,0.4); padding: 12px 5px; border-radius: 5px; border: 1px solid #555; margin-top: 5px;'>
            $html
        </div>";
    }
}