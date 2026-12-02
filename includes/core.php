<?php
/************************************
 * Core file
 ************************************/

require __DIR__ . "/../vendor/autoload.php"; // Composer Autoloader
require_once(__DIR__ . "/config.php");
require_once(__DIR__ . "/functions.php");

$is_cli = (php_sapi_name() === "cli");

if (!$is_cli) {
    $host = $_SERVER["HTTP_HOST"] ?? '';
    $is_dev_host = str_contains($host, "localhost")
        || str_contains($host, "127.0.0.1")
        || str_contains($host, "home.magic-empires.de");

    define("IS_DEV", $is_dev_host);

    if (str_contains($_SERVER["REQUEST_URI"] ?? '', "/magic-empires/")) {
        define("BASE_URL", "/magic-empires/");
    } else {
        define("BASE_URL", '/');
    }
} else {
    define("BASE_URL", '/');
    define("IS_DEV", true);
}

/*
    Check session and create if non-existent
*/
if (session_status() === PHP_SESSION_NONE) {
    if (IS_DEV) {
        session_name("ME_DEV_SESSID");
    } else {
        ini_set("session.cookie_domain", ".magic-empires.de");
    }

    ini_set("session.cookie_samesite", "Lax");
    ini_set("session.cookie_httponly", "1");

    if (!IS_DEV) {
        ini_set("session.cookie_secure", "1");
    }

    ini_set("session.gc_maxlifetime", (string)(TIMEOUT_MAX_SECONDS + 86400));

    session_start();
}

$js_folder = IS_DEV ? "js_src/" : "js/";

if (!$is_cli) {
    $nonce = base64_encode(random_bytes(16));
    $frame_ancestors = (basename($_SERVER["PHP_SELF"] ?? "") === "chat_embed.php")
        ? "'self' https://board.magic-empires.de"
        : "'self'";

    header("Content-Security-Policy: " .
        "default-src 'self'; " .
        "script-src 'self' 'nonce-$nonce' https://www.google.com/recaptcha/ https://www.gstatic.com/recaptcha/ https://storage.ko-fi.com; " .
        "frame-src https://www.google.com/recaptcha/ https://ko-fi.com 'self' https://board.magic-empires.de; " .
        "style-src 'self' 'unsafe-inline' https://storage.ko-fi.com https://fonts.googleapis.com; " .
        "img-src 'self' data: https://storage.ko-fi.com https://ko-fi.com; " .
        "connect-src 'self' https://ko-fi.com; " .
        "font-src 'self' https://fonts.gstatic.com;" .
        "object-src 'none'; " .
        "base-uri 'self'; " .
        "form-action 'self'; " .
        "frame-ancestors $frame_ancestors;");
}

/*
 * PHP Options
 */
$is_local_developer = str_contains($_SERVER["HTTP_HOST"] ?? '', "localhost")
    || str_contains($_SERVER["HTTP_HOST"] ?? '', "127.0.0.1");

if ($is_local_developer) {
    ini_set("display_errors", 1);
    ini_set("display_startup_errors", 1);
    error_reporting(E_ALL);
} else {
    ini_set("display_errors", 0);
    ini_set("display_startup_errors", 0);
    error_reporting(E_ALL);

    set_exception_handler("global_exception_handler");
    set_error_handler("global_error_handler");
    register_shutdown_function("fatal_error_shutdown_handler");
}

ini_set("max_execution_time", 300);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/*
 * AutoLoad classes
 */
spl_autoload_register(function ($class_name) {
    $file = __DIR__ . "/../classes/" . str_replace('\\', '/', $class_name) . ".php";

    if (file_exists($file)) {
        require_once $file;
    }
});

// Load .env file
new DotEnv(__DIR__ . "/.env")->load();

// Key Mapping
$prefix = IS_DEV ? "LOCALHOST_" : "ME_";

$client_key = getenv($prefix . "CLIENT_KEY");
$server_key = getenv($prefix . "SERVER_KEY");
define("APP_SECRET", getenv("APP_SECRET") ?: AVATAR_SALT);
putenv("CLIENT_KEY=$client_key");
putenv("SERVER_KEY=$server_key");
$_ENV["CLIENT_KEY"] = $client_key;
$_ENV["SERVER_KEY"] = $server_key;

// Database instance for classes
$db = Database::get_instance();
$db_instance = $db->get_connection();

// Logger instance
$logger = Logger::get_instance();

// Server Settings
$settings_res = $db_instance->query("SELECT name, value FROM system_settings");
$sys_settings = [];
while ($s_row = $settings_res->fetch_assoc()) {
    $sys_settings[$s_row["name"]] = $s_row["value"];
}

define("MAINTENANCE_MODE", ($sys_settings["maintenance_mode"] ?? '0') === '1');
define("MAINTENANCE_REASON", $sys_settings["maintenance_reason"] ?? "Wartungsarbeiten");
define("DEBUG_FIXED_MARCH_SECONDS", (int)($sys_settings["debug_fixed_march_seconds"] ?? 0));
define("NOOB_PROTECTION_MULT", (float)($sys_settings["noob_protection_mult"] ?? DEFAULT_NOOB_PROTECTION_MULT));
define("ADVENT_CALENDAR_ACTIVE", ($sys_settings["advent_calendar_active"] ?? '0') === '1');
define("ADVENT_CALENDAR_START", (int)($sys_settings["advent_calendar_start"] ?? 0));

$server_winter = ($sys_settings["winter_theme"] ?? '0') === '1';

// Create User instance
$user = new User($_SESSION["userid"] ?? -1, "", $_SESSION["kingdomid"] ?? -1);

if (!$is_cli) {
    require_once(__DIR__ . "/sessions.php");

    if (!is_ajax_request()) {
        ob_start("auto_inject_csrf_token");
    }
}

$disable_special = (($_COOKIE["me_disable_special_theme"] ?? "0") === "1")
    || (($_COOKIE["me_theme_pref"] ?? "") === "default");

$active_winter_event = ($server_winter && !$disable_special);
$active_winter_ui = $active_winter_event;

if (!$server_winter && !$is_cli && $user->is_logged_in() && (($_COOKIE["me_winter_ui_theme"] ?? "0") === "1")) {
    if (!empty($_SESSION["unlocked_winter_theme"])) {
        $active_winter_ui = true;
    } else if ($user->has_achievement(AchievementTypes::ACHIEVEMENT_SECRET_WINTER_THEME)) {
        $_SESSION["unlocked_winter_theme"] = true;
        $active_winter_ui = true;
    } else {
        setcookie("me_winter_ui_theme", "0", time() - 3600, "/", "", false, false);
    }
}

define("WINTER_EVENT_ACTIVE", $active_winter_event);
define("WINTER_THEME_ACTIVE", $active_winter_ui);


$error = "";
$view = "";