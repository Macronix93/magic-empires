<?php
require_once("../includes/ajax_core.php");

$uid = $user->get_user_id();
$my_gid = $user->get_user_guild_id();
$target_fid = get_int("target_id");
$fortress_logic = new GuildFortress();

$exit_err = static function (string $msg): never {
    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        send_json(["success" => false, "error" => $msg]);
    }

    echo "<div id='modal-title-data' data-title='Festungs-Marsch' data-width='550px' style='display: none;'></div>";
    echo "<div style='text-align: center; max-width: 520px; margin: 0 auto;'>" . show_error_box($msg) . "</div>";
    exit;
};

if ($my_gid <= 0) {
    $exit_err("Du bist Mitglied keiner Gilde!");
}

$perms = new Guild($user, $my_gid)->get_user_permissions($uid);
if (!$perms["can_edit_settings"]) {
    $exit_err("Nur Leader und Ratgeber können Festungs-Truppen gegen feindliche Festungen entsenden!");
}

$my_f = $fortress_logic->get_by_guild_id($my_gid);
if (!$my_f || empty($my_f["is_built"])) {
    $exit_err("Deine Gilde benötigt zuerst eine fertiggestellte Gildenfestung!");
}

$my_fid = (int)$my_f["id"];

$target_f = $db_instance->execute_query(
    "SELECT gf.*, g.name AS guild_name, g.tag AS guild_tag
     FROM guild_fortresses gf
     JOIN guilds g ON g.id = gf.guild_id
     WHERE gf.id = ?",
    [$target_fid]
)->fetch_assoc();

if (!$target_f || empty($target_f["is_built"])) {
    $exit_err("Diese Ziel-Festung existiert nicht oder befindet sich noch im Bau!");
}

if ((int)$target_f["guild_id"] === $my_gid) {
    $exit_err("Du kannst deine eigene Gildenfestung nicht angreifen!");
}

$cmd_stats = $fortress_logic->get_command_stats($my_fid);
$already_sent = (int)$db_instance->execute_query(
    "SELECT COUNT(*) FROM events WHERE source_fortress_id = ? AND targetid = ? AND actionid = ?",
    [$my_fid, $target_fid, ActionTypes::ACTION_FORTRESS_SEND_TROOPS]
)->fetch_column();

if ($already_sent > 0) {
    $exit_err("Eure Festung hat bereits einen Marsch zu dieser Ziel-Festung laufen!");
}

$soldiers_meta = $fortress_logic->fetch_allowed_soldiers();
$available = $fortress_logic->get_combined_available_troops($my_fid);

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $raw_soldiers = is_array($_POST["soldiers"] ?? null) ? $_POST["soldiers"] : [];
    $clean = [];

    foreach ($raw_soldiers as $raw_id => $raw_cnt) {
        if (!is_scalar($raw_cnt)) $exit_err("Ungültige Einheitenanzahl!");

        $id_str = (string)$raw_id;
        if (!ctype_digit($id_str) || (string)(int)$id_str !== $id_str) $exit_err("Ungültige Einheiten-ID!");

        $sid = (int)$id_str;
        if (!isset($soldiers_meta[$sid])) $exit_err("Diese Einheit kann nicht entsandt werden!");

        $cnt_str = trim((string)$raw_cnt);

        if ($cnt_str === "" || $cnt_str === "0") continue;

        if (!ctype_digit($cnt_str) || strlen($cnt_str) > 9) $exit_err("Ungültige Einheitenanzahl!");

        $cnt = (int)$cnt_str;
        if ($cnt > 0) $clean[$sid] = $cnt;
    }

    $res = $fortress_logic->launch_fortress_march($user, $target_fid, $clean);
    if (!$res["success"]) {
        send_json(["success" => false, "error" => $res["error"]]);
    }

    if (str_contains(post_str("from_page"), "guild.php")) {
        flash_success($res["message"]);
    }

    send_json(["success" => true, "message" => $res["message"]]);
}

$map = new Map($user);
$normal_time = $map->get_fortress_arrival_time((int)$my_f["mapx"], (int)$my_f["mapy"], (int)$target_f["mapx"], (int)$target_f["mapy"], $my_fid);
$scout_time = $map->get_fortress_arrival_time((int)$my_f["mapx"], (int)$my_f["mapy"], (int)$target_f["mapx"], (int)$target_f["mapy"], $my_fid, true);
$modifiers = $fortress_logic->get_combat_modifiers($my_fid);

$end_x = (int)$target_f["mapx"] + FORTRESS_GRID_SIZE - 1;
$end_y = (int)$target_f["mapy"] + FORTRESS_GRID_SIZE - 1;
$total_units_available = array_sum(array_column($available, "total"));

