<?php
require_once("includes/core.php");

$user->check_user_login();

Achievement::unlock($user->get_user_id(), AchievementTypes::ACHIEVEMENT_SECRET_TECHTREE);

$dependency_text = "";

// Current kingdom
$current_kid = $user->get_current_kingdom();
$main_kid = $user->get_main_kingdom();
$kingdom = new Kingdom($current_kid);
$main_k = ($current_kid === $main_kid) ? $kingdom : new Kingdom($main_kid);

// Fetch all buildings and their dependencies
$buildings = $kingdom->fetch_all_kingdom_buildings();
$techs = $kingdom->fetch_all_kingdom_techs();

if ($current_kid === $main_kid) {
    $main_buildings = $buildings;
    $main_techs = $techs;
    $embassy_level = $buildings[BuildingTypes::BUILDING_EMBASSY]->get_building_level();
} else {
    $main_buildings = $main_k->fetch_all_kingdom_buildings();
    $main_techs = $main_k->fetch_all_kingdom_techs();
    $embassy_level = $main_buildings[BuildingTypes::BUILDING_EMBASSY]->get_building_level();
}

// Check guild and tab beforehand
$my_guild_id = $user->get_user_guild_id();
$in_guild = ($my_guild_id > 0);
$has_embassy = ($embassy_level > 0);

$active_tab = get_str("tab", "kingdom");
if (!$in_guild || !in_array($active_tab, ["kingdom", "fortress"], true)) {
    $active_tab = "kingdom";
}

// Load guild fortress data
$fl = null;
$gf = null;
$has_built_fortress = false;
$fortress_id = 0;
$f_barracks_lvl = 0;

if ($in_guild) {
    $fl = new GuildFortress();
    $gf = $fl->get_by_guild_id($my_guild_id);
    $has_built_fortress = ($gf !== null && !empty($gf["is_built"]));
    $fortress_id = $has_built_fortress ? (int)$gf["id"] : 0;

    $view .= "<div class='tab' style='margin: 0 auto 12px auto; max-width: 380px;'>
        <div class='tablinks " . ($active_tab === "kingdom" ? "active" : "") . "' data-on-click='switchTechtreeTab' data-tab='kingdom' style='padding: 6px;'>Königreich</div>
        <div class='tablinks " . ($active_tab === "fortress" ? "active" : "") . "' data-on-click='switchTechtreeTab' data-tab='fortress' style='padding: 6px;'>Gildenfestung</div>
    </div>";
}

$view .= "<p style='font-style: italic; margin-top: 0;'>Klicke oder tippe auf einen Listeneintrag, um mehr zu erfahren.</p>";

// --- TAB 1: KINGDOM ---
$view .= "<div id='techtree_kingdom' class='js-techtree-tab' style='display: " . ($active_tab === "kingdom" ? "block" : "none") . ";'>";
$view .= '<div class="title-border">Gebäude-Struktur</div>';
$view .= '<table class="table">
    <tr>
        <td class="td-center td-gradient" colspan="2">
            <b>Gebäude</b></td>
        <td class="td-center td-gradient">
            <b>Voraussetzungen</b></td>
    </tr>';

