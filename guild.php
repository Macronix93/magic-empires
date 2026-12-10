<?php
require_once("includes/core.php");

$user->check_user_login();

$user_data = $db_instance->execute_query("SELECT guildid, ranking_points FROM users WHERE id = ?", [$user->get_user_id()])->fetch_assoc();
$my_guild_id = (int)$user_data["guildid"];
$guild_logic = new Guild($user, $my_guild_id);
$my_perms = $guild_logic->get_user_permissions($user->get_user_id());
$k = new Kingdom($user->get_current_kingdom());
$fortress_logic = new GuildFortress();
$guild_fortress = ($my_guild_id > 0) ? $fortress_logic->get_by_guild_id($my_guild_id) : null;
$can_open_fortress_tab = ($guild_fortress !== null) || $my_perms["can_edit_settings"];

$allowed_tabs = ["chat", "general", "settings", "mines", "research", "fortress"];
$referer = $_SERVER["HTTP_REFERER"] ?? '';
$is_external_nav = empty($referer) || !str_contains($referer, "guild.php");

if (isset($_GET["minepage"])) {
    $active_tab = "mines";
} else if (isset($_GET["tab"]) && in_array(get_str("tab"), $allowed_tabs, true)) {
    $active_tab = get_str("tab");

    setcookie("me_guild_tab", $active_tab, time() + COOKIE_LIFETIME_ONE_YEAR, "/", "", false, false);
} else if ($is_external_nav) {
    $active_tab = "chat";
} else {
    $active_tab = $_COOKIE["me_guild_tab"] ?? "chat";

    if (!in_array($active_tab, $allowed_tabs)) {
        $active_tab = "chat";
    }
}

