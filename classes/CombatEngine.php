<?php

class CombatEngine
{
    public static function calculate_pvp(array $attackers, array $defenders, int $wall_bonus = 0, ?float $armor_exp = null): array
    {
        $total_atk_units = 0;
        $total_def_units = 0;
        $total_atk_def = 0;
        $total_def_def = 0;
        $atk_def_pools = SoldierTypes::get_empty_category_map();
        $def_def_pools = SoldierTypes::get_empty_category_map();
        $atk_has_cat = [];
        $def_has_cat = [];

        foreach ($attackers as $u) {
            $cnt = (int)$u["count"];
            if ($cnt <= 0) continue;

            $cat = (int)$u["category"];
            $total_atk_units += $cnt;
            $u_def = $cnt * (int)$u['def'];
            $total_atk_def += $u_def;
            $atk_def_pools[$cat] = ($atk_def_pools[$cat] ?? 0) + $u_def;
            $atk_has_cat[$cat] = true;
        }

        foreach ($defenders as $u) {
            $cnt = (int)$u["count"];
            if ($cnt <= 0) continue;

            $cat = (int)$u["category"];
            $total_def_units += $cnt;
            $u_def = $cnt * (int)$u["def"];
            $total_def_def += $u_def;
            $def_def_pools[$cat] = ($def_def_pools[$cat] ?? 0) + $u_def;
            $def_has_cat[$cat] = true;
        }

        if ($total_atk_units <= 0 || $total_def_units <= 0) {
            return self::empty_result($attackers, $defenders, $total_atk_units, $total_def_units);
        }

        // RPS Logic
        $get_target_cat = fn(int $cat): int => match ($cat) {
            SoldierTypes::SOLDIER_TYPE_INFANTRY => SoldierTypes::SOLDIER_TYPE_CAVALRY,
            SoldierTypes::SOLDIER_TYPE_CAVALRY => SoldierTypes::SOLDIER_TYPE_ARCHERS,
            SoldierTypes::SOLDIER_TYPE_ARCHERS => SoldierTypes::SOLDIER_TYPE_INFANTRY,
            default => -1
        };

        // Damage Distribution
        $distribute = function (array $units, array $enemy_has_cat, array $enemy_def_pools, int $enemy_total_def, int $enemy_wall_bonus = 0) use ($get_target_cat) {
            $targeted_dmg = SoldierTypes::get_empty_category_map();
            $shared_dmg = 0;
            $total_raw_atk = 0;
            $global_focus_share = RPS_TARGET_FOCUS;

            usort($units, function ($a, $b) {
                $a_is_hero = !empty($a["h_lvl"]) || (isset($a["id"]) && str_starts_with((string)$a["id"], "hero"));
                $b_is_hero = !empty($b["h_lvl"]) || (isset($b["id"]) && str_starts_with((string)$b["id"], "hero"));
                return $b_is_hero <=> $a_is_hero;
            });

            $remaining_def_capacity = [];
            foreach ($enemy_def_pools as $cat => $cat_def) {
                $eff_cat_def = (float)$cat_def;

                if ($enemy_wall_bonus > 0 && $enemy_total_def > 0 && $cat_def > 0) {
                    $eff_cat_def += $enemy_wall_bonus * ($cat_def / $enemy_total_def);
                }

                $remaining_def_capacity[$cat] = $eff_cat_def * LETHALITY_PVP;
            }

            foreach ($units as $u) {
                $cnt = (int)$u["count"];
                if ($cnt <= 0) continue;

                $u_atk_sum = $cnt * (int)$u["atk"];
                $total_raw_atk += $u_atk_sum;
                $target_cat = isset($u["target_cat"]) ? (int)$u["target_cat"] : $get_target_cat((int)$u["category"]);
                $unit_rps_bonus = isset($u["rps_bonus"]) ? (float)$u["rps_bonus"] : RPS_BONUS;
                $focus_share = isset($u["target_focus"]) ? (float)$u["target_focus"] : $global_focus_share;
                $default_share = 1.0 - $focus_share;

                if ($target_cat !== -1 && !empty($enemy_has_cat[$target_cat])) {
                    $target_dmg = $u_atk_sum * $focus_share * (1.0 + $unit_rps_bonus);
                    $curr_capacity = $remaining_def_capacity[$target_cat] ?? 0;

                    if ($target_dmg > $curr_capacity && $curr_capacity > 0) {
                        $excess = $target_dmg - $curr_capacity;
                        $targeted_dmg[$target_cat] += $curr_capacity;
                        $remaining_def_capacity[$target_cat] = 0;
                        $shared_dmg += ($excess / (1.0 + $unit_rps_bonus)) + ($u_atk_sum * $default_share);
                    } else if ($curr_capacity <= 0) {
                        $shared_dmg += ($target_dmg / (1.0 + $unit_rps_bonus)) + ($u_atk_sum * $default_share);
                    } else {
                        $targeted_dmg[$target_cat] += $target_dmg;
                        $remaining_def_capacity[$target_cat] -= $target_dmg;
                        $shared_dmg += ($u_atk_sum * $default_share);
                    }
                } else {
                    $shared_dmg += $u_atk_sum;
                }
            }

            $final_incoming = SoldierTypes::get_empty_category_map();
            foreach ($enemy_def_pools as $cat => $cat_def) {
                $final_incoming[$cat] = $targeted_dmg[$cat];

                if ($enemy_total_def > 0 && $cat_def > 0) {
                    $final_incoming[$cat] += $shared_dmg * ($cat_def / $enemy_total_def);
                }
            }

            return ["incoming" => $final_incoming, "raw_atk" => $total_raw_atk];
        };

        $own_offense = $distribute($attackers, $def_has_cat, $def_def_pools, $total_def_def, $wall_bonus);
        $enemy_offense = $distribute($defenders, $atk_has_cat, $atk_def_pools, $total_atk_def, 0);

        // Wall strikes back
        $wall_counter = 0;
        if ($wall_bonus > 0) {
            $wall_counter = $wall_bonus * WALL_COUNTER_DAMAGE_FACTOR;
            foreach ($atk_def_pools as $cat => $cat_def) {
                if ($total_atk_def > 0 && $cat_def > 0) {
                    $enemy_offense["incoming"][$cat] += $wall_counter * ($cat_def / $total_atk_def);
                }
            }
        }

        $effective_counter = $enemy_offense["raw_atk"] + $wall_counter;

        // Damping
        $damping_atk = 1.0;
        $damping_def = 1.0;
        if ($own_offense["raw_atk"] > 0 && $effective_counter > 0) {
            $range = max(0.01, PVP_DAMPING_MAX_RATIO - PVP_DAMPING_THRESHOLD);
            $base_min = 1.0 - PVP_DAMPING_BASE_DISCOUNT;
            $hard_min = 1.0 - PVP_DAMPING_MAX_DISCOUNT;
            $slope = PVP_DAMPING_SLOPE;

            $damping_def *= self::calculate_pvp_damping($effective_counter, $own_offense["raw_atk"], $range, $base_min, $hard_min, $slope);
            $damping_atk *= self::calculate_pvp_damping($own_offense["raw_atk"], $effective_counter, $range, $base_min, $hard_min, $slope);
        }

        // Base Loss Ratios
        $get_loss_ratio = function (float $incoming, int $cat_def, bool $is_def) use ($wall_bonus, $total_def_def, $damping_def, $damping_atk): float {
            if ($cat_def <= 0) return 1.0;

            $eff_def = (float)$cat_def;
            if ($is_def && $total_def_def > 0) {
                $eff_def += $wall_bonus * ($cat_def / $total_def_def);
            }

            $damping = $is_def ? $damping_def : $damping_atk;

            return ($incoming / ($eff_def * LETHALITY_PVP)) * $damping;
        };

        $atk_cat_ratios = [];
        foreach ($atk_def_pools as $c => $c_def) {
            $atk_cat_ratios[$c] = $get_loss_ratio((float)($enemy_offense["incoming"][$c] ?? 0), $c_def, false);
        }

        $def_cat_ratios = [];
        foreach ($def_def_pools as $c => $c_def) {
            $def_cat_ratios[$c] = $get_loss_ratio((float)($own_offense["incoming"][$c] ?? 0), $c_def, true);
        }

        // Armor Modificator
        $avg_atk_def = $total_atk_def / $total_atk_units;
        $avg_def_def = $total_def_def / $total_def_units;
        $exp = ($armor_exp !== null) ? $armor_exp : ARMOR_WEIGHT_EXPONENT;

        [$atk_losses, $total_atk_losses] = self::calculate_unit_losses($attackers, $atk_cat_ratios, $avg_atk_def, $exp);
        [$def_losses, $total_def_losses] = self::calculate_unit_losses($defenders, $def_cat_ratios, $avg_def_def, $exp);

        // Calculate winner
        $atk_survivors = max(0, $total_atk_units - $total_atk_losses);
        $def_survivors = max(0, $total_def_units - $total_def_losses);
        $atk_survivor_ratio = $atk_survivors / $total_atk_units;
        $def_survivor_ratio = $def_survivors / $total_def_units;

        $attacker_won = ($atk_survivors > 0) && (
                ($total_def_losses >= $total_def_units) ||
                ($atk_survivor_ratio > $def_survivor_ratio)
            );

        $defender_won = ($def_survivors > 0) && (
                ($total_atk_losses >= $total_atk_units) ||
                ($def_survivor_ratio > $atk_survivor_ratio)
            );

        return [
            "attacker_losses" => $atk_losses,
            "defender_losses" => $def_losses,
            "total_atk_losses" => $total_atk_losses,
            "total_def_losses" => $total_def_losses,
            "total_atk_units" => $total_atk_units,
            "total_def_units" => $total_def_units,
            "attacker_raw_atk" => (int)round($own_offense["raw_atk"]),
            "defender_def_no_wall" => (int)round($total_def_def),
            "attacker_won" => $attacker_won,
            "defender_won" => $defender_won
        ];
    }