foreach ($buildings as $i => $building_obj) {
    $is_embassy = ($i === BuildingTypes::BUILDING_EMBASSY);
    $target_buildings = $is_embassy ? $main_buildings : $buildings;

    $current_building_level = $target_buildings[$i]->get_building_level();
    $building_dependencies = $building_obj->get_building_dependencies();

    if (!empty($building_dependencies)) {
        foreach ($building_dependencies as $dependency) {
            $level_of_dependency_building = $target_buildings[$dependency["dependencyid"]]->get_building_level();

            if ($dependency["dependencylevel"] > $level_of_dependency_building) {
                $dependency_text .= " <span class='error' style='white-space: nowrap;'>" . $target_buildings[$dependency["dependencyid"]]->get_building_name() . " (" . $dependency["dependencylevel"] . ")</span>";
            } else {
                $dependency_text .= " <span class='passed' style='white-space: nowrap;'>" . $target_buildings[$dependency["dependencyid"]]->get_building_name() . " (" . $dependency["dependencylevel"] . ")</span>";
            }
        }
    } else {
        $dependency_text = "<span style='white-space: nowrap;'>Keine</span>";
    }

    $view .= "<tr class='tr-hover td-cursor' data-on-click='openOverlay' data-url='ajax/techinfo.php?bid=" . e($i) . "' data-title='Gebäude-Info'>
                <td class='td-center' style='width: 5%;'>" . $building_obj->get_building_icon() . "</td>
                <td style='width: 35%;'>" . $building_obj->get_building_name() . " ($current_building_level)</td>
                <td class='techtree-requirements'>" . (!empty($dependency_text) ? $dependency_text : "-") . "</td>
            </tr>";

    $dependency_text = "";
}

$view .= '</table><br>';

$uni_techs = [];
$smithy_techs = [];

foreach ($techs as $t) {
    if ($t->get_origin_building() === BuildingTypes::BUILDING_SMITHY) {
        $smithy_techs[] = $t;
    } else {
        $uni_techs[] = $t;
    }
}

$render_tech_table = function ($tech_array, $title, $info_title) use ($buildings, $techs, $main_buildings, $main_techs, $current_kid, $main_k) {
    $html = '<div class="title-border">' . $title . '</div>';
    $html .= '<table class="table">
        <tr>
            <td class="td-center td-gradient" colspan="2"><b>Forschung</b></td>
            <td class="td-center td-gradient"><b>Voraussetzungen</b></td>
        </tr>';

    foreach ($tech_array as $t) {
        $is_imperial = ($t->get_tech_id() === TechTypes::TECH_TYPE_IMPERIAL);
        $target_buildings = $is_imperial ? $main_buildings : $buildings;
        $target_techs = $is_imperial ? $main_techs : $techs;

        $current_tech_level = $target_techs[$t->get_tech_id()]->get_tech_level();
        $tech_dependencies = $t->get_tech_dependencies();
        $dependency_text = "";

        if (!empty($tech_dependencies)) {
            foreach ($tech_dependencies as $dependency) {
                // Building dependencies
                if (isset($dependency["dependencyid"]) && $dependency["dependencyid"] !== -1) {
                    $needed = $dependency["dependencylevel"];
                    $current = $target_buildings[$dependency["dependencyid"]]->get_building_level();
                    $class = ($needed > $current) ? 'error' : 'passed';
                    $dependency_text .= " <span class='$class' style='white-space: nowrap;'>{$target_buildings[$dependency["dependencyid"]]->get_building_name()} ($needed)</span>";
                }
                // Tech dependencies
                if (isset($dependency["techdepid"]) && $dependency["techdepid"] !== -1) {
                    $needed = $dependency["techdeplevel"];
                    $current = $target_techs[$dependency["techdepid"]]->get_tech_level();
                    $class = ($needed > $current) ? 'error' : 'passed';
                    $dependency_text .= " <span class='$class' style='white-space: nowrap;'>{$target_techs[$dependency["techdepid"]]->get_tech_name()} ($needed)</span>";
                }
            }
        } else {
            $dependency_text = " - ";
        }

        if ($is_imperial && $current_kid !== $main_k->get_kingdom_id()) {
            $dependency_text = "Nur in <i>" . $main_k->get_kingdom_name() . "</i>";
        }

        $html .= "<tr class='tr-hover td-cursor' data-on-click='openOverlay' data-url='ajax/techinfo.php?tid=" . e($t->get_tech_id()) . "' data-title='$info_title'>
                    <td class='td-center' style='width: 5%;'>{$t->get_tech_icon()}</td>
                    <td style='width: 35%;'>{$t->get_tech_name()} ($current_tech_level)</td>
                    <td class='techtree-requirements'>$dependency_text</td>
                </tr>";
    }
    $html .= '</table><br>';

    return $html;
};

