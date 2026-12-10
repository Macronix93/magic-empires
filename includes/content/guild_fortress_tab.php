<?php
$html = "";

if (!$guild_fortress) {
    $place_costs = GuildFortress::get_placement_costs();
    $cd_left = $fortress_logic->get_placement_cooldown_left($my_guild_id);
    $ore_icons = [
        "coal" => ResourceTypes::RESOURCE_TYPE_COAL,
        "iron" => ResourceTypes::RESOURCE_TYPE_IRON,
        "sapphire" => ResourceTypes::RESOURCE_TYPE_SAPPHIRE,
        "diamond" => ResourceTypes::RESOURCE_TYPE_DIAMOND,
    ];
    $has_all_ores = true;
    $cost_items_html = "";

    foreach ($place_costs as $ore_key => $need) {
        if ($need <= 0) continue;

        $stock = $guild_logic->get_storage_amount($ore_key);
        if ($stock < $need) $has_all_ores = false;

        $cost_items_html .= "<div class='legend-item'>" . get_resource_icon($ore_icons[$ore_key]) . " " . get_resource_text($need, $stock) . "</div>";
    }

    $can_place_now = ($cd_left <= 0 && $has_all_ores);
    $btn_disabled = $can_place_now ? "" : "disabled";
    $cd_html = ($cd_left > 0)
        ? "<p class='error' style='margin: 0 0 12px 0; font-size: 14px;'>Sperrfrist aktiv: Neue Platzierung möglich in <b><span class='js-countdown' data-seconds='$cd_left' data-keep-params='true'>" . format_time_for_js($cd_left) . "</span></b></p>"
        : "";
    $ore_warn_html = (!$has_all_ores && $cd_left <= 0)
        ? "<p class='error' style='margin: 0 0 12px 0; font-size: 13px;'>Nicht genügend Spezialerze in der Gilden-Schatzkammer vorhanden.</p>"
        : "";
    $cost_box_html = ($cost_items_html !== "")
        ? "<div style='margin: 12px auto 15px auto; padding: 10px; background: rgba(0,0,0,0.3); border: 1px solid var(--border-gold); border-radius: 4px; max-width: 420px;'>
                <div style='font-size: 13px; opacity: 0.85; margin-bottom: 6px;'><b>Baukosten:</b></div>
                <div class='map-legend' style='padding-bottom: 0; gap: 12px;'>$cost_items_html</div>
           </div>"
        : "";

    $html .= "<div class='title-border' style='margin-top: 20px;'>Gildenfestung errichten</div>";
    $html .= "<div class='box-container' style='max-width: 600px; margin: 0 auto;'>
        <div class='box-header'>Festungs-Baustelle</div>
        <div class='box-content box-content-bg' style='padding: 20px; text-align: center;'>
            <p style='margin-top: 0;'>Deine Gilde besitzt noch keine eigene Festung.</p>
            <p style='font-size: 14px; opacity: 0.85;'>
                Wähle ein freies <b>2×2-Gebiet</b> auf der Weltkarte, um eine Baustelle zu errichten.
                Alle Gildenmitglieder können anschließend normale Kampfeinheiten entsenden, um die Festung gemeinsam aufzubauen
                (Kapazität: bis zu <b>" . fnum(FORTRESS_MAX_TROOPS_BASE, true) . "</b> Einheiten).
            </p>
            $cost_box_html
            $cd_html
            $ore_warn_html
            <button type='button' data-on-click='navigate' data-url='map.php?place_fortress=1' style='padding: 8px 20px; font-weight: bold;' $btn_disabled>
                Standort auf der Karte wählen
            </button>
        </div>
    </div>";

    echo $html;
    return;
}

$f_id = (int)$guild_fortress["id"];
$fx = (int)$guild_fortress["mapx"];
$fy = (int)$guild_fortress["mapy"];
$end_x = $fx + FORTRESS_GRID_SIZE - 1;
$end_y = $fy + FORTRESS_GRID_SIZE - 1;
$f_is_built = (bool)$guild_fortress["is_built"];
$f_max_troops = (int)$guild_fortress["max_troops"];
$f_link = "<a href='map.php?startx=$fx&starty=$fy' data-on-click='mapJump' data-x='$fx' data-y='$fy'>$fx:$fy – $end_x:$end_y</a>";

$garrison_grouped = $fortress_logic->get_garrison_grouped($f_id);
$incoming_fortress = $fortress_logic->get_incoming_troops($guild_fortress);
$cur_troops_total = array_sum(array_column($garrison_grouped, "total_units"));
$cur_total_atk = (float)array_sum(array_column($garrison_grouped, "total_atk"));
$my_uid = $user->get_user_id();
$can_manage = !empty($my_perms["can_edit_settings"]);
$send_btn_disabled = ($cur_troops_total >= $f_max_troops) ? "disabled title='Festung ist voll'" : "";

$f_buildings = $f_is_built ? $fortress_logic->fetch_all_buildings($f_id) : [];
$f_techs = $f_is_built ? $fortress_logic->fetch_all_techs($f_id) : [];
$f_events = $f_is_built ? ($fortress_events ?? $fortress_logic->get_active_events($my_guild_id, $f_id)) : [];
$f_own_soldiers = $f_is_built ? $fortress_logic->get_fortress_soldiers($f_id) : [];
$f_soldiers_meta = $f_is_built ? $fortress_logic->fetch_allowed_soldiers() : [];
$f_marches = $f_is_built ? $fortress_logic->get_outgoing_marches($f_id) : [];

$uni_lvl = $f_is_built ? $f_buildings[BuildingTypes::BUILDING_UNIVERSITY]->get_building_level() : 0;
$smithy_lvl = $f_is_built ? $f_buildings[BuildingTypes::BUILDING_SMITHY]->get_building_level() : 0;
$barracks_lvl = $f_is_built ? $f_buildings[BuildingTypes::BUILDING_BARRACKS]->get_building_level() : 0;
$wall_lvl = $f_is_built ? $f_buildings[BuildingTypes::BUILDING_WALL]->get_building_level() : 0;
$shrine_lvl = $f_is_built ? $f_buildings[BuildingTypes::BUILDING_SHRINE]->get_building_level() : 0;
$wt_lvl = $f_is_built ? $f_buildings[BuildingTypes::BUILDING_WATCHTOWER]->get_building_level() : 0;
$mkt_lvl = $f_is_built ? $f_buildings[BuildingTypes::BUILDING_MARKETPLACE]->get_building_level() : 0;

// Load wall status
$w_hp = ($f_is_built && $wall_lvl > 0) ? (int)$guild_fortress["wallhp"] : 0;
$w_max = ($f_is_built && $wall_lvl > 0) ? $fortress_logic->get_wall_max_hp($f_id) : 0;
$f_wall_damaged = ($wall_lvl > 0 && $w_hp < $w_max);

// Load watchtower alerts
$wt_vis = $wt_lvl * WATCHTOWER_DETECTION_PER_LEVEL;
$inc_attacks = [];
if ($f_is_built && $wt_lvl > 0) {
    $inc_attacks = $fortress_inc_attacks ?? $db_instance->execute_query(
        "SELECT e.eventid, e.arrivaltime
         FROM events e
         WHERE e.targetid = ?
           AND e.actionid = ?
           AND e.is_processing = 0
           AND e.arrivaltime > ?
           AND e.arrivaltime <= (? + ?)
           AND EXISTS (
               SELECT 1 FROM guild_fortress_march_troops gfmt
               WHERE gfmt.eventid = e.eventid
               HAVING MAX(gfmt.soldierid NOT IN (?, ?)) = 1
                   OR COUNT(DISTINCT gfmt.soldierid) > 1
           )
         ORDER BY e.arrivaltime",
        [$f_id, ActionTypes::ACTION_FORTRESS_SEND_TROOPS, $now, $now, $wt_vis, Soldiers::SOLDIER_SCOUT, Soldiers::SOLDIER_THIEF]
    )->fetch_all(MYSQLI_ASSOC);
}

// Load fortress marketplace offers beforehand
$f_offers = [];
$f_deliveries = [];
if ($f_is_built && $mkt_lvl > 0) {
    $fortress_logic->cleanup_marketplace();
    $f_offers = $db_instance->execute_query(
        "SELECT m.*, gf.name AS fortress_name, gf.mapx, gf.mapy, g.tag AS guild_tag, g.name AS guild_name
         FROM guild_fortress_marketplace m
         JOIN guild_fortresses gf ON gf.id = m.fortress_id
         JOIN guilds g ON g.id = m.guild_id
         WHERE m.expires_at > ?
         ORDER BY m.offerid DESC",
        [$now]
    )->fetch_all(MYSQLI_ASSOC);

    $f_deliveries = $db_instance->execute_query(
        "SELECT e.eventid, e.buildingname, e.arrivaltime, e.loot_food, e.loot_wood, e.loot_stone, e.loot_gold,
                e.source_fortress_id, u.username AS sender_name,
                gf_src.name AS src_fortress_name, g_src.tag AS src_guild_tag
         FROM events e
         LEFT JOIN users u ON u.id = e.userid
         LEFT JOIN guild_fortresses gf_src ON gf_src.id = e.source_fortress_id
         LEFT JOIN guilds g_src ON g_src.id = gf_src.guild_id
         WHERE e.targetid = ? AND e.actionid = ?
         ORDER BY e.arrivaltime",
        [$f_id, ActionTypes::ACTION_FORTRESS_RECEIVE_RESOURCES]
    )->fetch_all(MYSQLI_ASSOC);
}