$category_counts = SoldierTypes::get_empty_category_map();
foreach ($available as $sid => $av) {
    if (!isset($soldiers_meta[$sid])) continue;

    $cat = $soldiers_meta[$sid]["obj"]->get_soldier_category();
    $category_counts[$cat] += $av["total"];
}

$first_active_cat = -1;
foreach ($category_counts as $cid => $cnt) {
    if ($cnt > 0) {
        $first_active_cat = $cid;
        break;
    }
}
$show_all_checked = (($_COOKIE["me_list_view"] ?? "0") === "1");

$view = "";
if ($cmd_stats["is_full"]) {
    $view .= show_warning_box("<b>Befehlslimit erreicht:</b> Eure Festung führt bereits {$cmd_stats["occupied"]}/{$cmd_stats["max"]} Märsche aus.");
}
$view .= "<div id='stealth-warning-box' style='display: none; margin-bottom: 10px;'></div>
<div class='title-border'>Ziel: " . e($target_f["name"]) . "</div>
<table class='table' style='margin-top: 15px; max-width: 500px; text-align: left;'>
    <tr><td class='td-mapinfo'><b>Gilde</b></td><td><b style='color: var(--link-color);'>[" . e($target_f["guild_tag"]) . "]</b> " . e($target_f["guild_name"]) . "</td></tr>
    <tr><td class='td-mapinfo'><b>Gebiet</b></td><td>{$target_f["mapx"]}:{$target_f["mapy"]} – $end_x:$end_y</td></tr>
    <tr><td class='td-mapinfo'><b>Befehle</b></td><td>{$cmd_stats["occupied"]} / {$cmd_stats["max"]}</td></tr>
    <tr>
        <td class='td-mapinfo'><b>Ankunftszeit</b></td>
        <td>
            <span id='fortress-march-time-display'
                  data-normal-time='" . e(convert_sec_to_str($normal_time)) . "'
                  data-scout-time='" . e(convert_sec_to_str($scout_time)) . "'>" . convert_sec_to_str($normal_time) . "</span>
            <br><small style='opacity: 0.75;'>(Reine Spionage: " . convert_sec_to_str($scout_time) . ")</small>
        </td>
    </tr>
</table>";

