<?php

class User
{
    private static ?array $title_cache = null;
    private mysqli $db;
    private string $reg_status = "";
    private int $user_id;
    private string $user_name;
    private int $current_kingdom;
    private ?array $cached_unread_counts = null;
    private ?array $user_row = null;
    private ?int $cached_coin_limit = null;

    public function __construct(int $user_id, string $user_name, int $current_kingdom = -1)
    {
        $this->db = Database::get_instance()->get_connection();
        $this->user_id = $user_id;
        $this->user_name = $user_name;
        $this->current_kingdom = $current_kingdom;
    }

    public static function delete_user_avatar_files(int $user_id): void
    {
        $hashed_name = substr(hash("sha256", $user_id . AVATAR_SALT), 0, 12);
        $directory = __DIR__ . "/../" . UPLOADS_FILE_PATH;
        $files = glob($directory . $hashed_name . ".*");

        if (!empty($files)) {
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    /**
     * @throws Throwable
     */
    public function register_user(string $name, string $email, string $pass): void
    {
        $password = password_hash($pass, PASSWORD_BCRYPT);
        $activation_key = bin2hex(random_bytes(16));
        $ip = $_SERVER["REMOTE_ADDR"];
        $raw_device = $_COOKIE["me_device_id"] ?? null;
        $device_id = (is_string($raw_device) && preg_match('/^[a-f0-9]{32}$/', $raw_device))
            ? $raw_device
            : bin2hex(random_bytes(16));
        $timestamp = time();

        if (!isset($_COOKIE["me_device_id"])) {
            setcookie("me_device_id", $device_id, time() + (86400 * 365 * 2), "/", "", false, true);
        }

        // Create activation link to activate account
        $actual_link = "https://$_SERVER[HTTP_HOST]" . BASE_URL . "index.php?key=" . $activation_key;

        $subject = 'Magic-Empires - Registrierung';
        $message = "
            <h2 style='color: #d4af37; text-align: center; margin-top: 0;'>Willkommen, Eure Hoheit!</h2>
            <p>Seid gegrüßt, <b>" . e($name) . "</b>!</p>
            <p>Vielen Dank für Eure Registrierung in der Welt von Magic Empires. Euer Volk wartet bereits sehnsüchtig darauf, dass Ihr den Thron besteigt.</p>
            <p>Um Euer Königreich offiziell zu beanspruchen, klickt bitte auf den untenstehenden Button:</p>
            
            <div style='text-align: center; margin: 30px 0;'>
                <a href='" . $actual_link . "' 
                   style='background: #781e14; background: linear-gradient(0deg, #4b140a 0%, #781e14 100%);
                          color: #ffffff; padding: 15px 25px; text-decoration: none; border-radius: 3px; 
                          border: 2px solid #a57c00; font-weight: bold; display: inline-block;
                          text-shadow: 1px 1px 2px #000;'>
                   ACCOUNT AKTIVIEREN
                </a>
            </div>
            
            <p style='font-size: 13px; opacity: 0.8;'>Sollte der Button nicht funktionieren, kopiert diesen Link in Euren Browser:<br>
            <a href='$actual_link' style='color: #d4af37;'>$actual_link</a></p>
        ";

        if (send_mail($email, $subject, $message)) {
            $this->db->execute_query("INSERT INTO users (username, password, activationkey, email, registerdate, lastactivity, sessionid, ip, device_id) 
                                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$name, $password, $activation_key, $email, $timestamp, $timestamp, session_id(), $ip, $device_id]);

            unset($_SESSION["captcha_passed"]);

            $this->reg_status = show_passed_box("Du hast dich erfolgreich registriert!<br>Ein Aktivierungslink wurde an deine E-Mail gesendet.");
        } else {
            $this->reg_status = show_error_box("Mail konnte nicht gesendet werden!");
        }
    }

    /**
     * @throws Throwable
     */
    public function login_user(int $user_id): void
    {
        session_regenerate_id(true);
        $timestamp = time();

        $this->user_id = $user_id;

        $raw_device = $_COOKIE["me_device_id"] ?? null;
        $device_id = (is_string($raw_device) && preg_match('/^[a-f0-9]{32}$/', $raw_device))
            ? $raw_device
            : bin2hex(random_bytes(16));
        setcookie("me_device_id", $device_id, time() + (86400 * 365 * 2), "/", "", false, true);

        // Fetch users data
        $result = $this->db->execute_query("SELECT username, mainkingdom, msgcount, lastsentmsgend, device_id, chat_filter, tutorial_done FROM users WHERE id = ?", [$user_id]);
        $row = $result->fetch_assoc();
        $_SESSION["currlogin"] = $timestamp;
        $_SESSION["userid"] = $user_id;
        $_SESSION["message_count"] = $row["msgcount"];
        $_SESSION["message_timeframe_end"] = $row["lastsentmsgend"];
        $_SESSION["device_id"] = $device_id;
        $_SESSION["chat_filter"] = (bool)$row["chat_filter"];
        $_SESSION["tutorial_done"] = (bool)$row["tutorial_done"];

        $target_kid = (int)$row["mainkingdom"];
        if (!empty($_COOKIE["me_last_kid"])) {
            $cookie_kid = (int)$_COOKIE["me_last_kid"];
            $check_k = $this->db->execute_query("SELECT 1 FROM kingdoms WHERE id = ? AND userid = ?", [$cookie_kid, $user_id]);
            if ($check_k && $check_k->num_rows > 0) {
                $target_kid = $cookie_kid;
            }
        }
        $_SESSION["kingdomid"] = $target_kid;

        // Update login time and session id
        $this->db->execute_query("UPDATE users SET sessionid = ?, ip = ?, lastlogin = ?, lastactivity = ?, device_id = ? WHERE id = ?",
            [session_id(), $_SERVER["REMOTE_ADDR"], $timestamp, $timestamp, $device_id, $user_id]);

        // Check for new achievements
        Achievement::check($user_id);

        Logger::get_instance()->log_game("ACCOUNT", "LOGIN_SUCCESS");

        get_csrf_token();
    }

    public function process_user_events(): void
    {
        new EventManager($this)->process_all();
    }

    public function get_user_id(): int
    {
        return $this->user_id;
    }

    public function render_user(
        string  $content = "",
        ?string $status_color = null,
        ?string $popup_id = null,
        bool    $show_last_activity = false,
        ?int    $last_activity_timestamp = null,
        bool    $exact_time = false,
        bool    $show_title = false,
        bool    $show_guild = false,
        ?string $guild_tag = null,
        ?int    $guild_id = null,
        ?string $extra_badge = null
    ): string
    {
        $avatar = $this->get_avatar();
        static $avatar_render_counter = 0;
        $avatar_render_counter++;
        $pop_id = $popup_id ? ($popup_id . "_" . $avatar_render_counter) : ("av_pop_" . $this->user_id . "_" . $avatar_render_counter);
        $now = time();

        if ($show_last_activity && $status_color === null) {
            $act = $last_activity_timestamp ?? (int)($this->load_user_row()["lastactivity"] ?? 0);
            $diff = $now - $act;
            $status_color = ($diff > ONLINE_MAX_SECONDS) ? "#F55353" : ($diff > AFK_SECONDS ? "#FEDC56" : "#0BDA51");
        }

        $status_dot = $status_color ? "<span class='status-indicator' style='background-color: " . e($status_color) . ";'></span>" : "";

        if ($content === "") {
            if ($show_last_activity) {
                $act = $last_activity_timestamp ?? (int)($this->load_user_row()["lastactivity"] ?? 0);
                $act_str = $exact_time ? ($act === 0 ? "Nicht verfügbar" : date("d.m.Y \u\m H:i:s", $act) . " Uhr") : format_relative_activity($act, $now);
                $link_pop_id = "act_link_" . $this->user_id . "_" . $avatar_render_counter;

                $content = "<a href='#' data-on-click='openOverlay'  
                                        data-url='ajax/userinfo.php?userid=$this->user_id'  
                                        data-title='Spieler-Info'  
                                        class='popup user-name-link' 
                                        id='$link_pop_id' 
                                        style='cursor: pointer;'>" . e($this->user_name) . " <div id='{$link_pop_id}_box' class='popupbox'>Zuletzt aktiv: $act_str</div></a>";
            } else {
                $content = "<a href='#' class='user-name-link'  
                                    data-on-click='openOverlay'  
                                    data-url='ajax/userinfo.php?userid=$this->user_id'  
                                    data-title='Spieler-Info'  
                                    style='cursor: pointer;'>" . e($this->user_name) . "</a>";
            }
        }

        $title_html = "";
        if ($show_title) {
            $user_title = $this->get_active_title();

            if (!empty($user_title)) {
                $title_html = "<small class='user-title'>&bdquo;" . e($user_title) . "&ldquo;</small>";
            }
        }

        $guild_html = "";
        if ($show_guild) {
            if ($guild_tag === null && $guild_id === null) {
                $g_res = $this->db->execute_query(
                    "SELECT g.id, g.tag FROM guilds g JOIN users u ON g.id = u.guildid WHERE u.id = ?",
                    [$this->user_id]
                )->fetch_assoc();

                if ($g_res) {
                    $guild_tag = $g_res["tag"];
                    $guild_id = (int)$g_res["id"];
                }
            }

            if (!empty($guild_tag)) {
                $gid_attr = $guild_id ? "data-id='$guild_id'" : "";
                $guild_html = " <b style='cursor: pointer;' data-on-click='openGuildInfo' $gid_attr>[" . e($guild_tag) . "]</b>";
            }
        }

        $badge_html = !empty($extra_badge) ? " $extra_badge" : "";

        return "
            <div class='image-and-user'>
                <div class='avatar-container popup' id='$pop_id'>
                    <img class='user-image' src='$avatar' alt='Avatar'>
                    $status_dot
                    <div id='{$pop_id}_box' class='popupbox avatar-popup'>
                        <img src='$avatar' style='width: 80px; height: 80px; border-radius: 5px;' alt='Avatar'>
                    </div>
                </div>
                <div class='user-name-container' style='text-align: left; min-width: 0; flex: 1;'>
                    $content$guild_html$badge_html
                    $title_html
                </div>
            </div>";
    }

    public function get_avatar(): string
    {
        static $avatar_cache = [];

        if (isset($avatar_cache[$this->user_id])) {
            return $avatar_cache[$this->user_id];
        }

        $hashed_name = substr(hash("sha256", $this->user_id . AVATAR_SALT), 0, 12);
        $directory = __DIR__ . "/../" . UPLOADS_FILE_PATH;
        $files = glob($directory . $hashed_name . ".*");

        if (!empty($files)) {
            $info = pathinfo($files[0]);
            return $avatar_cache[$this->user_id] = UPLOADS_FILE_PATH . $hashed_name . "." . $info["extension"] . "?t=" . filemtime($files[0]);
        }

        return $avatar_cache[$this->user_id] = DEFAULT_AVATAR;
    }

    private function load_user_row(): array
    {
        if ($this->user_row === null && $this->user_id > 0) {
            $res = $this->db->execute_query("SELECT * FROM users WHERE id = ?", [$this->user_id]);
            $this->user_row = $res->fetch_assoc() ?: [];
        }
        return $this->user_row ?? [];
    }

    public function set_user_row(array $row): void
    {
        $this->user_row = $row;
    }

    public function get_active_title(): string
    {
        $row = $this->load_user_row();
        $title_id = (int)($row["active_title_id"] ?? 0);
        $gender = $row["gender"] ?? 'm';

        if ($title_id === 0) {
            return ""; // Don't show a title
        }

        if ($title_id === -1) {
            return ($gender === 'f') ? "Freifrau" : "Freiherr";
        }

        if (self::$title_cache === null) {
            $res = $this->db->query("SELECT id, title, title_f FROM achievements");
            self::$title_cache = [];
            while ($ach = $res->fetch_assoc()) {
                self::$title_cache[(int)$ach["id"]] = $ach;
            }
        }

        if (isset(self::$title_cache[$title_id])) {
            $ach = self::$title_cache[$title_id];
            return ($gender === 'f' && !empty($ach["title_f"])) ? $ach["title_f"] : $ach["title"];
        }

        return "";
    }

    public function clear_last_built_building(int $kingdom_id): void
    {
        if (isset($_SESSION["last_built_building"][$kingdom_id])) {
            unset($_SESSION["last_built_building"][$kingdom_id]);
        }
    }

    public function get_last_built_building(int $kingdom_id): ?array
    {
        return $_SESSION["last_built_building"][$kingdom_id] ?? null;
    }

    public function set_last_built_building($kingdom_id, $name, $level): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION["last_built_building"][$kingdom_id] = [
                "buildingname" => $name,
                "buildinglevel" => $level
            ];
        }
    }

    public function clear_last_researched_tech(int $kingdom_id, ?int $origin_building = null): void
    {
        if ($origin_building !== null) {
            unset($_SESSION["last_researched_tech"][$kingdom_id][$origin_building]);
        } else {
            unset($_SESSION["last_researched_tech"][$kingdom_id]);
        }
    }

    public function get_last_researched_tech(int $kingdom_id, ?int $origin_building = null): ?array
    {
        if ($origin_building !== null) {
            return $_SESSION["last_researched_tech"][$kingdom_id][$origin_building] ?? null;
        }
        return $_SESSION["last_researched_tech"][$kingdom_id] ?? null;
    }

    public function set_last_researched_tech(int $kingdom_id, string $tech_name, int $tech_level, int $origin_building = BuildingTypes::BUILDING_UNIVERSITY): void
    {
        if (!isset($_SESSION["last_researched_tech"])) {
            $_SESSION["last_researched_tech"] = [];
        }
        if (!isset($_SESSION["last_researched_tech"][$kingdom_id])) {
            $_SESSION["last_researched_tech"][$kingdom_id] = [];
        }

        $_SESSION["last_researched_tech"][$kingdom_id][$origin_building] = [
            "techname" => $tech_name,
            "techlevel" => $tech_level
        ];
    }

    public function clear_last_recruited_soldier(int $kingdom_id): void
    {
        if (isset($_SESSION["last_recruited_soldier"][$kingdom_id])) {
            unset($_SESSION["last_recruited_soldier"][$kingdom_id]);
        }
    }

    public function get_last_recruited_soldier(int $kingdom_id): ?array
    {
        return $_SESSION["last_recruited_soldier"][$kingdom_id] ?? null;
    }

    public function set_last_recruited_soldier(int $kingdom_id, $soldier_name, $soldier_count, int $category = 0): void
    {
        if (!isset($_SESSION["last_recruited_soldier"])) {
            $_SESSION["last_recruited_soldier"] = [];
        }

        $prev = $_SESSION["last_recruited_soldier"][$kingdom_id] ?? null;
        if ($prev && ($prev["soldiername"] ?? "") === $soldier_name) {
            $soldier_count += (int)($prev["soldiercount"] ?? 0);
        }

        $_SESSION["last_recruited_soldier"][$kingdom_id] = [
            "soldiername" => $soldier_name,
            "soldiercount" => $soldier_count,
            "category" => $category
        ];
    }

    public function set_last_upgraded_soldier(int $kingdom_id, string $name, int $count, int $category = 0): void
    {
        if (!isset($_SESSION["last_upgraded"])) {
            $_SESSION["last_upgraded"] = [];
        }

        $prev = $_SESSION["last_upgraded"][$kingdom_id] ?? null;
        if ($prev && ($prev["name"] ?? "") === $name) {
            $count += (int)($prev["count"] ?? 0);
        }

        $_SESSION["last_upgraded"][$kingdom_id] = [
            "name" => $name,
            "count" => $count,
            "category" => $category
        ];
    }

    public function get_last_upgraded_soldier(int $kingdom_id): ?array
    {
        return $_SESSION["last_upgraded"][$kingdom_id] ?? null;
    }

    public function clear_last_upgraded_soldier(int $kingdom_id): void
    {
        unset($_SESSION["last_upgraded"][$kingdom_id]);
    }

    public function get_unread_messages(): int
    {
        return $this->get_unread_counts()["total"];
    }

    public function get_unread_counts(): array
    {
        if ($this->cached_unread_counts !== null) {
            return $this->cached_unread_counts;
        }

        $uid = $this->get_user_id();
        if ($uid <= 0) {
            return [
                "pms" => 0,
                "server" => 0,
                "world" => 0,
                "guild" => 0,
                "support" => 0,
                "news" => 0,
                "suggestions" => 0,
                "achievements" => 0,
                "arena" => 0,
                "forum" => 0,
                "total" => 0
            ];
        }

        $gid = $this->get_user_guild_id();
        $is_staff = ($this->get_user_admin_level() > 0);

        $support_subquery = $is_staff
            ? "(SELECT COUNT(*) FROM support_messages sm 
                JOIN support_tickets t ON sm.ticketid = t.id 
                WHERE sm.hasread = 0 
                  AND sm.senderid != u.id 
                  AND (
                      (sm.is_admin_reply = 0 AND t.status = 1 AND t.userid != u.id) 
                      OR 
                      (sm.is_admin_reply = 1 AND t.userid = u.id)
                  ))"
            : "(SELECT COUNT(*) FROM support_messages sm 
                JOIN support_tickets t ON sm.ticketid = t.id 
                WHERE t.userid = u.id AND sm.is_admin_reply = 1 AND sm.hasread = 0 AND sm.senderid != u.id)";

        $guild_subquery = ($gid > 0)
            ? "(SELECT COUNT(*) FROM guild_chat WHERE guild_id = $gid AND id > u.last_guild_chat_id AND userid != u.id AND deleted = 0)"
            : "0";

        $suggestions_subquery = SUGGESTIONS_ENABLED
            ? "(
                (SELECT COUNT(*) FROM suggestions WHERE id > u.last_suggestion_read) +
                (SELECT COUNT(*) FROM suggestion_comments sc 
                 LEFT JOIN suggestion_reads sr ON sr.user_id = u.id AND sr.suggestion_id = sc.suggestion_id 
                 WHERE sc.id > IFNULL(sr.last_read_comment_id, 0) AND sc.user_id != u.id)
               )"
            : "0";

        $query = "
        SELECT 
            (SELECT COUNT(*) FROM messages WHERE receiverid = u.id AND hasread = 0 AND deleted = 0) AS pms,
            (SELECT COUNT(*) FROM server_messages WHERE receiverid = u.id AND hasread = 0) AS server,
            (SELECT COUNT(*) FROM world_chat WHERE id > u.last_world_chat_id AND userid != u.id AND deleted = 0) AS world,
            (SELECT COUNT(*) FROM user_achievements ua
             JOIN achievements a ON ua.achievement_id = a.id
             WHERE ua.user_id = u.id AND ua.is_claimed = 0 AND a.reward_coins > 0) AS claimable_achs,
            $guild_subquery AS guild,
            $support_subquery AS support,
            (SELECT COUNT(*) FROM news WHERE date > u.last_news_read) AS news,
            $suggestions_subquery AS suggestions,
            (SELECT COUNT(*) FROM arena_battles ab 
             JOIN arena_players ap ON ap.user_id = u.id 
             WHERE ab.defender_id = u.id 
               AND ap.last_viewed_logs > 0 
               AND ab.created_at > ap.last_viewed_logs) AS arena_unread
        FROM users u 
        WHERE u.id = ?";

        $res = $this->db->execute_query($query, [$uid])->fetch_assoc();

        $pms = (int)($res["pms"] ?? 0);
        $server = (int)($res["server"] ?? 0);
        $world = (int)($res["world"] ?? 0);
        $guild = (int)($res["guild"] ?? 0);
        $support = (int)($res["support"] ?? 0);
        $news = (int)($res["news"] ?? 0);
        $suggestions = (int)($res["suggestions"] ?? 0);
        $arena_unread = (int)($res["arena_unread"] ?? 0);
        $forum_unread = PhpBBBridge::get_unread_topics_count($this->get_user_name());
        $claimable_achs = (int)($res["claimable_achs"] ?? 0);

        $this->cached_unread_counts = [
            "pms" => $pms,
            "server" => $server,
            "world" => $world,
            "guild" => $guild,
            "support" => $support,
            "news" => $news,
            "suggestions" => $suggestions,
            "achievements" => $claimable_achs,
            "arena" => $arena_unread,
            "forum" => $forum_unread,
            "total" => $pms + $server + $world + $guild + $support + $news + $suggestions + $claimable_achs + $arena_unread + $forum_unread
        ];

        return $this->cached_unread_counts;
    }

    public function get_user_guild_id(): int
    {
        if ($this->user_id <= 0) {
            return -1;
        }

        $row = $this->load_user_row();
        return (int)($row["guildid"] ?? -1);
    }

    public function get_user_admin_level(): int
    {
        $row = $this->load_user_row();
        return (int)($row["adminlevel"] ?? 0);
    }

    public function get_user_score(): int
    {
        $row = $this->load_user_row();
        return (int)($row["score"] ?? 0);
    }

    public function get_ranking_points(): int
    {
        $row = $this->load_user_row();
        return (int)($row["ranking_points"] ?? 0);
    }

    public function get_user_name(): string
    {
        if (empty($this->user_name) && $this->user_id > 0) {
            $row = $this->load_user_row();
            $this->user_name = $row["username"] ?? "Unbekannt";
        }
        return $this->user_name;
    }

    public function get_main_kingdom(): int
    {
        $row = $this->load_user_row();
        return (int)($row["mainkingdom"] ?? 0);
    }

    public function spend_user_coins(int $cost): bool
    {
        if ($cost <= 0) return true;

        $this->db->execute_query("UPDATE users SET coins = coins - ? WHERE id = ? AND coins >= ?",
            [$cost, $this->user_id, $cost]
        );

        if ($this->db->affected_rows !== 1) {
            return false;
        }

        if ($this->user_row !== null) {
            $this->user_row["coins"] = (int)($this->db->execute_query("SELECT coins FROM users WHERE id = ?",
                [$this->user_id]
            )->fetch_column() ?? 0);
        }

        return true;
    }

    public function give_user_coins(int $amount): void
    {
        if ($amount === 0) return;

        $limit = $this->get_coin_limit();

        if ($amount > 0) {
            $this->db->execute_query(
                "UPDATE users SET coins = IF(coins >= ?, coins, LEAST(?, coins + ?)) WHERE id = ?",
                [$limit, $limit, $amount, $this->user_id]
            );
        } else {
            $this->db->execute_query(
                "UPDATE users SET coins = GREATEST(0, coins + ?) WHERE id = ?",
                [$amount, $this->user_id]
            );
        }

        $fresh = (int)($this->db->execute_query("SELECT coins FROM users WHERE id = ?", [$this->user_id])->fetch_column() ?? 0);
        if ($this->user_row !== null) {
            $this->user_row["coins"] = $fresh;
        }
    }

    public function get_user_coins(): int
    {
        $row = $this->load_user_row();
        return (int)($row["coins"] ?? 0);
    }

    public function get_coin_limit(): int
    {
        if ($this->cached_coin_limit !== null) {
            return $this->cached_coin_limit;
        }

        $result = $this->db->execute_query("
            SELECT MAX(b.buildinglevel) AS max_lvl 
            FROM buildings b 
            JOIN kingdoms k ON b.kingdomid = k.id 
            WHERE k.userid = ? AND b.buildingid IN (?, ?, ?, ?)",
            [$this->user_id, BuildingTypes::BUILDING_MILL, BuildingTypes::BUILDING_SAWMILL, BuildingTypes::BUILDING_STONEMINE,
                BuildingTypes::BUILDING_GOLDMINE]
        );

        $row = $result->fetch_assoc();
        if ($row["max_lvl"] === null) {
            return $this->cached_coin_limit = BOOST_COIN_BASE;
        }

        $max_lvl = (int)$row["max_lvl"];
        return $this->cached_coin_limit = 2 * (BOOST_COIN_BASE + BOOST_COIN_FACTOR * max(0, $max_lvl - 1));
    }

    public function invalidate_coin_limit_cache(): void
    {
        $this->cached_coin_limit = null;
    }

    public function get_guild_rank_id(): int
    {
        if ($this->user_id <= 0) {
            return 0;
        }

        $row = $this->load_user_row();
        return (int)($row["guild_rank_id"] ?? 0);
    }

    public function get_reg_status(): string
    {
        return $this->reg_status;
    }

    public function is_admin(): bool
    {
        return $this->get_user_admin_level() >= ADMIN_LEVEL_LIGHT_ADMIN;
    }

    /**
     * @throws Throwable
     */
    public function create_remember_me_token(): void
    {
        $this->db->execute_query(
            "DELETE FROM user_remember_tokens WHERE userid = ? AND expires_at < ?",
            [$this->user_id, time()]
        );

        $this->db->execute_query(
            "DELETE FROM user_remember_tokens 
         WHERE userid = ? 
         AND id NOT IN (
             SELECT id FROM (
                 SELECT id FROM user_remember_tokens 
                 WHERE userid = ? 
                 ORDER BY expires_at DESC 
                 LIMIT 5
             ) tmp
         )",
            [$this->user_id, $this->user_id]
        );

        $random_token = bin2hex(random_bytes(32));
        $token_hash = hash("sha256", $random_token);

        $expires = time() + (86400 * REMEMBER_ME_COOKIE_DAYS);
        $this->db->execute_query(
            "INSERT INTO user_remember_tokens (userid, token_hash, expires_at) VALUES (?, ?, ?)",
            [$this->user_id, $token_hash, $expires]
        );

        $cookie_value = $this->user_id . ':' . $random_token;
        $is_secure = (!empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off");
        setcookie("me_remember", $cookie_value, [
            "expires" => $expires,
            "path" => "/",
            "secure" => $is_secure,
            "httponly" => true,
            "samesite" => "Lax"
        ]);
    }

    public function refresh_remember_me_token(string $raw_token, string $token_hash): void
    {
        $expires = time() + (86400 * REMEMBER_ME_COOKIE_DAYS);

        $this->db->execute_query(
            "UPDATE user_remember_tokens SET expires_at = ? WHERE userid = ? AND token_hash = ?",
            [$expires, $this->user_id, $token_hash]
        );

        $cookie_value = $this->user_id . ':' . $raw_token;
        $is_secure = (!empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off");
        setcookie("me_remember", $cookie_value, [
            "expires" => $expires,
            "path" => "/",
            "secure" => $is_secure,
            "httponly" => true,
            "samesite" => "Lax"
        ]);
    }

    public function check_user_login_and_kingdom($building_type): array
    {
        // Check if user is logged in
        $this->check_user_login();

        // Get the current kingdom
        $current_kingdom = $this->get_current_kingdom();

        // Get kingdom info
        $kingdom = new Kingdom($current_kingdom);

        // Get building info
        $building = $kingdom->fetch_kingdom_building($building_type);

        // Check if building is built
        if (!$building) {
            change_location("towncenter.php");
        }

        return [
            "current_kingdom" => $current_kingdom,
            "building" => $building,
            "building_name" => $building->get_building_name(),
            "kingdom" => $kingdom,
            "level" => $building->get_building_level()
        ];
    }

    public function check_user_login(): void
    {
        if (!($this->is_logged_in())) {
            change_location("index.php", 0, 401, "Deine Session ist abgelaufen. Bitte lade die Seite neu.");
        }
    }

    public function is_logged_in(): bool
    {
        return isset($_SESSION["userid"]);
    }

    public function get_current_kingdom(): int
    {
        return $this->current_kingdom;
    }

    public function set_current_kingdom(int $kingdom_id): void
    {
        $this->current_kingdom = $kingdom_id;
    }

    public function check_vacation_eligibility(): array
    {
        $errors = [];
        $uid = $this->user_id;
        $flags = Soldier::get_user_deployment_flags($uid);

        if ($flags["marching"]) {
            $errors[] = "Es befinden sich noch eigene Truppen auf dem Marsch.";
        }
        if ($flags["mining"]) {
            $errors[] = "Du hast noch Schürftruppen in Minen stationiert.";
        }
        if ($flags["supporting"]) {
            $errors[] = "Du hast noch Unterstützungstruppen bei Gildenmitgliedern stehen.";
        }
        if ($flags["fortress"]) {
            $errors[] = "Du hast noch Truppen in der Gildenfestung stationiert.";
        }

        // Incoming attacks on kingdoms?
        $res_attacks = $this->db->execute_query("
            SELECT COUNT(*) FROM events e JOIN kingdoms k ON e.targetid = k.id
            WHERE k.userid = ? AND e.userid != ? AND e.actionid = ? AND e.arrivaltime > UNIX_TIMESTAMP()
        ", [$uid, $uid, ActionTypes::ACTION_SEND_TROOPS]);
        if ((int)$res_attacks->fetch_column() > 0) {
            $errors[] = "Deine Dörfer werden aktuell angegriffen!";
        }

        return $errors;
    }

    public function check_for_incoming_attacks(): array
    {
        $now = time();
        $uid = $this->user_id;

        // Attack on own + supported kingdoms, and on mines
        $query = "
            SELECT e.eventid, e.arrivaltime, wk.display_name AS kingdomname, e.targetx, e.targety, wk.kid AS kingdom_id,
                   IFNULL(t_intel.techlevel, 0) AS intel_level
            FROM (
                SELECT id AS kid, userid AS host_uid, kingdomname AS display_name
                FROM kingdoms
                WHERE userid = ?
    
                UNION ALL
    
                SELECT DISTINCT k.id AS kid, k.userid AS host_uid, CONCAT(k.kingdomname, ' (Hilfe: ', k.username, ')') AS display_name
                FROM stationed_troops st_sup
                JOIN kingdoms k ON st_sup.target_kingdom_id = k.id
                WHERE st_sup.owner_id = ?
                  AND st_sup.soldiercount > 0
                  AND k.userid != ?
            ) wk
            JOIN events e ON e.targetid = wk.kid
            JOIN buildings b ON wk.kid = b.kingdomid AND b.buildingid = " . BuildingTypes::BUILDING_WATCHTOWER . " AND b.buildinglevel > 0
            LEFT JOIN kingdom_boosts kb_wt ON wk.kid = kb_wt.kingdomid AND kb_wt.resource_type = " . ResourceTypes::RESOURCE_TYPE_WATCHTOWER . " AND kb_wt.ticks_remaining > 0
            LEFT JOIN techs t_intel ON wk.kid = t_intel.kingdomid AND t_intel.techid = " . TechTypes::TECH_TYPE_ARCANE_INTEL . "
            WHERE e.userid != wk.host_uid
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
    
            SELECT e.eventid, e.arrivaltime, CONCAT('Mine (Stufe ', mn.level, ')') AS kingdomname, e.targetx, e.targety,
                   " . MapFieldTypes::MAP_FIELD_MINE . " AS kingdom_id, 1 AS intel_level
            FROM events e
            JOIN mines mn ON e.targetx = mn.mapx AND e.targety = mn.mapy
            JOIN mine_stationed_troops mst ON mn.id = mst.mine_id
            JOIN users u_sender ON e.userid = u_sender.id
            JOIN users u_target ON mst.user_id = u_target.id
            WHERE mst.user_id = ?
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
                  WHERE st.eventid = e.eventid
                    AND st.soldierid != " . Soldiers::SOLDIER_SCOUT . "
              )
            GROUP BY e.eventid, e.arrivaltime, mn.level, e.targetx, e.targety
        ";

        $my_gid = $this->get_user_guild_id();
        $params = [$uid, $uid, $uid, $uid, $uid, $now, $now, $uid, $uid, $now];

        if ($my_gid > 0) {
            $query .= "
                UNION ALL
                SELECT e.eventid, e.arrivaltime, CONCAT(gf.name, ' (Gildenfestung)') AS kingdomname,
                       e.targetx, e.targety, " . MapFieldTypes::MAP_FIELD_GUILD_FORTRESS . " AS kingdom_id,
                       IFNULL(gft_intel.techlevel, 0) AS intel_level
                FROM events e
                JOIN guild_fortresses gf ON e.targetid = gf.id AND gf.is_built = 1
                JOIN guild_fortress_buildings gfb_wt
                     ON gfb_wt.fortress_id = gf.id
                    AND gfb_wt.buildingid = " . BuildingTypes::BUILDING_WATCHTOWER . "
                    AND gfb_wt.buildinglevel > 0
                LEFT JOIN guild_fortress_techs gft_intel
                     ON gft_intel.fortress_id = gf.id
                    AND gft_intel.techid = " . TechTypes::TECH_TYPE_ARCANE_INTEL . "
                WHERE gf.guild_id = ?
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
            array_push($params, $my_gid, $now, $now);
        }

        $wrapped_query = "
            SELECT atk.*,
                   (NOT EXISTS (
                       SELECT 1 FROM user_acknowledged_events uae
                       WHERE uae.event_id = atk.eventid AND uae.user_id = ?
                   )) AS is_new_db
            FROM ($query) atk
            ORDER BY atk.arrivaltime
        ";

        $result = $this->db->execute_query($wrapped_query, $params);

        $all_attacks = $result->fetch_all(MYSQLI_ASSOC);
        $ack_ids = array_map("intval", $_SESSION["acknowledged_attacks"] ?? []);
        foreach ($all_attacks as &$attack) {
            $is_kingdom_or_fortress = ((int)$attack["kingdom_id"] > 0 || (int)$attack["kingdom_id"] === MapFieldTypes::MAP_FIELD_GUILD_FORTRESS);
            if ($is_kingdom_or_fortress && (int)$attack["intel_level"] < 1) {
                $attack["arrivaltime"] = 0;
            }

            $eid = (int)$attack["eventid"];
            $is_db_new = !empty($attack["is_new_db"]);
            $attack["is_new"] = $is_db_new && !in_array($eid, $ack_ids, true);

            if (!$is_db_new && !in_array($eid, $ack_ids, true)) {
                $_SESSION["acknowledged_attacks"][] = $eid;
                $ack_ids[] = $eid;
            }
        }
        unset($attack);

        return $all_attacks;
    }

    public function check_for_incoming_support(): array
    {
        $now = time();
        $query = "
            SELECT e.eventid, e.arrivaltime, k.kingdomname, e.targetx, e.targety, u.username AS sender_name,
                   IFNULL(e.notification_sent, 0) AS notification_sent
            FROM events e
            JOIN kingdoms k ON e.targetid = k.id
            JOIN users u ON e.userid = u.id
            WHERE k.userid = ? 
              AND e.actionid = ? 
              AND e.is_processing = 0
              AND e.arrivaltime > ?
            ORDER BY e.arrivaltime
        ";
        $result = $this->db->execute_query($query, [$this->user_id, ActionTypes::ACTION_STATION_TROOPS, $now]);
        $supports = $result->fetch_all(MYSQLI_ASSOC);
        $ack_ids = array_map("intval", $_SESSION["acknowledged_supports"] ?? []);
        foreach ($supports as &$sup) {
            $eid = (int)$sup["eventid"];
            $sup["notification_sent"] = !empty($sup["notification_sent"]);
            $sup["is_new"] = (!$sup["notification_sent"] && !in_array($eid, $ack_ids, true));
            if ($sup["notification_sent"] && !in_array($eid, $ack_ids, true)) {
                $_SESSION["acknowledged_supports"][] = $eid;
                $ack_ids[] = $eid;
            }
        }
        unset($sup);
        return $supports;
    }

    public function acknowledge_attacks(array $event_ids): void
    {
        $unique_ids = array_values(array_unique(array_filter(array_map("intval", $event_ids), fn($id) => $id > 0)));

        if (empty($unique_ids) || $this->user_id <= 0) {
            return;
        }

        if (!isset($_SESSION["acknowledged_attacks"]) || !is_array($_SESSION["acknowledged_attacks"])) {
            $_SESSION["acknowledged_attacks"] = [];
        }

        $_SESSION["acknowledged_attacks"] = array_values(array_unique(array_merge(
            array_map("intval", $_SESSION["acknowledged_attacks"]),
            $unique_ids
        )));

        if (!empty($_SESSION["active_attacks"]) && is_array($_SESSION["active_attacks"])) {
            foreach ($_SESSION["active_attacks"] as &$attack) {
                if (in_array((int)$attack["eventid"], $unique_ids, true)) {
                    $attack["is_new"] = false;
                    $attack["is_new_db"] = 0;
                }
            }
            unset($attack);
        }

        $placeholders = implode(',', array_fill(0, count($unique_ids), '(?, ?)'));
        $params = [];
        foreach ($unique_ids as $eid) {
            $params[] = $this->user_id;
            $params[] = $eid;
        }

        $this->db->execute_query(
            "INSERT IGNORE INTO user_acknowledged_events (user_id, event_id) VALUES $placeholders",
            $params
        );
    }

    public function acknowledge_supports(array $event_ids): void
    {
        $unique_ids = array_values(array_unique(array_filter(array_map("intval", $event_ids), fn($id) => $id > 0)));

        if (empty($unique_ids) || $this->user_id <= 0) {
            return;
        }

        if (!isset($_SESSION["acknowledged_supports"]) || !is_array($_SESSION["acknowledged_supports"])) {
            $_SESSION["acknowledged_supports"] = [];
        }

        $_SESSION["acknowledged_supports"] = array_values(array_unique(array_merge(
            array_map("intval", $_SESSION["acknowledged_supports"]),
            $unique_ids
        )));

        if (!empty($_SESSION["active_supports"]) && is_array($_SESSION["active_supports"])) {
            foreach ($_SESSION["active_supports"] as &$sup) {
                if (in_array((int)$sup["eventid"], $unique_ids, true)) {
                    $sup["notification_sent"] = true;
                    $sup["is_new"] = false;
                }
            }
            unset($sup);
        }

        $placeholders = implode(',', array_fill(0, count($unique_ids), '?'));
        $this->db->execute_query(
            "UPDATE events SET notification_sent = 1 WHERE eventid IN ($placeholders) AND actionid = ?",
            array_merge($unique_ids, [ActionTypes::ACTION_STATION_TROOPS])
        );
    }

    public function get_sidebar_data(?int $specific_kid = null): array
    {
        $kid = $specific_kid ?? $this->current_kingdom;
        $gid = $this->get_user_guild_id();
        $uid = $this->user_id;

        $query = "
            SELECT 
                (SELECT 1 FROM world_events WHERE is_active = 1 AND end_time > UNIX_TIMESTAMP() LIMIT 1) AS has_event,
                (SELECT COUNT(*) FROM marketplace WHERE (guild_id = 0 OR (guild_id > 0 AND guild_id = ?)) AND userid != ?) AS market_count,
                (SELECT 1 FROM events WHERE guild_id = ? AND actionid = " . ActionTypes::ACTION_RESEARCH_TECH . " LIMIT 1) AS guild_research_active,
                (SELECT gtl.name FROM guild_projects gp JOIN guild_tech_list gtl ON gp.tech_id = gtl.id WHERE gp.guild_id = ? LIMIT 1) AS guild_project_name,
                ka.input_resource, ka.target_resource, ka.input_amount, ka.output_amount,
                IFNULL(b.buildinglevel, 0) AS lab_level,
                IFNULL(k_cur.wallhp, 0) AS wall_hp,
                IFNULL(b_wall.buildinglevel, 0) AS wall_level,
                IFNULL(t_wall.techlevel, 0) AS wall_tech_level
            FROM (SELECT 1) _d
            LEFT JOIN kingdom_alchemy ka ON ka.kingdom_id = ?
            LEFT JOIN buildings b ON b.kingdomid = ? AND b.buildingid = " . BuildingTypes::BUILDING_ALCHEMY_LAB . "
            LEFT JOIN kingdoms k_cur ON k_cur.id = ?
            LEFT JOIN buildings b_wall ON b_wall.kingdomid = ? AND b_wall.buildingid = " . BuildingTypes::BUILDING_WALL . "
            LEFT JOIN techs t_wall ON t_wall.kingdomid = ? AND t_wall.techid = " . TechTypes::TECH_TYPE_WALL_HP_INC . "
        ";
        $res = $this->db->execute_query($query, [$gid, $uid, $gid, $gid, $kid, $kid, $kid, $kid, $kid])->fetch_assoc();

        $guild_status = '';
        if ($gid > 0) {
            if (!empty($res["guild_research_active"])) {
                $guild_status = '<img src="images/icons/icon_time.png" class="ressource-icons" title="Gildenforschung läuft..." alt="Forschung">';
            } else if (!empty($res["guild_project_name"])) {
                $guild_status = '<img src="images/icons/icon_hammer.png" class="ressource-icons" title="Projekt aktiv: ' . e($res["guild_project_name"]) . '" alt="Projekt">';
            }
        }

        $alchemy_status = '';
        if ($res && $res["input_resource"] !== null) {
            $in_res = (int)$res["input_resource"];
            $out_res = (int)$res["target_resource"];
            $in_amt = (int)$res["input_amount"];
            $out_amt = (float)$res["output_amount"];
            $lab_lvl = (int)$res["lab_level"];
            $ready_to_claim = (int)round($out_amt);

            if ($ready_to_claim >= 1 && ($in_amt <= 0 || $in_res === -1)) {
                $alchemy_status = "ready";
            } else if ($in_amt > 0) {
                if ($in_res !== -1 && $out_res !== -1 && $lab_lvl > 0) {
                    $step = Alchemy::get_step_size($in_res, $out_res);
                    $rate = Alchemy::get_conversion_rate($in_res, $out_res);
                    $output_per_step = max(1, (int)round($step * $rate));
                    $max_output = Alchemy::get_max_output_buffer($in_res, $out_res, $lab_lvl);

                    $is_buffer_full = ($max_output > 0 && ($max_output - $ready_to_claim) < $output_per_step);
                    $is_insufficient_input = ($in_amt < $step);

                    if (($is_buffer_full || $is_insufficient_input) && $ready_to_claim >= 1) {
                        $alchemy_status = "ready";
                    } else {
                        $alchemy_status = "running";
                    }
                } else {
                    $alchemy_status = "running";
                }
            }
        }

        $is_alchemy_ready = ($alchemy_status === "ready");
        $wall_lvl = (int)($res["wall_level"] ?? 0);
        $wall_max_hp = ($wall_lvl * DEFAULT_WALL_HP) + ((int)($res["wall_tech_level"] ?? 0) * RESEARCH_WALL_HP_INC);
        $has_wall_damage = ($wall_lvl > 0 && (int)($res["wall_hp"] ?? 0) < $wall_max_hp);

        return [
            "has_world_event" => !empty($res["has_event"]),
            "market_offers" => (int)($res["market_count"] ?? 0),
            "guild_status" => $guild_status,
            "alchemy_status" => $alchemy_status,
            "has_wall_damage" => $has_wall_damage,
            "has_right_nav_alert" => ($is_alchemy_ready || $has_wall_damage)
        ];
    }

    public function get_gender(): string
    {
        return $this->load_user_row()["gender"] ?? 'm';
    }

    public function has_achievement(int $req_type): bool
    {
        return Achievement::has($this->user_id, $req_type);
    }

    public function consume_last_researched_flash(int $kingdom_id, int $origin_building): ?string
    {
        $last = $this->get_last_researched_tech($kingdom_id, $origin_building);

        if (!empty($last)) {
            $name = $last["techname"];
            $lvl = (int)$last["techlevel"];
            $this->clear_last_researched_tech($kingdom_id, $origin_building);

            return show_weighted_box("$name ($lvl → " . ($lvl + 1) . ")", "Forschung abgeschlossen:");
        }

        return null;
    }

    public static function delete_account(int $user_id, bool $block_email = false): ?string
    {
        if ($user_id <= 0) {
            return "Ungültige Benutzer-ID.";
        }

        $db = Database::get_instance()->get_connection();
        $logger = Logger::get_instance();

        $u_data = $db->execute_query("SELECT username, email, guildid FROM users WHERE id = ?", [$user_id])->fetch_assoc();

        if (!$u_data) {
            return "Der Benutzer existiert nicht!";
        }

        $username = $u_data["username"];
        $email = $u_data["email"];
        $guild_id = (int)($u_data["guildid"] ?? -1);
        $target_user = new User($user_id, $username);

        $db->begin_transaction();
        try {
            if ($block_email && !empty($email)) {
                $block_until = time() + (EMAIL_BLOCK_DAYS_AFTER_DELETION * 86400);
                $db->execute_query(
                    "INSERT INTO blocked_emails (email, blocked_until) VALUES (?, ?) ON DUPLICATE KEY UPDATE blocked_until = VALUES(blocked_until)",
                    [$email, $block_until]
                );
            }

            // Reverse attacks of other users
            $db->execute_query(
                "UPDATE events SET actionid = ?, arrivaltime = UNIX_TIMESTAMP() + (UNIX_TIMESTAMP() - buildingtime), targetid = -1, is_processing = 0
             WHERE targetid IN (SELECT id FROM kingdoms WHERE userid = ?) AND actionid = ?",
                [ActionTypes::ACTION_RETURN_TROOPS, $user_id, ActionTypes::ACTION_SEND_TROOPS]
            );

            // Reverse resource transports of other users
            $db->execute_query(
                "UPDATE events e JOIN kingdoms k_source ON e.targetid = k_source.id SET 
                e.actionid = ?, e.arrivaltime = UNIX_TIMESTAMP() + (UNIX_TIMESTAMP() - e.buildingtime),
                e.targetx = k_source.mapx, e.targety = k_source.mapy, e.kingdomid = e.targetid, e.targetid = -1,
                e.buildingname = 'Transport-Rückkehr', e.is_processing = 0 
             WHERE e.kingdomid IN (SELECT id FROM kingdoms WHERE userid = ?) AND e.userid != ? AND e.actionid = ?",
                [ActionTypes::ACTION_RETURN_RESOURCES, $user_id, $user_id, ActionTypes::ACTION_RECEIVE_RESOURCES]
            );

            $guild_manager = new Guild($target_user, $guild_id);
            $guild_manager->handle_leader_deletion($user_id);

            // Update guild research to guild leader
            $db->execute_query(
                "UPDATE events e JOIN guilds g ON e.guild_id = g.id SET e.userid = g.founder_id WHERE e.userid = ? AND e.guild_id IS NOT NULL",
                [$user_id]
            );

            // Convert kingdoms of the user to ruins
            Kingdom::convert_user_kingdoms_to_ruins($user_id);

            // Cleanup mine possessions
            $db->execute_query(
                "UPDATE mines m SET
                m.claimed_user_id = (SELECT mst.user_id FROM mine_stationed_troops mst WHERE mst.mine_id = m.id AND mst.user_id != ? LIMIT 1),
                m.claimed_guild_id = IF(
                    EXISTS(SELECT 1 FROM mine_stationed_troops mst WHERE mst.mine_id = m.id AND mst.user_id != ?),
                    m.claimed_guild_id,
                    NULL
                )
             WHERE m.claimed_user_id = ?",
                [$user_id, $user_id, $user_id]
            );

            // Remove user troops from guild fortress
            new GuildFortress()->remove_user_troops_on_wipe($user_id);

            // Delete account
            $db->execute_query("DELETE FROM users WHERE id = ?", [$user_id]);

            // Return orphaned support troops
            $em = new EventManager($target_user);
            $em->process_orphaned_support();

            $db->commit();
        } catch (Throwable $e) {
            $db->rollback();

            $logger->error("Fehler beim Löschen des Accounts ID $user_id: " . $e->getMessage());
            return "Ein Datenbankfehler ist aufgetreten. Der Account konnte nicht sicher gelöscht werden.";
        }

        self::delete_user_avatar_files($user_id);
        PhpBBBridge::delete_forum_user($username);

        return null;
    }
}