$allowed_subtabs = ["garrison", "buildings", "university", "smithy", "barracks", "wall", "watchtower", "marketplace", "shrine"];
$active_sub = $f_is_built ? get_str("fsub", "garrison") : "garrison";
$subtab_levels = [
    "university" => $uni_lvl,
    "smithy" => $smithy_lvl,
    "barracks" => $barracks_lvl,
    "shrine" => $shrine_lvl,
    "watchtower" => $wt_lvl,
    "marketplace" => $mkt_lvl
];

if (!in_array($active_sub, $allowed_subtabs, true)) {
    $active_sub = "garrison";
}

if (isset($subtab_levels[$active_sub]) && $subtab_levels[$active_sub] <= 0) {
    $active_sub = "buildings";
}

if (!$f_is_built) {
    $progress = GuildFortress::calculate_build_progress(
        (float)$guild_fortress["work_done"],
        (float)$guild_fortress["work_total"],
        $cur_total_atk,
        (int)($guild_fortress["last_update"] ?: $now),
        $now
    );
    $work_done = $progress["work_done"];
    $work_total = (int)$progress["work_total"];
    $eff_rate = $progress["effective_rate"];
    $rem_sec = $progress["est_seconds"];
    $percent_val = ($work_done / $work_total) * 100;
    $timer_html = ($eff_rate > 0)
        ? "<span class='js-countdown' data-seconds='$rem_sec' data-keep-params='true'>" . format_time_for_js($rem_sec) . "</span>"
        : "<span style='opacity: 0.7;'>Pausiert (keine Truppen vor Ort)</span>";
    $rate_str = ($eff_rate > 0) ? (fdec($eff_rate) . " Pkt./s") : "0 Pkt./s";
    $refund_pct = ($progress["work_done"] > 0) ? 0 : (int)round(FORTRESS_CANCEL_REFUND_RATE * 100);
    $cancel_cd_str = convert_sec_to_str(FORTRESS_CANCEL_COOLDOWN_SECONDS, false, false);
    $cancel_site_btn = $can_manage
        ? "<button type='button' class='btn-delete' data-on-click='confirmCancelFortress' data-refund='$refund_pct' data-cooldown='" . e($cancel_cd_str) . "'>Baustelle abbrechen</button>"
        : "";

    $html .= "<div class='box-container active-guild-project js-progress-wrapper' style='max-width: 600px; margin: 0 auto 20px auto;'>
        <div class='box-header'>Ausbaufortschritt der Baustelle</div>
        <div class='box-content box-content-bg' style='padding: 15px;'>
            <div class='split-content' style='margin-bottom: 6px;'><span>Standort:</span><b>$f_link</b></div>
            <div class='split-content' style='margin-bottom: 6px;'><span>Bau-Truppen:</span><b>" . fnum($cur_troops_total, true) . " / " . fnum($f_max_troops, true) . "</b></div>
            <div class='split-content' style='margin-bottom: 6px;'><span>Bautempo:</span><b class='passed'>$rate_str</b></div>
            <div class='split-content' style='margin-bottom: 10px;'><span>Restdauer:</span><b>$timer_html</b></div>
            <div class='split-content' style='margin-bottom: 4px;'>
                <span>Fortschritt:</span>
                <b class='js-mine-progress' data-work-done='$work_done' data-work-total='$work_total' data-rate='$eff_rate'>" . fdec($percent_val) . " %</b>
            </div>
            <div class='tick-progress-bg' style='height: 10px; margin-bottom: 14px;'>
                <div class='tick-progress-fill js-mine-progress-bar' style='width: " . min(100, $percent_val) . "%;'></div>
            </div>
            <div style='display: flex; justify-content: center; gap: 10px; flex-wrap: wrap;'>
                <button type='button' data-on-click='openOverlay' data-url='ajax/send_troops.php?x=$fx&y=$fy' $send_btn_disabled>
                    Truppen zum Bau entsenden
                </button>
                $cancel_site_btn
            </div>
        </div>
    </div>";
} else {
    $f_align = (int)$guild_fortress["alignment"];
    $f_shrine = $fortress_logic->get_shrine_data($f_align);
    $f_rites_lvl = $fortress_logic->get_tech_level($f_id, TechTypes::TECH_TYPE_ANCESTRAL_RITES);
    $f_res_config = [
        ResourceTypes::RESOURCE_TYPE_FOOD => ["val" => (int)$guild_fortress["food"], "max" => (int)$guild_fortress["maxfood"], "base" => (int)$guild_fortress["base_food_rate"], "tot" => (int)$guild_fortress["foodperhour"]],
        ResourceTypes::RESOURCE_TYPE_WOOD => ["val" => (int)$guild_fortress["wood"], "max" => (int)$guild_fortress["maxwood"], "base" => (int)$guild_fortress["base_wood_rate"], "tot" => (int)$guild_fortress["woodperhour"]],
        ResourceTypes::RESOURCE_TYPE_STONE => ["val" => (int)$guild_fortress["stone"], "max" => (int)$guild_fortress["maxstone"], "base" => (int)$guild_fortress["base_stone_rate"], "tot" => (int)$guild_fortress["stoneperhour"]],
        ResourceTypes::RESOURCE_TYPE_GOLD => ["val" => (int)$guild_fortress["gold"], "max" => (int)$guild_fortress["maxgold"], "base" => (int)$guild_fortress["base_gold_rate"], "tot" => (int)$guild_fortress["goldperhour"]],
    ];

    $res_rows = "";
    foreach ($f_res_config as $rtype => $rd) {
        $diff = $rd["tot"] - $rd["base"];
        $has_shrine = ($diff !== 0 && $f_align !== AlignmentTypes::ALIGN_NONE && $f_shrine);
        $p_cls = trim(($has_shrine ? "popup " : "") . ($rd["tot"] > $rd["base"] ? "passed" : ($rd["tot"] < $rd["base"] ? "error" : "")));
        $v_cls = ($rd["val"] >= $rd["max"]) ? "over-limit" : "under-limit";
        $pop_id = "fres_pop_$rtype";

        $popup_html = "";
        if ($has_shrine) {
            $b_perc = fdec(((float)$f_shrine["base_bonus"] + ($f_rites_lvl * SHRINE_TECH_STEP)) * 100);
            $m_perc = fdec(((float)$f_shrine["base_malus"] + ($f_rites_lvl * SHRINE_TECH_STEP)) * 100);
            $eff_line = ($diff > 0)
                ? "<span class='passed'>Schrein-Bonus: +" . fnum($diff) . "/h (+$b_perc%)</span>"
                : "<span class='error'>Schrein-Malus: -" . fnum(abs($diff)) . "/h (-$m_perc%)</span>";
            $popup_html = "<div id='{$pop_id}_box' class='popupbox'><b>Produktion:</b><br>Basis &amp; Forschung: " . fnum($rd["base"]) . "/h<br>$eff_line</div>";
        }

        $res_rows .= "<div class='split-content'>
            <div>" . get_resource_icon($rtype) . " <span class='$v_cls'>" . fnum($rd["val"]) . "</span> <small style='opacity: 0.65;'>/ " . fnum($rd["max"]) . "</small></div>
            <div class='$p_cls' id='$pop_id'>(" . fnum($rd["tot"]) . "/h)$popup_html</div>
        </div>";
    }

    $f_vill = (int)$guild_fortress["villager"];
    $f_max_vill = (int)$guild_fortress["maxvillager"];
    $f_vill_ph = (int)$guild_fortress["villagerperhour"];
    $vill_cls = ($f_vill >= $f_max_vill) ? "over-limit" : "under-limit";

    $html .= "<div class='box-container' style='max-width: 450px; margin: 0 auto 18px auto;'>
        <div class='box-header' style='justify-content: space-between; padding: 0 15px;'>
            <span>Festungs-Ressourcen</span>
            <small style='font-size: 13px;'>$f_link</small>
        </div>
        <div class='box-content box-content-bg' style='padding: 12px 16px;'>
            $res_rows
            <div class='split-content'>
                <div>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_VILLAGER) . " <span class='$vill_cls'>" . fnum($f_vill) . " / " . fnum($f_max_vill) . "</span></div>
                <div>(" . fnum($f_vill_ph) . "/h)</div>
            </div>
            <div class='split-content'>
                <div>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_ATTACK) . " <span>Garnison: " . fnum($cur_troops_total, true) . " / " . fnum($f_max_troops, true) . "</span></div>
                <button type='button' data-on-click='openOverlay' data-url='ajax/send_troops.php?x=$fx&y=$fy' style='font-size: 11px; padding: 2px 8px;' $send_btn_disabled>Stationieren</button>
            </div>
        </div>
    </div>";

    $garrison_badge = (!empty($incoming_fortress) || !empty($f_marches))
        ? " <img src='images/icons/icon_sword.png' class='ressource-icons guild-ft-research-icon' title='Truppenbewegungen aktiv' alt='Aktiv'>"
        : "";
    $buildings_badge = isset($f_events[ActionTypes::ACTION_FORTRESS_BUILD_BUILDING])
        ? " <img src='images/icons/icon_hammer.png' class='ressource-icons guild-ft-research-icon' title='Gebäude im Bau' alt='Im Bau'>"
        : "";
    $uni_badge = isset($f_events[ActionTypes::ACTION_FORTRESS_RESEARCH_TECH])
        ? " <img src='images/icons/icon_time.png' class='ressource-icons guild-ft-research-icon' title='Forschung läuft' alt='Forschung läuft'>"
        : "";
    $smithy_badge = isset($f_events[ActionTypes::ACTION_FORTRESS_SMITHY_UPGRADE])
        ? " <img src='images/icons/icon_time.png' class='ressource-icons guild-ft-research-icon' title='Verbesserung läuft' alt='Verbesserung läuft'>"
        : "";
    $barracks_badge = (isset($f_events[ActionTypes::ACTION_FORTRESS_BUILD_TROOPS]) || isset($f_events[ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS]))
        ? " <img src='images/icons/icon_time.png' class='ressource-icons guild-ft-research-icon' title='Ausbildung / Aufwertung läuft' alt='Ausbildung läuft'>"
        : "";
    $wall_badge = $f_wall_damaged
        ? " <span class='msg-badge guild-ft-research-icon' style='margin-left: 0;' title='Festungsmauer beschädigt'>!</span>"
        : "";
    $wt_badge = !empty($inc_attacks)
        ? " <span class='msg-badge guild-ft-research-icon' style='margin-left: 0;' title='Feindliche Angriffe gesichtet'>" . Messages::show_messages_indicator(count($inc_attacks)) . "</span>"
        : "";

    $mkt_badge = "";
    if (!empty($f_deliveries)) {
        $mkt_badge .= " <img src='images/icons/icon_time.png' class='ressource-icons guild-ft-research-icon' title='Warenlieferung unterwegs' alt='Lieferung'>";
    }
    if (!empty($f_offers)) {
        $mkt_badge .= " <span class='msg-badge golden-badge guild-ft-research-icon' style='margin-left: 0;' title='Aktive Handelsangebote'>" . count($f_offers) . "</span>";
    }

    $sub_defs = [
        "garrison" => ["label" => "Garnison", "enabled" => true, "badge" => $garrison_badge],
        "buildings" => ["label" => "Gebäude", "enabled" => true, "badge" => $buildings_badge],
        "university" => ["label" => "Universität", "enabled" => $uni_lvl > 0, "badge" => $uni_badge],
        "smithy" => ["label" => "Schmiede", "enabled" => $smithy_lvl > 0, "badge" => $smithy_badge],
        "barracks" => ["label" => "Kaserne", "enabled" => $barracks_lvl > 0, "badge" => $barracks_badge],
        "wall" => ["label" => "Mauer", "enabled" => $wall_lvl > 0, "badge" => $wall_badge],
        "shrine" => ["label" => "Schrein", "enabled" => $shrine_lvl > 0, "badge" => ""],
        "watchtower" => ["label" => "Wachturm", "enabled" => $wt_lvl > 0, "badge" => $wt_badge],
        "marketplace" => ["label" => "Marktplatz", "enabled" => $mkt_lvl > 0, "badge" => $mkt_badge]
    ];

    $html .= "<div class='tab' id='fortress-subtabs' style='max-width: 700px; margin: 0 auto 15px auto;'>";
    foreach ($sub_defs as $s_key => $s_cfg) {
        if (!$s_cfg["enabled"]) continue;

        $s_cls = ($active_sub === $s_key) ? "active" : "";
        $s_attr = "data-on-click='switchFortressSubTab' data-subtab='$s_key'";

        $html .= "<div class='tablinks $s_cls' $s_attr style='padding: 7px 6px; font-size: 14px; gap: 5px;'>
                    <span>{$s_cfg["label"]}</span>{$s_cfg["badge"]}
                </div>";
    }
    $html .= "</div>";
}

