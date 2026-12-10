<?php
require_once("../includes/ajax_core.php");

$uid = $user->get_user_id();
$current_kid = $user->get_current_kingdom();
$map = new Map($user);

// Load players kingdoms with resources etc.
$kingdoms = $db_instance->execute_query("
    SELECT k.id, k.kingdomname, k.mapx, k.mapy, k.alignment,
           k.food, k.maxfood, k.foodperhour, k.base_food_rate,
           k.wood, k.maxwood, k.woodperhour, k.base_wood_rate,
           k.stone, k.maxstone, k.stoneperhour, k.base_stone_rate,
           k.gold, k.maxgold, k.goldperhour, k.base_gold_rate,
           k.villager, k.maxvillager, k.villagerperhour,
           m.fieldtype, ft.fieldname
    FROM kingdoms k
    LEFT JOIN map m ON m.kingdomid = k.id
    LEFT JOIN field_types ft ON m.fieldtype = ft.fieldid
    WHERE k.userid = ?
    ORDER BY k.created_at, k.id
", [$uid])->fetch_all(MYSQLI_ASSOC);

$k_ids = array_map("intval", array_column($kingdoms, "id"));

// Load boosts
$boosts_by_k = [];
if (!empty($k_ids)) {
    $k_ids_str = implode(",", $k_ids);
    $res_boosts = $db_instance->execute_query("
        SELECT kingdomid, resource_type, boost_amount, ticks_remaining
        FROM kingdom_boosts
        WHERE kingdomid IN ($k_ids_str) AND ticks_remaining > 0
    ");
    while ($b = $res_boosts->fetch_assoc()) {
        $boosts_by_k[(int)$b["kingdomid"]][(int)$b["resource_type"]] = [
                "amount" => (int)$b["boost_amount"],
                "ticks" => (int)$b["ticks_remaining"]
        ];
    }
}

$columns = [
        ResourceTypes::RESOURCE_TYPE_FOOD => ["label" => "Nahrung", "cur" => "food", "max" => "maxfood", "prod" => "foodperhour", "base" => "base_food_rate"],
        ResourceTypes::RESOURCE_TYPE_WOOD => ["label" => "Holz", "cur" => "wood", "max" => "maxwood", "prod" => "woodperhour", "base" => "base_wood_rate"],
        ResourceTypes::RESOURCE_TYPE_STONE => ["label" => "Stein", "cur" => "stone", "max" => "maxstone", "prod" => "stoneperhour", "base" => "base_stone_rate"],
        ResourceTypes::RESOURCE_TYPE_GOLD => ["label" => "Gold", "cur" => "gold", "max" => "maxgold", "prod" => "goldperhour", "base" => "base_gold_rate"],
        ResourceTypes::RESOURCE_TYPE_VILLAGER => ["label" => "Dorfbewohner", "cur" => "villager", "max" => "maxvillager", "prod" => "villagerperhour", "base" => null],
];

$totals = array_map(function () {
    return ["cur" => 0, "max" => 0, "base" => 0, "shrine" => 0, "boost" => 0, "prod" => 0];
}, $columns);

foreach ($kingdoms as $k) {
    $kid = (int)$k["id"];
    $align = (int)$k["alignment"];

    foreach ($columns as $type => $col) {
        $prod_with_shrine = (int)$k[$col["prod"]];
        $has_shrine_col = ($col["base"] !== null && $align !== AlignmentTypes::ALIGN_NONE);
        $base_rate = $has_shrine_col ? (int)$k[$col["base"]] : $prod_with_shrine;
        $shrine_diff = $has_shrine_col ? ($prod_with_shrine - $base_rate) : 0;
        $boost = $boosts_by_k[$kid][$type]["amount"] ?? 0;

        $totals[$type]["cur"] += (int)$k[$col["cur"]];
        $totals[$type]["max"] += (int)$k[$col["max"]];
        $totals[$type]["base"] += $base_rate;
        $totals[$type]["shrine"] += $shrine_diff;
        $totals[$type]["boost"] += $boost;
        $totals[$type]["prod"] += $prod_with_shrine + $boost;
    }
}

$get_status_class = static function (int $cur, int $max): string {
    return ($max > 0 && $cur >= $max) ? "over-limit" : "";
};

$get_prod_class = static function (int $total_prod, int $base_prod): string {
    if ($total_prod > $base_prod) return "passed";
    if ($total_prod < $base_prod) return "error";
    return "";
};

// Helper
$render_res_popup_box = static function (
        string $pop_id,
        int    $type,
        string $label,
        int    $cur,
        int    $max,
        int    $prod,
        int    $base,
        int    $shrine_diff,
        int    $boost,
        ?int   $ticks = null
): string {
    $is_villager = ($type === ResourceTypes::RESOURCE_TYPE_VILLAGER);
    $base_label = $is_villager ? "Basis & Gebäude:" : "Basis & Forschung:";
    $has_breakdown = ($shrine_diff !== 0 || $boost > 0);

    $html = "<div id='{$pop_id}_box' class='popupbox all-res-popupbox'>";
    $html .= "<div class='all-res-popup-title'>" . get_resource_icon($type) . " <b>" . e($label) . "</b></div>";
    $html .= "<div class='all-res-popup-row'><span>Bestand:</span><b>" . fnum($cur, true) . " / " . fnum($max, true) . "</b></div>";
    $html .= "<div class='all-res-popup-row'><span>Ertrag:</span><b>+" . fnum($prod, true) . "/h</b></div>";

    if ($has_breakdown) {
        $html .= "<hr class='all-res-popup-hr'>";
        $html .= "<div class='all-res-popup-row'><span>$base_label</span><span>" . fnum($base, true) . "/h</span></div>";

        if ($shrine_diff > 0) {
            $html .= "<div class='all-res-popup-row passed'><span>Schrein-Bonus:</span><span>+" . fnum($shrine_diff, true) . "/h</span></div>";
        } elseif ($shrine_diff < 0) {
            $html .= "<div class='all-res-popup-row error'><span>Schrein-Malus:</span><span>-" . fnum(abs($shrine_diff), true) . "/h</span></div>";
        }

        if ($boost > 0) {
            $ticks_html = ($ticks !== null) ? " <small>(Noch $ticks Erträge)</small>" : "";
            $html .= "<div class='all-res-popup-row'><span class='passed'>Gebäude-Boost:</span><span><span class='passed'>+" . fnum($boost, true) . "/h</span>$ticks_html</span></div>";
        }
    }

    $html .= "</div>";
    return $html;
};
?>

<div id="modal-title-data" data-title="Ressourcenübersicht" data-width="860px" style="display: none;"></div>

<div class="all-res-wrapper">
    <div class="all-troops-sum-box all-res-sum-box">
        <div class="all-res-sum-grid">
            <?php foreach ($columns as $type => $col):
                $t = $totals[$type];
                $is_villager = ($type === ResourceTypes::RESOURCE_TYPE_VILLAGER);
                $pop_id = "pop_all_res_sum_" . $type;
                $sum_prod_class = $get_prod_class($t["prod"], $t["base"]);
                ?>
                <div class="popup all-res-sum-item <?= $is_villager ? "all-res-sum-villager" : "" ?>"
                     id="<?= $pop_id ?>">
                    <?= get_resource_icon($type) ?>
                    <span class="all-res-sum-values">
                        <b><?= fnum($t["cur"], false, true) ?></b>
                        <span class="all-res-sum-max">/ <?= fnum($t["max"], false, true) ?></span>
                        <span class="all-res-sum-prod <?= $sum_prod_class ?>">(+<?= fnum($t["prod"], false, true) ?>/h)</span>
                    </span>
                    <?= $render_res_popup_box(
                            $pop_id, $type, $col["label"],
                            $t["cur"], $t["max"], $t["prod"],
                            $t["base"], $t["shrine"], $t["boost"]
                    ) ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="all-troops-table all-res-table">
        <table class="table all-res-data-table">
            <colgroup>
                <col class="all-res-col-kingdom">
                <col class="all-res-col-resource">
                <col class="all-res-col-resource">
                <col class="all-res-col-resource">
                <col class="all-res-col-resource">
                <col class="all-res-col-villager">
            </colgroup>
            <thead>
            <tr>
                <td class="td-gradient"><b>Königreich</b></td>
                <?php foreach ($columns as $type => $col): ?>
                    <td class="td-gradient td-center" title="<?= e($col["label"]) ?>">
                        <?= get_resource_icon($type) ?>
                    </td>
                <?php endforeach; ?>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($kingdoms as $k):
                $kid = (int)$k["id"];
                $kx = (int)$k["mapx"];
                $ky = (int)$k["mapy"];
                $field_type = (int)($k["fieldtype"] ?? 0);
                $field_name = $k["fieldname"] ?? "";
                $field_color = $field_type > 0 ? $map->get_field_type_color($field_type) : "";
                ?>
                <tr>
                    <td class="all-res-kingdom-cell">
                        <a href="map.php?startx=<?= $kx ?>&starty=<?= $ky ?>"
                           data-on-click="mapJump" data-x="<?= $kx ?>" data-y="<?= $ky ?>">
                            <b><?= e($k["kingdomname"]) ?></b>
                        </a>
                        <?php if ($field_name !== ""): ?>
                            <div class="all-res-fieldtype">
                                <span class="all-res-fieldtype-dot"
                                      style="background-color: <?= $field_color ?>;"></span>
                                <span><?= e($field_name) ?></span>
                            </div>
                        <?php endif; ?>
                    </td>

                    <?php
                    $align = (int)$k["alignment"];
                    foreach ($columns as $type => $col):
                        $cur = (int)$k[$col["cur"]];
                        $max = (int)$k[$col["max"]];
                        $prod_with_shrine = (int)$k[$col["prod"]];
                        $has_shrine_col = ($col["base"] !== null && $align !== AlignmentTypes::ALIGN_NONE);
                        $base_rate = $has_shrine_col ? (int)$k[$col["base"]] : $prod_with_shrine;
                        $shrine_diff = $has_shrine_col ? ($prod_with_shrine - $base_rate) : 0;
                        $boost = $boosts_by_k[$kid][$type]["amount"] ?? 0;
                        $ticks = $boosts_by_k[$kid][$type]["ticks"] ?? 0;
                        $prod = $prod_with_shrine + $boost;

                        $status_class = $get_status_class($cur, $max);
                        $prod_class = $get_prod_class($prod, $base_rate);
                        $pop_id = "pop_all_res_k_{$kid}_$type";
                        ?>
                        <td class="td-center all-res-val-cell">
                            <div class="popup all-res-cell-popup" id="<?= $pop_id ?>">
                                <div class="all-res-val <?= $status_class ?>">
                                    <?= fnum($cur, false, true) ?>
                                </div>
                                <div class="all-res-sub">
                                    / <?= fnum($max, false, true) ?>
                                </div>
                                <div class="all-res-prod <?= $prod_class ?>">
                                    +<?= fnum($prod, false, true) ?>/h
                                </div>
                                <?= $render_res_popup_box(
                                        $pop_id, $type, $col["label"],
                                        $cur, $max, $prod,
                                        $base_rate, $shrine_diff, $boost,
                                        $boost > 0 ? $ticks : null
                                ) ?>
                            </div>
                        </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>