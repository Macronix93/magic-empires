<?php

class EconomyFormulas
{
    public static function calculate_shrine_effect(float $base_value, int $shrine_level, int $rites_level): float
    {
        if ($shrine_level <= 0) {
            return 0.0;
        }
        return $base_value + ($rites_level * SHRINE_TECH_STEP);
    }

    public static function calculate_production(float $base_food, float $base_wood, float $base_stone, float $base_gold,
                                                int   $alignment, float $bonus, float $malus): array
    {
        $food_ph = $base_food;
        $wood_ph = $base_wood;
        $stone_ph = $base_stone;
        $gold_ph = $base_gold;

        if ($alignment === AlignmentTypes::ALIGN_WAR) {
            $gold_ph *= (1.0 - $malus);
        } else if ($alignment === AlignmentTypes::ALIGN_IDOL) {
            $gold_ph *= (1.0 + $bonus);
            $food_ph *= (1.0 - $malus);
            $wood_ph *= (1.0 - $malus);
        } else if ($alignment === AlignmentTypes::ALIGN_NATURE) {
            $food_ph *= (1.0 + $bonus);
            $wood_ph *= (1.0 + $bonus);
            $stone_ph *= (1.0 - $malus);
        }

        return [
            "food" => (int)round($food_ph),
            "wood" => (int)round($wood_ph),
            "stone" => (int)round($stone_ph),
            "gold" => (int)round($gold_ph),
        ];
    }

    public static function calculate_storage_capacity(int $storage_level, int $tech_level, int $multiplier = 1): int
    {
        $lvl = max(1, $storage_level);
        return ((int)round(STORAGE_STARTING_VALUE * pow(STORAGE_INC_FACTOR, $lvl - 1))
                + ($tech_level * RESEARCH_STORAGE_INC)) * $multiplier;
    }

    public static function calculate_troop_limit(int $barracks_level, int $expansion_level): int
    {
        if ($barracks_level <= 0) {
            return TROOP_LIMIT_BASE;
        }
        $base = (int)(TROOP_LIMIT_BASE + TROOP_LIMIT_FACTOR * pow($barracks_level, TROOP_LIMIT_EXPONENT));
        return $base + ($expansion_level * BARRACKS_EXPANSION_CAPACITY_PER_LEVEL);
    }

    public static function calculate_wall_max_hp(int $wall_level, int $tech_level, int $hp_per_level = DEFAULT_WALL_HP,
                                                 int $tech_hp_inc = RESEARCH_WALL_HP_INC): int
    {
        return ($hp_per_level * $wall_level) + ($tech_level * $tech_hp_inc);
    }

    public static function calculate_wall_defense(int $wall_hp, int $wall_level = 1, int $hp_per_level = DEFAULT_WALL_HP): int
    {
        if ($wall_hp <= 0 || $wall_level <= 0) {
            return 0;
        }
        return (int)round($wall_hp * WALL_DEF_FACTOR * pow(WALL_DEF_GROWTH, $wall_hp / max(1, $hp_per_level)));
    }

    public static function calculate_estate_upgrade(int $new_level): array
    {
        return [
            "max_villager_inc" => (int)round(ESTATE_VILLAGER_BASE_INC + pow($new_level, 1.25) * ESTATE_VILLAGER_BASE_STEP),
            "growth_inc" => ($new_level % ESTATE_VILLAGER_GROWTH_STEP === 0) ? 1 : 0,
        ];
    }

    public static function calculate_march_speed_multiplier(int $cartography_level): float
    {
        return (float)max(0.1, 1.0 - ($cartography_level * CARTOGRAPHY_SPEED_BONUS));
    }

    public static function calculate_construction_time_multiplier(int $architecture_level): float
    {
        return (float)max(0.5, 1.0 - ($architecture_level * ARCHITECTURE_TIME_REDUCTION));
    }

    public static function calculate_repair_cost_multiplier(int $maintenance_level): float
    {
        return (float)max(0.3, 1.0 - ($maintenance_level * MAINTENANCE_REPAIR_REDUCTION));
    }

    public static function calculate_unit_recruit_time(int $base_time, int $weight_level): int
    {
        return max(1, (int)round($base_time * (1.0 - ($weight_level * SMITHY_WEIGHT_REDUCTION))));
    }

    public static function calculate_work_progress(float $work_done, float $work_total, float $current_atk, float $rate_factor,
                                                   float $min_duration_seconds, ?float $max_duration_seconds = null, int $last_update = 0,
                                                   ?int  $now = null): array
    {
        $now = $now ?? time();
        $work_total = max(1.0, $work_total);
        $work_done = max(0.0, $work_done);
        $elapsed = ($last_update > 0) ? max(0, $now - $last_update) : 0;

        $max_rate = $work_total / $min_duration_seconds;
        if ($current_atk > 0) {
            $effective_rate = min($current_atk * $rate_factor, $max_rate);
            if ($max_duration_seconds !== null && $max_duration_seconds > 0) {
                $min_rate = $work_total / $max_duration_seconds;
                $effective_rate = max($min_rate, $effective_rate);
            }
        } else {
            $effective_rate = 0.0;
        }

        $work_delta = 0.0;
        if ($elapsed > 0 && $effective_rate > 0) {
            $work_delta = min($effective_rate * $elapsed, max(0.0, $work_total - $work_done));
            $work_done = min($work_total, $work_done + $work_delta);
        }

        $progress_ratio = min(1.0, $work_done / $work_total);
        $rem_work = max(0.0, $work_total - $work_done);
        $est_seconds = ($effective_rate > 0) ? (int)ceil($rem_work / $effective_rate) : 0;

        return [
            "elapsed" => $elapsed,
            "effective_rate" => $effective_rate,
            "work_delta" => $work_delta,
            "work_done" => $work_done,
            "work_total" => $work_total,
            "progress_ratio" => $progress_ratio,
            "rem_work" => $rem_work,
            "est_seconds" => $est_seconds,
            "is_completed" => ($work_done >= $work_total),
        ];
    }
}