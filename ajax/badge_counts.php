<?php
require_once("../includes/ajax_core.php");

$unreads = $user->get_unread_counts();
$attacks = $user->check_for_incoming_attacks();
$supports = $user->check_for_incoming_support();
$_SESSION["active_attacks"] = $attacks;
$_SESSION["active_supports"] = $supports;
$ack_ids = array_map("intval", $_SESSION["acknowledged_attacks"] ?? []);
$ack_sup_ids = array_map("intval", $_SESSION["acknowledged_supports"] ?? []);
$new_attacks = count(array_filter($attacks, fn($a) => !empty($a["is_new"]) && !in_array((int)$a["eventid"], $ack_ids, true)));
$new_supports = count(array_filter($supports, fn($s) => !empty($s["is_new"]) && !in_array((int)$s["eventid"], $ack_sup_ids, true)));

session_write_close();

$inbox_only = $unreads["pms"] + $unreads["server"] + $unreads["support"];

send_json([
    "priv" => $inbox_only,
    "world" => (int)$unreads["world"],
    "guild" => (int)$unreads["guild"],
    "suggestions" => (int)$unreads["suggestions"],
    "achievements" => (int)($unreads["achievements"] ?? 0),
    "arena" => (int)($unreads["arena"] ?? 0),
    "arena_coins" => Arena::has_available_coins($user->get_user_id()),
    "forum" => (int)($unreads["forum"] ?? 0),
    "attacks" => $new_attacks,
    "supports" => $new_supports,
]);