    private static function empty_result(array $attackers, array $defenders, int $total_atk, int $total_def): array
    {
        $atk_losses = [];
        $raw_atk = 0;
        foreach ($attackers as $u) {
            $key = $u["key"] ?? $u["id"];
            $atk_losses[$key] = 0;

            if ($total_atk > 0 && isset($u["count"], $u["atk"])) {
                $raw_atk += ((int)$u["count"] * (int)$u["atk"]);
            }
        }

        $def_losses = [];
        foreach ($defenders as $u) {
            $key = $u["key"] ?? $u["id"];
            $def_losses[$key] = 0;
        }

        return [
            "attacker_losses" => $atk_losses,
            "defender_losses" => $def_losses,
            "total_atk_losses" => 0,
            "total_def_losses" => 0,
            "total_atk_units" => $total_atk,
            "total_def_units" => $total_def,
            "attacker_raw_atk" => $raw_atk,
            "defender_def_no_wall" => 0,
            "attacker_won" => ($total_atk > 0 && $total_def === 0),
            "defender_won" => ($total_def > 0 && $total_atk === 0)
        ];
    }

    private static function calculate_unit_losses(array $units, array $cat_ratios, float $avg_def, float $exp): array
    {
        $losses = [];
        $total_losses = 0;

        foreach ($units as $u) {
            $key = $u["key"] ?? $u["id"];
            $init = (int)$u["count"];
            if ($init <= 0) {
                $losses[$key] = 0;
                continue;
            }

            $base = $cat_ratios[$u["category"]] ?? 0.0;
            $armor = pow($avg_def / max(1, (int)$u["def"]), $exp);
            $ratio = max(0.0, min(1.0, $base * $armor));
            $loss = (int)round($init * $ratio);

            $losses[$key] = $loss;
            $total_losses += $loss;
        }

        return [$losses, $total_losses];
    }

