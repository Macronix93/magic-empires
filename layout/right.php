<div class="box-container left-right-container" id="ressource-box">
    <div class="box-header">Königreich-Info</div>
    <div class="box-content" style="padding: 10px; background-color: var(--box-content-color);">
        <?php
        if (!isset($kingdom) || !$kingdom instanceof Kingdom || $kingdom->get_kingdom_id() !== $user->get_current_kingdom()) {
            $kingdom = new Kingdom($user->get_current_kingdom());
        }

        $active_boosts = $kingdom->get_active_boosts(); // Get active resource boosts
        $current_align = $kingdom->get_kingdom_alignment();
        $shrine_mod = $kingdom->get_shrine_modifier();
        $shrine_malus = $kingdom->get_shrine_malus();

        $resource_config = [
                ResourceTypes::RESOURCE_TYPE_FOOD => [
                        "icon" => ResourceTypes::RESOURCE_TYPE_FOOD,
                        "val" => $kingdom->get_kingdom_food(), "max" => $kingdom->get_kingdom_max_food(),
                        "base_prod" => $kingdom->get_base_food_rate(),
                        "total_prod_with_shrine" => $kingdom->get_kingdom_food_per_hour()
                ],
                ResourceTypes::RESOURCE_TYPE_WOOD => [
                        "icon" => ResourceTypes::RESOURCE_TYPE_WOOD,
                        "val" => $kingdom->get_kingdom_wood(), "max" => $kingdom->get_kingdom_max_wood(),
                        "base_prod" => $kingdom->get_base_wood_rate(),
                        "total_prod_with_shrine" => $kingdom->get_kingdom_wood_per_hour()
                ],
                ResourceTypes::RESOURCE_TYPE_STONE => [
                        "icon" => ResourceTypes::RESOURCE_TYPE_STONE,
                        "val" => $kingdom->get_kingdom_stone(), "max" => $kingdom->get_kingdom_max_stone(),
                        "base_prod" => $kingdom->get_base_stone_rate(),
                        "total_prod_with_shrine" => $kingdom->get_kingdom_stone_per_hour()
                ],
                ResourceTypes::RESOURCE_TYPE_GOLD => [
                        "icon" => ResourceTypes::RESOURCE_TYPE_GOLD,
                        "val" => $kingdom->get_kingdom_gold(), "max" => $kingdom->get_kingdom_max_gold(),
                        "base_prod" => $kingdom->get_base_gold_rate(),
                        "total_prod_with_shrine" => $kingdom->get_kingdom_gold_per_hour()
                ],
        ];

        $coin_limit = $user->get_coin_limit();
        $current_coins = $user->get_user_coins();

        $now = time();
        $seconds_into_hour = $now % 3600;
        $seconds_until_full = 3600 - $seconds_into_hour;

        $display_min = floor($seconds_until_full / 60);
        $display_sec = $seconds_until_full % 60;
        $php_tick_timer_text = sprintf("%02d:%02d", $display_min, $display_sec);
        $php_tick_percent = ($seconds_into_hour / 3600) * 100;
        ?>
        <div id="desktop-only-switch">
            <form method="POST">
                <div class="kingdom-switch-container">
                    <?php
                    $kingdom_count = count($all_user_kingdoms);

                    if ($kingdom_count > 1): ?>
                        <img src="images/icons/icon_right_slow.png"
                             class="arrow-nav arrow-left"
                             data-on-click="switchKingdomPrev"
                             title="Vorheriges Königreich" alt="">
                    <?php endif; ?>

                    <label for="choosekingdom" style="display: none;">Königreich wählen</label>
                    <select id='choosekingdom' name='choosekingdom' data-on-change='changeKingdomSelect'>
                        <?php
                        $pos = 1;
                        $current_kid = $user->get_current_kingdom();

                        foreach ($all_user_kingdoms as $row) {
                            $id = $row["id"];
                            $selected = ($id == $current_kid) ? "selected='selected'" : "";

                            echo "<option value='$id' $selected>$pos - " . e($row["kingdomname"]) . " ({$row["mapx"]}:{$row["mapy"]})</option>";
                            $pos++;
                        }
                        ?>
                    </select>

                    <?php if ($kingdom_count > 1): ?>
                        <img src="images/icons/icon_right_slow.png"
                             class="arrow-nav"
                             data-on-click="switchKingdomNext"
                             title="Nächstes Königreich" alt="">
                    <?php endif; ?>
                </div>
            </form>
        </div>
        <div class="mobile-only-kname">
            <div style="font-size: 16px; text-align: center; margin-bottom: 6px;">
                <?= e($kingdom->get_kingdom_name()) ?> <span
                        style="opacity: 0.7; font-size: 13px;">(<?= $kingdom->get_kingdom_map_x() ?>:<?= $kingdom->get_kingdom_map_y() ?>)</span>
            </div>
        </div>
        <div class="resource-tick-wrapper">
            <div class="tick-label">
                <span>Nächster Ertrag in:</span>
                <span class="tick-timer"><?php echo $php_tick_timer_text; ?></span>
            </div>
            <div class="tick-progress-bg">
                <div class="tick-progress-fill" style="width: <?php echo $php_tick_percent; ?>%;"></div>
            </div>
        </div>
        <div style='border-bottom: 2px solid rgba(0, 0, 0, 0.5); margin-bottom: 5px; padding-bottom: 5px;'>
            <img src='images/icons/icon_time.png' class='ressource-icons' alt='Serverzeit' title='Serverzeit'/>
            <span class='servertime'><?= date("H:i:s", $now); ?></span>
        </div>
        <img src='images/icons/icon_score.png' class='ressource-icons' alt='Punkte'
             title='Punkte'/> <?= fnum($user->get_user_score(), true); ?>
        <div id="kingdom-info">
            <?php
            foreach ($resource_config as $type => $data) {
                $item_boost = $active_boosts[$type]["amount"] ?? 0;
                $ticks_left = $active_boosts[$type]["ticks"] ?? 0;

                // Actual difference of shrine bonus
                $actual_shrine_diff = $data["total_prod_with_shrine"] - $data["base_prod"];

                $has_shrine_effect = ($actual_shrine_diff != 0 && $current_align != AlignmentTypes::ALIGN_NONE);
                $has_item_boost = ($item_boost > 0);

                // Should the Popup Box be shown?
                $show_popup = ($has_shrine_effect || $has_item_boost);

                $total_display_prod = $data["total_prod_with_shrine"] + $item_boost;

                // Set CSS classes
                $prod_class = $show_popup ? "popup" : "";

                if ($total_display_prod > $data["base_prod"]) {
                    $prod_class .= " passed";
                } else if ($total_display_prod < $data["base_prod"]) {
                    $prod_class .= " error";
                }

                $side_prefix = $side_prefix ?? '';
                $prod_id = $side_prefix . "boost_info_" . $type;

                echo "<div class='split-content'>
                        <div>" . get_resource_icon($data["icon"]) . "
                            <span class='" . ($data["val"] >= $data["max"] ? "over-limit" : "under-limit") . "'>
                                " . fnum($data["val"]) . "
                            </span>
                        </div>
                        <div class='$prod_class' id='$prod_id'>
                (" . fnum($total_display_prod) . "/h)";

                if ($show_popup) {
                    echo "<div id='{$prod_id}_box' class='popupbox'>
                            <b>Aktive Boosts:</b><br>
                            Basis & Forschung: " . fnum($data["base_prod"]) . "/h<br>";

                    if ($has_shrine_effect) {
                        $display_bonus = fdec($kingdom->calculate_shrine_bonus($shrine_mod) * 100);
                        $display_malus = fdec($kingdom->calculate_shrine_bonus($shrine_malus) * 100);

                        if ($actual_shrine_diff > 0) {
                            echo "<span class='passed'>Schrein-Bonus: +" . fnum($actual_shrine_diff) . "/h</span> <span class='passed'>(+$display_bonus%)</span><br>";
                        } else {
                            echo "<span class='error'>Schrein-Malus: -" . fnum(abs($actual_shrine_diff)) . "/h</span> <span class='error'>(-$display_malus%)</span><br>";
                        }
                    }

                    if ($has_item_boost) {
                        echo "<span class='passed'>Gebäude-Boost: +" . fnum($item_boost) . "/h</span> <small>(Noch $ticks_left Erträge)</small>";
                    }

                    echo "</div>";
                }

                echo "</div></div>";
            }
            $vill_boost = $active_boosts[ResourceTypes::RESOURCE_TYPE_VILLAGER]["amount"] ?? 0;
            $vill_ticks_left = $active_boosts[ResourceTypes::RESOURCE_TYPE_VILLAGER]["ticks"] ?? 0;
            $has_vill_boost = ($vill_boost > 0);
            $base_vill_prod = $kingdom->get_kingdom_villager_per_hour();
            $total_vill_prod = $base_vill_prod + $vill_boost;

            $vill_prod_class = $has_vill_boost ? "popup passed" : "";
            $side_prefix = $side_prefix ?? '';
            $vill_prod_id = $side_prefix . "boost_info_villager";
            ?>
            <div class='split-content'>
                <div>
                    <img src='images/icons/icon_villager.png' class='ressource-icons' alt='Dorfbewohner'
                         title='Dorfbewohner'/>
                    <span class='<?= $kingdom->get_kingdom_villager() >= $kingdom->get_kingdom_max_villager() ? "over-limit" : "under-limit" ?>'>
                        <?= fnum($kingdom->get_kingdom_villager()) ?> / <?= fnum($kingdom->get_kingdom_max_villager()) ?>
                    </span>
                </div>
                <div class='<?= $vill_prod_class ?>' id='<?= $vill_prod_id ?>'>
                    (<?= fnum($total_vill_prod) ?>/h)
                    <?php if ($has_vill_boost): ?>
                        <div id='<?= $vill_prod_id ?>_box' class='popupbox'>
                            <b>Aktive Boosts:</b><br>
                            Basis & Gebäude: <?= fnum($base_vill_prod) ?>/h<br>
                            <span class='passed'>Gebäude-Boost: +<?= fnum($vill_boost) ?>/h</span>
                            <small>(Noch <?= $vill_ticks_left ?> Erträge)</small>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="split-content">
                <div>
                    <img src='images/icons/icon_coins.png' class='ressource-icons' alt='Münzen' title='Münzen'/>
                    <span class="<?= ($current_coins >= $coin_limit) ? "over-limit" : "under-limit" ?>">
                        <?= fnum($current_coins); ?> / <?= fnum($coin_limit); ?>
                    </span>
                </div>
                (<?= HOURLY_COIN_GAIN ?>/h)
            </div>
            <?php if ($kingdom_count > 1): ?>
                <div class="all-res-sidebar-btn-wrap">
                    <button type="button"
                            class="all-res-sidebar-btn"
                            data-on-click="openOverlay"
                            data-url="ajax/all_kingdom_resources.php"
                            data-title="Ressourcenübersicht">
                        Ressourcen-Übersicht
                    </button>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<div class="box-container left-right-container" style="margin-bottom: 0;">
    <div class="box-header">Gebäude</div>
    <div class="box-content">
        <div id="kingdom-buildings">
            <?php
            // Number of marketplace offers
            $total_market_offers = $sidebar_data["market_offers"];

            // Show kingdom buildings
            $kingdom_buildings = $kingdom->get_kingdom_buildings();
            $current_page = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));

            foreach ($kingdom_buildings as $building) {
                $building_file = $building["buildingfile"] . ".php";
                $building_obj = new Building();
                $building_obj->set_building_id($building["buildingid"]);
                $building_obj->set_building_name($building["buildingname"]);

                $is_market = ($building["buildingid"] == BuildingTypes::BUILDING_MARKETPLACE);
                $is_wall = ($building["buildingid"] == BuildingTypes::BUILDING_WALL);
                $is_alchemy = ($building["buildingid"] == BuildingTypes::BUILDING_ALCHEMY_LAB);
                $active_class = ($current_page === $building_file ? ' active' : '');

                echo "<div class='box$active_class' 
                           data-on-click='navigate' 
                           data-url='" . e($building_file) . "'>
                        <div class='split-content' style='width: 100%; align-items: center;'>
                            <div style='display: flex; align-items: center;'>
                                " . $building_obj->get_building_icon("menu-icons") . " 
                                " . e($building["buildingname"]) . "
                            </div>";

                if ($is_market && $total_market_offers > 0) {
                    echo "<span class='msg-badge golden-badge'>$total_market_offers</span>";
                }

                if ($is_wall && !empty($sidebar_data["has_wall_damage"])) {
                    echo "<span class='msg-badge' style='font-size: 16px;'>!</span>";
                }

                if ($is_alchemy) {
                    if ($sidebar_data["alchemy_status"] === "ready") {
                        echo "<span class='msg-badge' style='font-size: 16px;'>!</span>";
                    } else if ($sidebar_data["alchemy_status"] === "running") {
                        echo "<span class='msg-badge golden-badge'>...</span>";
                    }
                }

                echo "</div></div>";
            }
            ?>
        </div>
    </div>
</div>