<?php
require_once("../includes/ajax_core.php");

$event_id = get_int("id");
if ($event_id <= 0) {
    echo show_error_box("Ungültige Alarm-ID.");
    exit;
}

$uid = $user->get_user_id();
$my_gid = $user->get_user_guild_id();
$now = time();

$query = "
    SELECT e.eventid, e.arrivaltime, e.targetid, e.kingdomid AS source_id,
           IF(k.userid = ?, k.kingdomname, CONCAT(k.kingdomname, ' (', k.username, ')')) AS kingdomname,
           IFNULL(t_intel.techlevel, 0) AS intel_level,
           0 AS source_fortress_id,
           0 AS is_fortress
    FROM events e
    JOIN kingdoms k ON e.targetid = k.id
    JOIN buildings b ON k.id = b.kingdomid AND b.buildingid = " . BuildingTypes::BUILDING_WATCHTOWER . " AND b.buildinglevel > 0
    LEFT JOIN kingdom_boosts kb_wt ON k.id = kb_wt.kingdomid AND kb_wt.resource_type = " . ResourceTypes::RESOURCE_TYPE_WATCHTOWER . " AND kb_wt.ticks_remaining > 0
    LEFT JOIN techs t_intel ON k.id = t_intel.kingdomid AND t_intel.techid = " . TechTypes::TECH_TYPE_ARCANE_INTEL . "
    WHERE e.eventid = ?
      AND (
          k.userid = ?
          OR EXISTS (
              SELECT 1 FROM stationed_troops st_sup
              WHERE st_sup.target_kingdom_id = k.id AND st_sup.owner_id = ? AND st_sup.soldiercount > 0
          )
      )
      AND e.userid != k.userid
      AND e.userid != ?
      AND e.actionid = " . ActionTypes::ACTION_SEND_TROOPS . "
      AND e.is_processing = 0
      AND e.arrivaltime > ?
      AND e.arrivaltime <= (? + (b.buildinglevel * " . WATCHTOWER_DETECTION_PER_LEVEL . ") + IFNULL(kb_wt.boost_amount, 0))
      AND EXISTS (
          SELECT 1 FROM sent_troops st
          WHERE st.eventid = e.eventid
          HAVING MAX(st.soldierid NOT IN (" . Soldiers::SOLDIER_SCOUT . ", " . Soldiers::SOLDIER_THIEF . ")) = 1
              OR COUNT(DISTINCT st.soldierid) > 1
      )
    UNION ALL
    SELECT e.eventid, e.arrivaltime, e.targetid, e.kingdomid AS source_id,
           CONCAT('Mine (Stufe ', mn.level, ')') AS kingdomname,
           1 AS intel_level,
           0 AS source_fortress_id,
           0 AS is_fortress
    FROM events e
    JOIN mines mn ON e.targetx = mn.mapx AND e.targety = mn.mapy
    JOIN mine_stationed_troops mst ON mn.id = mst.mine_id
    JOIN users u_sender ON e.userid = u_sender.id
    JOIN users u_target ON mst.user_id = u_target.id
    WHERE e.eventid = ?
      AND mst.user_id = ?
      AND mst.soldiercount > 0
      AND e.userid != ?
      AND (u_sender.guildid <= 0 OR u_sender.guildid != u_target.guildid)
      AND e.targetid = " . MapFieldTypes::MAP_FIELD_MINE . "
      AND e.actionid = " . ActionTypes::ACTION_SEND_TROOPS . "
      AND e.is_processing = 0
      AND e.arrivaltime > ?
      AND mn.level > 1
      AND EXISTS (
          SELECT 1 FROM sent_troops st
          WHERE st.eventid = e.eventid AND st.soldierid != " . Soldiers::SOLDIER_SCOUT . "
      )
";

$params = [$uid, $event_id, $uid, $uid, $uid, $now, $now, $event_id, $uid, $uid, $now];

if ($my_gid > 0) {
    $query .= "
        UNION ALL
        SELECT e.eventid, e.arrivaltime, e.targetid, 0 AS source_id,
               CONCAT(gf.name, ' (Gildenfestung)') AS kingdomname,
               IFNULL(gft_intel.techlevel, 0) AS intel_level,
               IFNULL(e.source_fortress_id, 0) AS source_fortress_id,
               1 AS is_fortress
        FROM events e
        JOIN guild_fortresses gf ON e.targetid = gf.id AND gf.is_built = 1
        JOIN guild_fortress_buildings gfb_wt
             ON gfb_wt.fortress_id = gf.id
            AND gfb_wt.buildingid = " . BuildingTypes::BUILDING_WATCHTOWER . "
            AND gfb_wt.buildinglevel > 0
        LEFT JOIN guild_fortress_techs gft_intel
             ON gft_intel.fortress_id = gf.id
            AND gft_intel.techid = " . TechTypes::TECH_TYPE_ARCANE_INTEL . "
        WHERE e.eventid = ?
          AND gf.guild_id = ?
          AND e.actionid = " . ActionTypes::ACTION_FORTRESS_SEND_TROOPS . "
          AND e.is_processing = 0
          AND e.arrivaltime > ?
          AND e.arrivaltime <= (? + (gfb_wt.buildinglevel * " . WATCHTOWER_DETECTION_PER_LEVEL . "))
          AND EXISTS (
              SELECT 1 FROM guild_fortress_march_troops gfmt
              WHERE gfmt.eventid = e.eventid
              HAVING MAX(gfmt.soldierid NOT IN (" . Soldiers::SOLDIER_SCOUT . ", " . Soldiers::SOLDIER_THIEF . ")) = 1
                  OR COUNT(DISTINCT gfmt.soldierid) > 1
          )
    ";
    array_push($params, $event_id, $my_gid, $now, $now);
}

$query .= " LIMIT 1";
$row = $db_instance->execute_query($query, $params)->fetch_assoc();

if (!$row) {
    echo show_error_box("Dieser Angriff ist bereits eingetroffen oder nicht mehr verfügbar.");
    exit;
}

$user->acknowledge_attacks([$event_id]);
$wt_data = Conquest::build_watchtower_alert_data($row, $now, !empty($row["is_fortress"]));
$content = Messages::render_message_template($wt_data);
?>
<div id="modal-title-data" data-title="Wachturm-Meldung: <?= e($row["kingdomname"]) ?>" data-width="900px"
     style="display: none;"></div>
<div class="shared-report-modal">
    <div class="server-bubble" style="margin: 0; box-sizing: border-box; text-align: left;">
        <?= $content ?>
    </div>
</div>