    private static function calculate_pvp_damping(float $opposing_power, float $incoming_power, float $range, float $base_min, float $hard_min, float $slope): float
    {
        if ($incoming_power <= 0 || $opposing_power <= 0) {
            return 1.0;
        }

        $ratio = $opposing_power / $incoming_power;
        if ($ratio <= PVP_DAMPING_THRESHOLD) {
            return 1.0;
        }

        $min_factor = $base_min;
        if ($ratio > PVP_DAMPING_MAX_RATIO) {
            $min_factor = max($hard_min, $base_min - (($ratio - PVP_DAMPING_MAX_RATIO) * $slope));
        }

        $clamped = max(0.0, min(1.0, ($ratio - PVP_DAMPING_THRESHOLD) / $range));
        $raw_damping = pow(1.0 - $clamped, PVP_DAMPING_EXPONENT);

        return max($min_factor, $raw_damping);
    }

    public static function calculate_stealth(
        int  $atk_count,
        int  $def_scouts,
        int  $unit_atk,
        int  $unit_def,
        int  $wt_level,
        ?int $def_unit_atk = null,
        ?int $def_unit_def = null
    ): array
    {
        if ($def_scouts <= 0 || $atk_count <= 0) {
            return [
                "atk_losses" => 0,
                "def_losses" => 0,
                "survivors" => max(0, $atk_count)
            ];
        }

        $unit_def = max(1, $unit_def);
        $d_atk = $def_unit_atk ?? $unit_atk;
        $d_def = max(1, $def_unit_def ?? $unit_def);

        $p_atk_pool = $atk_count * $unit_atk;
        $p_def_pool = $atk_count * $unit_def;

        $e_atk_pool = $def_scouts * ($d_atk + ($wt_level * 0.5));
        $e_def_pool = $def_scouts * ($d_def + $wt_level);

        $range = max(0.01, PVP_DAMPING_MAX_RATIO - PVP_DAMPING_THRESHOLD);
        $base_min = 1.0 - PVP_DAMPING_BASE_DISCOUNT;
        $hard_min = 1.0 - PVP_DAMPING_MAX_DISCOUNT;

        $damping_atk = self::calculate_pvp_damping($p_atk_pool, $e_atk_pool, $range, $base_min, $hard_min, PVP_DAMPING_SLOPE);
        $damping_def = self::calculate_pvp_damping($e_atk_pool, $p_atk_pool, $range, $base_min, $hard_min, PVP_DAMPING_SLOPE);

        $p_loss_ratio = min(1.0, ($e_atk_pool / ($p_def_pool * SCOUT_COMBAT_LETHALITY)) * $damping_atk);
        $e_loss_ratio = min(1.0, ($p_atk_pool / ($e_def_pool * SCOUT_COMBAT_LETHALITY)) * $damping_def);

        $atk_losses = (int)round($atk_count * $p_loss_ratio);
        $def_losses = (int)round($def_scouts * $e_loss_ratio);

        return [
            "atk_losses" => $atk_losses,
            "def_losses" => $def_losses,
            "survivors" => max(0, $atk_count - $atk_losses)
        ];
    }