// --- SUB-TAB 1: GARNISON ---
$garrison_disp = (!$f_is_built || $active_sub === "garrison") ? "block" : "none";
$html .= "<div id='fortress_sub_garrison' class='js-fortress-subtab' style='display: $garrison_disp;'>";

if ($f_is_built && !empty($f_own_soldiers)) {
    $own_badges = "";

    foreach ($f_own_soldiers as $sid => $scnt) {
        if ($scnt <= 0 || !isset($f_soldiers_meta[$sid])) continue;

        $so = $f_soldiers_meta[$sid]["obj"];
        $own_badges .= render_unit_badge($so->get_soldier_icon_name(), $scnt, $so->get_soldier_name());
    }

    if ($own_badges !== "") {
        $html .= "<div class='title-border'>Festungs-Armee (Gilden-Truppen)</div>
        <div class='box-container' style='max-width: 700px; margin: 0 auto 20px auto;'>
            <div class='box-content box-content-bg' style='padding: 12px; display: flex; flex-wrap: wrap; gap: 6px; justify-content: center;'>$own_badges</div>
        </div>";
    }
}

$html .= "<div class='title-border'>Stationierte Truppen (" . fnum($cur_troops_total, true) . " / " . fnum($f_max_troops, true) . ")</div>";
if (!empty($garrison_grouped)) {
    $html .= "<table class='table fortress-garrison-table' style='max-width: 700px; margin: 0 auto;'>
        <colgroup><col class='fg-col-user'><col class='fg-col-troops'><col class='fg-col-action'></colgroup>
        <tr>
            <td class='td-gradient td-center'><b>Spieler</b></td>
            <td class='td-gradient td-center'><b>Truppen</b></td>
            <td class='td-gradient td-center'><b>Aktion</b></td>
        </tr>";

    foreach ($garrison_grouped as $u_data) {
        $g_uid = (int)$u_data["user_id"];
        $g_uname = $u_data["username"];
        $is_me = ($g_uid === $my_uid);
        $row_style = $is_me ? "style='background: rgba(212, 175, 55, 0.1);'" : "";
        $g_user_obj = new User($g_uid, $g_uname);
        $kingdoms_list = array_values($u_data["kingdoms"]);
        $has_multi = count($kingdoms_list) > 1;

        $troops_cell = "";
        foreach ($kingdoms_list as $idx => $k_grp) {
            if ($idx > 0) $troops_cell .= "<hr style='margin: 7px 0;'>";

            $kx = (int)$k_grp["mapx"];
            $ky = (int)$k_grp["mapy"];
            $k_link = "<a href='map.php?startx=$kx&starty=$ky' data-on-click='mapJump' data-x='$kx' data-y='$ky'>$kx:$ky</a>";
            $mini_btn = ($is_me && $has_multi)
                ? "<button type='button' class='fortress-mini-recall' data-on-click='confirmRecallFortressTroops' data-kingdomid='{$k_grp["kingdom_id"]}' data-kname='" . e($k_grp["kingdomname"]) . "' title='Nur Truppen aus diesem Königreich heimrufen'>Heimrufen</button>"
                : "";

            $troops_cell .= "<div class='fortress-origin-header'><span><b>" . e($k_grp["kingdomname"]) . "</b> <small style='opacity: 0.75;'>($k_link)</small></span>$mini_btn</div>";
            $troops_cell .= "<div class='all-troops-unit-list' style='justify-content: flex-start;'>";
            foreach ($k_grp["units"] as $u) {
                $troops_cell .= render_unit_badge($u["icon"], (int)$u["count"], $u["soldiername"], style: "padding: 2px 5px;");
            }
            $troops_cell .= "</div>";
        }

        if ($is_me) {
            $act_cell = "<button type='button' data-on-click='confirmRecallFortressTroops' data-kingdomid='0'>Alle Heimrufen</button>";
        } else if ($can_manage) {
            $act_cell = "<button type='button' class='btn-delete' data-on-click='confirmKickFortressTroops' data-userid='$g_uid' data-username='" . e($g_uname) . "'>Rauskicken</button>";
        } else {
            $act_cell = "-";
        }

        $html .= "<tr $row_style>
            <td style='vertical-align: middle;'>
                " . $g_user_obj->render_user() . "
                <div class='all-troops-count' style='margin-top: 6px;'>Gesamt: <b>" . fnum((int)$u_data["total_units"], true) . "</b></div>
            </td>
            <td style='vertical-align: middle; padding: 8px 10px;'>$troops_cell</td>
            <td class='td-center' style='vertical-align: middle;'>$act_cell</td>
        </tr>";
    }
    $html .= "</table>";
} else {
    $html .= "<p class='no-event'>Aktuell sind keine Spieler-Truppen in der Gildenfestung stationiert.</p>";
}

if (!empty($incoming_fortress)) {
    $html .= "<div class='title-border' style='margin-top: 25px;'>Unterwegs zur Festung (" . count($incoming_fortress) . ")</div>";
    $html .= "<table class='table' style='max-width: 700px; margin: 0 auto;'>
        <colgroup><col style='width: 32%;'><col style='width: 44%;'><col style='width: 24%;'></colgroup>
        <tr>
            <td class='td-gradient td-center'><b>Spieler</b></td>
            <td class='td-gradient td-center'><b>Truppen</b></td>
            <td class='td-gradient td-center'><b>Ankunft</b></td>
        </tr>";

    foreach ($incoming_fortress as $inc) {
        $inc_u = new User((int)$inc["user_id"], $inc["username"]);
        $diff = max(0, (int)$inc["arrivaltime"] - $now);

        $badges = "<div style='display: flex; flex-wrap: wrap; gap: 4px; justify-content: center;'>";
        foreach ($inc["units"] as $u) {
            $badges .= render_unit_badge($u["icon"], (int)$u["count"], $u["soldiername"], style: "padding: 2px 5px;");
        }
        $badges .= "</div>";

        $html .= "<tr>
            <td>" . $inc_u->render_user() . "<small style='opacity: 0.7;'>aus " . e($inc["kingdomname"]) . "</small></td>
            <td class='td-center'>$badges</td>
            <td class='td-center'><span class='js-countdown' data-seconds='$diff' data-keep-params='true'>" . format_time_for_js($diff) . "</span></td>
        </tr>";
    }

    $html .= "</table>";
}