$view .= $render_tech_table($uni_techs, "Universitäts-Forschungen", "Tech-Info");
$view .= $render_tech_table($smithy_techs, "Schmiede-Verbesserungen", "Schmiede-Info");

// --- GUILD TECHS ---
$guild_logic = new Guild($user, $my_guild_id);

$view .= '<div class="title-border">Gilden-Forschungen</div>';
$view .= '<table class="table">
    <tr>
        <td class="td-center td-gradient" colspan="2"><b>Forschung</b></td>
        <td class="td-center td-gradient"><b>Voraussetzungen</b></td>
    </tr>';

$all_guild_techs = $guild_logic->get_all_techs();

$guild_tech_count = count($all_guild_techs);

foreach ($all_guild_techs as $index => $gt) {
    $cur_lvl = (int)$gt["current_level"];
    $max_lvl = (int)$gt["max_level"];
    $icon = "images/icons/" . e($gt["icon"]) . ".png";

    $lvl_display = $in_guild ? "($cur_lvl/$max_lvl)" : "";
    $overlay_attrs = "data-on-click='openOverlay' data-url='ajax/techinfo.php?gtid=" . (int)$gt["id"] . "' data-title='Gilden-Forschung'";

    $view .= "<tr class='tr-hover'>
                <td class='td-center td-cursor' style='width: 5%;' $overlay_attrs>
                    <img src='$icon' class='buildable-icons' alt=''>
                </td>
                <td class='td-cursor' style='width: 35%;' $overlay_attrs>
                    " . e($gt["name"]) . " $lvl_display
                </td>";

    if ($index === 0) {
        $req_html = "";

        if (!$has_embassy) {
            $req_html .= "<span class='error' style='white-space: nowrap;'>Botschaft (1)</span> ";
        } else {
            $req_html .= "<span class='passed' style='white-space: nowrap;'>Botschaft (1)</span> ";
        }

        if (!$in_guild) {
            $req_html .= "<span class='error' style='white-space: nowrap;'>Gildenmitgliedschaft</span>";
        } else {
            $req_html .= "<span class='passed' style='white-space: nowrap;'>Gildenmitgliedschaft</span>";
        }

        $view .= "<td class='techtree-requirements no-hover' rowspan='$guild_tech_count'>
                    $req_html
                  </td>";
    }

    $view .= "</tr>";
}
$view .= '</table>';

$view .= '<div class="title-border">Einheiten</div>';
$view .= '<table class="table">
    <tr>
        <td class="td-center td-gradient" colspan="2"><b>Einheiten</b></td>
        <td class="td-center td-gradient"><b>Voraussetzungen</b></td>
    </tr>';

$res_soldiers = $db_instance->execute_query("SELECT * FROM soldier_list ORDER BY category, is_fortress_only, requiredlevel, id");
$barracks_lvl = $buildings[BuildingTypes::BUILDING_BARRACKS]->get_building_level();

foreach ($res_soldiers as $row) {
    $is_fortress_unit = !empty($row["is_fortress_only"]);

    if ($in_guild && $is_fortress_unit) {
        continue;
    }

    $s_obj = new Soldier();
    $s_obj->fill_from_row($row);
    $req_lvl = $s_obj->get_soldier_required_level();
    $is_hero = ($s_obj->get_soldier_id() == Soldiers::SOLDIER_HERO);
    $is_fortress_unit = !empty($row["is_fortress_only"]);

    if ($is_hero) {
        $status_class = "style='font-style: italic;'";
        $req_label = "Verteilung alle 24 Stunden";
    } else if ($is_fortress_unit) {
        $status_class = ($f_barracks_lvl >= $req_lvl) ? "class='passed'" : "class='error'";
        $req_label = "Gildenfestung: Kaserne ($req_lvl)";
    } else {
        $status_class = ($barracks_lvl >= $req_lvl) ? "class='passed'" : "class='error'";
        $req_label = "Kaserne ($req_lvl)";
    }

    $view .= "<tr class='tr-hover td-cursor' data-on-click='openOverlay' data-url='ajax/techinfo.php?sid=" . $s_obj->get_soldier_id() . "' data-title='Einheiten-Info'>
        <td class='td-center' style='width: 5%;'>{$s_obj->get_soldier_icon()}</td>
        <td style='width: 35%;'>" . e($s_obj->get_soldier_name()) . "</td>
        <td class='techtree-requirements'><span $status_class>$req_label</span></td>
    </tr>";
}