if ($active_tab === "fortress" && !$can_open_fortress_tab) {
    $active_tab = "chat";
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (!verify_csrf_token()) {
        change_location("guild.php", error: "Ungültiger Sicherheits-Token!");
    }

    $is_invite_only = !empty($_POST["g_invite_only"]);

    if ($my_guild_id === -1) {
        if (isset($_POST["create_guild"])) {
            $g_name = post_str("g_name");
            $g_tag = post_str("g_tag");
            $g_motto = post_str("g_motto");
            $g_min_score_raw = post_str("g_min_score", "0");

            $fail_create = static function (string $msg) use ($g_name, $g_tag, $g_motto, $g_min_score_raw, $is_invite_only): never {
                set_form_flash("guild_create", [
                    "g_name" => $g_name,
                    "g_tag" => $g_tag,
                    "g_motto" => $g_motto,
                    "g_min_score" => $g_min_score_raw,
                    "g_invite_only" => $is_invite_only,
                ]);
                change_location("guild.php", error: $msg);
            };

            if ($is_invite_only) {
                $min_score = -1;
            } else {
                $min_score = post_int("g_min_score");

                if ($min_score < 0) {
                    $fail_create("Die Mindestpunktzahl darf nicht negativ sein!");
                }
            }

            $res = $guild_logic->create_guild($g_name, $g_tag, $g_motto, $min_score);
            if ($res !== null) {
                $fail_create($res);
            }

            change_location("guild.php", success: "Gilde erfolgreich gegründet!");
        }

        change_location("guild.php");
    } else {
        if (isset($_POST["save_avatar"]) || isset($_POST["save_identity"]) || isset($_POST["save_profile"])) {
            if (!$my_perms["can_edit_settings"]) {
                change_location("guild.php?tab=settings", error: "Du hast keine Berechtigung, die Einstellungen zu ändern.");
            }

            $err = null;
            if (isset($_POST["save_avatar"])) {
                if (!empty($_FILES["guild_avatar"]["name"]) && is_string($_FILES["guild_avatar"]["name"])) {
                    $err = $guild_logic->update_avatar($_FILES["guild_avatar"]);
                } else {
                    $err = "Bitte wähle ein Bild aus.";
                }
            } else if (isset($_POST["save_identity"])) {
                $err = $guild_logic->update_settings(
                    post_str("g_name"),
                    post_str("g_tag"),
                    $guild_logic->get_motto() ?? "",
                    $guild_logic->get_min_score()
                );
            } else if (isset($_POST["save_profile"])) {
                if ($is_invite_only) {
                    $min_score = -1;
                } else {
                    $min_score = post_int("g_min_score");

                    if ($min_score < 0) {
                        change_location("guild.php?tab=settings", error: "Die Mindestpunktzahl darf nicht negativ sein!");
                    }
                }
                $err = $guild_logic->update_settings(
                    $guild_logic->get_name() ?? "",
                    $guild_logic->get_tag() ?? "",
                    post_str("g_motto"),
                    $min_score
                );
            }

            if ($err !== null) {
                change_location("guild.php?tab=settings", error: $err);
            }

            change_location("guild.php?tab=settings", success: "Änderungen erfolgreich gespeichert.");
        } else if (isset($_POST["mark_project"])) {
            if (!$my_perms["can_edit_settings"]) {
                change_location("guild.php?tab=research", error: "Keine Berechtigung.");
            }

            $tid = post_int("mark_project", -1);

            $db_instance->begin_transaction();
            try {
                $db_instance->execute_query("SELECT id FROM guilds WHERE id = ? FOR UPDATE", [$my_guild_id]);
                $guild_logic->load_guild($my_guild_id);

                if ($guild_logic->is_researching()) {
                    throw new RuntimeException("Es läuft bereits eine Forschung.");
                }

                $existing_project = $guild_logic->get_active_project();
                if ($existing_project) {
                    throw new RuntimeException("Es ist bereits ein Projekt aktiv (" . e($existing_project["name"]) . "). Bitte brich dieses erst ab.");
                }

                $tech_raw = $db_instance->execute_query("SELECT * FROM guild_tech_list WHERE id = ?", [$tid])->fetch_assoc();
                if (!$tech_raw) {
                    throw new RuntimeException("Diese Gilden-Forschung existiert nicht!");
                }

                $cur_lvl = $guild_logic->get_tech_level($tid);
                if ($cur_lvl >= (int)$tech_raw["max_level"]) {
                    throw new RuntimeException("Diese Gilden-Forschung ist bereits maximal ausgebaut!");
                }

                $costs = $guild_logic->calculate_tech_costs($tech_raw, $cur_lvl);
                $special_res_keys = ["coal", "iron", "sapphire", "diamond"];

                foreach ($special_res_keys as $key) {
                    if (($costs[$key] ?? 0) > $guild_logic->get_storage_amount($key)) {
                        throw new RuntimeException("Nicht genügend Spezialressourcen in der Schatzkammer!");
                    }
                }

                foreach ($special_res_keys as $key) {
                    if (($costs[$key] ?? 0) > 0) {
                        $guild_logic->modify_storage_resource($key, -$costs[$key]);
                    }
                }

                $guild_logic->set_active_project($tid);
                $db_instance->commit();

                $guild_logic->notify_guild("guild_project_started", ["tech" => $tech_raw["name"], "by" => $user->get_user_name()], [$user->get_user_id()]);

                change_location("guild.php?tab=research", success: "Neues Gilden-Projekt wurde markiert!");
            } catch (RuntimeException $e) {
                $db_instance->rollback();

                change_location("guild.php?tab=research", error: $e->getMessage());
            } catch (Throwable $e) {
                $db_instance->rollback();
                Logger::get_instance()->error("mark_project error: " . $e->getMessage());

                change_location("guild.php?tab=research", error: "Fehler beim Starten des Projekts.");
            }
        } else if (isset($_POST["contribute_project"])) {
            $db_instance->begin_transaction();
            try {
                $project = $db_instance->execute_query("
                    SELECT gp.*, gtl.name, gtl.icon, gtl.multiplicator,
                           gtl.food_cost, gtl.wood_cost, gtl.stone_cost, gtl.gold_cost,
                           gtl.coal_cost, gtl.iron_cost, gtl.sapphire_cost, gtl.diamond_cost, gtl.base_time
                    FROM guild_projects gp
                    JOIN guild_tech_list gtl ON gp.tech_id = gtl.id
                    WHERE gp.guild_id = ? FOR UPDATE
                ", [$my_guild_id])->fetch_assoc();

                if (!$project) {
                    throw new RuntimeException("Es ist kein Projekt markiert oder es wurde schon fertiggestellt.");
                }

                $am = is_array($_POST["am"] ?? null) ? $_POST["am"] : [];
                $input_amounts = [
                    max(0, is_scalar($am[ResourceTypes::RESOURCE_TYPE_FOOD] ?? null) ? (int)$am[ResourceTypes::RESOURCE_TYPE_FOOD] : 0),
                    max(0, is_scalar($am[ResourceTypes::RESOURCE_TYPE_WOOD] ?? null) ? (int)$am[ResourceTypes::RESOURCE_TYPE_WOOD] : 0),
                    max(0, is_scalar($am[ResourceTypes::RESOURCE_TYPE_STONE] ?? null) ? (int)$am[ResourceTypes::RESOURCE_TYPE_STONE] : 0),
                    max(0, is_scalar($am[ResourceTypes::RESOURCE_TYPE_GOLD] ?? null) ? (int)$am[ResourceTypes::RESOURCE_TYPE_GOLD] : 0),
                ];

                if (array_sum($input_amounts) <= 0) {
                    throw new RuntimeException("Bitte gib eine Menge an.");
                }

                $cur_lvl = $guild_logic->get_tech_level($project["tech_id"]);
                $costs = $guild_logic->calculate_tech_costs($project, $cur_lvl);
                $final_amounts = [
                    min($input_amounts[0], max(0, $costs["food"] - $project["current_food"])),
                    min($input_amounts[1], max(0, $costs["wood"] - $project["current_wood"])),
                    min($input_amounts[2], max(0, $costs["stone"] - $project["current_stone"])),
                    min($input_amounts[3], max(0, $costs["gold"] - $project["current_gold"]))
                ];
                $actual_total_to_take = array_sum($final_amounts);

                if ($actual_total_to_take <= 0) {
                    throw new RuntimeException("Diese Ressourcen werden für das aktuelle Projekt nicht mehr benötigt.");
                }

                if (!$k->pay_costs([
                    "cost_food" => $final_amounts[0],
                    "cost_wood" => $final_amounts[1],
                    "cost_stone" => $final_amounts[2],
                    "cost_gold" => $final_amounts[3],
                ])) {
                    throw new RuntimeException("Du hast nicht genügend Ressourcen für diesen Beitrag!");
                }

                $guild_logic->add_contribution($user->get_user_id(), $final_amounts);

                $research_started = false;
                $target_level = $cur_lvl + 1;
                $p_check = $db_instance->execute_query("SELECT * FROM guild_projects WHERE guild_id = ?", [$my_guild_id])->fetch_assoc();

                if ($p_check
                    && $p_check["current_food"] >= $costs["food"]
                    && $p_check["current_wood"] >= $costs["wood"]
                    && $p_check["current_stone"] >= $costs["stone"]
                    && $p_check["current_gold"] >= $costs["gold"]
                ) {
                    $finish = time() + $costs["time"];

                    $db_instance->execute_query(
                        "INSERT INTO events (actionid, userid, guild_id, buildingid, buildingname, buildingtime, buildinglevel) VALUES (?, ?, ?, ?, ?, ?, ?)",
                        [ActionTypes::ACTION_RESEARCH_TECH, $user->get_user_id(), $my_guild_id, $p_check["tech_id"], $project["name"], $finish, $cur_lvl]
                    );
                    $db_instance->execute_query("DELETE FROM guild_projects WHERE guild_id = ?", [$my_guild_id]);

                    $research_started = true;

                    $msg = "Projekt abgeschlossen! Die Forschung wurde gestartet.";
                } else if (array_sum($input_amounts) > $actual_total_to_take) {
                    $msg = "Beitrag eingezahlt! Es wurde nur ein Teil deiner Ressourcen benötigt.";
                } else {
                    $msg = "Dein Beitrag wurde erfolgreich eingezahlt!";
                }

                $db_instance->commit();
                if ($research_started) {
                    $guild_logic->notify_guild(
                        "guild_research_started",
                        ["tech" => $project["name"], "level" => $target_level, "by" => $user->get_user_name()],
                        [$user->get_user_id()]
                    );
                }

                change_location("guild.php?tab=research", success: $msg);
            } catch (RuntimeException $e) {
                $db_instance->rollback();

                change_location("guild.php?tab=research", error: $e->getMessage());
            } catch (Throwable $e) {
                $db_instance->rollback();
                $logger->error("guild contribute_project error: " . $e->getMessage());

                change_location("guild.php?tab=research", error: "Interner Fehler beim Einzahlen der Ressourcen.");
            }
        } else if (isset($_POST["cancel_project"])) {
            $db_instance->begin_transaction();
            try {
                $db_instance->execute_query("SELECT id FROM guilds WHERE id = ? FOR UPDATE", [$my_guild_id]);
                $project = $db_instance->execute_query("SELECT * FROM guild_projects WHERE guild_id = ? FOR UPDATE", [$my_guild_id])->fetch_assoc();

                if (!$project) {
                    throw new RuntimeException("Es ist kein aktives Projekt vorhanden.");
                }

                $total_donated = (int)$project["current_food"] + (int)$project["current_wood"] + (int)$project["current_stone"] + (int)$project["current_gold"];
                if ($total_donated === 0 && !$my_perms["can_edit_settings"]) {
                    throw new RuntimeException("Du hast keine Berechtigung, dieses Projekt abzubrechen.");
                }
                if ($total_donated > 0 && !$my_perms["is_founder"]) {
                    throw new RuntimeException("Da bereits Ressourcen gespendet wurden, kann das Projekt nur noch vom Gilden-Leader abgebrochen werden!");
                }

                if (!$guild_logic->cancel_active_project()) {
                    $db_instance->rollback();
                    change_location("guild.php?tab=research");
                }

                $db_instance->commit();
                $guild_logic->notify_guild("guild_project_cancelled", ["by" => $user->get_user_name()], [$user->get_user_id()]);

                change_location(
                    "guild.php?tab=research",
                    success: "Das Gilden-Projekt wurde erfolgreich abgebrochen." . ($total_donated > 0 ? " Es erfolgte kein Refund der Spenden." : "")
                );
            } catch (RuntimeException $e) {
                $db_instance->rollback();

                change_location("guild.php?tab=research", error: $e->getMessage());
            } catch (Throwable $e) {
                $db_instance->rollback();
                $logger->error("cancel_project error: " . $e->getMessage());

                change_location("guild.php?tab=research", error: "Fehler beim Abbrechen des Projekts.");
            }
        } else if (isset($_POST["fortress_action"])) {
            $f_res = $fortress_logic->handle_post_action($user, $my_guild_id, $my_perms);

            if ($f_res !== null) {
                change_location($f_res["redirect"], success: $f_res["success"] ?? null, error: $f_res["error"] ?? null);
            }
        }
    }

    change_location("guild.php?tab=" . urlencode($active_tab));
}


/*
 * HTML Content Part
 */
if ($my_guild_id === -1) {
    $view .= "<div class='title-border'>Gilde beitreten</div>";

    $invites = $db_instance->execute_query("
        SELECT i.id AS invite_id, g.name, g.tag 
        FROM guild_invites i 
        JOIN guilds g ON i.guild_id = g.id 
        WHERE i.user_id = ? AND i.expires_at > ?",
        [$user->get_user_id(), time()]
    );

    if ($invites->num_rows > 0) {
        while ($inv = $invites->fetch_assoc()) {
            $view .= "<div class='info-box event-warning'>
                        <img src='images/icons/icon_guild.png' class='ressource-icons' alt='Gilde'>
                        <span style='flex: 1;'>Die Gilde <b>[{$inv["tag"]}] {$inv["name"]}</b> möchte dich rekrutieren!</span>
                        <div style='display: flex; gap: 5px;'>
                            <button data-on-click='acceptGuildInvite' data-id='{$inv["invite_id"]}'>Annehmen</button>
                            <button data-on-click='declineGuildInvite' data-id='{$inv["invite_id"]}'>Ablehnen</button>
                        </div>
                    </div>";
        }
    }

    $guilds = $guild_logic->get_guild_list();
    $view .= "<table class='table guild-list-table' style='hyphens: auto;'>
                <colgroup>
                    <col class='guild-list-name'>
                    <col class='guild-list-leader'>
                    <col class='guild-list-members'>
                    <col class='guild-list-join-type'>
                    <col class='guild-list-join'>
                </colgroup>
                <tr>
                    <td class='td-gradient td-center'><b>Name</b></td>
                    <td class='td-gradient td-center'><b>Leader</b></td>
                    <td class='td-gradient td-center'><b>Mitgl.</b></td>
                    <td class='td-gradient td-center' colspan='2'><b>Beitritt</b></td>
                </tr>";

    if ($guilds->num_rows > 0) {
        while ($g = $guilds->fetch_assoc()) {
            $user_score = $user_data["ranking_points"];
            $is_invite_only = ($g["min_score"] == -1);

            $has_score = ($user_score >= $g["min_score"]);
            $has_space = ($g["member_count"] < $g["max_members"]);

            $btn_title = "";
            if ($is_invite_only) $btn_title = "Dieser Gilde kann nur per Einladung beigetreten werden.";
            else if (!$has_score) $btn_title = "Mindestpunktzahl von " . fnum($g["min_score"], true) . " benötigt.";
            else if (!$has_space) $btn_title = "Gilde ist voll.";
            else $btn_title = "Gilde beitreten";

            $score_display = $is_invite_only ? "Einladung" : ($g["min_score"] > 0 ? fnum($g["min_score"]) . " Punkte" : "Jeder");

            $action_icon = "";
            if (!$is_invite_only && $has_score && $has_space) {
                $action_icon = "<img src='images/icons/icon_join_guild.png' 
                                     class='ressource-icons' 
                                     style='cursor: pointer' 
                                     data-on-click='joinGuild' 
                                     data-id='{$g["id"]}' 
                                     data-name='" . e($g["name"]) . "' 
                                     title='$btn_title'>";
            } else {
                $action_icon = "<img src='images/icons/icon_join_guild.png' 
                                     class='ressource-icons' 
                                     style='opacity: 0.3; filter: grayscale(1); cursor: not-allowed;' 
                                     title='$btn_title' alt='Gilde beitreten'>";
            }

            $view .= "<tr>
                    <td>
                        " . $guild_logic->render_badge($g["id"], $g["tag"], $g["name"]) . "
                    </td>
                    <td class='td-center'>" . e($g["founder_name"]) . "</td>
                    <td class='td-center'>{$g["member_count"]} / {$g["max_members"]}</td>
                    <td class='td-center'>$score_display</td>
                    <td class='td-center'>$action_icon</td>
                  </tr>";
        }
    } else {
        $view .= "<tr><td colspan='5' class='td-center'>Bisher keine Gilden gegründet.</td></tr>";
    }
    $view .= "</table>";

    // Founding section
    if ($k->get_kingdom_building_level(BuildingTypes::BUILDING_EMBASSY) > 0) {
        $draft = consume_form_flash("guild_create");
        $has_draft = !empty($draft);
        $is_invite_checked = !$has_draft || !empty($draft["g_invite_only"]);
        $checked_create = $is_invite_checked ? "checked" : "";
        $disabled_create = $is_invite_checked ? "disabled" : "";
        $post_name = e((string)($draft["g_name"] ?? ""));
        $post_tag = e((string)($draft["g_tag"] ?? ""));
        $post_motto = e((string)($draft["g_motto"] ?? ""));
        $post_min_score = e((string)($draft["g_min_score"] ?? "0"));

        $view .= "<br><hr><br><div class='box-container' style='max-width: 650px; margin: 0 auto;'>
            <div class='box-header'>Eigene Gilde gründen</div>
            <form method='POST' class='box-content box-content-bg' style='padding: 15px;'>
                <table class='table'>
                    <tr>
                        <td>Gilden-Name:</td>
                        <td><input type='text' name='g_name' maxlength='" . GUILD_NAME_MAX . "' 
                            value='$post_name' required></td>
                    </tr>
                    <tr>
                        <td>Gilden-Tag:</td>
                        <td><input type='text' name='g_tag' maxlength='" . GUILD_TAG_MAX . "' 
                            value='$post_tag' required></td>
                    </tr>
                    <tr>
                        <td>Gilden-Motto (optional):</td>
                        <td><input type='text' name='g_motto' maxlength='" . GUILD_MOTTO_MAX . "' 
                            value='$post_motto'></td>
                    </tr>
                    <tr>
                        <td>Beitritt:</td>
                        <td>
                            <label style='display: flex; align-items: center; gap: 8px; margin-bottom: 5px;'>
                                <input type='checkbox' name='g_invite_only' id='g_invite_only_create' value='1' data-on-change='toggleCreateInviteOnly' style='width: auto;' $checked_create>
                                <span>Nur per Einladung</span>
                            </label>
                            <input type='text' name='g_min_score' id='g_min_score_create' maxlength='7'
                                value='$post_min_score' 
                                inputmode='numeric' pattern='[0-9]*' class='js-numeric-input' style='width: 120px;' $disabled_create>
                        </td>
                    </tr>
                </table>
                <input type='submit' name='create_guild' value='Gilde gründen' style='margin-top: 15px;'>
            </form>
        </div>";
    } else {
        $view .= "<div class='title-border' style='margin-top: 20px;'>Gilde gründen</div>";
        $view .= show_warning_box(
            "Du benötigst eine <b><a href='#' data-on-click='openOverlay' data-url='ajax/techinfo.php?bid=" . BuildingTypes::BUILDING_EMBASSY . "' data-title='Gebäude-Info'>Botschaft</a></b>, 
                        um eine Gilde zu gründen.");
    }
} else {
    $messages = new Messages($user);
    $unread_guild = $messages->get_unread_guild_count();
    $should_show_badge = ($active_tab !== "chat" && $unread_guild > 0);
    $unread_badge_style = $should_show_badge ? "display: inline-flex;" : "display: none;";
    $unread_badge_text = Messages::show_messages_indicator($unread_guild);

    $guild_info = $guild_logic->get_guild_info($my_guild_id);
    $ranks_res = $guild_logic->get_ranks();
    $ranks = $ranks_res->fetch_all(MYSQLI_ASSOC);

    $has_actions = ($my_perms["can_kick"] || $my_perms["can_edit_settings"]);
    $cooldown_time = convert_sec_to_str(GUILD_JOIN_COOLDOWN);

    $research_badge_html = "";
    if ($guild_logic->is_researching()) {
        $research_badge_html = " <img src='images/icons/icon_time.png' class='ressource-icons guild-research-icon' title='Forschung läuft' alt='Forschung läuft'>";
    } else if ($guild_logic->get_active_project()) {
        $research_badge_html = " <img src='images/icons/icon_hammer.png' class='ressource-icons guild-research-icon' title='Projekt aktiv' alt='Projekt aktiv'>";
    }

    $fortress_tab_class = !$can_open_fortress_tab ? "tab-disabled" : ($active_tab == "fortress" ? "active" : "");
    $fortress_tab_attr = !$can_open_fortress_tab
        ? "title='Deine Gilde besitzt noch keine Festung.'"
        : "data-on-click='switchGuildTab' data-tab='fortress'";

    $fortress_events = [];
    $fortress_inc_attacks = [];
    $fortress_badge_html = "";

    if ($guild_fortress && !$guild_fortress["is_built"]) {
        $fortress_badge_html = " <img src='images/icons/icon_hammer.png' class='ressource-icons guild-research-icon' title='Festung im Bau' alt='Im Bau'>";
    } else if ($guild_fortress && !empty($guild_fortress["is_built"])) {
        $gf_id = (int)$guild_fortress["id"];
        $fortress_events = $fortress_logic->get_active_events($my_guild_id, $gf_id);

        $gf_wt_lvl = $fortress_logic->get_building_level($gf_id, BuildingTypes::BUILDING_WATCHTOWER);
        if ($gf_wt_lvl > 0) {
            $now_ts = time();
            $gf_wt_vis = $gf_wt_lvl * WATCHTOWER_DETECTION_PER_LEVEL;
            $fortress_inc_attacks = $db_instance->execute_query(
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
                [$gf_id, ActionTypes::ACTION_FORTRESS_SEND_TROOPS, $now_ts, $now_ts, $gf_wt_vis, Soldiers::SOLDIER_SCOUT, Soldiers::SOLDIER_THIEF]
            )->fetch_all(MYSQLI_ASSOC);
        }

        $f_active_labels = [];
        $has_f_build = isset($fortress_events[ActionTypes::ACTION_FORTRESS_BUILD_BUILDING]);
        $has_f_uni = isset($fortress_events[ActionTypes::ACTION_FORTRESS_RESEARCH_TECH]);
        $has_f_smithy = isset($fortress_events[ActionTypes::ACTION_FORTRESS_SMITHY_UPGRADE]);
        $has_f_troops = isset($fortress_events[ActionTypes::ACTION_FORTRESS_BUILD_TROOPS])
            || isset($fortress_events[ActionTypes::ACTION_FORTRESS_UPGRADE_TROOPS]);

        if ($has_f_build) $f_active_labels[] = "Gebäude im Bau";
        if ($has_f_uni) $f_active_labels[] = "Universität forscht";
        if ($has_f_smithy) $f_active_labels[] = "Schmiede forscht";
        if ($has_f_troops) $f_active_labels[] = "Kaserne aktiv";

        $gf_wall_lvl = $fortress_logic->get_building_level($gf_id, BuildingTypes::BUILDING_WALL);
        $has_f_wall_dmg = ($gf_wall_lvl > 0 && (int)$guild_fortress["wallhp"] < $fortress_logic->get_wall_max_hp($gf_id));

        if (!empty($fortress_inc_attacks)) {
            $atk_cnt = count($fortress_inc_attacks);
            $fortress_badge_html = " <span class='msg-badge guild-research-icon' style='margin-left: 0;' title='Feindliche Angriffe auf die Festung: $atk_cnt'>" . Messages::show_messages_indicator($atk_cnt) . "</span>";
        } else if ($has_f_build) {
            $tip = e(implode(" | ", $f_active_labels));
            $fortress_badge_html = " <img src='images/icons/icon_hammer.png' class='ressource-icons guild-research-icon' title='$tip' alt='Aktiv'>";
        } else if (!empty($f_active_labels)) {
            $tip = e(implode(" | ", $f_active_labels));
            $fortress_badge_html = " <img src='images/icons/icon_time.png' class='ressource-icons guild-research-icon' title='$tip' alt='Aktiv'>";
        } else if ($has_f_wall_dmg) {
            $fortress_badge_html = " <span class='msg-badge guild-research-icon' style='margin-left: 0;' title='Festungsmauer beschädigt'>!</span>";
        }
    }

    $view .= "<div class='tab'>
        <div class='tablinks " . ($active_tab == "chat" ? "active" : '') . "' data-on-click='switchGuildTab' data-tab='chat' style='gap: 6px;'>
            <span>Chat</span>
            <span class='msg-badge guild-research-icon' id='badge-guild-tab' style='$unread_badge_style margin-left: 0;'>$unread_badge_text</span>
        </div>
        <div class='tablinks " . ($active_tab == "general" ? "active" : '') . "' data-on-click='switchGuildTab' data-tab='general'>Allgemein</div>
        <div class='tablinks " . ($active_tab == "settings" ? "active" : '') . "' data-on-click='switchGuildTab' data-tab='settings'>Einstellungen</div>
        <div class='tablinks " . ($active_tab == "mines" ? "active" : '') . "' data-on-click='switchGuildTab' data-tab='mines'>Minen</div>
        <div class='tablinks " . ($active_tab == "research" ? "active" : '') . "' data-on-click='switchGuildTab' data-tab='research' style='display: flex; align-items: center; justify-content: center; gap: 6px;'>
            <span>Forschung</span> $research_badge_html
        </div>
        <div class='tablinks $fortress_tab_class' $fortress_tab_attr style='display: flex; align-items: center; justify-content: center; gap: 6px;'>
            <span>Festung</span> $fortress_badge_html
        </div>
    </div>";
    $view .= "<div id='guild_tab_chat' class='js-guild-tab' style='display: " . ($active_tab == "chat" ? "block" : "none") . ";'>";
    $view .= "<div class='title-border' style='margin-top: 20px;'>Gilden-Chat</div>";
    $view .= $messages->show_guild_chat();
    $view .= "</div>";

    $view .= "<div id='guild_tab_general' class='js-guild-tab' style='display: " . ($active_tab == "general" ? "block" : "none") . ";'>";
    $view .= "<div class='msg-back-button-container'>
                <button class='btn-delete' data-on-click='confirmLeaveGuild' data-cooldown='$cooldown_time'>Gilde verlassen</button>
            </div>";
    $view .= "<img src='" . $guild_logic->get_avatar() . "' class='guild-avatar' alt='Wappen'>";
    $view .= "<h2 style='margin-top: 0;'>[" . e($guild_info["tag"]) . "] " . e($guild_info["name"]) . "</h2>";

    if ($guild_info["motto"]) {
        $view .= "<p class='guild-motto' style='margin-bottom: 25px; color: rgb(208,208,208); opacity: 0.7;'><i>&bdquo;" . e($guild_info["motto"]) . "&ldquo;</i></p>";
    }

    $members = $guild_logic->get_members_detailed($my_guild_id);

    $cur_members_count = $members->num_rows;
    $max_m = $guild_logic->get_max_members();

    $view .= "<div class='title-border'>Mitgliederliste ($cur_members_count / $max_m)</div>";
    $view .= "<table class='table guild-members-table'>
            <colgroup>
                <col>                                               <!-- Name -->
                <col class='col-g-score' style='width: 16%;'>       <!-- Score -->
                <col class='col-g-rank' style='width: 20%;'>        <!-- Rang -->
                " . ($has_actions ? "<col class='col-g-action' style='width: 125px;'>" : "") . " <!-- Aktion -->
            </colgroup>
            <tr>
                <td class='td-gradient td-center'><b>Name</b></td>
                <td class='td-gradient td-center'><b>Punkte</b></td>
                <td class='td-gradient td-center'><b>Rang</b></td>
                " . ($has_actions ? "<td class='td-gradient td-center'><b>Aktion</b></td>" : "") . "
            </tr>";

    while ($m = $members->fetch_assoc()) {
        $is_me = ($m["id"] == $user->get_user_id());
        $row_style = $is_me ? "style='background: rgba(212, 175, 55, 0.1);'" : "";

        $rank_display = "<b style='color: {$m["rank_color"]}'>" . e($m["rank_name"]) . "</b>";
        $action_content = "";

        if ($has_actions && !$is_me) {
            $my_rank = $user->get_guild_rank_id();

            $can_manage_target = $my_perms["is_founder"] || ($m["rank_id"] > $my_rank);

            if ($my_perms["can_edit_settings"] && $can_manage_target) {
                $action_content .= "<select data-on-change='changeMemberRank' data-userid='{$m["id"]}' class='guild-rank-select'>";

                foreach ($ranks as $r) {
                    if ($r["id"] == GuildRanks::GUILD_LEADER && !$my_perms["is_founder"]) continue;

                    if (!$my_perms["is_founder"] && $r["id"] <= $my_rank) continue;

                    $is_selected = ($r["id"] == $m["rank_id"]);
                    $disabled = $is_selected ? "disabled" : "";
                    $sel = $is_selected ? "selected" : "";

                    $action_content .= "<option value='{$r["id"]}' $sel $disabled>" . e($r["rank_name"]) . "</option>";
                }

                $action_content .= "</select>";
            }

            if ($my_perms["can_kick"] && !$m["is_founder"] && $can_manage_target) {
                $action_content .= "<img src='images/icons/icon_logout.png' class='ressource-icons kick-icon' 
                                  style='cursor:pointer; vertical-align: middle;' 
                                  data-on-click='confirmKickMember' 
                                  data-userid='{$m["id"]}' 
                                  data-username='" . e($m["username"]) . "'
                                  title='Mitglied entfernen'>";
            }
        }

        $guild_user = new User($m["id"], $m["username"]);

        $view .= "<tr $row_style>
                    <td>" . $guild_user->render_user("", null, null, true, (int)$m["lastactivity"], true) . "</td>
                    <td class='td-center'>" . fnum($m["ranking_points"], true) . "</td>
                    <td class='td-center'>$rank_display</td>";

        if ($has_actions) {
            $view .= "<td class='td-center guild-action-cell' style='white-space: nowrap;'>$action_content</td>";
        }

        $view .= "</tr>";
    }
    $view .= "</table>";

    $my_rank = $user->get_guild_rank_id();
    $can_view_invites = ($my_rank <= GuildRanks::GUILD_OFFICER || !empty($my_perms["can_invite"]));

    if ($can_view_invites) {
        $pending = $guild_logic->get_pending_invites($my_guild_id);

        if ($pending->num_rows > 0) {
            $view .= "<div class='title-border' style='margin-top: 35px;'>Offene Einladungen</div>";
            $view .= "<table class='table'>
                    <colgroup>
                        <col>
                        <col style='width: 35%'>
                        <col style='width: 20%'>
                        <col style='width: 50px;'>
                    </colgroup>
                    <tr>
                        <td class='td-gradient td-center'><b>Name</b></td>
                        <td class='td-gradient td-center'><b>Eingeladen von</b></td>
                        <td class='td-gradient td-center'><b>Ablauf</b></td>
                        <td class='td-gradient'></td>
                    </tr>";

            $is_high_rank = ($my_rank <= GuildRanks::GUILD_OFFICER);

            while ($p = $pending->fetch_assoc()) {
                $time_left = $p["expires_at"] - time();

                $invited_user = new User($p["invited_user_id"], $p["username"]);
                $inviter = new User($p["inviter_id"], $p["inviter_name"]);

                $is_my_invite = ((int)$p["inviter_id"] === $user->get_user_id());
                $can_cancel_this = ($is_high_rank || $is_my_invite);

                $action_cell = $can_cancel_this ? "
                    <img src='images/icons/icon_error.png' class='ressource-icons' 
                         style='cursor:pointer' 
                         data-on-click='confirmCancelInvite' 
                         data-id='{$p["id"]}' 
                         data-name='" . e($p["username"]) . "' 
                         title='Einladung zurückziehen' alt='X'>
                " : "-";

                $view .= "<tr>
                        <td>" . $invited_user->render_user() . "</td>
                        <td>" . $inviter->render_user() . "</td>
                        <td class='td-center'>" . convert_sec_to_str($time_left) . "</td>
                        <td class='td-center'>$action_cell</td>
                      </tr>";
            }
            $view .= "</table>";
        }
    }
    $view .= "</div>";

    $view .= "<div id='guild_tab_settings' class='js-guild-tab' style='display: " . ($active_tab == "settings" ? "block" : "none") . ";'>";
    $view .= "<div class='title-border' style='margin-top: 20px;'>Gilden-Verwaltung</div>";

    $can_edit = $my_perms["can_edit_settings"];
    $now = time();
    $last_change = $guild_logic->get_last_settings_change();
    $wait_time = $last_change + (GUILD_SETTINGS_CHANGE_COOLDOWN_DAYS * 86400) - $now;
    $cooldown_active = $wait_time > 0;

    // Avatar
    $view .= "
    <div class='box-container' style='max-width: 600px; margin: 0 auto 10px auto;'>
        <div class='box-header'>Gilden-Wappen</div>
        <div class='box-content box-content-bg' style='padding: 15px;'>
            " . ($can_edit ? "<form method='POST' enctype='multipart/form-data'>" : "") . "
                <div style='text-align: center;'>
                    <img src='" . $guild_logic->get_avatar() . "' 
                         style='width: 64px; height: 64px; border: 2px solid var(--border-gold); border-radius: 5px; background: rgba(0,0,0,0.3);' alt='Wappen'>
                    " . ($can_edit ? "
                        <br><br>
                        <input type='file' name='guild_avatar' required>
                        <p style='font-size: 12px; opacity: 0.6;'>Max. " . MAX_UPLOAD_FILE_SIZE . " KB | JPG, PNG, GIF</p>
                        <input type='submit' name='save_avatar' value='Wappen hochladen'>
                    " : "") . "
                </div>
            " . ($can_edit ? "</form>" : "") . "
        </div>
    </div>";

    // Identity
    $view .= "
    <div class='box-container' style='max-width: 600px; margin: 0 auto 10px auto;'>
        <div class='box-header'>Gilden-Identität</div>
        <div class='box-content box-content-bg' style='padding: 15px;'>
            " . ($can_edit ? "<form method='POST'>" : "") . "
                <table class='table'>
                    <tr>
                        <td>Gilden-Name:</td>
                        <td>" . ($can_edit ? "
                            <input type='text' name='g_name' value='" . e($guild_logic->get_name()) . "' 
                                   maxlength='" . GUILD_NAME_MAX . "' required " . ($cooldown_active ? "disabled" : "") . ">
                        " : "<b>" . e($guild_logic->get_name()) . "</b>") . "</td>
                    </tr>
                    <tr>
                        <td>Gilden-Tag:</td>
                        <td>" . ($can_edit ? "
                            <input type='text' name='g_tag' value='" . e($guild_logic->get_tag()) . "' 
                                   maxlength='" . GUILD_TAG_MAX . "' required " . ($cooldown_active ? "disabled" : "") . ">
                        " : "<b>[" . e($guild_logic->get_tag()) . "]</b>") . "</td>
                    </tr>
                </table>";

    if ($can_edit && $cooldown_active) {
        $view .= "<div style='margin-top: 10px; margin-bottom: -5px;'>
                    <small class='error'>Änderung möglich in <b><span class='js-countdown'
                       id='counter_guild'
                       data-seconds='$wait_time'>" . format_time_for_js($wait_time) . "</span></b></small>
                </div>";
    }

    if ($can_edit) {
        $view .= "<br><input type='submit' name='save_identity' value='Identität speichern' " . ($cooldown_active ? "disabled" : "") . "></form>";
    }
    $view .= "</div></div>";

    // Public Profile
    $is_invite_only = ($guild_logic->get_min_score() == -1);
    $checked_settings = $is_invite_only ? "checked" : "";
    $disabled_settings = $is_invite_only ? "disabled" : "";
    $score_settings_val = $is_invite_only ? 0 : $guild_logic->get_min_score();

    $td_styling = $can_edit ? "" : "style='width: 60%;'";

    $view .= "
    <div class='box-container' style='max-width: 600px; margin: 0 auto 0 auto;'>
        <div class='box-header'>Öffentliches Profil</div>
        <div class='box-content box-content-bg' style='padding: 15px;'>
            " . ($can_edit ? "<form method='POST'>" : "") . "
                <table class='table'>
                    <tr>
                        <td>Gilden-Motto:</td>
                        <td $td_styling>" . ($can_edit ? "
                            <input type='text' name='g_motto' value='" . e($guild_logic->get_motto()) . "' 
                                   maxlength='" . GUILD_MOTTO_MAX . "' style='width: 100%;'>
                        " : (!empty($guild_logic->get_motto())
            ? '<i>&bdquo;' . e($guild_logic->get_motto()) . '&ldquo;</i>'
            : 'Keins')) . "</td>
                    </tr>
                    <tr>
                        <td>Beitritts-Modus:</td>
                        <td>" . ($can_edit ? "
                            <label style='display: flex; align-items: center; gap: 8px; margin-bottom: 5px;'>
                                <input type='checkbox' name='g_invite_only' id='g_invite_only_settings' value='1' $checked_settings data-on-change='toggleSettingsInviteOnly' style='width: auto;'>
                                <span>Nur per Einladung</span>
                            </label>
                            <input type='text' name='g_min_score' id='g_min_score_settings' value='$score_settings_val' 
                                   class='js-numeric-input' style='width: 120px;' $disabled_settings>
                        " : "<b>" . ($is_invite_only ? "Nur per Einladung" : fnum($guild_logic->get_min_score(), true) . " Punkte") . "</b>") . "</td>
                    </tr>
                </table>";

    if ($can_edit) {
        $view .= "<br><input type='submit' name='save_profile' value='Profil speichern'></form>
                  <p style='font-size: 12px; opacity: 0.6; margin-top: 10px;'>Hinweis: Diese Felder können jederzeit angepasst werden.</p>";
    }
    $view .= "</div></div></div>";


    $view .= "<div id='guild_tab_mines' class='js-guild-tab' style='display: " . ($active_tab == "mines" ? "block" : "none") . ";'>";

    // Active Guild Miners + Last Storage Inserts Listing
    $view .= "<div class='title-border' style='margin-top: 20px;'>Letzten " . NUM_LAST_GUILD_MINERS . " Schürfvorgänge</div>";
    $res_logs = $db_instance->execute_query(
        "SELECT user_id, username, coal, iron, sapphire, diamond, created_at 
         FROM guild_storage_logs 
         WHERE guild_id = ? 
         ORDER BY created_at DESC, id DESC 
         LIMIT ?",
        [$my_guild_id, NUM_LAST_GUILD_MINERS]
    );

    if ($res_logs->num_rows > 0) {
        $view .= "<table class='table guild-mining-table' style='margin: 0 auto 20px auto;'>
        <colgroup>
            <col class='guild-mining-finish-member'>
            <col class='guild-mining-finish-ore'>
            <col class='guild-mining-finish-date'>
        </colgroup>
        <tr>
            <td class='td-gradient td-center'><b>Mitglied</b></td>
            <td class='td-gradient td-center'><b>Eingelagerte Erze</b></td>
            <td class='td-gradient td-center'><b>Zeitpunkt</b></td>
        </tr>";

        while ($log = $res_logs->fetch_assoc()) {
            $member_user = new User((int)$log["user_id"], $log["username"]);

            $badges = [];
            $special_res = [
                ResourceTypes::RESOURCE_TYPE_COAL => (int)$log["coal"],
                ResourceTypes::RESOURCE_TYPE_IRON => (int)$log["iron"],
                ResourceTypes::RESOURCE_TYPE_SAPPHIRE => (int)$log["sapphire"],
                ResourceTypes::RESOURCE_TYPE_DIAMOND => (int)$log["diamond"],
            ];

            foreach ($special_res as $res_type => $amount) {
                if ($amount > 0) {
                    $badges[] = "<div>" . get_resource_icon($res_type) . " " . fnum($amount) . "</div>";
                }
            }

            $date_display = date("d.m H:i", $log["created_at"]) . " Uhr";
            $view .= "<tr>
            <td>" . (!empty($log["user_id"]) ? $member_user->render_user() : e($log["username"])) . "</td>
            <td class='td-center'><div style='display: flex; gap: 4px; justify-content: center; flex-wrap: wrap;'>" . implode("", $badges) . "</div></td>
            <td class='td-center'>$date_display</td>
        </tr>";
        }
        $view .= "</table>";
    } else {
        $view .= "<p style='text-align: center; opacity: 0.6;'>Bisher wurden noch keine Spezial-Erze eingelagert.</p>";
    }

    $mines_per_page = NUM_MINES_PER_PAGE;
    $current_mine_page = max(1, get_int("minepage", 1));
    $mine_offset = ($current_mine_page - 1) * $mines_per_page;

    $active_mines_res = $db_instance->execute_query("
        SELECT
            mn.id AS mine_id, mn.mapx, mn.mapy, mn.level, mn.work_done, mn.work_total, mn.last_update,
            mn.stone, mn.gold, mn.coal, mn.iron, mn.sapphire, mn.diamond,
            (SELECT IFNULL(SUM(mst_all.soldiercount * mst_all.unit_atk), 0) FROM mine_stationed_troops mst_all WHERE mst_all.mine_id = mn.id) AS total_mine_atk,
            COUNT(*) OVER() AS total_count
        FROM mine_stationed_troops mst
        JOIN users u ON mst.user_id = u.id
        JOIN mines mn ON mst.mine_id = mn.id
        WHERE u.guildid = ?
        GROUP BY mn.id, mn.mapx, mn.mapy, mn.level, mn.work_done, mn.work_total, mn.last_update, mn.stone, mn.gold, mn.coal, mn.iron, mn.sapphire, mn.diamond
        ORDER BY mn.level DESC, mn.mapx
        LIMIT ?, ?
    ", [$my_guild_id, $mine_offset, $mines_per_page])->fetch_all(MYSQLI_ASSOC);

    $total_active_mines = !empty($active_mines_res) ? (int)$active_mines_res[0]["total_count"] : 0;
    $total_mine_pages = ceil($total_active_mines / $mines_per_page);

    $view .= "<div class='title-border' style='margin-top: 20px;'>Aktive Schürfvorgänge ($total_active_mines)</div>";

    if (!empty($active_mines_res)) {
        $mine_ids = array_column($active_mines_res, "mine_id");
        $placeholders = implode(',', array_fill(0, count($mine_ids), '?'));

        // All guild members of shown mines
        $grouped_members = [];
        $users_res = $db_instance->execute_query("
            SELECT DISTINCT mst.mine_id, u.id, u.username 
            FROM mine_stationed_troops mst 
            JOIN users u ON mst.user_id = u.id 
            WHERE mst.mine_id IN ($placeholders) AND u.guildid = ?
            ORDER BY u.username
        ", array_merge($mine_ids, [$my_guild_id]));
        while ($u_row = $users_res->fetch_assoc()) {
            $grouped_members[(int)$u_row["mine_id"]][] = $u_row;
        }

        // All troops of shown mines
        $grouped_troops = [];
        $t_res = $db_instance->execute_query("
            SELECT mst.mine_id, mst.soldier_id, SUM(mst.soldiercount) as soldiercount, sl.soldiername, sl.icon 
            FROM mine_stationed_troops mst 
            JOIN users u ON mst.user_id = u.id 
            JOIN soldier_list sl ON mst.soldier_id = sl.id 
            WHERE mst.mine_id IN ($placeholders) AND u.guildid = ? 
            GROUP BY mst.mine_id, mst.soldier_id, sl.soldiername, sl.icon 
            ORDER BY mst.soldier_id
        ", array_merge($mine_ids, [$my_guild_id]));
        while ($tr = $t_res->fetch_assoc()) {
            $grouped_troops[(int)$tr["mine_id"]][] = $tr;
        }

        $view .= "<table class='table guild-mining-table' style='margin: 0 auto;'>
        <colgroup>
            <col class='guild-mining-table-mine'>
            <col class='guild-mining-table-members'>
            <col class='guild-mining-table-troops'>
            <col class='guild-mining-table-progress'>
        </colgroup>
        <tr>
            <td class='td-gradient td-center'><b>Mine</b></td>
            <td class='td-gradient td-center'><b>Mitglieder</b></td>
            <td class='td-gradient td-center'><b>Truppen</b></td>
            <td class='td-gradient td-center'><b>Fortschritt</b></td>
        </tr>";

        foreach ($active_mines_res as $am) {
            $mine_id = (int)$am["mine_id"];
            $mx = (int)$am["mapx"];
            $my = (int)$am["mapy"];
            $mine_lvl = (int)$am["level"];

            $progress = EventManager::calculate_mine_progress(
                (float)$am["work_done"],
                (float)$am["work_total"],
                (float)$am["total_mine_atk"],
                (int)($am["last_update"] ?: $now),
                $now
            );
            $work_total = (int)$progress["work_total"];
            $work_done = $progress["work_done"];
            $effective_rate = $progress["effective_rate"];
            $mined_ratio = $progress["mined_ratio"];

            $loot_stone = (int)floor($am["stone"] * $mined_ratio);
            $loot_gold = (int)floor($am["gold"] * $mined_ratio);
            $loot_coal = (int)floor($am["coal"] * $mined_ratio);
            $loot_iron = (int)floor($am["iron"] * $mined_ratio);
            $loot_sapphire = (int)floor($am["sapphire"] * $mined_ratio);
            $loot_diamond = (int)floor($am["diamond"] * $mined_ratio);

            $loot_items = render_loot_items([
                ResourceTypes::RESOURCE_TYPE_STONE => $loot_stone,
                ResourceTypes::RESOURCE_TYPE_GOLD => $loot_gold,
                ResourceTypes::RESOURCE_TYPE_COAL => $loot_coal,
                ResourceTypes::RESOURCE_TYPE_IRON => $loot_iron,
                ResourceTypes::RESOURCE_TYPE_SAPPHIRE => $loot_sapphire,
                ResourceTypes::RESOURCE_TYPE_DIAMOND => $loot_diamond
            ]);

            $loot_popup_content = !empty($loot_items) ? "<div style='display: flex; gap: 6px; margin-top: 5px; flex-wrap: wrap;'>" .
                implode("", $loot_items) . "</div>" : "<div style='margin-top: 5px; opacity: 0.8;'><i>Noch keine Erze abgebaut.</i></div>";

            $percent_val = ($work_done / $work_total) * 100;
            $percent_display = fdec($percent_val);
            $c_link = "<a href='map.php?startx=$mx&starty=$my' data-on-click='mapJump' data-x='$mx' data-y='$my'>$mx:$my</a>";

            $members_html = "<div style='display: flex; flex-direction: column; gap: 4px; align-items: center;'>";
            if (!empty($grouped_members[$mine_id])) {
                foreach ($grouped_members[$mine_id] as $u_row) {
                    $m_user = new User((int)$u_row["id"], $u_row["username"]);
                    $members_html .= $m_user->render_user();
                }
            }
            $members_html .= "</div>";

            $troop_badges = "<div style='display: flex; flex-wrap: wrap; gap: 3px; justify-content: center;'>";
            if (!empty($grouped_troops[$mine_id])) {
                foreach ($grouped_troops[$mine_id] as $tr) {
                    $troop_badges .= render_unit_badge(
                        $tr["icon"],
                        (int)$tr["soldiercount"],
                        $tr["soldiername"],
                        style: "padding: 2px 5px;"
                    );
                }
            }
            $troop_badges .= "</div>";

            $pop_g_mine_td_id = "pop_g_mine_td_" . $mine_id;
            $view .= "<tr>
                <td class='td-center'>
                    <b>Stufe $mine_lvl</b><br>
                    <small>($c_link)</small>
                </td>
                <td class='td-center'>$members_html</td>
                <td class='td-center popup' id='$pop_g_mine_td_id'>
                    $troop_badges
                    <div id='{$pop_g_mine_td_id}_box' class='popupbox' style='text-align: left; min-width: 150px;'>
                        <b>Geschürfte Ressourcen:</b><br>$loot_popup_content
                    </div>
                </td>
                <td class='td-center'>
                    <span><b class='js-mine-progress' data-work-done='$work_done' data-work-total='$work_total' data-rate='$effective_rate'>$percent_display %</b></span>
                    <div class='tick-progress-bg mining-progress'>
                        <div class='tick-progress-fill js-mine-progress-bar' style='width: " . min(100, $percent_val) . "%;'></div>
                    </div>
                </td>
            </tr>";
        }
        $view .= "</table>";

        $view .= render_pagination($current_mine_page, (int)$total_mine_pages, "guild.php", "minepage", ["tab" => "mines"]);
    } else {
        $view .= "<p class='no-event'>Aktuell bauen keine Gildenmitglieder in Minen ab.</p>";
    }

    $view .= "</div>";

    // Guild Techs
    $view .= "<div id='guild_tab_research' class='js-guild-tab' style='display: " . ($active_tab == "research" ? "block" : "none") . ";'>";
    $project = $guild_logic->get_active_project();
    $is_researching = $guild_logic->is_researching();

    if ($is_researching) {
        $current_ev = $db_instance->execute_query("SELECT * FROM events WHERE guild_id = ? AND actionid = ? LIMIT 1", [$my_guild_id, ActionTypes::ACTION_RESEARCH_TECH])->fetch_assoc();
        $rem = $current_ev["buildingtime"] - time();

        $view .= "<div class='info-box event-passed' style='flex-direction: column; padding: 20px;'>
                <span style='font-size: 20px;'>Laufende Forschung:<br><b>{$current_ev["buildingname"]}</b></span>
                <span>Fertigstellung in:<br><b class='js-countdown' data-seconds='$rem'>" . format_time_for_js($rem) . "</b></span>
              </div>";
    } else if ($project) {
        $lvl = $guild_logic->get_tech_level($project["tech_id"]);
        $costs = $guild_logic->calculate_tech_costs($project, $lvl);

        $view .= "<div class='box-container active-guild-project'>
                <div class='box-header'>{$project["name"]} (Stufe " . ($lvl + 1) . ")</div>
                <div class='box-content box-content-bg' style='padding: 20px;'>
                    <div style='display: flex; gap: 20px; align-items: center; justify-content: center; flex-wrap: wrap;'>
                        <img src='images/icons/{$project["icon"]}.png' style='width: 64px; height: 64px;' alt=''>
                        <div style='flex: 1; min-width: 250px;'>";

        $res_map = [
            "food" => [ResourceTypes::RESOURCE_TYPE_FOOD, "Nahrung"],
            "wood" => [ResourceTypes::RESOURCE_TYPE_WOOD, "Holz"],
            "stone" => [ResourceTypes::RESOURCE_TYPE_STONE, "Stein"],
            "gold" => [ResourceTypes::RESOURCE_TYPE_GOLD, "Gold"]
        ];
        foreach ($res_map as $key => $info) {
            $cur = $project["current_$key"];
            $req = $costs[$key];

            $perc_raw = $req > 0 ? ($cur / $req) * 100 : 100;
            $is_finished = ($cur >= $req);

            if (!$is_finished && $perc_raw > 99.9) {
                $perc_display = "99,9";
            } else {
                $perc_display = fdec($perc_raw);
            }

            $color = $is_finished ? "color: #0BDA51;" : "";
            $bar_width = min(100, $perc_raw);

            $view .= "<div style='margin-bottom: 12px;'>
                <div class='split-content' style='margin-bottom: 4px;'>
                    <span class='guild-project-res-type'>" . get_resource_icon($info[0]) . " $info[1]</span>
                    <span class='guild-project-res-type'>" . fnum($cur) . " / " . fnum($req) . " <span style='$color'>(" . $perc_display . "%)</span></span>
                </div>
                <div class='tick-progress-bg' style='height: 10px;'>
                    <div class='project-progress-fill' style='width: $bar_width%;'></div>
                </div>
              </div>";
        }

        $special_res_map = [
            "coal" => [ResourceTypes::RESOURCE_TYPE_COAL, "Kohle"],
            "iron" => [ResourceTypes::RESOURCE_TYPE_IRON, "Eisen"],
            "sapphire" => [ResourceTypes::RESOURCE_TYPE_SAPPHIRE, "Saphir"],
            "diamond" => [ResourceTypes::RESOURCE_TYPE_DIAMOND, "Diamant"]
        ];

        foreach ($special_res_map as $key => $info) {
            $req = $costs[$key] ?? 0;

            if ($req > 0) {
                $view .= "<div style='margin-bottom: 12px;'>
                    <div class='split-content' style='margin-bottom: 4px;'>
                        <span class='guild-project-res-type'>" . get_resource_icon($info[0]) . " $info[1]</span>
                        <span class='guild-project-res-type'>" . fnum($req) . " / " . fnum($req) . " <span style='color: #0BDA51;'>(100%)</span></span>
                    </div>
                    <div class='tick-progress-bg' style='height: 10px;'>
                        <div class='project-progress-fill' style='width: 100%;'></div>
                    </div>
                  </div>";
            }
        }

        $rem_food = max(0, $costs["food"] - $project["current_food"]);
        $rem_wood = max(0, $costs["wood"] - $project["current_wood"]);
        $rem_stone = max(0, $costs["stone"] - $project["current_stone"]);
        $rem_gold = max(0, $costs["gold"] - $project["current_gold"]);

        $k_stock = [
            ResourceTypes::RESOURCE_TYPE_FOOD => $k->get_kingdom_food(),
            ResourceTypes::RESOURCE_TYPE_WOOD => $k->get_kingdom_wood(),
            ResourceTypes::RESOURCE_TYPE_STONE => $k->get_kingdom_stone(),
            ResourceTypes::RESOURCE_TYPE_GOLD => $k->get_kingdom_gold()
        ];
        $needed_map = [
            0 => [ResourceTypes::RESOURCE_TYPE_FOOD, $rem_food],
            1 => [ResourceTypes::RESOURCE_TYPE_WOOD, $rem_wood],
            2 => [ResourceTypes::RESOURCE_TYPE_STONE, $rem_stone],
            3 => [ResourceTypes::RESOURCE_TYPE_GOLD, $rem_gold]
        ];
        $donate_html = "";

        foreach ($needed_map as $idx => $n_info) {
            $res_type = $n_info[0];
            $rem = $n_info[1];
            $stock = $k_stock[$idx];
            $max_possible = max(0, min($rem, $stock));
            $is_disabled = ($rem <= 0 || $stock <= 0);

            $donate_html .= "<div style='display: flex; align-items: center; gap: 4px;'>
                " . get_resource_icon($res_type) . "
                <input type='text'
                       name='am[$idx]'
                       id='proj_am_$idx'
                       class='js-project-res-input'
                       placeholder='0'
                       style='width: 100%;'
                       inputmode='numeric'
                       pattern='[0-9]*'
                       data-needed='$rem'
                       data-stock='$stock'
                    " . ($rem <= 0 ? "disabled" : "") . ">
                <input type='button'
                       value='Max.'
                       data-on-click='fillProjectMax'
                       data-target='proj_am_$idx'
                       data-max='$max_possible'
                    " . ($is_disabled ? "disabled" : "") . "
                       style='font-size: 11px;'>
            </div>";
        }

        $view .= "      </div>
                </div>
                <hr>
                <h4 style='margin: 15px 0 10px 0;'>Projekt unterstützen</h4>
                <form method='POST'>
                    <div style='display: grid; grid-template-columns: 1fr 1fr; gap: 10px; max-width: 300px; margin: 0 auto;'>
                        $donate_html
                    </div>
                    <input type='submit' name='contribute_project' value='Ressourcen einzahlen' style='margin-top: 15px;'>
                </form>
            </div>
          </div>";
    } else {
        $view .= show_warning_box("Aktuell gibt es kein aktives Projekt.");
    }

    if ($is_researching || $project) {
        $top = $guild_logic->get_project_contributors();

        $view .= "<div class='title-border' style='margin-top: 25px;'>Projekt-Unterstützer</div>";
        if ($top->num_rows > 0) {
            $view .= "<table class='table' style='margin: 0 auto 20px auto;'>
                        <colgroup>
                            <col class='guild-donation-table-name'>
                            <col class='guild-donation-table-resources'>
                            <col class='guild-donation-table-sum'>
                        </colgroup>
                        <tr>
                            <td class='td-gradient td-center' style='text-align: left;'><b>Name</b></td>
                            <td class='td-gradient td-center'><b>Ressourcen</b></td>
                            <td class='td-gradient td-center'><b>Summe</b></td>
                        </tr>";

            while ($r = $top->fetch_assoc()) {
                $contributor_user = new User($r["id"], $r["username"]);

                $donated_items = [];
                if ((int)$r["food"] > 0) {
                    $donated_items[] = "<span class='guild-donation-table'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_FOOD) . " " . fnum((int)$r["food"]) . "</span>";
                }
                if ((int)$r["wood"] > 0) {
                    $donated_items[] = "<span class='guild-donation-table'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_WOOD) . " " . fnum((int)$r["wood"]) . "</span>";
                }
                if ((int)$r["stone"] > 0) {
                    $donated_items[] = "<span class='guild-donation-table'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_STONE) . " " . fnum((int)$r["stone"]) . "</span>";
                }
                if ((int)$r["gold"] > 0) {
                    $donated_items[] = "<span class='guild-donation-table'>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_GOLD) . " " . fnum((int)$r["gold"]) . "</span>";
                }

                $donations_html = !empty($donated_items)
                    ? "<div style='display: flex; flex-wrap: wrap; gap: 4px 8px; justify-content: center; align-items: center;'>" . implode("", $donated_items) . "</div>"
                    : "-";

                $view .= "<tr>
                    <td>" . $contributor_user->render_user() . "</td>
                    <td class='td-center'>$donations_html</td>
                    <td class='td-center'>" . fnum($r["val"]) . "</td>
                </tr>";
            }
            $view .= "</table>";
        } else {
            $view .= "<p style='text-align: center; opacity: 0.6;'>Bisher hat noch niemand zu diesem Projekt beigetragen.</p>";
        }
    }

    // Active Boni
    $guild_boni_view = "";

    $storage_lvl = $guild_logic->get_tech_level(GuildTechTypes::GUILD_TECH_TYPE_STORAGE);
    if ($storage_lvl > 0) {
        $guild_boni_view .= "<tr><td>Gilden-Schatzkammer:</td><td class='passed'>Stufe $storage_lvl (Erweiterte Kapazität)</td></tr>";
    }

    $event_gold_lvl = $guild_logic->get_tech_level(GuildTechTypes::GUILD_TECH_EVENT_GOLD);
    if ($event_gold_lvl > 0) {
        $val = fdec($event_gold_lvl * GUILD_BONUS_EVENT_GOLD_PER_LVL * 100);
        $guild_boni_view .= "<tr><td>Kriegsbeute-Kult:</td><td class='passed'>+$val% Gold aus Welt-Events</td></tr>";
    }

    $trade_speed_lvl = $guild_logic->get_tech_level(GuildTechTypes::GUILD_TECH_ALLY_TRADE_SPEED);
    if ($trade_speed_lvl > 0) {
        $val = fdec($trade_speed_lvl * GUILD_BONUS_ALLY_TRADE_SPEED_PER_LVL * 100);
        $guild_boni_view .= "<tr><td>Allianz-Handel:</td><td class='passed'>-$val% Karawanenzeit zu Verbündeten</td></tr>";
    }

    $support_cap_lvl = $guild_logic->get_tech_level(GuildTechTypes::GUILD_TECH_SUPPORT_CAPACITY);
    if ($support_cap_lvl > 0) {
        $val = fnum($support_cap_lvl * GUILD_BONUS_SUPPORT_CAP_PER_LVL);
        $guild_boni_view .= "<tr><td>Feldlager-Logistik:</td><td class='passed'>+$val stationierbare Unterstützungstruppen</td></tr>";
    }

    $support_speed_lvl = $guild_logic->get_tech_level(GuildTechTypes::GUILD_TECH_SUPPORT_SPEED);
    if ($support_speed_lvl > 0) {
        $val = fdec($support_speed_lvl * GUILD_BONUS_SUPPORT_SPEED_PER_LVL * 100);
        $guild_boni_view .= "<tr><td>Eilige Verstärkung:</td><td class='passed'>-$val% Marschzeit für Unterstützung</td></tr>";
    }

    $member_limit_lvl = $guild_logic->get_tech_level(GuildTechTypes::GUILD_TECH_MEMBER_LIMIT);
    if ($member_limit_lvl > 0) {
        $val = fnum($member_limit_lvl * GUILD_BONUS_MEMBER_LIMIT_PER_LVL);
        $total_max = GUILD_BASE_MEMBER_LIMIT + ($member_limit_lvl * GUILD_BONUS_MEMBER_LIMIT_PER_LVL);
        $guild_boni_view .= "<tr><td>Ratsversammlung:</td><td class='passed'>+$val Mitglieder-Slots (Gesamt: $total_max)</td></tr>";
    }

    $trade_discount_lvl = $guild_logic->get_tech_level(GuildTechTypes::GUILD_TECH_ALLY_TRADE_DISCOUNT);
    if ($trade_discount_lvl > 0) {
        $val = fdec($trade_discount_lvl * GUILD_BONUS_ALLY_TRADE_DISCOUNT_PER_LVL * 100);
        $guild_boni_view .= "<tr><td>Kaufmannskunst:</td><td class='passed'>-$val% Münzkosten bei Allianzkäufen</td></tr>";
    }

    if (!empty($guild_boni_view)) {
        $view .= "<div class='title-border'>Aktive Gilden-Boni</div>";
        $view .= "<table class='table' style='margin-bottom: 25px;'>$guild_boni_view</table>";
    }

    // Guild Storage
    $res_map = [
        "coal" => ResourceTypes::RESOURCE_TYPE_COAL,
        "iron" => ResourceTypes::RESOURCE_TYPE_IRON,
        "sapphire" => ResourceTypes::RESOURCE_TYPE_SAPPHIRE,
        "diamond" => ResourceTypes::RESOURCE_TYPE_DIAMOND
    ];

    $view .= "<div style='margin-bottom: 20px;'>";
    $view .= "<div class='title-border' style='margin-top: 20px;'>Gilden-Schatzkammer</div>";
    $view .= "<div style='display: flex; flex-wrap: wrap; justify-content: center; gap: 15px;'>";
    $view .= "<div class='storage-listing'>";

    foreach ($res_map as $key => $type) {
        $cur = $guild_logic->get_storage_amount($key);
        $max = $guild_logic->get_storage_limit($key);
        $view .= "<div class='split-content' style='gap: 15px;'>
                    <div>" . get_resource_icon($type) . " " . fnum($cur) . "</div>von " . fnum($max) . "
                  </div>";
    }
    $view .= "</div></div></div>";

    // Tech List
    $view .= "<div class='title-border'>Verfügbare Forschungen</div>";
    $view .= "<table class='table'>";
    $view .= '<colgroup>
                <col class="col-guild-description">
                <col class="col-guild-action">
            </colgroup>';
    $view .= '<tr>
                    <td class="td-center td-gradient">
                        <b>Forschung</b></td>
                    <td class="td-center td-gradient">
                        <b>Aktion</b></td>
                </tr>';

    $all_techs = $guild_logic->get_all_techs();
    foreach ($all_techs as $t) {
        $level = (int)$t["current_level"];
        $max_lvl = (int)$t["max_level"];
        $costs = $guild_logic->calculate_tech_costs($t, $level);

        $res_html = "";
        $special_res_html = "";
        $has_special_resources = true;

        if ($level < $max_lvl) {
            $base_res_types = [
                "food" => ResourceTypes::RESOURCE_TYPE_FOOD,
                "wood" => ResourceTypes::RESOURCE_TYPE_WOOD,
                "stone" => ResourceTypes::RESOURCE_TYPE_STONE,
                "gold" => ResourceTypes::RESOURCE_TYPE_GOLD
            ];

            $special_res_types = [
                "coal" => ResourceTypes::RESOURCE_TYPE_COAL,
                "iron" => ResourceTypes::RESOURCE_TYPE_IRON,
                "sapphire" => ResourceTypes::RESOURCE_TYPE_SAPPHIRE,
                "diamond" => ResourceTypes::RESOURCE_TYPE_DIAMOND
            ];

            foreach ($base_res_types as $key => $icon_id) {
                if (($costs[$key] ?? 0) > 0) {
                    $res_html .= "<div class='legend-item' style='margin-right: 8px;'>"
                        . get_resource_icon($icon_id) . " " . fnum($costs[$key])
                        . "</div>";
                }
            }

            foreach ($special_res_types as $key => $icon_id) {
                $cost = ($costs[$key] ?? 0);

                if ($cost > 0) {
                    $current_stock = $guild_logic->get_storage_amount($key);

                    if ($cost > $current_stock) {
                        $has_special_resources = false;
                    }

                    $cost_display = get_resource_text($cost, $current_stock);
                    $special_res_html .= "<div class='legend-item' style='margin-right: 8px;'>"
                        . get_resource_icon($icon_id) . " " . $cost_display
                        . "</div>";
                }
            }
        }

        $action_btn = "";
        if ($level >= $max_lvl) {
            $action_btn = "<b class='passed'>MAX</b>";
        } else if ($is_researching) {
            $action_btn = "-";
        } else if ($project && $project["tech_id"] == $t["id"]) {
            $action_btn = "<b class='passed'>AKTIV</b>";

            $total_donated = (int)$project["current_food"] + (int)$project["current_wood"] + (int)$project["current_stone"] + (int)$project["current_gold"];
            $show_cancel_btn = false;

            if ($total_donated === 0 && $my_perms["can_edit_settings"]) {
                $show_cancel_btn = true;
            } else if ($total_donated > 0 && $my_perms["is_founder"]) {
                $show_cancel_btn = true;
            }

            if ($show_cancel_btn) {
                $action_btn .= "<br><div style='margin-top: 5px;'>
                                <form method='POST' action='guild.php?tab=research' style='margin: 0;'>
                                    <input type='hidden' name='cancel_project' value='1'>
                                    <button type='button' data-on-click='confirmCancelProject' data-donated='$total_donated'>
                                        Abbrechen
                                    </button>
                                </form>
                            </div>";
            }
        } else if ($my_perms["can_edit_settings"]) {
            $disabled = ($project || !$has_special_resources) ? " disabled" : "";

            $action_btn = "<form method='POST' action='guild.php?tab=research' style='margin: 0;'>
                            <input type='hidden' name='mark_project' value='{$t["id"]}'>
                            <button type='submit'$disabled>Markieren</button>
                        </form>";
        } else {
            $action_btn = "-";
        }

        $view .= "<tr>
            <td>
                <div class='map-legend' style='justify-content: left;'>
                    <img src='images/icons/{$t["icon"]}.png' class='buildable-icons' alt=''>
                    <div class='legend-item'>
                        <b class='popup' id='gt_{$t["id"]}'>{$t["name"]} ($level / $max_lvl)
                            <div id='gt_{$t["id"]}_box' class='popupbox'>{$t['description']}</div>
                        </b>
                    </div>
                </div>";

        if ($level < $max_lvl) {
            if (!empty($res_html)) {
                $view .= "<div class='map-legend' style='justify-content: left; gap: 2px; margin-top: 10px;'>$res_html</div>";
            }
            if (!empty($special_res_html)) {
                $view .= "<div class='map-legend' style='justify-content: left; gap: 2px;'>$special_res_html</div>";
            }
            $view .= get_resource_icon(ResourceTypes::RESOURCE_TYPE_RECRUIT_TIME) . " " . convert_sec_to_str($costs["time"]);
        }

        $view .= "
            </td>
            <td class='td-center'>$action_btn</td>
        </tr>";
    }
    $view .= "</table></div>";

    // Guild Fortress Tab
    $view .= "<div id='guild_tab_fortress' class='js-guild-tab' style='display: " . ($active_tab == "fortress" ? "block" : "none") . ";'>";
    $view .= get_include_contents("includes/content/guild_fortress_tab.php", [
        "user" => $user,
        "db_instance" => $db_instance,
        "my_guild_id" => $my_guild_id,
        "my_perms" => $my_perms,
        "guild_logic" => $guild_logic,
        "fortress_logic" => $fortress_logic,
        "guild_fortress" => $guild_fortress,
        "fortress_events" => $fortress_events,
        "fortress_inc_attacks" => $fortress_inc_attacks,
        "now" => $now
    ]);
    $view .= "</div>";
}

/*
 * HTML Section
 */
$title = "Gilde";
$header = "Gilde";
$script_files = ["userinfo", "guild", "chat", "timer"];

include("layout/base.php");