if ($f_is_built) {
    if (!empty($f_marches)) {
        $html .= "<div class='title-border' style='margin-top: 25px;'>Aktive Festungs-Märsche (" . count($f_marches) . ")</div>";
        $html .= "<table class='table' style='max-width: 700px; margin: 0 auto;'>
            <colgroup>
                <col style='width: 18%;'>
                <col style='width: 34%;'>
                <col style='width: 24%;'>
                <col style='width: 24%;'>
            </colgroup>
            <tr>
                <td class='td-gradient td-center'><b>Art</b></td>
                <td class='td-gradient td-center'><b>Truppen</b></td>
                <td class='td-gradient td-center'><b>Ziel</b></td>
                <td class='td-gradient td-center'><b>Ankunft</b></td>
            </tr>";
        foreach ($f_marches as $fm) {
            $is_ret = ($fm["actionid"] === ActionTypes::ACTION_FORTRESS_RETURN_TROOPS);
            $type_lbl = $is_ret
                ? "Rückkehr"
                : ($fm["is_pure_scout"] ? "Spionage" : ($fm["is_pure_thief"] ? "Diebeszug" : "Angriff"));
            $diff = max(0, $fm["arrivaltime"] - $now);

            $badges = "<div style='display: flex; flex-wrap: wrap; gap: 4px; justify-content: center;'>";
            foreach ($fm["units"] as $u) {
                $badges .= render_unit_badge($u["icon"], (int)$u["count"], $u["soldiername"], style: "padding: 2px 5px;");
            }
            $badges .= "</div>";

            $c_lnk = "<a href='map.php?startx={$fm["targetx"]}&starty={$fm["targety"]}' data-on-click='mapJump' data-x='{$fm["targetx"]}' data-y='{$fm["targety"]}'>{$fm["targetx"]}:{$fm["targety"]}</a>";
            $tgt_tag = !empty($fm["target_guild_tag"]) ? "[" . e($fm["target_guild_tag"]) . "] " : "";
            $cancel_btn = (!$is_ret && $can_manage && empty($fm["is_processing"]))
                ? "<div class='delete-btn'><button type='button' class='btn-delete' style='width: 22px; height: 22px; padding: 0;' data-on-click='confirmCancelFortressMarch' data-id='{$fm["eventid"]}' title='Marsch abbrechen'>&times;</button></div>"
                : "";
            $html .= "<tr>
                <td class='td-center'>$type_lbl</td>
                <td class='td-center'>$badges</td>
                <td class='td-center'>$tgt_tag" . e($fm["target_name"]) . "<br><small>$c_lnk</small></td>
                <td class='td-center td-timer-cell' style='position: relative;'>
                    <span class='js-countdown' data-seconds='$diff' data-keep-params='true'>" . format_time_for_js($diff) . "</span>
                    $cancel_btn
                </td>
            </tr>";
        }
        $html .= "</table>";
    }
}

if ($f_is_built && !empty($my_perms["is_founder"])) {
    $demolish_cd_str = convert_sec_to_str(FORTRESS_DEMOLISH_COOLDOWN_SECONDS, false, false);
    $html .= "
    <div class='box-container' style='max-width: 700px; margin: 30px auto 0 auto; border-color: #a62121;'>
        <div class='box-header' style='background: #a62121; color: white; border-bottom: #340202 2px solid;'>Festung abreißen</div>
        <div class='box-content box-content-bg-danger' style='padding: 15px; text-align: center;'>
            <p class='error' style='margin-top: 0; font-size: 14px;'>
                <b>Achtung:</b> Alle Gebäude, Forschungen, Rohstoffe und Festungs-Truppen werden unwiderruflich zerstört (kein Refund).
                Stationierte Truppen aller Gildenmitglieder werden automatisch zu ihren Königreichen zurückgeschickt.
                Danach gilt eine Sperrfrist von <b>$demolish_cd_str</b>.
            </p>
            <button type='button' class='btn-delete' data-on-click='confirmDemolishFortress' data-cooldown='" . e($demolish_cd_str) . "' style='padding: 6px 18px;'>
                Gildenfestung abreißen
            </button>
        </div>
    </div>";
}
$html .= "</div>";