    public static function calculate_war_shrine_multiplier(
        int   $alignment,
        int   $shrine_level,
        int   $rites_level = 0,
        float $base_bonus = SHRINE_WAR_DEFAULT_BONUS
    ): float
    {
        if ($alignment !== AlignmentTypes::ALIGN_WAR || $shrine_level <= 0) {
            return 1.0;
        }

        $effective_base = ($base_bonus > 0) ? $base_bonus : SHRINE_WAR_DEFAULT_BONUS;
        return 1.0 + $effective_base + ($rites_level * SHRINE_TECH_STEP);
    }

    public static function build_combat_modifiers(array $tech_levels, float $shrine_atk_mult = 1.0): array
    {
        return [
            "shrine_atk_mult" => $shrine_atk_mult,
            "smithy" => [
                SoldierTypes::SOLDIER_TYPE_INFANTRY => [
                    "atk" => (int)($tech_levels[TechTypes::TECH_TYPE_BLADES] ?? 0) * SMITHY_INF_ATK_BONUS,
                    "def" => (int)($tech_levels[TechTypes::TECH_TYPE_SHIELDWALL] ?? 0) * SMITHY_INF_DEF_BONUS,
                ],
                SoldierTypes::SOLDIER_TYPE_CAVALRY => [
                    "atk" => (int)($tech_levels[TechTypes::TECH_TYPE_LANCE_RIDING] ?? 0) * SMITHY_CAV_ATK_BONUS,
                    "def" => (int)($tech_levels[TechTypes::TECH_TYPE_CUIRASS] ?? 0) * SMITHY_CAV_DEF_BONUS,
                ],
                SoldierTypes::SOLDIER_TYPE_ARCHERS => [
                    "atk" => (int)($tech_levels[TechTypes::TECH_TYPE_ARROWHEADS] ?? 0) * SMITHY_ARC_ATK_BONUS,
                    "def" => (int)($tech_levels[TechTypes::TECH_TYPE_DOUBLET] ?? 0) * SMITHY_ARC_DEF_BONUS,
                ],
            ],
        ];
    }

    public static function calculate_unit_stats(int $base_atk, int $base_def, int $category, array $modifiers): array
    {
        $shrine_mult = (float)($modifiers["shrine_atk_mult"] ?? 1.0);
        $smithy_atk = (int)($modifiers["smithy"][$category]["atk"] ?? 0);
        $smithy_def = (int)($modifiers["smithy"][$category]["def"] ?? 0);

        $atk_with_shrine = (int)round($base_atk * $shrine_mult);
        $shrine_atk = $atk_with_shrine - $base_atk;

        return [
            "atk" => $atk_with_shrine + $smithy_atk,
            "def" => $base_def + $smithy_def,
            "smithy_atk" => $smithy_atk,
            "smithy_def" => $smithy_def,
            "shrine_atk" => $shrine_atk,
        ];
    }

