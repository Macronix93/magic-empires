<?php
if (!isset($js_folder)) {
    $js_folder = (defined("IS_DEV") && IS_DEV) ? "js_src/" : "js/";
}

$js_suffix = ".js";
$js_main_file = "main.js";

$kingdom_count = 0;
$all_user_kingdoms = [];
$sidebar_data = $user->get_sidebar_data();

if (empty($header_icon)) {
    if (isset($building) && is_object($building) && method_exists($building, "get_building_id")) {
        $header_icon = "images/icons/icon_building" . $building->get_building_id() . ".png";
    } else {
        $current_file = basename(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH));
        $icon_key = ($current_file === "messages.php" && isset($_GET["worldchat"])) ? "worldchat" : $current_file;
        $header_icon = PAGE_ICONS[$icon_key] ?? null;
    }
}

$show_attack_alert = false;
$show_support_alert = false;
$atk_count = 0;
$sup_count = 0;

if ($user->is_logged_in()) {
    $script_files = $script_files ?? [];

    if (in_array("userinfo", $script_files, true)) {
        if (!in_array("sendtroops", $script_files, true)) {
            $script_files[] = "sendtroops";
        }

        if (!in_array("guild", $script_files, true)) {
            $script_files[] = "guild";
        }
    } else {
        $script_files[] = "userinfo";
    }

    $uid = $user->get_user_id();

    if (empty($all_user_kingdoms)) {
        $all_user_kingdoms = $db_instance->execute_query(
                "SELECT id, kingdomname, mapx, mapy FROM kingdoms WHERE userid = ? ORDER BY created_at, id",
                [$uid]
        )->fetch_all(MYSQLI_ASSOC);
    }

    $kingdom_count = count($all_user_kingdoms);

    $ack_ids = array_map("intval", $_SESSION["acknowledged_attacks"] ?? []);
    $ack_sup_ids = array_map("intval", $_SESSION["acknowledged_supports"] ?? []);
    $atk_count = !empty($_SESSION["active_attacks"]) ? count(array_filter($_SESSION["active_attacks"],
            fn($atk) => !empty($atk["is_new"]) && !in_array((int)$atk["eventid"], $ack_ids, true))) : 0;
    $sup_count = !empty($_SESSION["active_supports"]) ? count(array_filter($_SESSION["active_supports"],
            fn($sup) => !empty($sup["is_new"]) && !in_array((int)$sup["eventid"], $ack_sup_ids, true))) : 0;

    $show_attack_alert = ($atk_count > 0);
    $show_support_alert = ($sup_count > 0);
}
?>
<!DOCTYPE html>
<html lang="de"
      class="<?= trim((WINTER_THEME_ACTIVE ? 'theme-winter ' : '') . (WINTER_EVENT_ACTIVE ? 'theme-winter-event' : '')) ?>">
<head>
    <?php include("layout/head_meta.php"); ?>

    <title>
        <?php
        if (IS_DEV) {
            echo "[LOKAL]" . (!empty($title) ? " - $title" : "");
        } else {
            echo (!empty($title)) ? "Magic Empires - $title" : "Magic Empires";
        }
        ?>
    </title>

    <?php
    $main_js_path = $js_folder . $js_main_file;
    $main_v = file_exists($main_js_path) ? filemtime($main_js_path) : time();
    ?>
    <script type="text/javascript" src="<?= $main_js_path ?>?v=<?= $main_v ?>" defer></script>

    <?php
    if (!empty($script_files)) {
        foreach ($script_files as $script_file) {
            $path = $js_folder . $script_file . $js_suffix;
            $v = file_exists($path) ? filemtime($path) : time();
            echo '<script type="text/javascript" src="' . $path . '?v=' . $v . '" defer></script>';
        }
    }
    echo $head_extra ?? '';
    ?>
</head>
<body class="preload logged-in"
        <?php
        if (!isset($_COOKIE["me_remember"])) {
            echo 'data-timeout="' . TIMEOUT_MAX_SECONDS . '"';
        }
        ?>
      data-server-time="<?= time(); ?>"
      data-flash-limit="<?= TITLE_FLASH_SECONDS ?>"
>
<?php
if ($user->is_logged_in() && AdventCalendar::should_show_intro($user->get_user_id())) {
    echo AdventCalendar::render_intro_modal();
}
?>
<?php if (isset($show_attack_alert) && $show_attack_alert): ?>
    <?php
    $sync_offset = fmod(microtime(true), 2);
    ?>
    <div class="attack-alert-overlay" style="animation-delay: -<?= $sync_offset; ?>s;"></div>
<?php endif; ?>

<?php if (isset($show_support_alert) && $show_support_alert): ?>
    <?php
    $sync_offset = fmod(microtime(true), 2);
    ?>
    <div class="support-alert-overlay" style="animation-delay: -<?= $sync_offset; ?>s;"></div>
<?php endif; ?>
<div class="header img">
    <img src="images/header.png" alt="Header"/>
</div>
<?php
ob_start();
include("layout/left.php");
$left_menu_html = ob_get_clean();

