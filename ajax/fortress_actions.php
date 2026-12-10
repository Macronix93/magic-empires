<?php
require_once("../includes/ajax_core.php");
require_post();

$action = post_str("action");
$fortress_logic = new GuildFortress();

switch ($action) {
    case "place_fortress":
        $x = post_int("x");
        $y = post_int("y");

        $res = $fortress_logic->place_fortress($user, $x, $y);
        if ($res["success"]) {
            send_json([
                "success" => true,
                "fortress_id" => $res["fortress_id"],
                "anchor_x" => $res["anchor_x"],
                "anchor_y" => $res["anchor_y"],
                "message" => "Die Festungs-Baustelle wurde erfolgreich bei ({$res["anchor_x"]}:{$res["anchor_y"]}) platziert!"
            ]);
        }

        send_json([
            "success" => false,
            "error" => $res["error"] ?? "Festung konnte nicht platziert werden."
        ]);

    case "cancel_fortress":
        $my_gid = $user->get_user_guild_id();
        $guild_logic = new Guild($user, $my_gid);

        $perms = $guild_logic->get_user_permissions($user->get_user_id());
        if (!$perms["can_edit_settings"]) {
            send_json(["success" => false, "error" => "Nur Leader und Ratgeber können den Festungsbau abbrechen!"]);
        }

        $res = $fortress_logic->destroy_fortress($my_gid, $user);
        if ($res["success"]) {
            $refund_note = !empty($res["refund"])
                ? " Ein Teil der Spezialerze wurde in die Schatzkammer erstattet."
                : "";
            flash_success("Der Bau der Gildenfestung wurde abgebrochen. Alle Truppen kehren heim.$refund_note");
        }

        send_json($res);

    case "demolish_fortress":
        $my_gid = $user->get_user_guild_id();
        $guild_logic = new Guild($user, $my_gid);

        $perms = $guild_logic->get_user_permissions($user->get_user_id());
        if (!$perms["is_founder"]) {
            send_json(["success" => false, "error" => "Nur der Gilden-Leader kann eine fertige Gildenfestung abreißen!"]);
        }

        if (trim(post_str("confirm_word")) !== "ABREISSEN") {
            send_json(["success" => false, "error" => "Bestätigungswort falsch! Bitte exakt 'ABREISSEN' eingeben."]);
        }

        $res = $fortress_logic->destroy_fortress($my_gid, $user, "demolish");
        if ($res["success"]) {
            flash_success("Die Gildenfestung wurde abgerissen. Alle stationierten Truppen befinden sich auf dem Heimweg.");
        }

        send_json($res);

    case "recall_troops":
        $my_gid = $user->get_user_guild_id();

        $fortress = $fortress_logic->get_by_guild_id($my_gid);
        if (!$fortress) {
            send_json(["success" => false, "error" => "Deine Gilde besitzt keine Festung."]);
        }

        $kid = post_int("kingdom_id");
        $res = $fortress_logic->recall_user_troops((int)$fortress["id"], $user->get_user_id(), $kid > 0 ? $kid : null);
        if ($res["success"]) {
            flash_success("Deine Truppen befinden sich auf dem Rückmarsch in dein Königreich.");
        }

        send_json($res);

    case "kick_troops":
        $my_gid = $user->get_user_guild_id();
        $guild_logic = new Guild($user, $my_gid);

        $perms = $guild_logic->get_user_permissions($user->get_user_id());
        if (!$perms["can_edit_settings"]) {
            send_json(["success" => false, "error" => "Nur Leader und Ratgeber können Truppen anderer Mitglieder aus der Festung entfernen!"]);
        }

        $fortress = $fortress_logic->get_by_guild_id($my_gid);
        if (!$fortress) {
            send_json(["success" => false, "error" => "Deine Gilde besitzt keine Festung."]);
        }

        $target_uid = post_int("target_user_id");
        if ($target_uid <= 0) {
            send_json(["success" => false, "error" => "Ungültiger Spieler."]);
        }

        $is_self = ($target_uid === $user->get_user_id());
        $res = $fortress_logic->recall_user_troops(
            (int)$fortress["id"],
            $target_uid,
            null,
            !$is_self,
            $user->get_user_name()
        );

        if ($res["success"]) {
            flash_success($is_self
                ? "Deine Truppen befinden sich auf dem Heimweg."
                : "Die Truppen des Spielers wurden aus der Festung entlassen und befinden sich auf dem Heimweg."
            );
        }

        send_json($res);

    case "cancel_march":
        $my_gid = $user->get_user_guild_id();

        $perms = new Guild($user, $my_gid)->get_user_permissions($user->get_user_id());
        if (!$perms["can_edit_settings"]) {
            send_json(["success" => false, "error" => "Nur Leader und Ratgeber können Festungs-Märsche abbrechen!"]);
        }

        $eid = post_int("event_id");
        $res = $fortress_logic->cancel_fortress_march($eid, $my_gid);
        if ($res["success"]) {
            flash_success("Der Festungs-Marsch wurde abgebrochen. Die Truppen kehren zurück.");
        }

        send_json($res);

    default:
        send_json(["success" => false, "error" => "Unbekannte Aktion."]);
}