if ($f_is_built) {
    // --- SUB-TAB 2: BUILDINGS ---
    $build_ev = $f_events[ActionTypes::ACTION_FORTRESS_BUILD_BUILDING] ?? null;
    $tc_lvl = $f_buildings[BuildingTypes::BUILDING_TOWNCENTER]->get_building_level();
    $arch_lvl = $fortress_logic->get_tech_level($f_id, TechTypes::TECH_TYPE_ARCHITECTURE);
    $build_time_mult = max(0.5, 1.0 - ($arch_lvl * ARCHITECTURE_TIME_REDUCTION));

    $html .= "<div id='fortress_sub_buildings' class='js-fortress-subtab' style='display: " . ($active_sub === "buildings" ? "block" : "none") . ";'>";
    $html .= "<table class='table building-table' style='max-width: 700px;'>
        <colgroup><col class='col-description'><col class='col-action'></colgroup>
        <tr><td class='td-center td-gradient'><b>Gebäude</b></td><td class='td-center td-gradient'><b>Aktion</b></td></tr>";

    foreach ($f_buildings as $bid => $b_obj) {
        $lvl = $b_obj->get_building_level();
        $is_max = ($lvl >= Building::get_max_building_level($bid));
        $deps_ok = true;

        foreach ($b_obj->get_building_dependencies() as $dep) {
            $did = (int)$dep["dependencyid"];

            if (isset($f_buildings[$did]) && (int)$dep["dependencylevel"] > $f_buildings[$did]->get_building_level()) {
                $deps_ok = false;
                break;
            }
        }

        if (!$deps_ok) continue;

        $costs = GuildFortress::scale_costs($b_obj->calculate_building_cost());
        $base_sec = round($b_obj->get_building_time() * pow($b_obj->get_building_mult(), $lvl));
        $dur_str = convert_sec_to_str((int)round($base_sec * $build_time_mult));

        if ($is_max) {
            $act_html = "<b class='passed'>MAX</b>";
        } else if ($build_ev) {
            if ((int)$build_ev["buildingid"] === $bid) {
                $rem = max(0, (int)$build_ev["buildingtime"] - $now);
                $act_html = "Bauzeit:<br><span class='js-countdown' data-seconds='$rem' data-keep-params='true' data-hide-id='f-cancel-build'>" . format_time_for_js($rem) . "</span>";
                if ($can_manage) {
                    $act_html .= "<form id='f-cancel-build' method='POST' action='guild.php?tab=fortress&fsub=buildings' style='margin-top: 5px;'>
                        <input type='hidden' name='fortress_action' value='cancel_build'>
                        <input type='hidden' name='fsub' value='buildings'>
                        <input type='hidden' name='bid' value='$bid'>
                        <input type='submit' value='Abbruch'>
                    </form>";
                }
            } else {
                $act_html = "-";
            }
        } else {
            $max_by_tc = ($bid === BuildingTypes::BUILDING_STORAGE) ? ($tc_lvl + 1) : $tc_lvl;
            if ($bid !== BuildingTypes::BUILDING_TOWNCENTER && ($lvl + 1) > $max_by_tc) {
                $need_tc = ($bid === BuildingTypes::BUILDING_STORAGE) ? $lvl : ($lvl + 1);
                $act_html = "<span class='error item-needed'>Dorfzentrum Stufe $need_tc benötigt</span>";
            } else if (!$can_manage) {
                $act_html = "<small style='opacity: 0.6;'>Nur Leitung</small>";
            } else {
                $dis = $fortress_logic->can_afford_costs($guild_fortress, $costs) ? "" : "disabled";
                $act_html = "<form method='POST' action='guild.php?tab=fortress&fsub=buildings'>
                    <input type='hidden' name='fortress_action' value='build'>
                    <input type='hidden' name='fsub' value='buildings'>
                    <input type='hidden' name='bid' value='$bid'>
                    <input type='submit' value='" . ($lvl > 0 ? "Upgrade" : "Bauen") . "' $dis>
                </form>";
            }
        }

        $html .= "<tr><td>
            <div class='map-legend' style='justify-content: left;'>
                <div class='legend-item'>" . $b_obj->get_building_icon() . "</div>
                <div class='legend-item'><b class='popup' id='fb_desc_$bid'>" . e($b_obj->get_building_name()) . " ($lvl)
                    <div id='fb_desc_{$bid}_box' class='popupbox'>" . e($b_obj->get_building_description()) . "</div>
                </b></div>
            </div>";
        if (!$is_max) {
            $html .= "<div class='map-legend' style='justify-content: left; margin-top: 8px; gap: 5px;'>" . $fortress_logic->render_cost_legend($guild_fortress, $costs) . "</div>
                <div class='map-legend' style='justify-content: left;'><div class='legend-item'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_TIME) . " $dur_str</div></div>";
        }
        $html .= "</td><td class='td-center'>$act_html</td></tr>";
    }
    $html .= "</table></div>";

    // --- SUB-TABS 3 & 4: UNIVERSITY & SMITH ---
    $render_research_sub = function (string $sub_key, int $origin, int $action_id, float $speed_mult) use (
        $f_techs, $f_buildings, $f_events, $guild_fortress, $fortress_logic, $can_manage, $now, $active_sub
    ): string {
        $ev = $f_events[$action_id] ?? null;
        $out = "<div id='fortress_sub_$sub_key' class='js-fortress-subtab' style='display: " . ($active_sub === $sub_key ? "block" : "none") . ";'>";
        $out .= "<table class='table building-table' style='max-width: 700px;'>
            <colgroup><col class='col-description'><col class='col-action'></colgroup>
            <tr><td class='td-center td-gradient'><b>Forschung</b></td><td class='td-center td-gradient'><b>Aktion</b></td></tr>";

        foreach ($f_techs as $tid => $tech) {
            if ($tech->get_origin_building() !== $origin) continue;

            $lvl = $tech->get_tech_level();
            $is_max = $tech->is_max_level();
            if (!$is_max && !$tech->meets_dependencies($f_buildings, $f_techs)) continue;

            $costs = GuildFortress::scale_costs($tech->calculate_tech_cost());
            $dur = $tech->calculate_research_seconds($lvl, $speed_mult);

            if ($is_max) {
                $act_html = "<b class='passed'>MAX</b>";
            } else if ($ev) {
                if ((int)$ev["buildingid"] === $tid) {
                    $rem = max(0, (int)$ev["buildingtime"] - $now);
                    $act_html = "Forschungszeit:<br><span class='js-countdown' data-seconds='$rem' data-keep-params='true' data-hide-id='f-cancel-$sub_key'>" . format_time_for_js($rem) . "</span>";

                    if ($can_manage) {
                        $act_html .= "<form id='f-cancel-$sub_key' method='POST' action='guild.php?tab=fortress&fsub=$sub_key' style='margin-top: 5px;'>
                            <input type='hidden' name='fortress_action' value='cancel_research'>
                            <input type='hidden' name='fsub' value='$sub_key'>
                            <input type='hidden' name='tid' value='$tid'>
                            <input type='submit' value='Abbruch'>
                        </form>";
                    }
                } else {
                    $act_html = "-";
                }
            } else {
                $target_lvl = $lvl + 1;
                $locks = [];

                if ($origin === BuildingTypes::BUILDING_UNIVERSITY) {
                    $req_u = Tech::get_required_university_level($tid, $target_lvl);
                    if ($f_buildings[BuildingTypes::BUILDING_UNIVERSITY]->get_building_level() < $req_u) {
                        $locks[] = "Universität Stufe $req_u benötigt";
                    }

                    foreach (Tech::get_extra_building_requirements($tid, $target_lvl) as $rb => $rl) {
                        if ($f_buildings[$rb]->get_building_level() < $rl) {
                            $locks[] = $f_buildings[$rb]->get_building_name() . " Stufe $rl benötigt";
                        }
                    }
                } else {
                    $req_s = Tech::get_required_smithy_level($tid, $target_lvl);

                    if ($f_buildings[BuildingTypes::BUILDING_SMITHY]->get_building_level() < $req_s) {
                        $locks[] = "Schmiede Stufe $req_s benötigt";
                    }
                }

                if (!empty($locks)) {
                    $act_html = "<span class='error item-needed'>" . implode("<br>", $locks) . "</span>";
                } else if (!$can_manage) {
                    $act_html = "<small style='opacity: 0.6;'>Nur Leitung</small>";
                } else {
                    $dis = $fortress_logic->can_afford_costs($guild_fortress, $costs) ? "" : "disabled";
                    $act_html = "<form method='POST' action='guild.php?tab=fortress&fsub=$sub_key'>
                        <input type='hidden' name='fortress_action' value='research'>
                        <input type='hidden' name='fsub' value='$sub_key'>
                        <input type='hidden' name='tid' value='$tid'>
                        <input type='submit' value='" . ($lvl > 0 ? "Upgrade" : "Forschen") . "' $dis>
                    </form>";
                }
            }

            $out .= "<tr><td>
                <div class='map-legend' style='justify-content: left;'>
                    <div class='legend-item'>" . $tech->get_tech_icon() . "</div>
                    <div class='legend-item'><b class='popup' id='ft_{$sub_key}_$tid'>" . e($tech->get_tech_name()) . " ($lvl)
                        <div id='ft_{$sub_key}_{$tid}_box' class='popupbox'>" . e($tech->get_tech_description()) . "</div>
                    </b></div>
                </div>";
            if (!$is_max) {
                $out .= "<div class='map-legend' style='justify-content: left; margin-top: 8px; gap: 5px;'>" . $fortress_logic->render_cost_legend($guild_fortress, $costs) . "</div>";
                $out .= get_resource_icon(ResourceTypes::RESOURCE_TYPE_RECRUIT_TIME) . " " . convert_sec_to_str($dur);
            }
            $out .= "</td><td class='td-center'>$act_html</td></tr>";
        }

        $out .= "</table></div>";
        return $out;
    };

    if ($uni_lvl > 0) {
        $schol_lvl = $fortress_logic->get_tech_level($f_id, TechTypes::TECH_TYPE_SCHOLARSHIP);
        $html .= $render_research_sub("university", BuildingTypes::BUILDING_UNIVERSITY, ActionTypes::ACTION_FORTRESS_RESEARCH_TECH, max(0.1, 1.0 - ($schol_lvl * SCHOLARSHIP_RESEARCH_REDUCTION)));
    }
    if ($smithy_lvl > 0) {
        $met_lvl = $fortress_logic->get_tech_level($f_id, TechTypes::TECH_TYPE_METALLURGY);
        $html .= $render_research_sub("smithy", BuildingTypes::BUILDING_SMITHY, ActionTypes::ACTION_FORTRESS_SMITHY_UPGRADE, max(0.1, 1.0 - ($met_lvl * METALLURGY_RESEARCH_REDUCTION)));
    }

    // --- SUB-TAB 5: BARRACKS ---
    if ($barracks_lvl > 0) {
        $rec_ev = $f_events[ActionTypes::ACTION_FORTRESS_BUILD_TROOPS] ?? null;
        $upg_ev = $f_events[ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS] ?? null;
        $f_troop_limit = $fortress_logic->get_fortress_troop_limit($f_id);
        $f_troop_occ = $fortress_logic->get_fortress_troop_count($f_id, $my_guild_id);
        $f_space_left = max(0, $f_troop_limit - $f_troop_occ);
        $dyn_limit = max(MIN_SOLDIERS_RECRUIT_INPUT, (int)floor(($barracks_lvl / MAX_BUILDING_LEVEL) * MAX_SOLDIERS_RECRUIT_INPUT));
        $w_lvl = $fortress_logic->get_tech_level($f_id, TechTypes::TECH_TYPE_WEIGHT);
        $sm_mult = 1.0 - ($w_lvl * SMITHY_WEIGHT_REDUCTION);
        $mult = FORTRESS_COST_MULTIPLIER;
        $cat_labels = [
            SoldierTypes::SOLDIER_TYPE_INFANTRY => "Infanterie",
            SoldierTypes::SOLDIER_TYPE_CAVALRY => "Kavallerie",
            SoldierTypes::SOLDIER_TYPE_ARCHERS => "Fernkampf",
            SoldierTypes::SOLDIER_TYPE_SPECIAL => "Spezialeinheiten"
        ];
        $prev_cat = -1;

        $html .= "<div id='fortress_sub_barracks' class='js-fortress-subtab' style='display: " . ($active_sub === "barracks" ? "block" : "none") . ";'>";
        $html .= "<div class='garnison-box' style='margin-bottom: 15px;'>
            <div class='split-content'><b>Festungs-Armee:</b><span>" . fnum($f_troop_occ, true) . " / " . fnum($f_troop_limit, true) . "</span></div>
            <div class='split-content'><b>Warteschlangenlimit:</b><span>$dyn_limit Einheiten</span></div>
        </div>";
        $html .= "<table class='table building-table' style='max-width: 700px;'><colgroup><col class='col-description'><col class='col-action'></colgroup>";

        foreach ($f_soldiers_meta as $sid => $s_entry) {
            $s_obj = $s_entry["obj"];
            $is_elite = $s_entry["is_fortress_only"];
            $owned = $f_own_soldiers[$sid] ?? 0;
            $req_lvl = $s_obj->get_soldier_required_level();

            if ($req_lvl > $barracks_lvl && $owned <= 0) continue;

            $cat = $s_obj->get_soldier_category();
            if ($prev_cat !== $cat) {
                $prev_cat = $cat;
                $html .= "<tr><td class='td-center td-gradient'><b>" . ($cat_labels[$cat] ?? "") . "</b></td><td class='td-center td-gradient'><b>Aktion</b></td></tr>";
            }

            $c_food = $s_obj->get_soldier_food_cost() * $mult;
            $c_wood = $s_obj->get_soldier_wood_cost() * $mult;
            $c_stone = $s_obj->get_soldier_stone_cost() * $mult;
            $c_gold = $s_obj->get_soldier_gold_cost() * $mult;
            $c_vill = $s_obj->get_soldier_villager_cost();
            $unit_time = max(1, (int)round($s_obj->get_soldier_time() * $sm_mult));

            if ($req_lvl > $barracks_lvl) {
                $act_html = "<span class='error item-needed'>Kaserne Stufe $req_lvl benötigt</span>";
            } else if ($rec_ev || $upg_ev) {
                if ($rec_ev && (int)$rec_ev["soldierid"] === $sid) {
                    $raw_goal = max(1, (int)$rec_ev["soldiergoal"]);
                    $elapsed = max(0, $now - (int)$rec_ev["buildingtime"]);
                    $rem_goal = max(1, $raw_goal - (int)floor($elapsed / $unit_time));
                    $rem_sec = max(0, $unit_time - ($elapsed % $unit_time));
                    $act_html = "In Ausbildung: <b id='f-rec-goal-$sid'>$rem_goal</b><br>
                        <span class='js-countdown' data-seconds='$rem_sec' data-unit-time='$unit_time' data-goal='$rem_goal' data-goal-target='f-rec-goal-$sid' data-keep-params='true'>" . format_time_for_js($rem_sec) . "</span>";

                    if ($can_manage) {
                        $act_html .= "<form method='POST' action='guild.php?tab=fortress&fsub=barracks' style='margin-top: 5px;'>
                            <input type='hidden' name='fortress_action' value='cancel_train'>
                            <input type='hidden' name='fsub' value='barracks'>
                            <input type='hidden' name='recruit' value='$sid'>
                            <input type='submit' value='Abbruch'>
                        </form>";
                    }
                } else if ($upg_ev && (int)$upg_ev["buildingid"] === $sid) {
                    $to_id = (int)$upg_ev["soldierid"];
                    $to_name = isset($f_soldiers_meta[$to_id]) ? $f_soldiers_meta[$to_id]["obj"]->get_soldier_name() : "Einheit";
                    $to_ut = isset($f_soldiers_meta[$to_id]) ? max(1, (int)round($f_soldiers_meta[$to_id]["obj"]->get_soldier_time() * $sm_mult)) : 1;
                    $raw_goal = max(1, (int)$upg_ev["soldiergoal"]);
                    $elapsed = max(0, $now - (int)$upg_ev["buildingtime"]);
                    $rem_goal = max(1, $raw_goal - (int)floor($elapsed / $to_ut));
                    $rem_sec = max(0, $to_ut - ($elapsed % $to_ut));
                    $act_html = "Aufwertung zu <b>" . e($to_name) . "</b>: <b id='f-upg-goal-$sid'>$rem_goal</b><br>
                        <span class='js-countdown' data-seconds='$rem_sec' data-unit-time='$to_ut' data-goal='$rem_goal' data-goal-target='f-upg-goal-$sid' data-keep-params='true'>" . format_time_for_js($rem_sec) . "</span>";

                    if ($can_manage) {
                        $act_html .= "<form method='POST' action='guild.php?tab=fortress&fsub=barracks' style='margin-top: 5px;'>
                            <input type='hidden' name='fortress_action' value='cancel_train'>
                            <input type='hidden' name='fsub' value='barracks'>
                            <input type='hidden' name='recruit' value='$sid'>
                            <input type='submit' value='Abbruch'>
                        </form>";
                    }
                } else {
                    $act_html = "-";
                }
            } else if (!$can_manage) {
                $act_html = "<small style='opacity: 0.6;'>Nur Leitung</small>";
            } else {
                $max_train = min($dyn_limit, $f_space_left);
                if ($c_food > 0) $max_train = min($max_train, intdiv((int)$guild_fortress["food"], $c_food));
                if ($c_wood > 0) $max_train = min($max_train, intdiv((int)$guild_fortress["wood"], $c_wood));
                if ($c_stone > 0) $max_train = min($max_train, intdiv((int)$guild_fortress["stone"], $c_stone));
                if ($c_gold > 0) $max_train = min($max_train, intdiv((int)$guild_fortress["gold"], $c_gold));
                if ($c_vill > 0) $max_train = min($max_train, intdiv((int)$guild_fortress["villager"], $c_vill));
                $max_train = max(0, $max_train);

                $upg_options = "";
                if ($cat !== SoldierTypes::SOLDIER_TYPE_SPECIAL && $owned > 0) {
                    foreach ($f_soldiers_meta as $t_sid => $t_entry) {
                        $t_obj = $t_entry["obj"];
                        $is_higher = ($t_obj->get_soldier_required_level() > $req_lvl) || ($t_entry["is_fortress_only"] && !$is_elite);

                        if ($t_sid !== $sid && $t_obj->get_soldier_category() === $cat && $is_higher && $t_obj->get_soldier_required_level() <= $barracks_lvl) {
                            $upg_options .= "<option value='$t_sid'>Aufwertung: " . e($t_obj->get_soldier_name()) . "</option>";
                        }
                    }
                }

                $can_any = ($max_train > 0 || $upg_options !== "");
                $dis_inp = $can_any ? "" : "disabled";
                $max_btn_dis = ($max_train <= 0 && $upg_options === "") ? "disabled" : "";

                $act_html = "<form method='POST' action='guild.php?tab=fortress&fsub=barracks' style='display: flex; flex-direction: column; gap: 5px; align-items: center;'>
                    <input type='hidden' name='fortress_action' value='train'>
                    <input type='hidden' name='fsub' value='barracks'>
                    <input type='hidden' name='recruit' value='$sid'>
                    <div style='display: flex; gap: 4px; align-items: center;'>
                        <input type='text' name='count' id='f_rec_cnt_$sid' class='js-numeric-input' size='3' maxlength='2' inputmode='numeric' pattern='[0-9]*' placeholder='0' style='width: 45px; text-align: center;' $dis_inp>
                        <input type='button' value='Max.' data-on-click='fillFortressTrainMax' data-target='f_rec_cnt_$sid' data-max='$max_train' data-owned='$owned' data-dynlimit='$dyn_limit' $max_btn_dis>
                    </div>";

                if ($upg_options !== "") {
                    $act_html .= "<select name='upgrade_to' class='js-upgrade-select'><option value=''>Ausbildung</option>$upg_options</select>";
                }

                $act_html .= "<input type='submit' value='Starten' $dis_inp></form>";
            }

            $elite_badge = $is_elite ? " <small style='color: var(--link-color);'>[Festungs-Elite]</small>" : "";
            $html .= "<tr><td>
                <div class='map-legend' style='justify-content: left;'>
                    <div class='legend-item'>" . $s_obj->get_soldier_icon() . "</div>
                    <div class='legend-item'><b class='popup' id='fs_desc_$sid'>" . e($s_obj->get_soldier_name()) . " ($owned)$elite_badge
                        <div id='fs_desc_{$sid}_box' class='popupbox'>" . e($s_obj->get_soldier_description()) . "</div>
                    </b></div>
                </div>
                <div class='map-legend' style='justify-content: left; margin-top: 8px; gap: 6px;'>
                    " . $fortress_logic->render_cost_legend($guild_fortress, ["cost_food" => $c_food, "cost_wood" => $c_wood, "cost_stone" => $c_stone, "cost_gold" => $c_gold]) . "
                    <div class='legend-item'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_VILLAGER) . " " . get_resource_text($c_vill, (int)$guild_fortress["villager"]) . "</div>
                </div>
                <div class='map-legend' style='justify-content: left;'>
                    <div class='legend-item'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_ATTACK) . " " . $s_obj->get_soldier_attack() . "</div>
                    <div class='legend-item'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_DEFENSE) . " " . $s_obj->get_soldier_defense() . "</div>
                    <div class='legend-item'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_RECRUIT_TIME) . " " . convert_sec_to_str($unit_time) . "</div>
                </div>
            </td><td class='td-center'>$act_html</td></tr>";
        }
        $html .= "</table></div>";
    }

    // --- SUB-TAB 6: WALL ---
    if ($wall_lvl > 0) {
        $w_diff = max(0, $w_max - $w_hp);
        $w_def = GuildFortress::calculate_wall_defense($w_hp, $wall_lvl);
        $m_lvl = $fortress_logic->get_tech_level($f_id, TechTypes::TECH_TYPE_MAINTENANCE);
        $m_mult = max(0.3, 1.0 - ($m_lvl * MAINTENANCE_REPAIR_REDUCTION));
        $w_perc = $w_max > 0 ? min(100, ($w_hp / $w_max) * 100) : 0;

        $wall_btns = "";
        if ($can_manage) {
            foreach ([10 => "Kleine Reparatur (+10%)", 25 => "Große Reparatur (+25%)", 100 => "Vollständige Reparatur"] as $perc => $lbl) {
                $amt = ($perc === 100) ? $w_diff : min($w_diff, (int)($w_max * ($perc / 100)));
                $cost = (int)round($amt * BASE_WALL_REPAIR_COST * $m_mult);
                $can_aff = ((int)$guild_fortress["stone"] >= $cost);
                $dis = ($amt <= 0 || !$can_aff) ? "disabled" : "";
                $c_cls = !$can_aff ? "error" : "";
                $wall_btns .= "<form method='POST' action='guild.php?tab=fortress&fsub=wall' style='margin-bottom: 8px;'>
                    <input type='hidden' name='fortress_action' value='repair_wall'>
                    <input type='hidden' name='fsub' value='wall'>
                    <input type='hidden' name='repair_percent' value='$perc'>
                    <button type='submit' style='width: 100%; display: flex; justify-content: space-between; align-items: center; padding: 8px 12px;' $dis>
                        <span>$lbl</span>
                        <span>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_STONE) . " <b class='$c_cls'>" . fnum($cost) . "</b></span>
                    </button>
                </form>";
            }
        } else {
            $wall_btns = "<p style='font-size: 13px; opacity: 0.7; margin-bottom: 0;'>Nur Leader und Ratgeber können die Festungsmauer reparieren.</p>";
        }

        $html .= "<div id='fortress_sub_wall' class='js-fortress-subtab' style='display: " . ($active_sub === "wall" ? "block" : "none") . ";'>
            <div class='box-container' style='max-width: 480px; margin: 0 auto;'>
                <div class='box-header'>Festungsmauer (Stufe $wall_lvl)</div>
                <div class='box-content box-content-bg' style='padding: 15px;'>
                    <div class='split-content' style='margin-bottom: 10px;'><b>Verteidigungs-Bonus:</b><b class='passed'>+" . fnum($w_def, true) . " DEF</b></div>
                    <div style='display: flex; align-items: center; gap: 8px; margin-bottom: 5px; font-size: 14px;'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_HEALTH) . " <span>" . fnum($w_hp) . " / " . fnum($w_max) . "</span></div>
                    <div class='wall-hp-bar' style='margin-bottom: 18px;'><div style='width: $w_perc%; height: 100%; background: linear-gradient(90deg, #15803b, #2ecc71);'></div></div>
                    $wall_btns
                </div>
            </div>
        </div>";
    }

    // --- SUB-TAB 7: SHRINE ---
    if ($shrine_lvl > 0) {
        $cur_align = (int)$guild_fortress["alignment"];
        $shrine_cost = SHRINE_CHANGE_COST * FORTRESS_COST_MULTIPLIER;
        $res_aligns = $db_instance->execute_query(
            "SELECT * FROM shrine_alignments WHERE required_level <= ? ORDER BY required_level",
            [$shrine_lvl]
        );

        $html .= "<div id='fortress_sub_shrine' class='js-fortress-subtab' style='display: " . ($active_sub === "shrine" ? "block" : "none") . ";'>";
        $html .= "<p style='margin-top: 0;'>Wähle die Gesinnung für die Gildenfestung. Ein Wechsel kostet <b>" . fnum($shrine_cost, true) . " Gold</b>.</p>";
        if ($can_manage) {
            $html .= "<form method='POST' action='guild.php?tab=fortress&fsub=shrine' style='margin-bottom: 18px;'>
                <input type='hidden' name='fortress_action' value='reset_align'>
                <input type='hidden' name='fsub' value='shrine'>
                <button type='submit' " . ($cur_align === AlignmentTypes::ALIGN_NONE ? "disabled" : "") . ">Gesinnung ablegen</button>
            </form>";
        }

        $html .= "<div style='max-width: 520px; margin: 0 auto;'>";
        while ($al = $res_aligns->fetch_assoc()) {
            $is_act = ($cur_align === (int)$al["id"]);
            $act_style = $is_act ? " border: 2px solid var(--link-color); background: var(--box-selected);" : "";
            $b_val = fdec(((float)$al["base_bonus"] + ($f_rites_lvl * SHRINE_TECH_STEP)) * 100);
            $m_val = fdec(((float)$al["base_malus"] + ($f_rites_lvl * SHRINE_TECH_STEP)) * 100);
            $al_btn = $can_manage
                ? "<form method='POST' action='guild.php?tab=fortress&fsub=shrine'>
                       <input type='hidden' name='fortress_action' value='choose_align'>
                       <input type='hidden' name='fsub' value='shrine'>
                       <input type='hidden' name='alignment_id' value='{$al["id"]}'>
                       <button type='submit' " . ($is_act ? "disabled" : "") . ">" . ($is_act ? "Bereits gewählt" : "Dienen") . "</button>
                   </form>"
                : ($is_act ? "<b class='passed'>Aktiv</b>" : "");

            $html .= "<div class='box-container' style='margin-bottom: 14px;$act_style'>
                <div class='box-header'>" . e($al["name"]) . "</div>
                <div class='box-content box-content-bg' style='padding: 12px;'>
                    <span class='passed'>+$b_val% " . e($al["bonus_text"]) . "</span><br>
                    <span class='error'>-$m_val% " . e($al["malus_text"]) . "</span><br><br>
                    $al_btn
                </div>
            </div>";
        }
        $html .= "</div></div>";
    }

    if ($wt_lvl > 0) {
        $intel_lvl = $fortress_logic->get_tech_level($f_id, TechTypes::TECH_TYPE_ARCANE_INTEL);

        $alerts_html = "";
        if (!empty($inc_attacks)) {
            $alerts_html .= "<table class='table' style='width: 100%; margin-top: 15px;'>
            <tr><td class='td-gradient'><b>Feindliche Festungs-Angriffe</b></td><td class='td-gradient td-center'><b>Ankunft</b></td></tr>";

            foreach ($inc_attacks as $ia) {
                $eid = (int)$ia["eventid"];
                $diff = max(0, (int)$ia["arrivaltime"] - $now);
                $t_disp = ($intel_lvl >= 1)
                    ? "<span class='js-countdown' data-seconds='$diff' data-no-reload='true'>" . format_time_for_js($diff) . "</span>"
                    : "Unbekannt";
                $alerts_html .= "<tr class='tr-hover td-cursor' data-on-click='openOverlay' data-url='ajax/watchtower_alert_view.php?id=$eid' data-title='Festungs-Wachturm'>
                <td class='error'><b>Angriff auf " . e($guild_fortress["name"]) . "</b></td>
                <td class='td-center'><b>$t_disp</b></td>
            </tr>";
            }

            $alerts_html .= "</table>";
        } else {
            $alerts_html = "<p class='no-event' style='margin-top: 15px;'>Aktuell wurden keine feindlichen Angriffe gesichtet.</p>";
        }

        $html .= "<div id='fortress_sub_watchtower' class='js-fortress-subtab' style='display: " . ($active_sub === "watchtower" ? "block" : "none") . ";'>
            <div class='box-container' style='max-width: 520px; margin: 0 auto;'>
                <div class='box-header'>Festungs-Wachturm (Stufe $wt_lvl)</div>
                <div class='box-content box-content-bg' style='padding: 15px;'>
                    <div class='split-content' style='margin-bottom: 6px;'><b>Sichtweite:</b><b class='passed'>" . convert_sec_to_str($wt_vis) . "</b></div>
                    <div class='split-content'><b>Arkane Aufklärung:</b><b>Stufe $intel_lvl / 5</b></div>
                    $alerts_html
                </div>
            </div>
        </div>";
    }

    if ($mkt_lvl > 0) {
        $f_daily = $fortress_logic->get_daily_trades_info($f_id);
        $f_mkt_cap = $fortress_logic->get_market_capacity($f_id);
        $f_daily_full = $f_daily["is_full"];
        $fm_dis = $f_daily_full ? "disabled" : "";

        $f_stocks_js = [
            ResourceTypes::RESOURCE_TYPE_FOOD => (int)$guild_fortress["food"],
            ResourceTypes::RESOURCE_TYPE_WOOD => (int)$guild_fortress["wood"],
            ResourceTypes::RESOURCE_TYPE_STONE => (int)$guild_fortress["stone"],
            ResourceTypes::RESOURCE_TYPE_GOLD => (int)$guild_fortress["gold"],
        ];

        $g_ores_js = [
            "coal" => $guild_logic->get_storage_amount("coal"),
            "iron" => $guild_logic->get_storage_amount("iron"),
            "sapphire" => $guild_logic->get_storage_amount("sapphire"),
            "diamond" => $guild_logic->get_storage_amount("diamond"),
        ];
        $render_ore_fees = static function (array $fee_map, array $stock_map): array {
            $ore_icon_map = [
                "coal" => ResourceTypes::RESOURCE_TYPE_COAL,
                "iron" => ResourceTypes::RESOURCE_TYPE_IRON,
                "sapphire" => ResourceTypes::RESOURCE_TYPE_SAPPHIRE,
                "diamond" => ResourceTypes::RESOURCE_TYPE_DIAMOND,
            ];
            $parts = [];
            $can_afford = true;

            foreach ($ore_icon_map as $ore => $res_id) {
                $amt = (int)($fee_map[$ore] ?? 0);
                if ($amt <= 0) continue;

                $have = (int)($stock_map[$ore] ?? 0);
                if ($have < $amt) $can_afford = false;

                $parts[] = "<span style='display: inline-flex; align-items: center; gap: 3px; white-space: nowrap;'>"
                    . get_resource_icon($res_id) . " " . get_resource_text($amt, $have) . "</span>";
            }
            return [
                "html" => !empty($parts) ? implode(" ", $parts) : "-",
                "can_afford" => $can_afford,
            ];
        };

        $html .= "<div id='fortress_sub_marketplace' class='js-fortress-subtab' style='display: " . ($active_sub === "marketplace" ? "block" : "none") . ";'>";
        $html .= "<div class='info-box marketplace-daily-box'>
            <img src='images/icons/icon_building10.png' class='buildable-icons' alt='Marktplatz'>
            <span>
                <b>Heutige Festungs-Handelsaktionen:</b> {$f_daily["current"]} von {$f_daily["max"]}<br>
                <b>Kapazität:</b> Max. " . fnum($f_mkt_cap) . " pro Angebot (nur Festung &harr; Festung)
            </span>
        </div>";

        if ($can_manage) {
            $html .= "<form method='POST' action='guild.php?tab=fortress&fsub=marketplace' id='fortress-market-form'>
            <input type='hidden' name='fortress_action' value='market_create'>
            <input type='hidden' name='fsub' value='marketplace'>
            <table class='table marketplace-form-table' style='margin-bottom: 18px; max-width: 700px; width: 100%;'>
                <tr>
                    <td>
                        <label for='fm_sv'>Festung bietet:</label><br>
                        <input type='text' name='sv' id='fm_sv' size='6' maxlength='7' inputmode='numeric' pattern='[0-9]*' placeholder='0' $fm_dis>
                        <select name='s' id='fm_s' class='marketplace-dropdown' $fm_dis>
                            <option value='" . ResourceTypes::RESOURCE_TYPE_FOOD . "'>Nahrung</option>
                            <option value='" . ResourceTypes::RESOURCE_TYPE_WOOD . "'>Holz</option>
                            <option value='" . ResourceTypes::RESOURCE_TYPE_STONE . "'>Stein</option>
                            <option value='" . ResourceTypes::RESOURCE_TYPE_GOLD . "'>Gold</option>
                        </select>
                    </td>
                    <td>
                        <label for='fm_dv'>Festung sucht:</label><br>
                        <input type='text' name='dv' id='fm_dv' size='6' maxlength='7' inputmode='numeric' pattern='[0-9]*' placeholder='0' $fm_dis>
                        <select name='d' id='fm_d' class='marketplace-dropdown' $fm_dis>
                            <option value='" . ResourceTypes::RESOURCE_TYPE_FOOD . "'>Nahrung</option>
                            <option value='" . ResourceTypes::RESOURCE_TYPE_WOOD . "' selected>Holz</option>
                            <option value='" . ResourceTypes::RESOURCE_TYPE_STONE . "'>Stein</option>
                            <option value='" . ResourceTypes::RESOURCE_TYPE_GOLD . "'>Gold</option>
                        </select>
                    </td>
                    <td style='width: 190px; text-align: center; font-size: 13px;'>
                        <div class='popup' id='fm_fee_info'>
                            <div style='display: flex; flex-direction: column; align-items: center; gap: 4px;'>
                                <div><small style='opacity: 0.8;'>Einstellgebühr:</small><div id='fm-live-listing-fee' style='display: flex; gap: 6px; justify-content: center; flex-wrap: wrap;'>-</div></div>
                                <div><small style='opacity: 0.8;'>Käufer-Gebühr:</small><div id='fm-live-buyer-fee' style='display: flex; gap: 6px; justify-content: center; flex-wrap: wrap;'>-</div></div>
                            </div>
                            <div id='fm_fee_info_box' class='popupbox' style='text-align: left; min-width: 250px;'>
                                <b>Spezialerz-Gebühren (Gilden-Schatzkammer):</b><br>
                                Die Einstellgebühr wird sofort aus der Schatzkammer abgebucht.<br>
                                <i class='error'>Bei Löschung KEIN Refund – erst bei Ablauf.</i><br><br>
                                <b>Käufer-Gebühr:</b> Wird bei Annahme aus der Schatzkammer des Käufers bezahlt.
                            </div>
                        </div>
                    </td>
                    <td class='td-center' style='width: 140px;'>
                        <input type='submit' id='fm_submit' value='Einstellen' disabled>
                    </td>
                </tr>
            </table>
        </form>
        <div id='fortress-market-config'
             data-stocks='" . e(json_encode($f_stocks_js)) . "'
             data-guild-ores='" . e(json_encode($g_ores_js)) . "'
             data-ore-fees='" . e(json_encode(FORTRESS_MARKET_ORE_FEES)) . "'
             data-fee-step='" . FORTRESS_MARKET_FEE_STEP . "'
             data-listing-mult='" . FORTRESS_MARKET_LISTING_FEE_MULT . "'
             data-max-cap='$f_mkt_cap'
             data-max-ratio='" . MAX_MARKET_RATIO . "'
             data-daily-full='" . ($f_daily_full ? "true" : "false") . "'
             style='display: none;'></div>";
        }

        $html .= "<div class='title-border'>Festungs-Handelsangebote</div>";
        if (!empty($f_offers)) {
            $map_mkt = new Map($user);
            $html .= "<table class='table marketplace-table' style='max-width: 700px; width: 100%;'>
            <colgroup>
                <col style='width: 24%;'>
                <col style='width: 26%;'>
                <col style='width: 13%;'>
                <col style='width: 12%;'>
                <col style='width: 18%;'>
                <col style='width: 7%;'>
            </colgroup>
            <tr>
                <td class='td-center td-gradient'><b>Festung</b></td>
                <td class='td-center td-gradient'><b>Bietet &harr; Sucht</b></td>
                <td class='td-center td-gradient'><b>Ankunft</b></td>
                <td class='td-center td-gradient'><b>Endet in</b></td>
                <td class='td-center td-gradient' colspan='2'><b>Gebühr</b></td>
            </tr>";
            foreach ($f_offers as $fo) {
                $offer_fees = GuildFortress::calculate_market_fees(
                    (int)$fo["supply"], (int)$fo["supplyvalue"],
                    (int)$fo["demand"], (int)$fo["demandvalue"]
                );
                $fee_view = $render_ore_fees($offer_fees["buyer"], $g_ores_js);

                $is_own_offer = ((int)$fo["fortress_id"] === $f_id);
                $rem = max(0, (int)$fo["expires_at"] - $now);
                $arr_str = $is_own_offer
                    ? "-"
                    : convert_sec_to_str($map_mkt->get_fortress_caravan_time($fx, $fy, (int)$fo["mapx"], (int)$fo["mapy"], $f_id), true);

                $act_cell = "-";
                if ($can_manage) {
                    if ($is_own_offer) {
                        $act_cell = "<form method='POST' action='guild.php?tab=fortress&fsub=marketplace' style='margin: 0;'>
                        <input type='hidden' name='fortress_action' value='market_cancel'>
                        <input type='hidden' name='fsub' value='marketplace'>
                        <input type='hidden' name='offer_id' value='{$fo["offerid"]}'>
                        <input type='submit' class='btn-delete' value='' title='Angebot löschen'>
                    </form>";
                    } else {
                        $can_aff_demand = ($f_stocks_js[(int)$fo["demand"]] ?? 0) >= (int)$fo["demandvalue"];
                        $acc_dis = ($f_daily_full || !$can_aff_demand || !$fee_view["can_afford"]) ? "disabled" : "";
                        $act_cell = "<form method='POST' action='guild.php?tab=fortress&fsub=marketplace' style='margin: 0;'>
                        <input type='hidden' name='fortress_action' value='market_accept'>
                        <input type='hidden' name='fsub' value='marketplace'>
                        <input type='hidden' name='offer_id' value='{$fo["offerid"]}'>
                        <input type='submit' class='btn-accept' value='' title='Angebot annehmen' $acc_dis>
                    </form>";
                    }
                }

                $g_badge = "<span style='cursor: pointer;' data-on-click='openGuildInfo' data-id='{$fo["guild_id"]}'><b style='color: var(--link-color);'>[" . e($fo["guild_tag"]) . "]</b> " . e($fo["fortress_name"]) . "</span>";
                $html .= "<tr>
                <td>$g_badge</td>
                <td class='td-center'>
                    <div class='trade-item-stack'>
                        <span>" . get_resource_icon((int)$fo["supply"]) . fnum((int)$fo["supplyvalue"]) . "</span>
                        <span class='trade-arrow'>&#10234;</span>
                        <span>" . get_resource_icon((int)$fo["demand"]) . fnum((int)$fo["demandvalue"]) . "</span>
                    </div>
                </td>
                <td class='td-center'>$arr_str</td>
                <td class='td-center'><span class='js-countdown' data-seconds='$rem' data-keep-params='true'>" . format_time_for_js($rem) . "</span></td>
                <td class='td-center'><div style='display: flex; flex-wrap: wrap; gap: 4px; justify-content: center; font-size: 13px;'>{$fee_view["html"]}</div></td>
                <td class='td-center'>$act_cell</td>
            </tr>";
            }
            $html .= "</table>";
        } else {
            $html .= "<p class='no-event'>Derzeit gibt es keine Festungs-Handelsangebote.</p>";
        }

        if (!empty($f_deliveries)) {
            $html .= "<div class='title-border' style='margin-top: 25px;'>Eingehende Warenlieferungen (" . count($f_deliveries) . ")</div>";
            $html .= "<table class='table' style='max-width: 700px; width: 100%;'>
            <tr>
                <td class='td-center td-gradient'><b>Herkunft</b></td>
                <td class='td-center td-gradient'><b>Ressourcen</b></td>
                <td class='td-center td-gradient'><b>Ankunft</b></td>
            </tr>";
            foreach ($f_deliveries as $fd) {
                $diff = max(0, (int)$fd["arrivaltime"] - $now);
                $origin_lbl = !empty($fd["source_fortress_id"])
                    ? ("[" . e($fd["src_guild_tag"] ?? "") . "] " . e($fd["src_fortress_name"] ?? "Festung"))
                    : ("Mitglied: <b>" . e($fd["sender_name"] ?? "Unbekannt") . "</b>");
                $items = render_loot_items([
                    ResourceTypes::RESOURCE_TYPE_FOOD => (int)$fd["loot_food"],
                    ResourceTypes::RESOURCE_TYPE_WOOD => (int)$fd["loot_wood"],
                    ResourceTypes::RESOURCE_TYPE_STONE => (int)$fd["loot_stone"],
                    ResourceTypes::RESOURCE_TYPE_GOLD => (int)$fd["loot_gold"],
                ]);
                $html .= "<tr>
                <td class='td-center'>$origin_lbl<br><small style='opacity: 0.7;'>" . e($fd["buildingname"]) . "</small></td>
                <td class='td-center'><div style='display: flex; flex-wrap: wrap; gap: 6px; justify-content: center;'>" . implode("", $items) . "</div></td>
                <td class='td-center'><span class='js-countdown' data-seconds='$diff' data-keep-params='true'>" . format_time_for_js($diff) . "</span></td>
            </tr>";
            }
            $html .= "</table>";
        }

        $html .= "</div>";
    }
}

echo $html;