ob_start();
$side_prefix = "desk_";
include("layout/right.php");
$right_menu_desk_html = ob_get_clean();
$right_menu_mob_html = str_replace("desk_boost_info_", "mob_boost_info_", $right_menu_desk_html);
?>
<div class="content-box">
    <div class="left-container">
        <?= $left_menu_html ?>
    </div>
    <div class="middle-container">
        <div id="middle-flash-container" class="middle-flash-container">
            <?= render_game_flashes($flash_box ?? null, $error ?? "") ?>
        </div>
        <div class="big-box-container">
            <div class="big-box-header">
                <?php if (!empty($header_icon) && file_exists($header_icon)): ?>
                    <img src="<?= e($header_icon) ?>" class="header-icon" alt="">
                <?php endif; ?>
                <?= $header ?? 'Default Header'; ?>
            </div>
            <div class="big-box-content">
                <?= $view ?? "Default Content"; ?>
            </div>
        </div>
    </div>
    <div class="right-container">
        <?= $right_menu_desk_html ?>
    </div>
</div>
<div id="nav-left-trigger" class="mobile-trigger">
    <div class="mobile-hamburger">
        <span></span>
        <span></span>
        <span></span>
    </div>
    <?php if ($user->is_logged_in()):
        $has_mobile_alert = (!empty($show_attack_alert) || !empty($show_support_alert));
        $nav_unread_total = $user->get_unread_messages();

        if (basename($_SERVER["PHP_SELF"]) === "guild.php") {
            $nav_unread_total = max(0, $nav_unread_total - ($user->get_unread_counts()["guild"] ?? 0));
        }
        ?>
        <span class="nav-notification-dot" id="mobile-nav-dot"
              data-has-alert="<?= $has_mobile_alert ? "true" : "false" ?>"
              style="<?= ($nav_unread_total > 0 || $has_mobile_alert) ? '' : "display: none;" ?>">
        </span>
    <?php endif; ?>
</div>
<div id="nav-left-menu" class="mobile-side-nav">
    <?= $left_menu_html ?>
</div>
<?php if ($kingdom_count > 1): ?>
    <?php
    $cur_k_id = $user->get_current_kingdom();
    $cur_kname = "";
    $cur_pos = 1;

    foreach ($all_user_kingdoms as $idx => $k) {
        if ($k["id"] == $cur_k_id) {
            $cur_pos = $idx + 1;
            $cur_kname = $k["kingdomname"];
            break;
        }
    }
    ?>
    <div class="mobile-nav-arrow" style="left: 60px; top: 1px;" data-on-click="switchKingdomPrev">
        <span class="arrow-nav-symbol" title="Vorheriges Königreich">❮</span>
    </div>
    <div class="mobile-kingdom-display" style="top: 1px;" data-on-click="toggleMobileKingdomMenu">
        <span class="mobile-kingdom-title"><?= $cur_pos ?> - <?= e($cur_kname) ?> <span
                    style="font-size: 10px; opacity: 0.7;">▾</span></span>
    </div>
    <div id="mobile-kingdom-dropdown" class="mobile-kingdom-dropdown">
        <?php
        foreach ($all_user_kingdoms as $idx => $m_k):
            $pos = $idx + 1;
            $is_active = ($m_k["id"] == $cur_k_id);
            ?>
            <div class="mobile-kingdom-dropdown-item<?= $is_active ? ' active' : '' ?>"
                 data-on-click="selectMobileKingdom"
                 data-id="<?= $m_k["id"] ?>">
                <span class="mobile-dropdown-kname"><?= $pos ?> - <?= e($m_k["kingdomname"]) ?></span>
                <span class="mobile-dropdown-coords"><?= $m_k["mapx"] ?>:<?= $m_k["mapy"] ?></span>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="mobile-nav-arrow" style="right: 60px; top: 1px;" data-on-click="switchKingdomNext">
        <span class="arrow-nav-symbol" title="Nächstes Königreich">❯</span>
    </div>
<?php endif; ?>
<div id="nav-right-trigger" class="mobile-trigger">
    <img src="images/icons/icon_castle_nav.png" class="mobile-trigger-castle" alt="Königreich">
    <?php if ($user->is_logged_in()): $right_has_alert = !empty($sidebar_data["has_right_nav_alert"]); ?>
        <span class="nav-notification-dot" id="mobile-right-nav-dot"
              style="<?= $right_has_alert ? '' : 'display: none;' ?>">
        </span>
    <?php endif; ?>
</div>
<div id="nav-right-menu" class="mobile-side-nav">
    <?= $right_menu_mob_html ?>
</div>
<div id="onpage-overlay" class="overlay-modal" style="display: none;">
    <div id="overlay-handle" class="overlay-header">
        <span id="overlay-title"></span>
        <button data-on-click="closeOverlay" class="overlay-close-btn" tabindex="-1">&times;</button>
    </div>
    <div id="overlay-content-body" class="overlay-body">
        <div class="spinner"></div>
    </div>
</div>
</body>
</html>