if ($total_units_available <= 0) {
    $view .= "<div style='margin-top: 20px;'>" . show_warning_box("In deiner Gildenfestung stehen aktuell keine Truppen bereit.") . "</div>";
} else {
    $view .= "<form action='javascript:void(0);'
                    data-ajax-url='ajax/fortress_send_troops.php?target_id=$target_fid'
                    method='POST' id='send-troops-form'
                    data-on-submit='submitSendTroopsForm'
                    data-is-fortress-attack='true'
                    data-target-fortress-id='$target_fid'
                    data-scout-id='" . Soldiers::SOLDIER_SCOUT . "'
                    data-thief-id='" . Soldiers::SOLDIER_THIEF . "'>
        <div id='troop-summary-container' style='display: none; flex-direction: column; align-items: center;'>
            <div class='title-border' style='margin-bottom: 10px; margin-top: 15px;'>
                Gewählte Streitmacht <span class='battle-report-troops-origin' style='letter-spacing: normal;'>(<span id='troop-summary-count'>0</span>)</span>
            </div>
            <div id='troop-summary-list' style='display: flex; gap: 5px; justify-content: center; align-items: center; flex-wrap: wrap;'></div>
            <div id='troop-summary-totals' style='width: 100%; display: flex; justify-content: center; margin-top: 15px;'></div>
        </div>
        <div id='troop-action-buttons' style='display: flex; align-items: center; justify-content: center; gap: 10px; margin: 20px;'>
            <input type='submit' value='Aus Festung entsenden' disabled>
            <input type='button' value='Alle wählen' data-on-click='selectAllTroops' " . ($cmd_stats["is_full"] ? "disabled" : "") . ">
            <input type='button' value='X' data-on-click='clearAllTroops' style='width: 32px;'>
        </div>";

    $categories = SoldierTypes::get_labels();
    $view .= "<div class='tab' id='sendtroops-tabs' style='margin: 0 auto 10px auto; max-width: 500px; text-align: center; " . ($show_all_checked ? "display: none;" : "") . "'>";
    foreach ($categories as $cid => $cname) {
        if ($cid === SoldierTypes::SOLDIER_TYPE_SUPPORT) continue;

        if (($category_counts[$cid] ?? 0) > 0) {
            $act = ($cid === $first_active_cat) ? "active" : "";
            $view .= "<div class='tablinks $act' data-on-click='filterSendTroops' data-category='$cid'>$cname</div>";
        } else {
            $view .= "<div class='tablinks tab-disabled'>$cname</div>";
        }
    }
    $view .= "</div>";

    $view .= "<table class='table send-selection-table' style='max-width: 500px;'>
        <colgroup><col style='width: auto;'><col style='width: 130px;'></colgroup>
        <tr id='sendtroops-header' style='" . ($show_all_checked ? "display: none;" : "") . "'>
            <td class='td-center td-gradient'>Einheit</td>
            <td class='td-center td-gradient'>Anzahl</td>
        </tr>";

    $prev_cat = -1;
    $cat_names = [
        SoldierTypes::SOLDIER_TYPE_INFANTRY => "Infanterie",
        SoldierTypes::SOLDIER_TYPE_CAVALRY => "Kavallerie",
        SoldierTypes::SOLDIER_TYPE_ARCHERS => "Fernkampf",
        SoldierTypes::SOLDIER_TYPE_SPECIAL => "Spezialeinheiten",
    ];

    foreach ($soldiers_meta as $sid => $entry) {
        if (empty($available[$sid]["total"])) continue;

        $s_obj = $entry["obj"];
        $unit_cat = $s_obj->get_soldier_category();
        $tot_cnt = $available[$sid]["total"];
        $own_cnt = $available[$sid]["own"];
        $st_cnt = $available[$sid]["stationed"];

        if ($prev_cat !== $unit_cat) {
            $prev_cat = $unit_cat;
            $div_style = $show_all_checked ? "" : "display: none;";
            $view .= "<tr class='unit-category-divider' style='$div_style'>
                <td class='td-center td-gradient'><b>" . ($cat_names[$unit_cat] ?? "") . "</b></td>
                <td class='td-center td-gradient'><b>Anzahl</b></td>
            </tr>";
        }

        $stats = CombatEngine::calculate_unit_stats($s_obj->get_soldier_attack(), $s_obj->get_soldier_defense(), $unit_cat, $modifiers);
        $row_style = ($show_all_checked || $unit_cat === $first_active_cat) ? "" : "display: none;";
        $split_hint = ($own_cnt > 0 && $st_cnt > 0)
            ? "<small style='opacity: 0.7; display: block;'>Festung: " . fnum($own_cnt, true) . " | Gilde: " . fnum($st_cnt, true) . "</small>"
            : "";
        $dis_attr = $cmd_stats["is_full"] ? "disabled" : "";

        $view .= "<tr class='unit-row' data-unit-category='$unit_cat' style='$row_style'>
            <td>
                <div class='image-and-user' style='margin-bottom: 5px;'>" . $s_obj->get_soldier_icon() . " <div><b>" . e($s_obj->get_soldier_name()) . " (" . fnum($tot_cnt, true) . ")</b>$split_hint</div></div>
                <div class='map-legend' style='justify-content: left;'>
                    <div class='legend-item' style='width: 60px;'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_ATTACK) . " {$stats["atk"]}</div>
                    <div class='legend-item' style='margin-left: 15px;'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_DEFENSE) . " {$stats["def"]}</div>
                </div>
            </td>
            <td class='td-center'>
                <div style='display: flex; gap: 5px; align-items: center; justify-content: center;'>
                    <input type='text' id='sol_$sid' name='soldiers[$sid]' size='5' maxlength='6' inputmode='numeric' pattern='[0-9]*'
                           class='js-unit-input' data-name='" . e($s_obj->get_soldier_name()) . "' data-id='$sid'
                           data-icon='" . e($s_obj->get_soldier_icon_name()) . "' data-max='$tot_cnt'
                           data-atk='{$stats["atk"]}' data-def='{$stats["def"]}' $dis_attr>
                    <input type='button' value='Max.' data-on-click='fillMaxAndRefresh' data-target='sol_$sid' data-value='$tot_cnt' tabindex='-1' $dis_attr>
                    <input type='button' value='X' data-on-click='resetUnitAndRefresh' data-target='sol_$sid' style='width: 32px;' tabindex='-1' $dis_attr>
                </div>
            </td>
        </tr>";
    }
    $view .= "</table></form>";
}

echo "<div id='modal-title-data' data-title='Festungs-Marsch: " . e($target_f["name"]) . "' data-width='850px' style='display: none;'></div>";
echo "<div style='padding: 10px; max-width: 850px; margin: 0 auto; box-sizing: border-box; text-align: left;'>$view</div>";