    public static function censor_defender_units(array $atk_units, array $def_units): array
    {
        $needed_atk = 0;
        foreach ($atk_units as $u) {
            $count = (int)($u["initial"] ?? 0);
            $def = max(1, (int)($u["def"] ?? 1));
            $needed_atk += (int)ceil($count * $def * LETHALITY_PVP);
        }

        $total_def_atk = 0;
        foreach ($def_units as $u) {
            $total_def_atk += (int)($u["initial"] ?? 0) * max(1, (int)($u["atk"] ?? 1));
        }

        if ($total_def_atk <= $needed_atk) {
            return $def_units;
        }

        $censored = [];
        $accumulated_atk = 0;

        foreach ($def_units as $u) {
            $losses = (int)($u["losses"] ?? 0);

            if ($losses > 0) {
                $u_atk = max(1, (int)($u["atk"] ?? 1));
                $shown_count = min((int)$u["initial"], $losses + 1);
                $censored[$u["id"]] = array_merge($u, [
                    "initial" => $shown_count,
                    "losses" => $losses,
                ]);
                $accumulated_atk += $shown_count * $u_atk;
            }
        }

        foreach ($def_units as $u) {
            if ($accumulated_atk >= $needed_atk) {
                break;
            }

            $u_id = $u["id"];
            $u_atk = max(1, (int)($u["atk"] ?? 1));
            $rem_atk = $needed_atk - $accumulated_atk;
            $units_needed = (int)ceil($rem_atk / $u_atk);

            if (isset($censored[$u_id])) {
                $already_shown = $censored[$u_id]["initial"];
                $available = (int)$u["initial"] - $already_shown;
                $add = min($available, $units_needed);
                $censored[$u_id]["initial"] += $add;
                $accumulated_atk += $add * $u_atk;
            } else {
                $shown_count = min((int)$u["initial"], max(1, $units_needed));
                $censored[$u_id] = array_merge($u, [
                    "initial" => $shown_count,
                    "losses" => 0,
                ]);
                $accumulated_atk += $shown_count * $u_atk;
            }
        }

        return array_values($censored);
    }

    public static function distribute_proportional(array $pools, int $amount): array
    {
        $result = array_fill_keys(array_keys($pools), 0);
        if ($amount <= 0 || empty($pools)) {
            return $result;
        }

        $total_avail = array_sum(array_column($pools, "available"));
        if ($total_avail <= 0) {
            return $result;
        }

        $target = min($amount, $total_avail);
        $remainders = [];
        $assigned = 0;

        foreach ($pools as $idx => $p) {
            $avail = (int)$p["available"];

            if ($avail <= 0) {
                $remainders[$idx] = 0.0;
                continue;
            }

            $exact = $target * ($avail / $total_avail);
            $base = min($avail, (int)floor($exact));
            $result[$idx] = $base;
            $remainders[$idx] = $exact - $base;
            $assigned += $base;
        }

        $left = $target - $assigned;
        if ($left > 0) {
            $indices = array_keys($pools);

            usort($indices, static function ($a, $b) use ($remainders, $pools) {
                $cmp = $remainders[$b] <=> $remainders[$a];
                return ($cmp !== 0) ? $cmp : ((int)$pools[$b]["available"] <=> (int)$pools[$a]["available"]);
            });

            foreach ($indices as $idx) {
                if ($left <= 0) {
                    break;
                }

                $avail = (int)$pools[$idx]["available"] - $result[$idx];
                if ($avail > 0) {
                    $add = min($left, $avail);
                    $result[$idx] += $add;
                    $left -= $add;
                }
            }
        }

        return $result;
    }

    public static function calculate_wall_hp_after_rams(int $wall_before, int $ram_count, int $siege_level): int
    {
        if ($wall_before <= 0) {
            return 0;
        }

        if ($ram_count <= 0) {
            return $wall_before;
        }

        $ram_damage = (int)round(($ram_count * RAM_FLAT_DAMAGE) * (1.0 + ($siege_level * SMITHY_SIEGE_BONUS)));
        return max(0, $wall_before - $ram_damage);
    }

    public static function calculate_wall_hp_after_battle(int   $hp_after_rams, int $wall_level, int $wall_max_hp,
                                                          float $attacker_raw_atk, float $defender_def_no_wall): int
    {
        if ($hp_after_rams <= 0 || $wall_level <= 0) {
            return max(0, $hp_after_rams);
        }

        $wall_absorption = $wall_level * (WALL_ABSORPTION_PER_LEVEL * WALL_ABSORPTION_MULTIPLIER);
        $damage_diff = $attacker_raw_atk - $defender_def_no_wall;
        $effective_damage = max(0, $damage_diff - $wall_absorption);
        $normal_dmg = min(
            $effective_damage * (WALL_EFFECTIVE_DMG_FACTOR * WALL_NORMAL_TROOP_DAMAGE_FACTOR),
            $wall_max_hp * WALL_MAX_NORMAL_DAMAGE_PERCENT
        );
        return max(0, $hp_after_rams - (int)round($normal_dmg));
    }
}