$view .= '</table>';
$view .= '</div>';

// --- TAB 2: GUILD FORTRESS ---
if ($in_guild) {
    $f_buildings = $fl->fetch_all_buildings($fortress_id);
    $f_techs = $fl->fetch_all_techs($fortress_id);
    $f_soldiers = $fl->fetch_allowed_soldiers();
    $f_barracks_lvl = isset($f_buildings[BuildingTypes::BUILDING_BARRACKS])
        ? $f_buildings[BuildingTypes::BUILDING_BARRACKS]->get_building_level()
        : 0;

    $view .= "<div id='techtree_fortress' class='js-techtree-tab' style='display: " . ($active_tab === "fortress" ? "block" : "none") . ";'>";

    if (!$has_built_fortress) {
        $view .= "<div class='tech-info-box' style='margin-bottom: 12px;'>
            <i>Deine Gilde besitzt aktuell noch keine fertiggestellte Gildenfestung. Angezeigt werden alle verfügbaren Ausbauten (Stufe 0) inkl. Festungskosten (&times;" . FORTRESS_COST_MULTIPLIER . ").</i>
        </div>";
    }

    // Buildings for fortresses
    $view .= '<div class="title-border">Gebäude-Struktur</div>';
    $view .= '<table class="table">
        <tr>
            <td class="td-center td-gradient" colspan="2"><b>Gebäude</b></td>
            <td class="td-center td-gradient"><b>Voraussetzungen</b></td>
        </tr>';

    foreach ($f_buildings as $bid => $b_obj) {
        $cur_lvl = $b_obj->get_building_level();
        $b_deps = $b_obj->get_building_dependencies();
        $dep_html = "";

        if (!empty($b_deps)) {
            foreach ($b_deps as $dep) {
                $dep_id = (int)$dep["dependencyid"];
                if (!isset($f_buildings[$dep_id])) continue;

                $needed = (int)$dep["dependencylevel"];
                $have = $f_buildings[$dep_id]->get_building_level();
                $cls = ($needed > $have) ? "error" : "passed";
                $dep_html .= " <span class='$cls' style='white-space: nowrap;'>" . $f_buildings[$dep_id]->get_building_name() . " ($needed)</span>";
            }
        }

        if ($dep_html === "") {
            $dep_html = "<span style='white-space: nowrap;'>Keine</span>";
        }

        $view .= "<tr class='tr-hover td-cursor' data-on-click='openOverlay' data-url='ajax/techinfo.php?bid=" . e($bid) . "&fortress=1' data-title='Festungs-Gebäude-Info'>
            <td class='td-center' style='width: 5%;'>" . $b_obj->get_building_icon() . "</td>
            <td style='width: 35%;'>" . $b_obj->get_building_name() . " ($cur_lvl)</td>
            <td class='techtree-requirements'>$dep_html</td>
        </tr>";
    }
    $view .= '</table><br>';

    // University & blacksmith techs for fortresses
    $f_uni_techs = [];
    $f_smithy_techs = [];
    foreach ($f_techs as $ft) {
        if ($ft->get_origin_building() === BuildingTypes::BUILDING_SMITHY) {
            $f_smithy_techs[] = $ft;
        } else {
            $f_uni_techs[] = $ft;
        }
    }

    $render_fortress_tech_table = function (array $tech_array, string $section_title, string $info_title) use ($f_buildings, $f_techs): string {
        $html = '<div class="title-border">' . $section_title . '</div>';
        $html .= '<table class="table">
            <tr>
                <td class="td-center td-gradient" colspan="2"><b>Forschung</b></td>
                <td class="td-center td-gradient"><b>Voraussetzungen</b></td>
            </tr>';

        foreach ($tech_array as $t) {
            $cur_lvl = $t->get_tech_level();
            $deps = $t->get_tech_dependencies();
            $dep_html = "";

            if (!empty($deps)) {
                foreach ($deps as $dep) {
                    if (isset($dep["dependencyid"]) && $dep["dependencyid"] !== -1 && isset($f_buildings[$dep["dependencyid"]])) {
                        $needed = (int)$dep["dependencylevel"];
                        $have = $f_buildings[$dep["dependencyid"]]->get_building_level();
                        $cls = ($needed > $have) ? "error" : "passed";
                        $dep_html .= " <span class='$cls' style='white-space: nowrap;'>{$f_buildings[$dep["dependencyid"]]->get_building_name()} ($needed)</span>";
                    }
                    if (isset($dep["techdepid"]) && $dep["techdepid"] !== -1 && isset($f_techs[$dep["techdepid"]])) {
                        $needed = (int)$dep["techdeplevel"];
                        $have = $f_techs[$dep["techdepid"]]->get_tech_level();
                        $cls = ($needed > $have) ? "error" : "passed";
                        $dep_html .= " <span class='$cls' style='white-space: nowrap;'>{$f_techs[$dep["techdepid"]]->get_tech_name()} ($needed)</span>";
                    }
                }
            }

            if ($dep_html === "") {
                $dep_html = " - ";
            }

            $html .= "<tr class='tr-hover td-cursor' data-on-click='openOverlay' data-url='ajax/techinfo.php?tid=" . e($t->get_tech_id()) . "&fortress=1' data-title='$info_title'>
                <td class='td-center' style='width: 5%;'>{$t->get_tech_icon()}</td>
                <td style='width: 35%;'>{$t->get_tech_name()} ($cur_lvl)</td>
                <td class='techtree-requirements'>$dep_html</td>
            </tr>";
        }
        $html .= '</table><br>';

        return $html;
    };

    $view .= $render_fortress_tech_table($f_uni_techs, "Universitäts-Forschungen", "Festungs-Tech-Info");
    $view .= $render_fortress_tech_table($f_smithy_techs, "Schmiede-Verbesserungen", "Festungs-Schmiede-Info");

    // Guild fortress units
    $view .= '<div class="title-border">Einheiten</div>';
    $view .= '<table class="table">
        <tr>
            <td class="td-center td-gradient" colspan="2"><b>Einheiten</b></td>
            <td class="td-center td-gradient"><b>Voraussetzungen</b></td>
        </tr>';

    foreach ($f_soldiers as $sid => $s_entry) {
        $s_obj = $s_entry["obj"];
        $is_elite = $s_entry["is_fortress_only"];
        $req_lvl = $s_obj->get_soldier_required_level();
        $cls = ($f_barracks_lvl >= $req_lvl) ? "passed" : "error";
        $elite_badge = $is_elite ? " <small style='color: var(--link-color);'>(Elite)</small>" : "";

        $view .= "<tr class='tr-hover td-cursor' data-on-click='openOverlay' data-url='ajax/techinfo.php?sid=" . $sid . "&fortress=1' data-title='Festungs-Einheiten-Info'>
            <td class='td-center' style='width: 5%;'>{$s_obj->get_soldier_icon()}</td>
            <td style='width: 35%;'>" . e($s_obj->get_soldier_name()) . "$elite_badge</td>
            <td class='techtree-requirements'><span class='$cls'>Kaserne ($req_lvl)</span></td>
        </tr>";
    }

    $view .= '</table>';
    $view .= '</div>';
}

/*
 * HTML Section
 */
$title = "Techtree";
$header = "Techtree";
$script_files = ["userinfo", "techtree"];

include("layout/base.php");