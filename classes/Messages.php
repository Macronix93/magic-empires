<?php

class Messages
{
    private mysqli $db;
    private User $user;
    public const array SHAREABLE_REPORT_TEMPLATES = [
        "battle_pvp", "battle_monster", "battle_ruin", "mine_battle", "spy_report", "spy_monster_camp", "spy_mine",
        "spy_ruin", "spy_resource_tile", "watchtower_alert", "thief_report", "thief_detected", "battle_fortress",
        "fortress_spy_report", "fortress_thief_report", "fortress_thief_detected"
    ];

    public function __construct(User $user)
    {
        $this->db = Database::get_instance()->get_connection();
        $this->user = $user;
    }

    private static function render_redirected_units_note(array $redirects): string
    {
        if (empty($redirects)) return "";

        $parts = [];

        foreach ($redirects as $r) {
            $name = SPECIAL_UNIT_LIMITS[(int)$r["id"]]["name"] ?? "Spezialeinheiten";
            $parts[] = (int)$r["count"] . "x " . e($name) . " &rarr; <b>" . e($r["kingdom_name"]) . "</b>";
        }

        return "<div style='margin-top: 10px; font-size: 13px; opacity: 0.9;'>"
            . "<i>Hinweis (Einheitenlimit erreicht): Umgeleitet nach " . implode(", ", $parts) . "</i></div>";
    }

    public static function is_report_shareable(?string $template): bool
    {
        return !empty($template) && in_array($template, self::SHAREABLE_REPORT_TEMPLATES, true);
    }

    public static function get_report_share_label(array $data): ?string
    {
        $template = $data["template"] ?? "";

        return match ($template) {
            "battle_pvp" => "Kampfbericht vs. " . ($data["opponent_name"] ?? "Gegner") . (!empty($data["opponent_kname"]) ? " (" . $data["opponent_kname"] . ")" : ""),
            "battle_monster" => "Kampfbericht: Camp (Lv " . ($data["camp_level"] ?? 1) . ")",
            "battle_ruin" => "Kampfbericht: " . ($data["ruin_name"] ?? "Ruine"),
            "mine_battle" => "Kampfbericht: Erzmine",
            "spy_report" => "Spionage: " . ($data["opp_name"] ?? "Gegner") . (!empty($data["target_kname"]) ? " – " . $data["target_kname"] : ""),
            "spy_monster_camp" => "Spionage: Camp (Lv " . ($data["camp_level"] ?? 1) . ")",
            "spy_mine" => "Spionage: Erzmine",
            "spy_ruin" => "Spionage: Ruine",
            "spy_resource_tile" => "Spionage: Vorratslager",
            "watchtower_alert" => "Wachturm-Meldung: " . ($data["kingdom_name"] ?? ""),
            "thief_report" => "Diebeszug: " . ($data["opp_name"] ?? "Gegner") . (!empty($data["target_kname"]) ? " – " . $data["target_kname"] : ""),
            "thief_detected" => "Nachtwache vs. " . ($data["attacker_name"] ?? "Gegner") . (!empty($data["target_kname"]) ? " (" . $data["target_kname"] . ")" : ""),
            "battle_fortress" => "Festungskampf: " . ($data["source_name"] ?? "Festung") . " vs. " . ($data["target_name"] ?? "Festung"),
            "fortress_spy_report" => "Festungs-Spionage: " . ($data["target_name"] ?? "Festung"),
            "fortress_thief_report" => "Festungs-Diebeszug: " . ($data["target_name"] ?? "Festung"),
            "fortress_thief_detected" => "Festungs-Wache vs. " . ($data["source_name"] ?? "Gegner"),
            default => null
        };
    }

    public static function render_share_button(int $msg_id): string
    {
        return "<img src='images/icons/icon_share.png' class='ressource-icons' 
                        data-on-click='openOverlay' 
                        data-url='ajax/share_report_modal.php?id=$msg_id' 
                        data-title='Kampfbericht teilen' data-width='460px' 
                        title='Kampfbericht teilen' style='cursor: pointer;' alt='Teilen'>";
    }

    public static function broadcast_server_message(int $category = MessageCategories::CATEGORY_DEFAULT, ?array $data = null): array
    {
        $db = Database::get_instance()->get_connection();
        $now = time();
        $json = is_array($data) ? json_encode($data, JSON_UNESCAPED_UNICODE) : null;

        $res = $db->query("SELECT id, username FROM users WHERE status = 1");
        if ($res->num_rows === 0) return [];

        $rows = [];
        $types = "";
        $params = [];
        $users = [];

        while ($u = $res->fetch_assoc()) {
            $users[] = $u;
            $rows[] = "(?, ?, ?, ?, ?, ?)";
            $types .= "isiiss";
            $params[] = (int)$u["id"];
            $params[] = $u["username"];
            $params[] = $now;
            $params[] = "";
            $params[] = $category;
            $params[] = $json;
        }

        $sql = "INSERT INTO server_messages (receiverid, receiver, date, message, category, data_json) VALUES " . implode(", ", $rows);

        $stmt = $db->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();

        return $users;
    }

    public static function send_server_message(int               $user_id, string $user_name, int $category = MessageCategories::CATEGORY_DEFAULT,
                                               array|string|null $data = null): void
    {
        $db = Database::get_instance()->get_connection();
        $message = "";
        $json = null;

        if (is_array($data)) {
            $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        } else if (is_string($data)) {
            $message = $data;
        }

        $db->execute_query(
            "INSERT INTO server_messages (receiverid, receiver, date, message, category, data_json) VALUES (?, ?, ?, ?, ?, ?)",
            [$user_id, $user_name, time(), $message, $category, $json]
        );
    }

    public static function check_rate_limit(): int
    {
        $now = time();
        $timeframe_end = $_SESSION["message_timeframe_end"] ?? 0;
        $count = $_SESSION["message_count"] ?? 0;

        if ($now >= $timeframe_end) {
            $_SESSION["message_count"] = 0;
            $_SESSION["message_timeframe_end"] = $now + MESSAGES_RATE_INTERVAL;
            $count = 0;
        }

        if ($count >= MAX_MESSAGES_RATELIMIT) {
            return max(1, $timeframe_end - $now);
        }

        $_SESSION["message_count"] = $count + 1;
        return 0;
    }

    public static function sanitize_text(string $raw_text, bool $allow_newlines = true, bool $allow_emojis = true): string
    {
        if (!mb_check_encoding($raw_text, "UTF-8")) {
            $raw_text = mb_scrub($raw_text, "UTF-8");
        }

        $strip_pattern = '[^\P{Cc}\r\n]|\p{Cf}|\p{Mn}|\p{Me}|[\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}]';
        if ($allow_emojis) {
            $cp = '[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B50}]';
            $unit = $cp . '\x{FE0F}?[\x{1F3FB}-\x{1F3FF}]?';
            $emoji_seq = "([0-9#*]\x{FE0F}?\x{20E3}|$unit(?:\x{200D}$unit)*)";
            $cleaned = preg_replace_callback(
                "/$emoji_seq|(?:$strip_pattern)+/u",
                static fn(array $m): string => !empty($m[1]) ? $m[1] : '',
                $raw_text
            ) ?? '';
        } else {
            $cleaned = preg_replace("/$strip_pattern/u", '', $raw_text) ?? '';
        }

        if ($allow_newlines) {
            $cleaned = preg_replace([
                '/\r\n?|\p{Zl}|\p{Zp}/u',
                '/\h+/u',
                '/^\h+|\h+$/mu',
            ], ["\n", ' ', ''], $cleaned) ?? '';
        } else {
            $cleaned = preg_replace('/\s+/u', ' ', $cleaned) ?? '';
        }

        return preg_replace('/^\s+|\s+$/u', '', $cleaned) ?? '';
    }

    public static function clean_and_validate_chat_text(string $raw_text): array
    {
        if (strlen($raw_text) > MAX_MESSAGE_LENGTH * 8) {
            return ["error" => "Nachricht zu lang! (Max. " . MAX_MESSAGE_LENGTH . " Zeichen)"];
        }

        $cleaned = self::sanitize_text($raw_text);
        $text_only = trim(preg_replace('/\[\/?quote.*?]/i', '', $cleaned) ?? "");
        if (empty($cleaned) || empty($text_only)) {
            return ["error" => "Bitte eine Nachricht eingeben!"];
        }

        $length = mb_strlen($cleaned, "UTF-8");
        if ($length > MAX_MESSAGE_LENGTH) {
            return ["error" => "Nachricht zu lang! ($length / " . MAX_MESSAGE_LENGTH . ")"];
        }

        $line_breaks = substr_count($cleaned, "\n");
        if ($line_breaks > MAX_LINE_BREAK_COUNT) {
            return ["error" => "Dein Text darf maximal " . MAX_LINE_BREAK_COUNT . " Zeilenumbrüche beinhalten!"];
        }

        return ["text" => $cleaned];
    }

    public static function render_chat_bubble(
        string  $chat_type,
        int     $msg_id,
        int     $sender_id,
        string  $sender_name,
        string  $raw_message,
        int     $timestamp,
        User    $viewer_user,
        ?string $avatar_url = null,
        ?array  $preloaded_reactions = null
    ): string
    {
        $is_me = ($sender_id === $viewer_user->get_user_id());
        $is_admin = $viewer_user->is_admin();

        $bubble_class = $is_me ? "receiver-bubble" : "sender-bubble";
        $dom_id = match ($chat_type) {
            "world" => "world-msg-$msg_id",
            "guild" => "guild-msg-$msg_id",
            default => "msg-$msg_id"
        };

        if ($avatar_url === null) {
            $sender_obj = $is_me ? $viewer_user : new User($sender_id, $sender_name);
            $avatar_url = $sender_obj->get_avatar();
        }

        $sender_display = $is_me ? "Du" : "<a href='#' data-on-click='openOverlay' data-url='ajax/userinfo.php?userid=$sender_id' data-title='Spieler-Info'>" . e($sender_name) . "</a>";

        $quote_icon = "<img src='images/icons/icon_quote.png' class='ressource-icons' style='cursor: pointer;' " .
            "data-on-click='quoteMessage' data-author='" . e($sender_name) . "' data-text='" . e($raw_message) . "' title='Nachricht zitieren' alt=''>";

        $can_delete = $is_me || $is_admin;
        if ($chat_type === "guild" && !$can_delete) {
            $my_rank = $viewer_user->get_guild_rank_id();
            if ($my_rank > 0 && $my_rank <= GuildRanks::GUILD_OFFICER) {
                $can_delete = true;
            }
        }

        $delete_icon = "";
        if ($can_delete) {
            $del_action = match ($chat_type) {
                "world" => "deleteWorldChatMsg",
                "guild" => "deleteGuildChatMsg",
                default => "deleteChatMsg"
            };
            $delete_icon = "<img src='images/icons/icon_delete.png' class='ressource-icons' data-on-click='$del_action' data-id='$msg_id' style='cursor: pointer;' alt='Löschen'>";
        }

        $reaction_type = match ($chat_type) {
            "world" => "world_chat",
            "guild" => "guild_chat",
            default => "chat"
        };

        $formatted_text = self::format_chat_message($raw_message);
        $date_str = date(DATE_FORMAT_CHAT, $timestamp);

        $pop_id = "chat_av_" . $chat_type . "_" . $msg_id . "_" . mt_rand(100, 999);
        $avatar_html = "
        <div class='avatar-container popup' id='$pop_id'>
            <img class='user-image' src='" . e($avatar_url) . "' alt=''>
            <div id='{$pop_id}_box' class='popupbox avatar-popup'>
                <img src='" . e($avatar_url) . "' style='width: 80px; height: 80px; border-radius: 5px;' alt=''>
            </div>
        </div>";

        return "
        <div class='$bubble_class' id='$dom_id'>
            <div class='message-border'>
                <span class='msg-header-left'>
                    $avatar_html
                    <span>$sender_display <small class='msg-date'>$date_str</small></span>
                </span>
                <span style='display: flex; gap: 5px; align-items: center;'>
                    " . self::render_reactions_bar($reaction_type, $msg_id, $viewer_user, "btn_only", $preloaded_reactions) . "
                    $quote_icon
                    $delete_icon
                </span>
            </div>
            <div class='chat-text'>$formatted_text</div>
            <div class='chat-reaction-footer'>
                " . self::render_reactions_bar($reaction_type, $msg_id, $viewer_user, "badges_only", $preloaded_reactions) . "
            </div>
        </div>";
    }

    public static function format_chat_message(string $raw_text, ?bool $use_filter = null): string
    {
        $filter = ($use_filter !== null) ? $use_filter : (!empty($_SESSION["chat_filter"]));

        $text = e($raw_text);
        $text = self::parse_chat_quotes($text);
        $text = nl2br($text);

        if ($filter) {
            $text = self::filter_chat_message($text);
        }

        $text = self::parse_chat_coordinates($text);
        $text = self::parse_chat_reports($text);

        return self::wrap_emojis($text);
    }

    public static function parse_chat_quotes(string $text): string
    {
        $max_depth = 5;
        $depth = 0;
        $open_divs = 0;
        $output = '';

        $pattern = '#(\[quote=[^\[\]]+]|\[/quote])#iu';
        $parts = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        foreach ($parts as $part) {
            if ($part === '' || $part === null) continue;

            if (preg_match('#^\[quote=([^]]+)]$#i', $part, $m)) {
                $depth++;

                if ($depth <= $max_depth) {
                    $name = trim(strip_tags(preg_replace('/\p{C}/u', '', $m[1])));

                    if (preg_match('/^[a-zA-Z0-9äöüÄÖÜß \-_]{1,24}$/u', $name)) {
                        $output .= '<div class="chat-quote"><span class="chat-quote-author">' . e($name) . ' schrieb:</span>';
                        $open_divs++;
                    } else {
                        $output .= e($part);
                        $depth--;
                    }
                }
            } else if ($part === '[/quote]') {
                if ($depth > 0) {
                    if ($depth <= $max_depth && $open_divs > 0) {
                        $output .= '</div>';
                        $open_divs--;
                    }
                    $depth--;
                }
            } else {
                $output .= $part;
            }
        }

        while ($open_divs > 0) {
            $output .= '</div>';
            $open_divs--;
        }

        return $output;
    }

    public static function parse_chat_reports(string $text): string
    {
        $pattern = '/\[report:(\d+):([a-f0-9]{8})(?:\|([^]]+))?]/iu';

        return preg_replace_callback($pattern, function ($m) {
            $id = (int)$m[1];
            $hash = $m[2];
            $label = !empty($m[3]) ? trim($m[3]) : "Kampfbericht";
            $expected = substr(hash_hmac("sha256", (string)$id, APP_SECRET), 0, 8);

            if (!hash_equals($expected, $hash)) {
                return $m[0];
            }

            $url = "ajax/report_view.php?id=$id&h=$hash";

            return "<a href='#' data-on-click='openOverlay' data-url='$url' data-title='" . e($label) . "' class='chat-coord-link'>⚔️ " . e($label) . "</a>";
        }, $text);
    }

    public static function filter_chat_message($text): string
    {
        if (empty($text)) return '';

        $filtered_text = (string)$text;

        $censor_fn = function ($matches) {
            return str_repeat('*', mb_strlen($matches[0], 'UTF-8'));
        };

        $filtered_text = preg_replace_callback('/(?<![bmhwBMHW])(?<!kl)(?<!ha)(?<!nachb)arsch/iu', $censor_fn, $filtered_text);
        $filtered_text = preg_replace_callback('/(?<!k)anal/iu', $censor_fn, $filtered_text);

        $patterns = get_prepared_chat_patterns();

        foreach ($patterns as $pattern) {
            $res = preg_replace_callback($pattern, $censor_fn, $filtered_text);
            if ($res !== null) {
                $filtered_text = $res;
            }
        }

        return $filtered_text;
    }

    public static function parse_chat_coordinates(string $text): string
    {
        $pattern = '/(<[^>]+>)|(?<![\d:])(100|[1-9][0-9]|0?[1-9])\s*[:|]\s*(100|[1-9][0-9]|0?[1-9])(?![:\d])(?!\s*(?:uhr|std\.?|stunden?|h|min\.?|minuten?|sek\.?|sekunden?)\b)/iu';

        return preg_replace_callback($pattern, function ($matches) {
            if (!empty($matches[1])) {
                return $matches[1];
            }

            $x = (int)$matches[2];
            $y = (int)$matches[3];

            if ($x >= 1 && $x <= MAX_X && $y >= 1 && $y <= MAX_Y) {
                $display_text = $matches[2] . ':' . $matches[3];
                $url = "ajax/share_coords_preview.php?x=$x&y=$y";
                return "<a href='map.php?startx=$x&starty=$y' data-on-click='openOverlay' data-url='$url' data-title='Koordinaten $display_text' class='chat-coord-link'>$display_text</a>";
            }

            return $matches[0];
        }, $text);
    }

    public static function wrap_emojis($text): array|string|null
    {
        $cp = '[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B50}]';
        $unit = $cp . '\x{FE0F}?[\x{1F3FB}-\x{1F3FF}]?';
        $keycap = '[0-9#*]\x{FE0F}?\x{20E3}';
        $flag = '[\x{1F1E6}-\x{1F1FF}]{2}';
        $pattern = "/(<[^>]+>)|($keycap|$flag|$unit(?:\x{200D}$unit)*)/u";

        return preg_replace_callback($pattern, static function (array $m): string {
            if (!empty($m[1])) {
                return $m[1];
            }

            $emoji = $m[2];
            if (preg_match('/^([0-9#*])\x{20E3}$/u', $emoji, $km)) {
                $emoji = $km[1] . "\u{FE0F}\u{20E3}";
            }

            return '<span class="emoji-fix">' . $emoji . '</span>';
        }, (string)$text);
    }

    public static function fetch_reactions_for_ids(string $type, array $ids, int $viewer_uid): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (empty($ids)) return [];

        $db = Database::get_instance()->get_connection();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $query = "
            SELECT r.entity_id, r.emoji, COUNT(*) AS total,
                   MAX(IF(r.user_id = ?, 1, 0)) AS self_reacted,
                   GROUP_CONCAT(u.username ORDER BY r.id ASC SEPARATOR ', ') AS names
            FROM reactions r
            JOIN users u ON r.user_id = u.id
            WHERE r.entity_type = ? AND r.entity_id IN ($placeholders)
            GROUP BY r.entity_id, r.emoji
        ";
        $res = $db->execute_query($query, array_merge([$viewer_uid, $type], $ids));
        $map = array_fill_keys($ids, []);

        while ($row = $res->fetch_assoc()) {
            $map[(int)$row["entity_id"]][] = $row;
        }
        return $map;
    }

    public static function render_reactions_bar(string $type, int $id, User $user, string $mode = "full",
                                                ?array $preloaded_rows = null): string
    {
        $my_id = $user->get_user_id();
        $db = Database::get_instance()->get_connection();
        $badges_html = "";

        if ($preloaded_rows !== null) {
            $has_reactions = !empty($preloaded_rows);

            if ($mode !== "btn_only") {
                foreach ($preloaded_rows as $row) {
                    $active_class = (!empty($row["self_reacted"])) ? " active" : '';
                    $user_list = e($row["names"]);
                    $popup_id = "reac_" . $type . "_" . $id . "_" . md5($row["emoji"]);

                    $badges_html .= '
                    <span class="reaction-badge' . $active_class . ' popup" id="' . $popup_id . '"
                          data-on-click="toggleReaction" data-type="' . $type . '" data-id="' . $id . '" data-emoji="' . e($row["emoji"]) . '">
                        ' . e($row["emoji"]) . ' <small>' . $row["total"] . '</small>
                        <div id="' . $popup_id . '_box" class="popupbox"><b>Reaktionen:</b><br>' . $user_list . '</div>
                    </span>';
                }
            }
        } else {
            $has_reactions = false;
            if ($mode !== "btn_only") {
                $query = "
                SELECT r.emoji, COUNT(*) AS total,
                       MAX(IF(r.user_id = ?, 1, 0)) AS self_reacted,
                       GROUP_CONCAT(u.username ORDER BY r.id ASC SEPARATOR ', ') AS names
                FROM reactions r
                JOIN users u ON r.user_id = u.id
                WHERE r.entity_type = ? AND r.entity_id = ?
                GROUP BY r.emoji";
                $res = $db->execute_query($query, [$my_id, $type, $id]);

                while ($row = $res->fetch_assoc()) {
                    $has_reactions = true;
                    $active_class = (!empty($row["self_reacted"])) ? " active" : '';
                    $user_list = e($row["names"]);
                    $popup_id = "reac_" . $type . "_" . $id . "_" . md5($row["emoji"]);
                    $badges_html .= '
                    <span class="reaction-badge' . $active_class . ' popup" id="' . $popup_id . '"
                          data-on-click="toggleReaction" data-type="' . $type . '" data-id="' . $id . '" data-emoji="' . e($row["emoji"]) . '">
                        ' . e($row["emoji"]) . ' <small>' . $row["total"] . '</small>
                        <div id="' . $popup_id . '_box" class="popupbox"><b>Reaktionen:</b><br>' . $user_list . '</div>
                    </span>';
                }
            } else {
                $res_count = $db->execute_query(
                    "SELECT 1 FROM reactions WHERE entity_type = ? AND entity_id = ? LIMIT 1",
                    [$type, $id]
                );
                $has_reactions = ($res_count->num_rows > 0);
            }
        }

        $picker_html = '';
        if ($mode === "full" || $mode === "btn_only") {
            $picker_html = '<div class="reaction-add-wrapper" style="position:relative; display:inline-block;">
                <span class="reaction-add" data-on-click="toggleReactionPicker" data-type="' . e($type) . '" data-id="' . $id . '">🙂</span>
                <div class="reaction-picker" style="display:none;"></div>
            </div>';
        }

        $info_btn = ($has_reactions && $mode === "btn_only")
            ? "<img src='images/icons/icon_feedback.png' class='ressource-icons' style='cursor: pointer; opacity: 0.7;'
                data-on-click='openReactorList' data-type='$type' data-id='$id' title='Wer hat reagiert?' alt=''>"
            : "";

        $html = '<div class="reaction-container mode-' . $mode . '" data-type="' . $type . '" data-id="' . $id . '">';
        if ($mode === "full") {
            $html .= '<div class="reaction-bar-btn-row">' . $picker_html . '</div>';
            $html .= '<div class="reaction-bar-badges-row">' . $badges_html . '</div>';
        } else if ($mode === "btn_only") {
            $html .= $picker_html . $info_btn;
        } else if ($mode === "badges_only") {
            $html .= $badges_html;
        }
        $html .= '</div>';
        return $html;
    }

    public static function get_chat_emojis(): array
    {
        return [
            '😀', '😃', '😄', '😁', '😅', '😂', '🥲', '🤣', '😊', '😇', '🙂', '😉', '😌', '😍', '🥰', '😘',
            '😎', '🤓', '🧐', '🤨', '🤔', '😐', '😑', '😶', '🙄', '😏', '😣', '😥', '😮', '🤐', '😯',
            '😴', '🥱', '😫', '🤤', '😒', '😓', '😔', '😕', '🙃', '🤑', '😲', '☹️', '🙁', '😖', '😞',
            '😟', '😤', '😱', '😰', '😪', '😭', '😡', '😠', '🤬', '😈', '👿', '💀', '☠️', '💩', '🤡', '👻', '❤️',
            '👍', '👎', '👌', '🤌', '✌️', '🤞', '🤟', '🤘', '🤙', '👊', '👋', '👏', '🙏', '💪', '👃', '🤝', '🫡', '❓', '❗',
            '⚔️', '🛡️', '🏰', '🏯', '🏹', '🐎', '🔥', '💣', '🧱', '⚒️', '📜', '🗺️', '👑', '🏆', '💎',
            '💰', '🪙', '🍞', '🥩', '🌲', '🪵', '🪨', '🧂', '⛏️', '⚖️', '📦', '🛒', '📈', '📉', '👀', '🦆',
            '✨', '⭐', '🌟', '💥', '🎈', '🎉', '🎊', '🎁', '✅', '❌', '⚠️', '🚩', '🏴', '🍺', '🍻', '🆗',
            '0️⃣', '1️⃣', '2️⃣', '3️⃣', '4️⃣', '5️⃣', '6️⃣', '7️⃣', '8️⃣', '9️⃣', '🔟', '🔢', '🎄', '🎅'
        ];
    }

    public static function render_emoji_picker(
        string $menu_class = "",
        string $container_style = "",
        string $menu_style = "",
        string $button_style = ""
    ): string
    {
        $c_style = $container_style !== "" ? " style='" . e($container_style) . "'" : "";
        $m_classes = trim("emoji-menu " . $menu_class);
        $m_style = $menu_style !== "" ? " style='" . e($menu_style) . "'" : "";
        $b_style = $button_style !== "" ? " style='" . e($button_style) . "'" : "";

        $emojis_html = "";
        foreach (self::get_chat_emojis() as $emoji) {
            $emojis_html .= "<span data-on-click='pickEmoji'>$emoji</span>";
        }

        return "<div class='emoji-picker-container'$c_style>"
            . "<div id='emoji-menu' class='" . e($m_classes) . "'$m_style>$emojis_html</div>"
            . "<button type='button' class='emoji-trigger' data-on-click='toggleEmojis' title='Emoji einfügen'$b_style>🙂</button>"
            . "</div>";
    }

    public static function get_batch_reaction_badges(string $reaction_type, array $message_ids, User $viewer_user): array
    {
        if (empty($message_ids)) return [];

        $reactions_map = self::fetch_reactions_for_ids($reaction_type, $message_ids, $viewer_user->get_user_id());

        $result_map = [];
        foreach ($message_ids as $id) {
            $result_map[$id] = self::render_reactions_bar(
                $reaction_type, (int)$id, $viewer_user, "badges_only", $reactions_map[(int)$id] ?? []
            );
        }

        return $result_map;
    }

    public function send_message(
        int    $sender_id,
        string $sender_name,
        int    $receiver_id,
        string $receiver_name,
        int    $time,
        string $message): void
    {
        $query = "INSERT INTO messages (senderid, sender, receiverid, receiver, date, message) VALUES (?, ?, ?, ?, ?, ?)";
        $this->db->execute_query($query, [$sender_id, $sender_name, $receiver_id, $receiver_name, $time, $message]);

        send_user_push(
            $receiver_id,
            "📩 Neue Nachricht",
            "$sender_name hat dir eine Nachricht geschrieben.",
            "messages",
            "messages.php?action=read&s=" . $sender_id
        );
    }

    public function get_server_history_paged(?int $oldest_id = null, int $category = -1, int $limit = 20): array
    {
        $uid = $this->user->get_user_id();
        $params = [$uid];
        $category_sql = "";

        if ($category !== -1) {
            $category_sql = " AND category = ? ";
            $params[] = $category;
        }

        if ($oldest_id === null) {
            $query = "SELECT * FROM server_messages WHERE receiverid = ? $category_sql ORDER BY id DESC LIMIT ?";
        } else {
            $query = "SELECT * FROM server_messages WHERE receiverid = ? $category_sql AND id < ? ORDER BY id DESC LIMIT ?";
            $params[] = $oldest_id;
        }

        $params[] = $limit;
        $result = $this->db->execute_query($query, $params);
        return $result->fetch_all(MYSQLI_ASSOC);
    }

    public function show_private_inbox(): string
    {
        $html = "";

        // Get all conversations for the user
        $query = "
                    SELECT 
                        u.id AS participant_id,
                        u.username AS sendername,
                        MAX(m.date) AS latest_message_date,
                        COUNT(CASE WHEN m.receiverid = ? AND m.hasread = 0 AND m.deleted = 0 THEN 1 END) AS unreadcount
                    FROM messages m
                    JOIN users u ON 
                        (u.id = m.senderid AND m.receiverid = ?) OR 
                        (u.id = m.receiverid AND m.senderid = ?)
                    WHERE (m.senderid = ? OR m.receiverid = ?) 
                      AND m.deleted = 0
                    GROUP BY u.id, u.username
                    ORDER BY latest_message_date DESC
        ";

        $uid = $this->user->get_user_id();
        $result = $this->db->execute_query($query, [$uid, $uid, $uid, $uid, $uid]);

        $html .= "
                    <div class='msg-back-button-container'>
                        <button data-on-click='navigate' data-url='messages.php'>Zurück</button>
                    </div>
        ";
        $html .= "
            <form id='form-delete-conversation' method='POST' action='messages.php' style='display: none;'>
                <input type='hidden' name='delete_conversation' value='1'>
                <input type='hidden' name='partner_id' id='delete-partner-id' value=''>
            </form>
        ";

        if ($result->num_rows == 0) {
            $html .= "Du hast keine Konversationen!<br>";
        } else {
            $html .= "
                    <table class='table'>
                        <tr>
                            <td class='td-center td-gradient'>
                                <b>Chatpartner</b>
                            </td>
                            <td class='td-center td-gradient' colspan='2' style='width: 55%;'>
                                <b>Letzte Nachricht</b>
                            </td>
                        </tr>
            ";

            foreach ($result as $row) {
                $num_unread_messages = $row["unreadcount"];
                $sender_name = $row["sendername"];
                $latest_timestamp = $row["latest_message_date"];
                $old_conversation = time() - $latest_timestamp > CONV_INACTIVITY_TIME ? " tr-inactive" : "";
                $chat_partner = new User($row["participant_id"], $sender_name);

                $badge = ($num_unread_messages > 0)
                    ? "<span class='msg-badge'>" . self::show_messages_indicator($num_unread_messages) . "</span>"
                    : "";
                $name_and_badge = "<div style='display: flex; justify-content: space-between; align-items: center; width: 100%;'><span>" . e($sender_name) . "</span>$badge</div>";

                $html .= "
                    <tr class='tr-hover$old_conversation'>
                        <td class='td-cursor' 
                            data-on-click='navigate' 
                            data-url='messages.php?action=read&s=" . e($row["participant_id"]) . "'>
                            " . $chat_partner->render_user($name_and_badge) . "
                        </td>
                        <td class='td-cursor' 
                            data-on-click='navigate' 
                            data-url='messages.php?action=read&s=" . e($row["participant_id"]) . "'>
                            am " . date("d.m.Y \u\m H:i:s", $latest_timestamp) . "
                        </td>
                        <td class='td-center'>
                            <img src='images/icons/icon_delete.png' 
                                 class='ressource-icons' 
                                 alt='Löschen' 
                                 data-on-click='confirmDeleteConversation' 
                                 data-id='" . e($row["participant_id"]) . "' 
                                 data-name='" . e($sender_name) . "' 
                                 style='cursor: pointer;'>
                        </td>
                    </tr>
                ";
            }

            $html .= "</table>";
        }

        $html .= "<br><a href='messages.php?action=new'><button type='button' style='margin-top: 5px;'>Neue Konversation</button></a>";

        return $html;
    }

    public static function show_messages_indicator(int $number): string
    {
        if ($number <= 0) {
            return "";
        }

        return ($number > 9) ? "9+" : (string)$number;
    }

    public function show_server_inbox(): string
    {
        $uid = $this->user->get_user_id();

        // How many new messages do we have?
        $res_count = $this->db->execute_query("SELECT COUNT(*) FROM server_messages WHERE receiverid = ? AND hasread = 0", [$uid]);
        $unread_count = (int)$res_count->fetch_row()[0];

        // Calculate dynamic limit (up to max. 100 new messages)
        $dynamic_limit = max(SHOW_MESSAGES_LIMIT, min(100, $unread_count));

        $query = "SELECT * FROM server_messages WHERE receiverid = ? ORDER BY id DESC LIMIT ?";
        $result = $this->db->execute_query($query, [$uid, $dynamic_limit + 1]);

        if ($result->num_rows == 0) {
            return "<div id='server-empty-category' style='opacity: 0.6;'>Keine Servernachrichten vorhanden.</div>";
        }

        $rows = $result->fetch_all(MYSQLI_ASSOC);

        // Mark every unread message as read
        $this->db->execute_query("UPDATE server_messages SET hasread = 1 WHERE receiverid = ? AND hasread = 0", [$uid]);

        $has_more = (count($rows) > $dynamic_limit);
        if ($has_more) {
            array_pop($rows);
        }

        // Acknowledge watchtower alerts shown in server inbox across all devices
        $wt_ack_ids = [];
        $has_legacy_wt = false;

        foreach ($rows as $r) {
            if (!empty($r["data_json"])) {
                $d = json_decode($r["data_json"], true);

                if (($d["template"] ?? "") === "watchtower_alert") {
                    if (!empty($d["event_id"])) {
                        $wt_ack_ids[] = (int)$d["event_id"];
                    } else {
                        $has_legacy_wt = true;
                    }
                }
            }
        }

        if ($has_legacy_wt && !empty($_SESSION["active_attacks"])) {
            foreach ($_SESSION["active_attacks"] as $atk) {
                if ((int)($atk["kingdom_id"] ?? 0) > 0) {
                    $wt_ack_ids[] = (int)$atk["eventid"];
                }
            }
        }

        if (!empty($wt_ack_ids)) {
            $this->user->acknowledge_attacks($wt_ack_ids);
        }

        $last_unread_index = -1;
        foreach ($rows as $index => $row) {
            if (!$row["hasread"]) {
                $last_unread_index = $index;
            }
        }

        $html = "";
        foreach ($rows as $index => $row) {
            $share_btn = "";

            if (!empty($row["data_json"])) {
                $data = json_decode($row["data_json"], true);
                $data["msg_date"] = (int)$row["date"];

                $content = self::render_message_template($data);

                $is_combat_cat = in_array((int)$row["category"], [MessageCategories::CATEGORY_PVP, MessageCategories::CATEGORY_PVE], true);

                if ($is_combat_cat && self::is_report_shareable($data["template"] ?? null)) {
                    $share_btn = self::render_share_button((int)$row["id"]);
                }
            } else {
                $content = $row["message"];
            }

            $html .= "<div class='server-bubble' data-category='{$row["category"]}' id='msg-{$row["id"]}'>
                            <div class='message-border'>
                                Am " . date("d.m.Y \u\m H:i:s", $row["date"]) . "
                                <span style='display: flex; gap: 8px; align-items: center;'>
                                    $share_btn
                                    <img src='images/icons/icon_delete.png' class='ressource-icons'  
                                            data-on-click='deleteServerMsg'  
                                            data-id='{$row["id"]}'  
                                            style='cursor: pointer;' alt=''>
                                </span>
                            </div>
                            $content
                        </div>";

            if ($index === $last_unread_index) {
                $html .= "<div id='new-message-line' class='error'>Neue Nachrichten seit " . date("d.m.Y H:i", $row["date"]) . "</div>";
            }
        }

        if ($has_more) {
            $html .= "<button id='load-more-server-btn' 
                          data-on-click='loadMoreServerMsgs' 
                          style='margin: 10px auto; display: block;'>Ältere Berichte laden</button>";
        }

        return $html;
    }

    public static function render_message_template(array $data): string
    {
        $type = $data["template"] ?? $data["type"] ?? "text";

        switch ($type) {
            case "fortress_market_offer_expired":
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Festungs-Marktplatz",
                        "Ein Handelsangebot eurer Gildenfestung ist abgelaufen.",
                        0, 0,
                        "Die angebotenen Rohstoffe sowie die Einstellgebühr wurden zurückerstattet.",
                        "neutral",
                        $data["loot"] ?? []
                    ) . "</div>";

            case "fortress_trade_accepted":
                $b_tag = !empty($data["buyer_tag"]) ? "[" . e($data["buyer_tag"]) . "] " : "";
                $b_name = e($data["buyer_name"] ?? "eine Gildenfestung");
                $arr = convert_sec_to_str((int)($data["arrival_time"] ?? 0));
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Festungs-Handel angenommen",
                        "<b>$b_tag$b_name</b> hat euer Festungs-Angebot angenommen.",
                        0, 0,
                        "Die Karawane mit dem Erlös trifft in <b>$arr</b> in eurer Festung ein.",
                        "success",
                        $data["loot"] ?? []
                    ) . "</div>";

            case "fortress_resource_delivered":
                $fname = e($data["fortress_name"] ?? "Gildenfestung");
                $is_member = !empty($data["is_member_delivery"]);
                $main = $is_member
                    ? "Deine Rohstoff-Lieferung ist in eurer Gildenfestung <b>$fname</b> eingetroffen."
                    : "Eine Handels-Karawane ist in eurer Gildenfestung <b>$fname</b> eingetroffen.";
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Festungs-Warenlieferung",
                        $main,
                        0, 0,
                        "Die Rohstoffe wurden in das Festungslager eingelagert.",
                        "neutral",
                        $data["loot"] ?? []
                    ) . "</div>";

            case "battle_fortress":
                $role = $data["role"] ?? "attacker";
                $is_atk = ($role === "attacker");
                $is_shared = !empty($data["is_shared_view"]);
                $src_tag = !empty($data["attacker_guild_tag"]) ? "[" . e($data["attacker_guild_tag"]) . "] " : "";
                $tgt_tag = !empty($data["defender_guild_tag"]) ? "[" . e($data["defender_guild_tag"]) . "] " : "";
                $src_name = e($data["source_name"] ?? "Gildenfestung");
                $tgt_name = e($data["target_name"] ?? "Gildenfestung");
                $sx = (int)($data["source_x"] ?? 0);
                $sy = (int)($data["source_y"] ?? 0);
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $s_link = "<a href='map.php?startx=$sx&starty=$sy' data-on-click='mapJump' data-x='$sx' data-y='$sy'>$sx:$sy</a>";
                $t_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $wall_def = (int)($data["wall_defense"] ?? 0);
                $is_total_defeat = (($data["outcome"] ?? "") === "total_defeat");
                $left_wall = $is_atk ? 0 : $wall_def;
                $right_wall = ($is_atk && !$is_total_defeat) ? $wall_def : 0;

                $header = $is_atk
                    ? "Festungskampf: <b>$tgt_tag$tgt_name</b> ($t_link)"
                    : "Festungs-Verteidigung: <b>$tgt_tag$tgt_name</b> ($t_link)";
                $sub_hdr = "Angriff aus: <b>$src_tag$src_name</b> ($s_link)";
                $left_lbl = $is_atk
                    ? ($is_shared ? "Angreifer ($src_tag$src_name)" : "Eure Festungs-Armee")
                    : ($is_shared ? "Verteidiger ($tgt_tag$tgt_name)" : "Eure Verteidigung");
                $right_lbl = $is_atk ? "Verteidiger ($tgt_tag$tgt_name)" : "Angreifer ($src_tag$src_name)";
                $def_empty = ($is_atk && $is_total_defeat)
                    ? "<i>Keine Überlebenden – Verteidiger unbekannt.</i>"
                    : "<i>Keine Truppen stationiert.</i>";

                $html = "<div class='battle-report'>";
                $html .= "<div class='title-border'>$header</div>";
                $html .= "<div class='battle-report-troops-origin'>$sub_hdr</div>";
                $html .= BattleReportRenderer::render_vs_grid(
                    $data["atk_units"] ?? [],
                    $data["def_units"] ?? [],
                    $left_lbl,
                    $right_lbl,
                    $left_wall,
                    $right_wall,
                    $def_empty
                );

                $out = self::resolve_pvp_outcome($data["outcome"] ?? "repelled", $role);
                $html .= BattleReportRenderer::render_outcome_box(
                    $out["title"],
                    $out["main_text"],
                    (int)($data["wall_before"] ?? 0),
                    (int)($data["wall_after"] ?? 0),
                    $out["sub_text"] ?? "",
                    $out["type"] ?? "neutral"
                );

                if (!$is_shared && !empty($data["my_fortress_units"])) {
                    $html .= "<div class='battle-column' style='background: rgba(0, 123, 255, 0.15); border-color: #3498db;'>";
                    $html .= "<div class='report-section-title' style='border-color: #3498db;'>Deine beteiligten Festungs-Truppen</div>";
                    $html .= "<div style='display: flex; flex-wrap: wrap; gap: 8px; justify-content: center;'>";
                    foreach ($data["my_fortress_units"] as $u) {
                        $html .= BattleReportRenderer::render_unit_card($u);
                    }
                    $html .= "</div></div>";
                }

                if (!empty($data["loot"])) {
                    $l_title = $is_atk ? "Erbeutete Festungs-Ressourcen" : "Gestohlene Festungs-Ressourcen";
                    $html .= BattleReportRenderer::render_resource_box($data["loot"], $l_title, $is_atk ? "passed" : "error");
                }

                if (!empty($data["scout_intel"])) {
                    $html .= "<div class='battle-column'><div class='title-border'>Spionage:</div>" . BattleReportRenderer::render_scout_intel($data["scout_intel"]) . "</div>";
                }
                $html .= "</div>";
                return $html;

            case "fortress_spy_report":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $sx = (int)($data["source_x"] ?? 0);
                $sy = (int)($data["source_y"] ?? 0);
                $t_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $s_link = "<a href='map.php?startx=$sx&starty=$sy' data-on-click='mapJump' data-x='$sx' data-y='$sy'>$sx:$sy</a>";
                $tgt_tag = !empty($data["target_guild_tag"]) ? "[" . e($data["target_guild_tag"]) . "] " : "";
                $tgt_name = e($data["target_name"] ?? "Gildenfestung");
                $src_name = e($data["source_name"] ?? "Gildenfestung");

                $html = "<div class='battle-report'>";
                $html .= "<div class='title-border'>Festungs-Spionage: <b>$tgt_tag$tgt_name</b> ($t_link)</div>";
                $html .= "<div class='battle-report-troops-origin'>Späher aus: <b>$src_name</b> ($s_link)</div>";

                if (!empty($data["success"]) && !empty($data["intel"])) {
                    $html .= "<div class='battle-column'>" . BattleReportRenderer::render_scout_intel($data["intel"]) . "</div>";
                    $html .= BattleReportRenderer::render_own_scout_status((int)($data["atk_scouts"] ?? 0), (int)($data["atk_losses"] ?? 0), !empty($data["is_shared_view"]));
                } else {
                    $badge = "<div style='display: flex; justify-content: center; margin-top: 15px;'>" . BattleReportRenderer::render_unit_card("Festungs-Späher", (int)($data["atk_scouts"] ?? 0), (int)($data["atk_losses"] ?? 0), "icon_scout") . "</div>";
                    $html .= BattleReportRenderer::render_outcome_box("Spionage gescheitert", "Eure Späher wurden in <b>$tgt_tag$tgt_name</b> entdeckt und ausgeschaltet.$badge", 0, 0, "Kein Späher kehrte zurück.", "error");
                }

                $html .= "</div>";
                return $html;

            case "fortress_spy_detected":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $sx = (int)($data["source_x"] ?? 0);
                $sy = (int)($data["source_y"] ?? 0);
                $t_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $s_link = "<a href='map.php?startx=$sx&starty=$sy' data-on-click='mapJump' data-x='$sx' data-y='$sy'>$sx:$sy</a>";
                $src_tag = !empty($data["attacker_guild_tag"]) ? "[" . e($data["attacker_guild_tag"]) . "] " : "";
                $src_name = e($data["source_name"] ?? "Gegner");
                $tgt_name = e($data["target_name"] ?? "Gildenfestung");

                $badges = "<div style='display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; margin-top: 15px;'>";
                if ((int)($data["def_scouts"] ?? 0) > 0) {
                    $badges .= BattleReportRenderer::render_unit_card("Festungs-Späher", (int)$data["def_scouts"], (int)($data["def_losses"] ?? 0), "icon_scout");
                }
                $badges .= BattleReportRenderer::render_unit_card("Feindliche Späher", (int)($data["atk_scouts"] ?? 0), (int)($data["atk_losses"] ?? 0), "icon_scout");
                $badges .= "</div>";

                $all_el = !empty($data["all_eliminated"]);

                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Festungs-Wache: Späher entdeckt!",
                        "Späher von <b>$src_tag$src_name</b> ($s_link) wurden in eurer Festung <b>$tgt_name</b> ($t_link) ertappt.$badges",
                        0, 0,
                        $all_el ? "Alle feindlichen Späher wurden ausgeschaltet." : "Einigen Spähern gelang die Flucht.",
                        $all_el ? "success" : "neutral"
                    ) . "</div>";

            case "fortress_thief_report":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $sx = (int)($data["source_x"] ?? 0);
                $sy = (int)($data["source_y"] ?? 0);
                $t_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $s_link = "<a href='map.php?startx=$sx&starty=$sy' data-on-click='mapJump' data-x='$sx' data-y='$sy'>$sx:$sy</a>";
                $tgt_tag = !empty($data["target_guild_tag"]) ? "[" . e($data["target_guild_tag"]) . "] " : "";
                $tgt_name = e($data["target_name"] ?? "Gildenfestung");
                $src_name = e($data["source_name"] ?? "Gildenfestung");
                $loot = $data["loot"] ?? [];
                $loot_mapped = [
                    ResourceTypes::RESOURCE_TYPE_FOOD => (int)($loot["food"] ?? 0),
                    ResourceTypes::RESOURCE_TYPE_WOOD => (int)($loot["wood"] ?? 0),
                    ResourceTypes::RESOURCE_TYPE_STONE => (int)($loot["stone"] ?? 0),
                    ResourceTypes::RESOURCE_TYPE_GOLD => (int)($loot["gold"] ?? 0),
                ];
                $has_loot = array_sum($loot_mapped) > 0;

                $badges = "<div style='display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; margin-top: 15px;'>"
                    . BattleReportRenderer::render_unit_card([
                        "id" => Soldiers::SOLDIER_THIEF,
                        "name" => "Festungs-Diebe",
                        "initial" => (int)($data["atk_thieves"] ?? 0),
                        "losses" => (int)($data["thief_losses"] ?? 0)
                    ])
                    . "</div>";
                $html = "<div class='battle-report'><div class='title-border'>Festungs-Diebeszug: <b>$tgt_tag$tgt_name</b> ($t_link)</div><div class='battle-report-troops-origin'>Diebe aus: <b>$src_name</b> ($s_link)</div>";

                if (!empty($data["success"])) {
                    $main = ($has_loot
                            ? "Die Diebe sind in <b>$tgt_tag$tgt_name</b> eingedrungen und haben Festungs-Vorräte entwendet!"
                            : "In <b>$tgt_tag$tgt_name</b> wurden keine ungeschützten Vorräte gefunden.")
                        . ($has_loot ? BattleReportRenderer::render_resource_list($loot_mapped) : "") . $badges;
                    $html .= BattleReportRenderer::render_outcome_box($has_loot ? "Diebeszug erfolgreich" : "Keine Beute", $main, 0, 0, "Die Überlebenden kehren in eure Festung zurück.", $has_loot ? "success" : "neutral");
                } else {
                    $html .= BattleReportRenderer::render_outcome_box("Diebeszug gescheitert", "Alle Diebe wurden in <b>$tgt_tag$tgt_name</b> von feindlichen Spähern abgefangen.$badges", 0, 0, "Kein Dieb kehrte zurück.", "error");
                }

                return $html . "</div>";

            case "fortress_thief_detected":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $sx = (int)($data["source_x"] ?? 0);
                $sy = (int)($data["source_y"] ?? 0);
                $t_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $s_link = "<a href='map.php?startx=$sx&starty=$sy' data-on-click='mapJump' data-x='$sx' data-y='$sy'>$sx:$sy</a>";
                $src_tag = !empty($data["attacker_guild_tag"]) ? "[" . e($data["attacker_guild_tag"]) . "] " : "";
                $src_name = e($data["source_name"] ?? "Gegner");
                $tgt_name = e($data["target_name"] ?? "Gildenfestung");
                $loot = $data["loot"] ?? [];
                $loot_mapped = [
                    ResourceTypes::RESOURCE_TYPE_FOOD => (int)($loot["food"] ?? 0),
                    ResourceTypes::RESOURCE_TYPE_WOOD => (int)($loot["wood"] ?? 0),
                    ResourceTypes::RESOURCE_TYPE_STONE => (int)($loot["stone"] ?? 0),
                    ResourceTypes::RESOURCE_TYPE_GOLD => (int)($loot["gold"] ?? 0),
                ];
                $has_loot = array_sum($loot_mapped) > 0;

                $badges = "<div style='display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; margin-top: 15px;'>";
                if ((int)($data["def_scouts"] ?? 0) > 0) {
                    $badges .= BattleReportRenderer::render_unit_card([
                        "id" => Soldiers::SOLDIER_SCOUT,
                        "name" => "Festungs-Späher",
                        "initial" => (int)$data["def_scouts"],
                        "losses" => (int)($data["def_losses"] ?? 0)
                    ]);
                }

                $badges .= BattleReportRenderer::render_unit_card([
                    "id" => Soldiers::SOLDIER_THIEF,
                    "name" => "Feindliche Diebe",
                    "initial" => (int)($data["atk_thieves"] ?? 0),
                    "losses" => (int)($data["thief_losses"] ?? 0)
                ]);
                $badges .= "</div>";

                $all_el = !empty($data["all_eliminated"]);

                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Festungs-Nachtwache: Diebe!",
                        "Diebe von <b>$src_tag$src_name</b> ($s_link) sind in eure Festung <b>$tgt_name</b> ($t_link) eingedrungen."
                        . ($has_loot ? BattleReportRenderer::render_resource_list($loot_mapped, true) : "") . $badges,
                        0, 0,
                        $all_el ? "Eure Späher konnten alle Diebe ausschalten!" : "Einige Diebe konnten entkommen.",
                        $all_el ? "success" : ($has_loot ? "error" : "neutral")
                    ) . "</div>";

            case "fortress_target_destroyed_return":
                $tgt_name = e($data["target_name"] ?? "Zielfestung");
                $src_name = e($data["source_name"] ?? "Eure Festung");
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Ziel-Festung abgerissen – Truppen kehren um",
                        "Die gegnerische Gildenfestung <b>$tgt_name</b> ($c_link) wurde abgerissen. Eure Truppen haben sofort umgedreht und marschieren zurück nach <b>$src_name</b>."
                    ) . "</div>";

            case "fortress_march_return_former_member":
                $fname = e($data["fortress_name"] ?? "Gildenfestung");
                $tx = (int)($data["x"] ?? 0);
                $ty = (int)($data["y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $travel = convert_sec_to_str((int)($data["travel_time"] ?? 0));

                $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; justify-content: center;'>";
                foreach (($data["units"] ?? []) as $u) {
                    $units_html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                }
                $units_html .= "</div>";

                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Festungs-Truppen auf dem Heimweg",
                        "Deine überlebenden Truppen aus dem Festungs-Feldzug von <b>$fname</b> ($c_link) kehren direkt in dein Königreich zurück.$units_html",
                        0, 0, "Ankunft in $travel.", "support"
                    ) . "</div>";

            case "fortress_placed":
                $name = e($data["name"] ?? "Gildenfestung");
                $by = e($data["by"] ?? "Die Gildenführung");
                $tx = (int)($data["x"] ?? 0);
                $ty = (int)($data["y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Festungs-Baustelle errichtet!",
                        "<b>$by</b> hat die Baustelle für <b>$name</b> bei $c_link platziert.<br>Entsendet nun Truppen zur Baustelle, um den Bau voranzutreiben!",
                        0, 0,
                        "Je stärker die entsandten Truppen, desto schneller wird die Festung fertiggestellt.",
                        "success"
                    ) . "</div>";

            case "fortress_completed":
                $name = e($data["name"] ?? "Gildenfestung");
                $tx = (int)($data["x"] ?? 0);
                $ty = (int)($data["y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Gildenfestung fertiggestellt!",
                        "Der Bau von <b>$name</b> ($c_link) wurde erfolgreich abgeschlossen!<br>Alle beteiligten Truppen verbleiben vorerst als Garnison in der Festung.",
                        0, 0,
                        "Leader und Ratgeber können nun Gebäude, Forschungen und Truppen im Gilden-Tab verwalten.",
                        "success"
                    ) . "</div>";

            case "fortress_arrival_result":
                $status = $data["status"] ?? "arrived";
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $fname = e($data["fortress_name"] ?? "Gildenfestung");

                if ($status === "not_found" || $status === "no_alliance") {
                    $reason = ($status === "not_found")
                        ? "Die Gildenfestung bei $c_link existiert nicht mehr."
                        : "Da du nicht mehr Mitglied der entsprechenden Gilde bist, wurde deinen Truppen der Zutritt bei $c_link verwehrt.";
                    return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                            "Stationierung abgebrochen", $reason, 0, 0, "Deine Truppen befinden sich auf dem Heimweg.", "error"
                        ) . "</div>";
                }

                if ($status === "full") {
                    $max_cap = (int)($data["max_capacity"] ?? FORTRESS_MAX_TROOPS_BASE);
                    $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin-top: 15px; justify-content: center;'>";
                    foreach (($data["units"] ?? []) as $u) {
                        $units_html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                    }

                    $units_html .= "</div>";
                    return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                            "Gildenfestung voll",
                            "Die Garnison von <b>$fname</b> ($c_link) hat ihr Limit von <b>" . fnum($max_cap, true) . " Einheiten</b> erreicht.$units_html",
                            0, 0, "Deine Truppen treten den Rückmarsch an.", "error"
                        ) . "</div>";
                }

                if ($status === "partial") {
                    $st_html = "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin: 10px 0; justify-content: center;'>";
                    foreach (($data["stationed_units"] ?? []) as $u) {
                        $st_html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                    }

                    $st_html .= "</div>";
                    $ret_html = "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin: 10px 0; justify-content: center;'>";
                    foreach (($data["returned_units"] ?? []) as $u) {
                        $ret_html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                    }

                    $ret_html .= "</div>";
                    return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                            "Gildenfestung teilweise belegt",
                            "Ein Teil deiner Truppen wurde in <b>$fname</b> ($c_link) stationiert. Die übrigen Einheiten kehren um.
                                    <div class='report-section-title' style='margin-top: 12px;'>Stationiert</div>$st_html
                                    <div class='report-section-title' style='margin-top: 12px;'>Rückkehrend</div>$ret_html"
                        ) . "</div>";
                }

                $is_built = !empty($data["is_built"]);
                $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin-top: 15px; justify-content: center;'>";
                foreach (($data["units"] ?? []) as $u) {
                    $units_html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                }
                $units_html .= "</div>";

                $main = $is_built
                    ? "Deine Truppen sind in <b>$fname</b> ($c_link) eingetroffen und stehen nun in der Festungs-Garnison.$units_html"
                    : "Deine Truppen haben die Baustelle von <b>$fname</b> ($c_link) erreicht und unterstützen nun den Aufbau!$units_html";
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        $is_built ? "In Festung stationiert" : "Festungsbau unterstützt",
                        $main, 0, 0, "Du kannst deine Truppen jederzeit im Gilden-Tab „Festung“ zurückrufen.", "success"
                    ) . "</div>";

            case "fortress_troops_kicked":
                $fname = e($data["fortress_name"] ?? "Gildenfestung");
                $by = e($data["kicked_by"] ?? "Die Gildenführung");
                $tx = (int)($data["x"] ?? 0);
                $ty = (int)($data["y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";

                $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin-top: 15px; justify-content: center;'>";
                foreach (($data["units"] ?? []) as $u) {
                    $units_html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                }
                $units_html .= "</div>";

                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Truppen aus Festung entlassen",
                        "<b>$by</b> hat deine stationierten Truppen aus <b>$fname</b> ($c_link) entlassen.$units_html",
                        0, 0, "Deine Einheiten befinden sich auf dem Heimweg zu ihren jeweiligen Ursprungskönigreichen.", "support"
                    ) . "</div>";

            case "fortress_cancelled":
                $fname = e($data["name"] ?? "Gildenfestung");
                $by = e($data["by"] ?? "Die Gildenführung");
                $tx = (int)($data["x"] ?? 0);
                $ty = (int)($data["y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $refund = $data["refund"] ?? [];
                $refund_mapped = [
                    ResourceTypes::RESOURCE_TYPE_COAL => (int)($refund["coal"] ?? 0),
                    ResourceTypes::RESOURCE_TYPE_IRON => (int)($refund["iron"] ?? 0),
                    ResourceTypes::RESOURCE_TYPE_SAPPHIRE => (int)($refund["sapphire"] ?? 0),
                    ResourceTypes::RESOURCE_TYPE_DIAMOND => (int)($refund["diamond"] ?? 0),
                ];
                $refund_html = BattleReportRenderer::render_resource_list($refund_mapped);
                $main = "<b>$by</b> hat den Bau von <b>$fname</b> ($c_link) abgebrochen." . ($refund_html !== "" ? "<br><br>Erstattete Spezialerze:$refund_html" : "");
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Festungsbau abgebrochen",
                        $main,
                        0,
                        0,
                        "Alle stationierten und anmarschierenden Truppen befinden sich auf dem Heimweg.",
                        "error"
                    ) . "</div>";

            case "fortress_demolished":
                $fname = e($data["name"] ?? "Gildenfestung");
                $by = e($data["by"] ?? "Der Gilden-Leader");
                $tx = (int)($data["x"] ?? 0);
                $ty = (int)($data["y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Gildenfestung abgerissen",
                        "<b>$by</b> hat die Gildenfestung <b>$fname</b> ($c_link) abgerissen.",
                        0,
                        0,
                        "Alle stationierten Spieler-Truppen befinden sich auf dem Rückmarsch in ihre Königreiche.",
                        "error"
                    ) . "</div>";

            case "fortress_destroyed_early_return":
                $fname = e($data["fortress_name"] ?? "Gildenfestung");
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $home_name = e($data["home_name"] ?? "dein Königreich");
                $mode = $data["mode"] ?? "demolish";
                $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin-top: 15px; justify-content: center;'>";
                foreach (($data["units"] ?? []) as $u) {
                    $units_html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                }
                $units_html .= "</div>";
                $reason_text = ($mode === "cancel")
                    ? "Der Bau von <b>$fname</b> ($c_link) wurde abgebrochen."
                    : "Die Gildenfestung <b>$fname</b> ($c_link) existiert nicht mehr.";
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Festung entfernt – Vorzeitige Rückkehr",
                        "$reason_text Deine Truppen aus <b>$home_name</b> haben sofort umgedreht.$units_html",
                        0,
                        0,
                        "Deine Einheiten kehren ohne Verzögerung in ihre Garnison zurück."
                    ) . "</div>";

            case "advent_gift_collected":
                $day = (int)($data["day"] ?? 1);
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $home_name = e($data["home_name"] ?? "Königreich");
                $coins = (int)($data["coins"] ?? $day);
                $res = $data["resources"] ?? [];
                $troops = $data["troops"] ?? [];

                $main_text = "Dein Bote hat das <b>Advents-Geschenk von Tag $day</b> bei $c_link erfolgreich geborgen!";

                $loot_display = [
                    ResourceTypes::RESOURCE_TYPE_COINS => $coins,
                    ResourceTypes::RESOURCE_TYPE_FOOD => $res[ResourceTypes::RESOURCE_TYPE_FOOD] ?? 0,
                    ResourceTypes::RESOURCE_TYPE_WOOD => $res[ResourceTypes::RESOURCE_TYPE_WOOD] ?? 0,
                    ResourceTypes::RESOURCE_TYPE_STONE => $res[ResourceTypes::RESOURCE_TYPE_STONE] ?? 0,
                    ResourceTypes::RESOURCE_TYPE_GOLD => $res[ResourceTypes::RESOURCE_TYPE_GOLD] ?? 0,
                ];

                if (!empty($troops)) {
                    $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; justify-content: center;'>";
                    foreach ($troops as $t) {
                        $units_html .= BattleReportRenderer::render_unit_card($t, 0, 0, "", true);
                    }
                    $units_html .= "</div>";
                    $main_text .= $units_html . self::render_redirected_units_note($data["redirected_units"] ?? []);
                }

                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "🎁 Advents-Geschenk geborgen",
                        $main_text,
                        0, 0,
                        "Die Rohstoffe und Münzen befinden sich mit deinem Boten auf dem Rückmarsch nach $home_name.",
                        "success",
                        $loot_display
                    ) . "</div>";

            case "arena_season_reward":
                $rank = (int)($data["rank"] ?? 1);
                $elo = (int)($data["elo"] ?? 1000);
                $loot = $data["loot"] ?? [];

                $main_text = "Die Arena-Saison wurde offiziell beendet!<br><br>";
                $main_text .= "Du hast die Saison auf <b>Rang $rank</b> mit <b>$elo ELO</b> abgeschlossen.";

                if (!empty($loot)) {
                    $main_text .= "<br><br><b>Deine verdiente Saison-Beute:</b>";
                    $main_text .= BattleReportRenderer::render_resource_list($loot);
                }

                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "🏆 Arena Saison-Abschluss",
                        $main_text,
                        0, 0,
                        "Die Rohstoffe wurden deinem Königreich gutgeschrieben und dein ELO wurde für die nächste Saison angepasst.",
                        "success"
                    ) . "</div>";

            case "arena_season_started":
                $month = e($data["month_name"] ?? "diesem Monat");
                $main_text = "Die Pforten der Arena haben sich wieder geöffnet!<br><br>"
                    . "Die <b>Saison für $month</b> ist gestartet. Alle Wertungen und Helden wurden zurückgesetzt. "
                    . "Formiere deine Verteidigungsmacht, trainiere deinen Champion und kämpfe um Ruhm, ELO-Punkte und Saison-Prämien!";

                $sub_text = "
                <div style='margin-top: 10px; text-align: center;'>
                    <button type='button' data-on-click='navigate' data-url='arena.php' style='padding: 6px 20px;'>
                        Zur Arena
                    </button>
                </div>";

                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "⚔️ Neue Arena-Saison gestartet!", $main_text, 0, 0, $sub_text, "success"
                    ) . "</div>";

            case "achievement_unlocked":
                $ach_name = e($data["name"] ?? "Errungenschaft");
                $ach_title = e($data["title"] ?? "Titel");
                $ach_desc = e($data["description"] ?? "");
                $coins = (int)($data["reward_coins"] ?? 0);

                $coin_text = ($coins > 0) ? get_resource_icon(ResourceTypes::RESOURCE_TYPE_COINS) . " <b>+$coins</b><br><br>
                Gehe zu <a href='achievements.php'>Errungenschaften</a>, um deine Belohnung zu beanspruchen!" : "";

                $main_text = "Du hast eine neue <b>Errungenschaft</b> gemeistert:";
                $main_text .= "<div style='margin: 15px; text-align: center;'><b>„{$ach_name}“</b><br><small style='opacity: 0.8;'>$ach_desc</small></div>";
                $main_text .= "Neuer Titel freigeschaltet: <b class='passed'>&bdquo;$ach_title&ldquo;</b><br>Belohnung: $coin_text";
                $sub_text = "Du kannst deinen neuen Titel in den <a href='settings.php'>Einstellungen</a> aktivieren.";
                $wrapped_title = "🏆 Errungenschaft freigeschaltet!";

                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box($wrapped_title, $main_text, 0, 0, $sub_text, "success"
                    ) . "</div>";

            case "guild_project_started":
                $tech = e($data["tech"] ?? "Projekt");
                $by = e($data["by"] ?? "Jemand");
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Neues Gilden-Projekt",
                        "Ein neues Ziel wurde ausgerufen: <b>$tech</b>.<br>Alle Mitglieder sind aufgerufen, Rohstoffe beizusteuern!",
                        0, 0, "Veranlasst durch: $by"
                    ) . "</div>";

            case "guild_research_started":
                $tech = e($data["tech"] ?? "Forschung");
                $lvl = (int)($data["level"] ?? 1);
                $by = e($data["by"] ?? "Jemand");
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Gildenforschung gestartet",
                        "Die Ressourcen für <b>$tech (Stufe $lvl)</b> wurden vollständig gesammelt. Die Forschung hat begonnen!",
                        0, 0, "Finaler Beitrag durch: $by", "success"
                    ) . "</div>";

            case "guild_project_cancelled":
                $by = e($data["by"] ?? "Jemand");
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Projekt abgebrochen",
                        "Das aktuelle Gilden-Projekt wurde von <b>$by</b> abgebrochen.",
                        0, 0, "", "error"
                    ) . "</div>";

            case "guild_new_member":
                $name = e($data["name"] ?? "Ein Mitglied");
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Neues Gilden-Mitglied",
                        "<b>$name</b> ist der Gilde soeben beigetreten.",
                        0, 0, "", "success"
                    ) . "</div>";

            case "guild_research_completed":
                $tech = e($data["tech"] ?? "Forschung");
                $lvl = (int)($data["level"] ?? 1);
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Gildenforschung abgeschlossen",
                        "Die Forschung <b>$tech</b> wurde erfolgreich auf <b>Stufe $lvl</b> verbessert!",
                        0, 0, "", "success"
                    ) . "</div>";

            case "guild_member_left":
                $name = e($data["name"] ?? "Ein Mitglied");
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Gilden-Austritt",
                        "<b>$name</b> hat die Gilde verlassen.",
                        0, 0, "", "error"
                    ) . "</div>";

            case "guild_settings_updated":
                $by = e($data["by"] ?? "Die Gildenführung");
                $changes = e($data["changes"] ?? "Allgemein");

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Gilden-Update",
                        "Die Gilden-Einstellungen <i>$changes</i> wurden durch <b>$by</b> aktualisiert."
                    ) .
                    "</div>";

            case "home_kingdom_lost":
                $old_name = e($data["old_k_name"] ?? "Unbekannt");
                $main_name = e($data["main_k_name"] ?? "Hauptstadt");
                $delay_seconds = (int)($data["delay_seconds"] ?? CONQUERED_HOME_REDIRECT_DELAY);
                $delay_str = convert_sec_to_str($delay_seconds);
                $main_text = "Während deine Truppen auf dem Rückmarsch waren, wurde dein Königreich <b>$old_name</b> von einem Feind erobert!<br><br>
                              Deine Einheiten haben den Befehl erhalten, sofort zu deinem Haupt-Königreich <b>$main_name</b> abzudrehen.";

                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Heimat-Königreich verloren!",
                        $main_text,
                        0,
                        0,
                        "Durch das neue Ziel verzögert sich die Ankunft um $delay_str.",
                        "error"
                    ) . "</div>";

            case "troop_return":
                $target_x = (int)($data["target_x"] ?? 0);
                $target_y = (int)($data["target_y"] ?? 0);
                $target_name = e($data["target_name"] ?? "Unbekannt");
                $home_name = e($data["home_name"] ?? "Königreich");

                $c_link = "<a href='map.php?startx=$target_x&starty=$target_y' data-on-click='mapJump' data-x='$target_x' data-y='$target_y'>$target_x:$target_y</a>";

                $loot = $data["loot"] ?? [];
                $units = $data["units"] ?? [];

                $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 10px; margin-top: 15px; justify-content: center;'>";
                foreach ($units as $t) {
                    $units_html .= BattleReportRenderer::render_unit_card($t);
                }
                $units_html .= "</div>";

                $main_text = "Deine Truppen sind vom Feldzug zu <b>$target_name</b> ($c_link) zurückgekehrt. ";
                $main_text .= !empty($loot) ? "Die Heimkehrer haben wertvolle Beute im Gepäck!" : "Die Soldaten beziehen wieder ihre Quartiere.";
                $main_text .= BattleReportRenderer::render_resource_list($loot);
                $main_text .= $units_html;

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box("Truppenrückkehr - $home_name", $main_text) .
                    "</div>";

            case "battle_monster":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $hx = (int)($data["home_x"] ?? 0);
                $hy = (int)($data["home_y"] ?? 0);
                $home_name = e($data["home_name"] ?? "Königreich");
                $camp_lvl = (int)($data["camp_level"] ?? 1);

                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $h_link = "<a href='map.php?startx=$hx&starty=$hy' data-on-click='mapJump' data-x='$hx' data-y='$hy'>$hx:$hy</a>";

                $html = "<div class='battle-report'>";
                $html .= "<div class='title-border'>Kampfbericht: Monstercamp ($c_link)</div>";
                $html .= "<div class='battle-report-troops-origin'>Truppen aus: <b>$home_name</b> ($h_link)</div>";
                $atk_side_label = !empty($data["is_shared_view"]) ? "Angreifer" : "Deine Truppen";
                $html .= BattleReportRenderer::render_vs_grid($data["atk_units"] ?? [], $data["def_units"] ?? [], $atk_side_label, "Monsterhorde (Lv $camp_lvl)");

                $out = $data["outcome"] ?? "defeat";
                if (!is_array($out)) {
                    $out = match ($out) {
                        "victory" => ["title" => "Sieg!", "text" => "Das Camp wurde gesäubert.", "sub" => "Deine Truppen bringen die Beute nach Hause!", "style" => "success"],
                        "pyrrhic_victory" => ["title" => "Sieg!", "text" => "Das Camp wurde gesäubert.", "sub" => "Alle Truppen fielen im Kampf. Die Beute ging verloren!", "style" => "success"],
                        "flawless" => ["title" => "Erfolgreiches Gefecht", "text" => "Wir haben die Reihen der Monster gelichtet!", "sub" => "Angriff ohne eigene Verluste. Wir ziehen uns taktisch zurück.", "style" => "success"],
                        "tactical_retreat" => ["title" => "Taktischer Rückzug", "text" => "Die Monsterhorde wurde geschwächt.", "sub" => "Wir konnten das Camp nicht vollständig säubern.", "style" => "neutral"],
                        "hard_resistance" => ["title" => "Harter Widerstand", "text" => "Die Monster waren diesmal zu stark!", "sub" => "Unsere Truppen mussten fliehen.", "style" => "error"],
                        "total_defeat" => ["title" => "Niederlage", "text" => "Deine Armee wurde vollständig vernichtet!", "sub" => "Kein einziger Soldat kehrte lebend zurück.", "style" => "error"],
                        default => ["title" => "Pattsituation", "text" => "Keine Seite konnte die Oberhand gewinnen.", "sub" => "Wir ziehen uns zurück.", "style" => "neutral"]
                    };
                }

                $html .= BattleReportRenderer::render_outcome_box(
                    $out["title"] ?? "Kampfausgang",
                    $out["text"] ?? "",
                    0, 0,
                    $out["sub"] ?? "",
                    $out["style"] ?? "neutral",
                    $data["loot"] ?? []
                );
                $html .= "</div>";
                return $html;

            case "battle_ruin":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $kname = e($data["ruin_name"] ?? "Vergessenes Reich");
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";

                $html = "<div class='battle-report'>";
                $html .= "<div class='title-border'>Schlacht um die Ruinen von $kname ($c_link)</div>";
                $atk_side_label = !empty($data["is_shared_view"]) ? "Angreifer" : "Deine Truppen";
                $html .= BattleReportRenderer::render_vs_grid($data["atk_units"] ?? [], $data["def_units"] ?? [], $atk_side_label, "Besatzer der Ruine");

                $out = $data["outcome"] ?? "defeat";
                if (!is_array($out)) {
                    $out = match ($out) {
                        "victory" => ["title" => "Sieg!", "text" => "Die Ruinen wurden erfolgreich erstürmt.", "sub" => "Die Schätze wurden geborgen!", "style" => "success"],
                        "pyrrhic_victory" => ["title" => "Sieg!", "text" => "Die Ruinen wurden erstürmt.", "sub" => "Deine Truppen fielen. Die Beute ging verloren!", "style" => "success"],
                        default => ["title" => "Rückzug", "text" => "Die Verteidiger leisteten zu starken Widerstand.", "sub" => "Unsere Truppen mussten sich zurückziehen.", "style" => "error"]
                    };
                }

                $html .= BattleReportRenderer::render_outcome_box(
                    $out["title"] ?? "Kampfausgang",
                    $out["text"] ?? "",
                    0, 0,
                    $out["sub"] ?? "",
                    $out["style"] ?? "neutral",
                    $data["loot"] ?? []
                );
                $html .= "</div>";
                return $html;

            case "plunder":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $home_name = e($data["home_name"] ?? "Königreich");
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";

                $raiders_sent = (int)($data["raiders_sent"] ?? 0);
                $raiders_lost = (int)($data["raiders_lost"] ?? 0);
                $loot = $data["loot"] ?? [];
                $was_emptied = !empty($data["was_emptied"]);
                $is_success = ($raiders_sent > $raiders_lost);

                $html = "<div class='battle-report'>";

                if ($is_success) {
                    $main_text = "Unsere Räuber haben ein verlassenes Lager ($c_link) überfallen und Ressourcen erbeutet:";
                    $main_text .= BattleReportRenderer::render_resource_list($loot);
                    if ($was_emptied) {
                        $main_text .= "<br><b>Das Lager wurde komplett geleert.</b>";
                    }
                    $report_title = "Erfolgreiche Plünderung - $home_name";
                    $sub_text = "Die Überlebenden treten mit der Beute den Rückweg an.";
                    $report_type = "normal";
                } else {
                    $main_text = "Unsere Räuber haben ein verlassenes Lager ($c_link) überfallen, wurden aber im Hinterhalt von Dieben überwältigt!";
                    $report_title = "Plünderung gescheitert - $home_name";
                    $sub_text = "Niemand kehrte lebend zurück, die Beute ging verloren!";
                    $report_type = "error";
                }

                $main_text .= "<div style='display: flex; flex-wrap: wrap; gap: 10px; margin-top: 15px; justify-content: center;'>";
                $main_text .= BattleReportRenderer::render_unit_card("Räuber", $raiders_sent, $raiders_lost, "icon_robber");
                $main_text .= "</div>";

                if ($raiders_lost > 0) {
                    $main_text .= "<div style='margin-top: 10px; color: #ff4d4d; font-size: 0.9em;'>";
                    $main_text .= "⚠️ <b>Verluste:</b> $raiders_lost Räuber wurden bei Kämpfen mit im Hinterhalt lauernden Dieben getötet.";
                    $main_text .= "</div>";
                }

                $html .= BattleReportRenderer::render_outcome_box($report_title, $main_text, 0, 0, $sub_text, $report_type);
                $html .= "</div>";
                return $html;

            case "plunder_already_empty":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = ($tx > 0 && $ty > 0)
                    ? "(<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>)"
                    : "";
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Plünderung fehlgeschlagen",
                        "Deine Truppen finden nur ein bereits geplündertes Lager $c_link vor.",
                        0, 0,
                        "Jemand war schneller! Die Truppen kehren um.",
                    ) . "</div>";

            case "plunder_no_raiders":
                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Keine Räuber",
                        "Ohne spezialisierte Räuber können wir diese massiven Vorräte nicht abtransportieren.",
                        0, 0,
                        "Die Truppen kehren unverrichteter Dinge um.",
                    ) .
                    "</div>";

            case "camp_cleared":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";

                if (!empty($data["is_spy"])) {
                    return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                            "Spionage zwecklos",
                            "Unsere Späher berichten, dass das Camp bei ($c_link) bereits aufgelöst wurde.",
                            0, 0,
                            "Es gibt hier nichts mehr zu sehen. Die Späher kehren heim."
                        ) . "</div>";
                }
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Camp bereits gesäubert",
                        "Deine Truppen sind eingetroffen ($c_link), aber das Monstercamp wurde bereits vernichtet.",
                        0, 0,
                        "Die Soldaten treten unverrichteter Dinge den Rückweg an."
                    ) . "</div>";

            case "ruin_decayed":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Ruine verfallen",
                        "Die Ruinen bei ($tx:$ty) sind endgültig zerfallen. Deine Truppen kehren um."
                    ) . "</div>";

            case "settle_result":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $field_name = e($data["field_name"] ?? "Unbekannt");
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $loc = "$c_link <b>($field_name)</b>";

                $status = $data["status"] ?? "error";

                if ($status === "success") {
                    $kname = e($data["founded_name"] ?? "Neues Reich");
                    $main = "<b>Erfolg!</b> Unsere Siedler haben bei $loc fruchtbares Land erschlossen.";
                    $sub = "Das neue Königreich <b>$kname</b> wurde erfolgreich gegründet und steht nun unter deinem Banner. Die restlichen Truppen kehren heim.";

                    return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box("Neues Dorf gegründet", $main, 0, 0, $sub, "success") . "</div>";
                } else if ($status === "failed_roll") {
                    $chance = (int)($data["chance"] ?? 30);
                    $main = "Die Gründung bei $loc ist fehlgeschlagen.";
                    $sub = "Die Siedler konnten sich nicht auf einen Standort einigen. Bei einer Erfolgschance von $chance% haben sie aufgegeben und kehren um.";

                    return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box("Expedition gescheitert", $main, 0, 0, $sub, "error") . "</div>";
                } else if ($status === "blocked") {
                    return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                            "Gründung abgebrochen",
                            "Bei der Ankunft bei $loc mussten unsere Siedler feststellen, dass das Land nicht mehr frei ist.",
                            0, 0,
                            "In der Zwischenzeit hat sich dort etwas anderes niedergelassen. Die Truppen kehren um.",
                            "error"
                        ) . "</div>";
                } else if ($status === "limit_reached") {
                    return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                            "Gründung untersagt",
                            "Deine Siedler sind bei $loc bereit, das Banner zu hissen, aber deine Verwaltung meldet: <b>Limit erreicht!</b>",
                            0, 0,
                            "Das Imperium kann derzeit keine weiteren Königreiche verwalten. Die Truppen kehren um.",
                            "error"
                        ) . "</div>";
                } else if ($status === "creation_error") {
                    return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                            "Gründungsfehler",
                            "Obwohl das Land ideal schien, verhinderte ein Fehler den Bau.",
                            0, 0,
                            "Kontaktiere bitte den Support.",
                            "error"
                        ) . "</div>";
                } else {
                    return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                            "Keine Siedler",
                            "Hier bei $loc kann eine Siedlung errichtet werden.",
                            0, 0,
                            "Du hast zwar Truppen geschickt, aber keinen <b>Gründungskarren</b>. Ohne Siedler können wir dieses Land nicht beanspruchen.",
                        ) . "</div>";
                }

            case "trade_delivery":
                $kname = e($data["target_name"] ?? "Königreich");
                $main_text = "Eine Karawane ist in deinem Königreich <b>$kname</b> eingetroffen.";
                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box("Warenlieferung", $main_text, 0, 0, "Die Vorräte wurden in die Lager eingelagert.", "neutral", $data["loot"] ?? []) .
                    "</div>";

            case "battle_pvp":
                $role = $data["role"] ?? "attacker";
                $is_attacker = ($role === "attacker");
                $is_supporter = ($role === "supporter");
                $is_shared = !empty($data["is_shared_view"]);

                $wall_def = (int)($data["wall_defense"] ?? 0);
                $is_total_atk_defeat = (($data["outcome"] ?? "") === "total_defeat");
                $left_wall_def = $is_attacker ? 0 : $wall_def;
                $right_wall_def = ($is_attacker && !$is_total_atk_defeat) ? $wall_def : 0;

                $opponent_name = e($data["opponent_name"] ?? "Gegner");
                $opp_x = (int)($data["opp_x"] ?? 0);
                $opp_y = (int)($data["opp_y"] ?? 0);
                $my_x = (int)($data["my_x"] ?? 0);
                $my_y = (int)($data["my_y"] ?? 0);

                $opp_link = "<a href='map.php?startx=$opp_x&starty=$opp_y' data-on-click='mapJump' data-x='$opp_x' data-y='$opp_y'>$opp_x:$opp_y</a>";
                $my_link = "<a href='map.php?startx=$my_x&starty=$my_y' data-on-click='mapJump' data-x='$my_x' data-y='$my_y'>$my_x:$my_y</a>";
                $my_kname = e($data["my_kname"] ?? "Königreich");
                $opponent_kname = e($data["opponent_kname"] ?? "Königreich");

                $atk_name = e($data["attacker_name"] ?? ($is_attacker ? "Angreifer" : $opponent_name));
                $def_name = e($data["defender_name"] ?? ($is_attacker ? $opponent_name : "Verteidiger"));

                if ($is_shared) {
                    $header_title = "Kampfbericht: <b>$atk_name</b> vs. <b>$def_name</b>";

                    if ($is_attacker) {
                        $sub_title = "Schlachtfeld: <b>$opponent_kname</b> ($opp_link)";
                        $atk_label = "Angreifer: $atk_name";
                        $def_label = "Verteidiger: $def_name";
                    } else {
                        $sub_title = "Schlachtfeld: <b>$my_kname</b> ($my_link)";
                        $atk_label = "Verteidiger: $def_name";
                        $def_label = "Angreifer: $atk_name";
                    }
                } else {
                    if ($is_attacker) {
                        $header_title = "Kampfbericht: <b>$opponent_name</b> – <i>$opponent_kname</i> ($opp_link)";
                        $sub_title = "Truppen aus: <b>$my_kname</b> ($my_link)";
                        $atk_label = "Deine Truppen";
                        $def_label = "Verteidiger";
                    } else if ($is_supporter) {
                        $header_title = "Unterstützungskampf: <b>$my_kname</b> ($my_link)";
                        $sub_title = "Angriff von: <b>$opponent_name</b> - <b>$opponent_kname</b> ($opp_link)";
                        $atk_label = "Gesamte Verteidigung";
                        $def_label = "Angreifer: $opponent_name";
                    } else {
                        $header_title = "Angriff von: <b>$opponent_name</b> - <i>$opponent_kname</i> ($opp_link)";
                        $sub_title = "Verteidigung von: <b>$my_kname</b> ($my_link)";
                        $atk_label = "Deine Verteidigung";
                        $def_label = "Angreifer";
                    }
                }

                $def_empty_msg = ($is_attacker && $is_total_atk_defeat)
                    ? "<i>Wir haben keine Überlebenden – Verteidiger unbekannt.</i>"
                    : "<i>Keine Truppen stationiert.</i>";

                $html = "<div class='battle-report'>";
                $html .= "<div class='title-border'>$header_title</div>";
                $html .= "<div class='battle-report-troops-origin'>$sub_title</div>";
                $html .= BattleReportRenderer::render_vs_grid(
                    $data["atk_units"] ?? [],
                    $data["def_units"] ?? [],
                    $atk_label,
                    $def_label,
                    $left_wall_def,
                    $right_wall_def,
                    $def_empty_msg
                );

                if ($is_shared) {
                    $raw_outcome = $data["outcome"] ?? "repelled";
                    if ($raw_outcome === "victory") {
                        $out = [
                            "title" => "Sieg für Angreifer ($atk_name)",
                            "main_text" => "Die Truppen von <b>$atk_name</b> haben die Verteidigung durchbrochen.",
                            "sub_text" => "",
                            "type" => "neutral"
                        ];
                    } else if ($raw_outcome === "total_defeat") {
                        $out = [
                            "title" => "Sieg für Verteidiger ($def_name)",
                            "main_text" => "Die Truppen von <b>$atk_name</b> wurden vollständig vernichtet.",
                            "sub_text" => "",
                            "type" => "neutral"
                        ];
                    } else if ($raw_outcome === "unhindered") {
                        $out = [
                            "title" => "Ungehinderter Vorstoß ($atk_name)",
                            "main_text" => "Es waren keine Truppen zur Gegenwehr anwesend.",
                            "sub_text" => "",
                            "type" => "neutral"
                        ];
                    } else if ($raw_outcome === "mutual_annihilation") {
                        $out = [
                            "title" => "Gegenseitige Vernichtung",
                            "main_text" => "Sowohl die Truppen von <b>$atk_name</b> als auch die Verteidiger von <b>$def_name</b> wurden restlos vernichtet.",
                            "sub_text" => "",
                            "type" => "neutral"
                        ];
                    } else {
                        $out = [
                            "title" => "Sieg für Verteidiger ($def_name)",
                            "main_text" => "Die Truppen von <b>$def_name</b> haben dem Angriff standgehalten.",
                            "sub_text" => "",
                            "type" => "neutral"
                        ];
                    }
                } else {
                    $out = self::resolve_pvp_outcome($data["outcome"] ?? "repelled", $role);
                }

                $html .= BattleReportRenderer::render_outcome_box(
                    $out["title"],
                    $out["main_text"],
                    (int)($data["wall_before"] ?? 0),
                    (int)($data["wall_after"] ?? 0),
                    $out["sub_text"] ?? "",
                    $out["type"] ?? "neutral"
                );

                if ($is_supporter && !$is_shared && !empty($data["my_support_units"])) {
                    $html .= "<div class='battle-column' style='background: rgba(0, 123, 255, 0.15); border-color: #3498db;'>";
                    $html .= "<div class='report-section-title' style='border-color: #3498db;'>Deine eingesetzten Hilfstruppen</div>";
                    $html .= "<div style='display: flex; flex-wrap: wrap; gap: 8px; justify-content: center;'>";

                    foreach ($data["my_support_units"] as $u) {
                        $html .= BattleReportRenderer::render_unit_card($u);
                    }

                    $html .= "</div></div>";
                }

                if (!$is_attacker && !$is_supporter && !empty($data["support_summary"])) {
                    $html .= "<div class='battle-column' style='background: rgba(0, 123, 255, 0.15); border-color: #3498db;'>";
                    $html .= "<div class='report-section-title'>Gilden-Unterstützung</div>";

                    foreach ($data["support_summary"] as $s_entry) {
                        $html .= "<div class='battle-supporter-name'>Unterstützung von <b>" . e($s_entry["username"]) . "</b>:</div>";
                        $html .= "<div style='display: flex; flex-wrap: wrap; gap: 6px; justify-content: flex-start;'>";

                        foreach ($s_entry["units"] as $u) {
                            $html .= BattleReportRenderer::render_unit_card($u);
                        }

                        $html .= "</div>";
                    }

                    $html .= "</div>";
                }

                if (!empty($data["conquest"])) {
                    if ($is_shared) {
                        $cq_raw = $data["conquest"];

                        if ($cq_raw === "conquered_attacker" || $cq_raw === "conquered_defender" || $cq_raw === "conquered_defender_wiped") {
                            $html .= BattleReportRenderer::render_outcome_box(
                                "Königreich erobert",
                                "Das Königreich wurde erfolgreich von <b>$atk_name</b> eingenommen."
                            );
                        } else if ($cq_raw === "failed_attacker") {
                            $html .= BattleReportRenderer::render_outcome_box(
                                "Eroberungsversuch gescheitert",
                                "Der Versuch von <b>$atk_name</b>, das Königreich einzunehmen, schlug fehl."
                            );
                        }
                    } else {
                        $cq = self::resolve_conquest_data($data["conquest"]);

                        if ($cq) {
                            $html .= BattleReportRenderer::render_outcome_box(
                                $cq["title"],
                                $cq["main_text"],
                                0, 0,
                                $cq["sub_text"] ?? "",
                                $cq["type"]
                            );
                        }
                    }
                }

                if (!empty($data["loot"])) {
                    $loot_title = $is_shared ? "Erbeutete Ressourcen ($atk_name)" : ($is_attacker ? "Erbeutete Ressourcen" : "Gestohlene Ressourcen");
                    $color = $is_shared ? "passed" : ($is_attacker ? "passed" : "error");
                    $html .= BattleReportRenderer::render_resource_box($data["loot"], $loot_title, $color);
                }

                if (!empty($data["scout_intel"])) {
                    $html .= "<div class='battle-column'>";
                    $html .= "<div class='title-border'>Spionage:</div>";
                    $html .= BattleReportRenderer::render_scout_intel($data["scout_intel"]);
                    $html .= "</div>";
                }

                $html .= "</div>";
                return $html;

            case "thief_aborted_guild":
                $opp_name = e($data["opponent_name"] ?? "Ein Mitspieler");
                $kname = e($data["target_kname"] ?? "Königreich");
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Diebeszug abgebrochen: Verbündetes Königreich",
                        "Deine Diebe erreichten <b>$kname</b> ($c_link). Da das Königreich mittlerweile von deinem Gildenmitglied <b>$opp_name</b> gehalten wird, wurde der Diebeszug abgebrochen.",
                        0,
                        0,
                        "Deine Diebe treten unverzüglich den Rückmarsch an."
                    ) . "</div>";

            case "thief_aborted_protection":
                $reason = $data["reason"] ?? "noob";
                $kname = e($data["target_kname"] ?? "Königreich");
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";

                $title = ($reason === "new_kingdom") ? "Diebeszug abgebrochen: Gründungsschutz" : "Diebeszug abgebrochen: Noob-Schutz";
                $main = ($reason === "new_kingdom")
                    ? "Das Ziel-Königreich <b>$kname</b> ($c_link) steht noch unter Gründungsschutz!"
                    : "Der Besitzer von <b>$kname</b> ($c_link) steht unter Noob-Schutz!";
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        $title,
                        $main,
                        0,
                        0,
                        "Deine Diebe kehren unverrichteter Dinge um.",
                        "error"
                    ) . "</div>";

            case "thief_report":
                $is_shared = !empty($data["is_shared_view"]);
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $hx = (int)($data["home_x"] ?? 0);
                $hy = (int)($data["home_y"] ?? 0);
                $target_kname = e($data["target_kname"] ?? "Unbekannt");
                $opp_name = e($data["opp_name"] ?? "Gegner");
                $atk_name = e($data["attacker_name"] ?? "Angreifer");
                $home_kname = e($data["home_kname"] ?? "Königreich");
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $h_link = "<a href='map.php?startx=$hx&starty=$hy' data-on-click='mapJump' data-x='$hx' data-y='$hy'>$hx:$hy</a>";
                $atk_thieves = (int)($data["atk_thieves"] ?? 0);
                $thief_losses = (int)($data["thief_losses"] ?? 0);
                $def_scouts = (int)($data["def_scouts"] ?? 0);
                $def_losses = (int)($data["def_losses"] ?? 0);
                $loot = $data["loot"] ?? [];

                $html = "<div class='battle-report'>";
                $html .= "<div class='title-border'>Diebeszug: <b>$opp_name</b> – <i>$target_kname</i> ($c_link)</div>";
                $html .= "<div class='battle-report-troops-origin'>Diebe aus: <b>$home_kname</b> ($h_link)</div>";

                $badges_html = "<div style='display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; margin-top: 15px;'>";
                $badges_html .= BattleReportRenderer::render_unit_card([
                    "id" => Soldiers::SOLDIER_THIEF,
                    "name" => $is_shared ? "Diebe ($atk_name)" : "Deine Diebe",
                    "initial" => $atk_thieves,
                    "losses" => $thief_losses
                ]);
                if ($def_scouts > 0 && ($thief_losses > 0 || $def_losses > 0)) {
                    $badges_html .= BattleReportRenderer::render_unit_card([
                        "id" => Soldiers::SOLDIER_SCOUT,
                        "name" => "Wach-Späher",
                        "initial" => $def_scouts,
                        "losses" => $def_losses
                    ]);
                }
                $badges_html .= "</div>";

                if (!empty($data["success"])) {
                    $loot_mapped = [
                        ResourceTypes::RESOURCE_TYPE_FOOD => (int)($loot["food"] ?? $loot[ResourceTypes::RESOURCE_TYPE_FOOD] ?? 0),
                        ResourceTypes::RESOURCE_TYPE_WOOD => (int)($loot["wood"] ?? $loot[ResourceTypes::RESOURCE_TYPE_WOOD] ?? 0),
                        ResourceTypes::RESOURCE_TYPE_STONE => (int)($loot["stone"] ?? $loot[ResourceTypes::RESOURCE_TYPE_STONE] ?? 0),
                        ResourceTypes::RESOURCE_TYPE_GOLD => (int)($loot["gold"] ?? $loot[ResourceTypes::RESOURCE_TYPE_GOLD] ?? 0),
                    ];
                    $has_loot = array_sum($loot_mapped) > 0;

                    $main_text = $has_loot
                        ? "Die Diebe sind an der Garnison vorbei in <b>$target_kname</b> eingedrungen und haben Rohstoffe entwendet!"
                        : "Die Diebe sind in <b>$target_kname</b> eingedrungen, konnten jedoch keine ungeschützten Vorräte finden.";
                    $sub_text = ($thief_losses > 0)
                        ? "Feindliche Späher konnten $thief_losses Diebe im Schattenkampf abfangen."
                        : "Alle Diebe kehren unversehrt mit ihrer Beute zurück.";

                    $loot_html = $has_loot ? BattleReportRenderer::render_resource_list($loot_mapped) : "";

                    $html .= BattleReportRenderer::render_outcome_box(
                        $has_loot ? "Diebeszug erfolgreich" : "Keine ungeschützte Beute",
                        $main_text . $loot_html . $badges_html,
                        0,
                        0,
                        $sub_text,
                        $has_loot ? "success" : "neutral"
                    );
                } else {
                    $main_text = "Die Diebe wurden im Königreich <b>$target_kname</b> von den Spähern von <b>$opp_name</b> entdeckt und restlos ausgeschaltet." . $badges_html;
                    $html .= BattleReportRenderer::render_outcome_box(
                        "Diebeszug gescheitert",
                        $main_text,
                        0,
                        0,
                        "Kein einziger Dieb kehrte lebend zurück.",
                        "error"
                    );
                }
                $html .= "</div>";
                return $html;

            case "thief_detected":
                $is_shared = !empty($data["is_shared_view"]);
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $hx = (int)($data["home_x"] ?? 0);
                $hy = (int)($data["home_y"] ?? 0);
                $attacker = e($data["attacker_name"] ?? "Gegner");
                $home_kname = e($data["home_kname"] ?? "Unbekannt");
                $target_kname = e($data["target_kname"] ?? "Königreich");
                $def_scouts = (int)($data["def_scouts"] ?? 0);
                $def_losses = (int)($data["def_losses"] ?? 0);
                $atk_thieves = (int)($data["atk_thieves"] ?? 0);
                $thief_losses = (int)($data["thief_losses"] ?? 0);
                $all_eliminated = !empty($data["all_eliminated"]);
                $loot = $data["loot"] ?? [];

                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $h_link = "<a href='map.php?startx=$hx&starty=$hy' data-on-click='mapJump' data-x='$hx' data-y='$hy'>$hx:$hy</a>";

                $badges_html = "<div style='display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; margin-top: 15px;'>";
                if ($def_scouts > 0) {
                    $badges_html .= BattleReportRenderer::render_unit_card([
                        "id" => Soldiers::SOLDIER_SCOUT,
                        "name" => $is_shared ? "Verteidigende Späher" : "Deine Späher",
                        "initial" => $def_scouts,
                        "losses" => $def_losses
                    ]);
                }
                $badges_html .= BattleReportRenderer::render_unit_card([
                    "id" => Soldiers::SOLDIER_THIEF,
                    "name" => "Feindliche Diebe",
                    "initial" => $atk_thieves,
                    "losses" => $thief_losses
                ]);
                $badges_html .= "</div>";

                $loot_mapped = [
                    ResourceTypes::RESOURCE_TYPE_FOOD => (int)($loot["food"] ?? $loot[ResourceTypes::RESOURCE_TYPE_FOOD] ?? 0),
                    ResourceTypes::RESOURCE_TYPE_WOOD => (int)($loot["wood"] ?? $loot[ResourceTypes::RESOURCE_TYPE_WOOD] ?? 0),
                    ResourceTypes::RESOURCE_TYPE_STONE => (int)($loot["stone"] ?? $loot[ResourceTypes::RESOURCE_TYPE_STONE] ?? 0),
                    ResourceTypes::RESOURCE_TYPE_GOLD => (int)($loot["gold"] ?? $loot[ResourceTypes::RESOURCE_TYPE_GOLD] ?? 0),
                ];
                $has_loot = array_sum($loot_mapped) > 0;
                $stolen_html = $has_loot ? BattleReportRenderer::render_resource_list($loot_mapped, true) : "";

                $def_main = "Diebe von <b>$attacker</b> aus <b>$home_kname</b> ($h_link) sind in das Königreich <b>$target_kname</b> ($c_link) geschlichen."
                    . $stolen_html . $badges_html;

                $def_sub = $all_eliminated
                    ? "Die wachsamen Späher konnten alle feindlichen Diebe abfangen und ausschalten!"
                    : (($def_scouts > 0) ? "Einigen Dieben gelang trotz Gegenwehr der Späher die Flucht." : "Da keine Späher stationiert waren, konnten die Diebe ungehindert plündern.");
                $def_box_type = $all_eliminated ? "success" : ($has_loot ? "error" : "neutral");

                $html = "<div class='battle-report'>";
                $html .= BattleReportRenderer::render_outcome_box("Nachtwache: Diebe entdeckt!", $def_main, 0, 0, $def_sub, $def_box_type);
                $html .= "</div>";
                return $html;

            case "spy_report":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $hx = (int)($data["home_x"] ?? 0);
                $hy = (int)($data["home_y"] ?? 0);
                $target_kname = e($data["target_kname"] ?? "Unbekannt");
                $opp_name = e($data["opp_name"] ?? "Gegner");
                $home_kname = e($data["home_kname"] ?? "Königreich");
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $h_link = "<a href='map.php?startx=$hx&starty=$hy' data-on-click='mapJump' data-x='$hx' data-y='$hy'>$hx:$hy</a>";
                $atk_scouts = (int)($data["atk_scouts"] ?? 0);
                $atk_losses = (int)($data["atk_losses"] ?? 0);

                $html = "<div class='battle-report'>";
                $html .= "<div class='title-border'>Spionage: <b>$opp_name</b> – <i>$target_kname</i> ($c_link)</div>";
                $html .= "<div class='battle-report-troops-origin'>Späher aus: <b>$home_kname</b> ($h_link)</div>";

                if (!empty($data["success"]) && !empty($data["intel"])) {
                    $html .= "<div class='battle-column'>";
                    $html .= BattleReportRenderer::render_scout_intel($data["intel"]);
                    $html .= "</div>";
                    $html .= BattleReportRenderer::render_own_scout_status($atk_scouts, $atk_losses, !empty($data["is_shared_view"]));
                } else {
                    $badge = "<div style='display: flex; justify-content: center; margin-top: 15px;'>" .
                        BattleReportRenderer::render_unit_card(!empty($data["is_shared_view"]) ? "Späher" : "Deine Späher", $atk_scouts, $atk_losses, "icon_scout") .
                        "</div>";

                    $main_text = "Unsere Späher wurden im Königreich <b>$target_kname</b> von <b>$opp_name</b> entdeckt und abgefangen." . $badge;
                    $html .= BattleReportRenderer::render_outcome_box(
                        "Spionage gescheitert",
                        $main_text,
                        0, 0,
                        "Kein einziger Späher kehrte lebend zurück.",
                        "error"
                    );
                }

                $html .= "</div>";
                return $html;

            case "spy_detected":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $hx = (int)($data["home_x"] ?? 0);
                $hy = (int)($data["home_y"] ?? 0);
                $attacker = e($data["attacker_name"] ?? "Gegner");
                $home_kname = e($data["home_kname"] ?? "Unbekannt");
                $target_kname = e($data["target_kname"] ?? "Königreich");
                $def_scouts = (int)($data["def_scouts"] ?? 0);
                $def_losses = (int)($data["def_losses"] ?? 0);
                $atk_scouts = (int)($data["atk_scouts"] ?? 0);
                $atk_losses = (int)($data["atk_losses"] ?? 0);
                $all_eliminated = !empty($data["all_eliminated"]);

                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $h_link = "<a href='map.php?startx=$hx&starty=$hy' data-on-click='mapJump' data-x='$hx' data-y='$hy'>$hx:$hy</a>";

                $badges_html = "";
                if ($def_scouts > 0) {
                    $badges_html = "<div style='display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; margin-top: 15px;'>";
                    $badges_html .= BattleReportRenderer::render_unit_card("Deine Späher", $def_scouts, $def_losses, "icon_scout");

                    if ($atk_scouts > 0) {
                        $badges_html .= BattleReportRenderer::render_unit_card("Gegnerische Späher", $atk_scouts, $atk_losses, "icon_scout");
                    }

                    $badges_html .= "</div>";
                }

                $def_main = "Späher von <b>$attacker</b> aus <b>$home_kname</b> ($h_link) wurden dabei ertappt, wie sie unser Königreich <b>$target_kname</b> ($c_link) ausspionierten." . $badges_html;

                $def_sub = $all_eliminated
                    ? "Unsere Wachen konnten alle feindlichen Spione eliminieren."
                    : "Einigen feindlichen Spionen gelang leider die Flucht mit Informationen.";

                $def_box_type = $all_eliminated ? "success" : "neutral";

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Grenzwache: Eindringlinge!",
                        $def_main,
                        0, 0,
                        $def_sub,
                        $def_box_type
                    ) .
                    "</div>";

            case "resource_tile_depleted_early_return":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $home_name = e($data["home_name"] ?? "Königreich");

                $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin-top: 15px; justify-content: center;'>";
                foreach (($data["units"] ?? []) as $u) {
                    $units_html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                }
                $units_html .= "</div>";

                $main_text = "Das <b>Vorratslager</b> bei $c_link wurde bereits vollständig geplündert oder ist verfallen. 
                                Deine Truppen aus <b>$home_name</b> haben sofort umgedreht und befinden sich auf dem Rückmarsch.$units_html";
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Vorratslager erschöpft – Vorzeitige Rückkehr",
                        $main_text,
                        0, 0,
                        "Deine Einheiten kehren ohne Verzögerung in ihr Königreich zurück."
                    ) . "</div>";

            case "station_target_conquered_early_return":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $target_name = e($data["target_name"] ?? "Königreich");
                $home_name = e($data["home_name"] ?? "Königreich");

                $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin-top: 15px; justify-content: center;'>";
                foreach (($data["units"] ?? []) as $u) {
                    $units_html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                }
                $units_html .= "</div>";

                $main_text = "Dein Ziel-Königreich <b>$target_name</b> ($c_link) wurde vom Feind erobert! Deine zur Stationierung entsandten Truppen 
                                aus <b>$home_name</b> haben sofort auf freiem Feld umgedreht und befinden sich auf dem Rückmarsch.$units_html";
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        "Ziel erobert – Vorzeitige Rückkehr",
                        $main_text,
                        0,
                        0,
                        "Deine Einheiten kehren ohne Verzögerung in ihre Garnison zurück.",
                        "error"
                    ) . "</div>";

            case "spy_resource_tile":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $hx = (int)($data["home_x"] ?? 0);
                $hy = (int)($data["home_y"] ?? 0);
                $home_name = e($data["home_name"] ?? "Königreich");
                $atk_scouts = (int)($data["atk_scouts"] ?? 0);
                $losses = (int)($data["losses"] ?? 0);
                $is_success = !empty($data["success"]);

                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $h_link = "<a href='map.php?startx=$hx&starty=$hy' data-on-click='mapJump' data-x='$hx' data-y='$hy'>$hx:$hy</a>";

                $html = "<div class='battle-report'>";
                $html .= "<div class='title-border'>Spionage: Vorratslager ($c_link)</div>";
                $html .= "<div class='battle-report-troops-origin'>Späher aus: <b>$home_name</b> ($h_link)</div>";
                $html .= "<div class='battle-column'>";

                if ($is_success) {
                    $html .= "<div class='report-section-title'>Gefundene Vorräte</div>";
                    $html .= BattleReportRenderer::render_scout_resource_bar($data["resources"] ?? []);

                    if ($losses > 0) {
                        $html .= BattleReportRenderer::render_outcome_box(
                            "Erfolg!",
                            "Ein Späher verunglückte bei der Mission, aber die anderen konnten die Vorräte schätzen.",
                            0, 0, "", "success"
                        );
                    }
                } else {
                    $html .= BattleReportRenderer::render_outcome_box(
                        "Totalverlust",
                        "Dein Späher ist auf dem Weg zum Lager spurlos verschwunden. Wir haben keine Informationen erhalten.",
                        0, 0, "", "error"
                    );
                }

                $html .= BattleReportRenderer::render_own_scout_status($atk_scouts, $losses, !empty($data["is_shared_view"]));
                $html .= "</div></div>";
                return $html;

            case "spy_monster_camp":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $hx = (int)($data["home_x"] ?? 0);
                $hy = (int)($data["home_y"] ?? 0);
                $home_name = e($data["home_name"] ?? "Königreich");
                $camp_lvl = (int)($data["camp_level"] ?? 1);
                $atk_scouts = (int)($data["atk_scouts"] ?? 0);
                $losses = (int)($data["losses"] ?? 0);
                $is_success = !empty($data["success"]);

                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $h_link = "<a href='map.php?startx=$hx&starty=$hy' data-on-click='mapJump' data-x='$hx' data-y='$hy'>$hx:$hy</a>";

                $html = "<div class='battle-report'>";
                $html .= "<div class='title-border'>Spionage: Monstercamp ($c_link)</div>";
                $html .= "<div class='battle-report-troops-origin'>Späher aus: <b>$home_name</b> ($h_link)</div>";
                $html .= "<div class='battle-column'>";

                if ($is_success) {
                    $html .= "<div class='report-section-title'>Gesichtete Kreaturen (Stufe $camp_lvl)</div>";
                    $html .= "<div style='display: flex; flex-wrap: wrap; gap: 5px; margin-bottom: 15px; justify-content: center;'>";

                    $sim_data = [];
                    foreach (($data["monsters"] ?? []) as $u) {
                        $sim_data[$u["id"]] = $u["count"];
                        $html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                    }
                    $html .= "</div>";

                    if (!empty($sim_data)) {
                        $encoded = urlencode(json_encode($sim_data));
                        $html .= "<div style='text-align: center;'>
                            <a href='warsim.php?import_monsters=$encoded'>
                                <button type='button'>⚔️ Werte in War Simulator übertragen</button>
                            </a>
                        </div>";
                    }

                    $est = $data["est_loot"] ?? [];
                    $html .= "<div class='report-section-title' style='margin-top: 10px;'>Geschätzte Beute</div>";
                    $html .= "<div style='background: rgba(0,0,0,0.3); padding: 10px; border-radius: 5px; text-align: left;'>";
                    $html .= "<b>Münzen:</b> " . ($est["coins_min"] ?? 0) . " bis " . ($est["coins_max"] ?? 0) . " " . get_resource_icon(ResourceTypes::RESOURCE_TYPE_COINS) . "<br>";
                    $html .= "<b>Nahrung/Gold:</b> " . fnum($est["food_gold_min"] ?? 0) . " bis " . fnum($est["food_gold_max"] ?? 0) . "<br>";
                    $html .= "<b>Holz/Stein:</b> " . fnum($est["wood_stone_min"] ?? 0) . " bis " . fnum($est["wood_stone_max"] ?? 0) . "<br>";
                    $html .= "<div style='margin-top: 5px; font-size: 13px; opacity: 0.8;'><i>Hinweis: Nahrung und Gold sind garantiert. Holz und Stein generieren zu " . MONSTER_CAMP_RES_CHANCE . "%.</i></div>";
                    $html .= "</div>";
                } else {
                    $html .= BattleReportRenderer::render_outcome_box(
                        "Mission gescheitert!",
                        "Keiner der Späher kehrte aus dem Camp zurück.",
                        0, 0,
                        "",
                        "error"
                    );
                }

                $html .= BattleReportRenderer::render_own_scout_status($atk_scouts, $losses, !empty($data["is_shared_view"]));
                $html .= "</div></div>";
                return $html;

            case "spy_aborted_guild":
                $opp_name = e($data["opponent_name"] ?? "Ein Mitspieler");
                $kname = e($data["target_kname"] ?? "Königreich");
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";

                $title = "Spionage abgebrochen: Verbündetes Königreich";
                $main = "Deine Späher erreichten <b>$kname</b> ($c_link). Da das Königreich mittlerweile von deinem Gildenmitglied <b>$opp_name</b> gehalten wird, wurde die Spionage abgebrochen.";
                $sub = "Deine Späher treten unverzüglich den Rückmarsch an.";
                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box($title, $main, 0, 0, $sub) . "</div>";

            case "spy_mine":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $hx = (int)($data["home_x"] ?? 0);
                $hy = (int)($data["home_y"] ?? 0);
                $home_name = e($data["home_name"] ?? "Königreich");
                $mine_lvl = (int)($data["mine_level"] ?? 1);
                $atk_scouts = (int)($data["atk_scouts"] ?? 0);
                $losses = (int)($data["losses"] ?? 0);
                $is_success = !empty($data["success"]);

                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $h_link = "<a href='map.php?startx=$hx&starty=$hy' data-on-click='mapJump' data-x='$hx' data-y='$hy'>$hx:$hy</a>";

                $html = "<div class='battle-report'>";
                $html .= "<div class='title-border'>Spionage: Erzmine (Stufe $mine_lvl) ($c_link)</div>";
                $html .= "<div class='battle-report-troops-origin'>Späher aus: <b>$home_name</b> ($h_link)</div>";
                $html .= "<div class='battle-column'>";

                if ($is_success) {
                    $res_std = $data["res_standard"] ?? [];
                    $html .= "<div class='report-section-title'>Verbleibende Rohstoffe</div>";
                    if (array_sum($res_std) > 0) {
                        $html .= BattleReportRenderer::render_scout_resource_bar($res_std);
                    } else {
                        $html .= "<div style='text-align: center; padding: 5px; opacity: 0.8;'><i>Keine Rohstoffe mehr vorhanden.</i></div>";
                    }

                    $res_spec = $data["res_special"] ?? [];
                    $html .= "<div class='report-section-title' style='margin-top: 15px;'>Spezial-Erze (für Gilden-Schatzkammer)</div>";
                    if (array_sum($res_spec) > 0) {
                        $html .= BattleReportRenderer::render_scout_resource_bar($res_spec);
                    } else {
                        $html .= "<div style='text-align: center; padding: 5px; opacity: 0.8;'><i>Keine Spezial-Erze mehr vorhanden.</i></div>";
                    }

                    $html .= "<div class='report-section-title' style='margin-top: 15px;'>Stationierte Truppen</div>";
                    $defenders = $data["defenders"] ?? [];
                    if (!empty($defenders)) {
                        $occupiers = array_map('e', $data["occupiers"] ?? []);
                        $html .= "<div style='text-align: center; margin-bottom: 8px; font-size: 13px; color: var(--link-color);'>Besetzt durch: <b>" . implode(", ", $occupiers) . "</b></div>";
                        $html .= "<div style='display: flex; flex-wrap: wrap; gap: 5px; justify-content: center;'>";

                        foreach ($defenders as $d) {
                            $html .= BattleReportRenderer::render_unit_card($d, 0, 0, "", true);
                        }

                        $html .= "</div>";
                    } else {
                        $html .= "<div style='text-align: center; opacity: 0.8; margin-bottom: 8px;'><i>Die Mine ist aktuell unbesetzt.</i></div>";
                    }

                    if ($losses > 0) {
                        $html .= "<div style='margin-top: 10px; color: #ff4d4d; font-size: 0.9em; text-align: center;'>";
                        $html .= "⚠️ <b>Verluste:</b> $losses Späher wurden von der Minen-Besatzung entdeckt und ausgeschaltet.";
                        $html .= "</div>";
                    }
                } else {
                    $html .= BattleReportRenderer::render_outcome_box(
                        "Spionage gescheitert",
                        "Deine Späher wurden bei der Erzmine ($c_link) von der Besatzung entdeckt und vollständig ausgelöscht!",
                        0, 0,
                        "Es konnten keine Informationen beschafft werden.",
                        "error"
                    );
                }

                $html .= BattleReportRenderer::render_own_scout_status($atk_scouts, $losses, !empty($data["is_shared_view"]));
                $html .= "</div></div>";
                return $html;

            case "mine_depleted":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Erzmine erschöpft",
                        "Deine Truppen sind bei den Koordinaten ($c_link) eingetroffen, aber die Erzmine existiert nicht mehr oder wurde bereits vollständig abgebaut.",
                        0, 0,
                        "Deine Einheiten haben unverrichteter Dinge den Rückmarsch angetreten."
                    ) . "</div>";

            case "mine_depleted_early_return":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $home_name = e($data["home_name"] ?? "Königreich");
                $units = $data["units"] ?? [];

                $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin-top: 15px; justify-content: center;'>";
                foreach ($units as $u) {
                    $units_html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                }
                $units_html .= "</div>";

                $main_text = "Die <b>Erzmine</b> bei $c_link wurde vollständig erschöpft und existiert nicht mehr.
                             Deine Truppen aus <b>$home_name</b> haben sofort auf freiem Feld umgedreht und befinden sich auf dem Rückmarsch.$units_html";

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Mine erschöpft – Vorzeitige Rückkehr",
                        $main_text,
                        0, 0,
                        "Deine Einheiten kehren ohne Verzögerung in ihre Garnison zurück."
                    ) .
                    "</div>";

            case "spy_mine_detected":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $attacker = e($data["attacker_name"] ?? "Gegner");
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Späher abgewehrt",
                        "Feindliche Späher von <b>$attacker</b> haben unsere Schürfer in der Mine bei $c_link beobachtet, wurden aber entdeckt.",
                        0, 0,
                        "Unsere Truppen schürfen wachsam weiter."
                    ) .
                    "</div>";

            case "spy_ruin":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $losses = (int)($data["losses"] ?? 0);
                $kname = e($data["ruin_name"] ?? "Vergessenes Reich");
                $atk_scouts = (int)($data["atk_scouts"] ?? 0);
                $is_success = array_key_exists("success", $data) ? !empty($data["success"]) : ($atk_scouts > $losses);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";

                $html = "<div class='battle-report'><div class='battle-column'>";
                $html .= "<div class='title-border'>Kundschafterbericht: Ruinen von $kname ($c_link)</div>";

                if ($is_success) {
                    $html .= "<div class='report-section-title'>Gelagerte Schätze</div>";
                    $html .= BattleReportRenderer::render_scout_resource_bar($data["resources"] ?? []);
                    $html .= "<div class='report-section-title' style='margin-top: 15px;'>Gesichtete Besatzer</div>";
                    $html .= "<div style='display: flex; flex-wrap: wrap; gap: 5px; justify-content: center; margin-top: 10px;'>";

                    $sim_data = [];
                    foreach (($data["monsters"] ?? []) as $u) {
                        $sim_data[$u["id"]] = (int)$u["count"];
                        $html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                    }

                    $html .= "</div>";

                    if (!empty($sim_data)) {
                        $encoded = urlencode(json_encode($sim_data));
                        $html .= "<div style='text-align: center; margin: 15px 0;'>
                            <a href='warsim.php?import_monsters=$encoded'>
                                <button type='button'>⚔️ Werte in War Simulator übertragen</button>
                            </a>
                        </div>";
                    }
                } else {
                    $html .= BattleReportRenderer::render_outcome_box(
                        "Mission gescheitert!",
                        "Keiner der Späher kehrte aus den Ruinen zurück.",
                        0, 0, "", "error"
                    );
                }

                $html .= BattleReportRenderer::render_own_scout_status($atk_scouts, $losses, !empty($data["is_shared_view"]));
                $html .= "</div></div>";
                return $html;

            case "support_turned_back":
                $reason = $data["reason"] ?? "target_lost";
                $target = e($data["target_name"] ?? "Königreich");

                [$title_reason, $main_reason] = match ($reason) {
                    "no_alliance" => ["Kein Bündnis", "Da ihr nicht mehr in derselben Gilde seid, wurde deinen Truppen der Einlass in <b>$target</b> verwehrt."],
                    "storage_full" => ["Lager voll", "Das Unterstützungslager in <b>$target</b> ist bereits voll belegt."],
                    default => ["Ziel unbekannt", "Das Ziel-Königreich <b>$target</b> existiert nicht mehr."]
                };

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Hilfsaktion fehlgeschlagen: $title_reason",
                        $main_reason,
                        0, 0,
                        "Deine Truppen haben sofort den Rückmarsch angetreten.",
                        "error"
                    ) . "</div>";

            case "support_arrival":
                $role = $data["role"] ?? "recipient";
                $is_recipient = ($role === "recipient");

                $sender = e($data["sender_name"] ?? "Verbündeter");
                $recipient = e($data["recipient_name"] ?? "Herrscher");
                $target = e($data["target_name"] ?? "Königreich");
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";

                $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; margin-top: 15px;'>";
                foreach (($data["units"] ?? []) as $t) {
                    $units_html .= BattleReportRenderer::render_unit_card($t, 0, 0, "", true);
                }
                $units_html .= "</div>";

                if ($is_recipient) {
                    $title = "Gilden-Unterstützung erhalten";
                    $main = "Die Truppen von <b>$sender</b> sind in <b>$target</b> ($c_link) eingetroffen. $units_html";
                    $sub = "Sie schützen ab sofort dein Königreich.";
                } else {
                    $title = "Unterstützung angekommen";
                    $main = "Deine Truppen haben <b>$target</b> ($c_link) von <b>$recipient</b> erreicht und die Stellung bezogen. $units_html";
                    $sub = "Du kannst sie jederzeit über deine Kaserne zurückrufen.";
                }

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box($title, $main, 0, 0, $sub, "support") .
                    "</div>";

            case "support_recalled":
                $action_type = $data["action_type"] ?? "withdrawn";
                $owner = e($data["owner_name"] ?? "Besitzer");
                $host = e($data["host_name"] ?? "Gastgeber");
                $target = e($data["target_name"] ?? "Königreich");

                $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; margin-top: 15px;'>";
                foreach (($data["units"] ?? []) as $t) {
                    $units_html .= BattleReportRenderer::render_unit_card($t, 0, 0, "", true);
                }
                $units_html .= "</div>";

                if ($action_type === "withdrawn") {
                    $title = "Unterstützung beendet";
                    $main = "Der Spieler <b>$owner</b> hat seine Truppen aus deinem Königreich <b>$target</b> abgezogen.$units_html";
                    $sub = "Die Einheiten haben den Rückmarsch angetreten.";
                } else {
                    $title = "Unterstützung entlassen";
                    $main = "Der Spieler <b>$host</b> hat deine Truppen aus seinem Königreich <b>$target</b> entlassen.$units_html";
                    $sub = "Deine Einheiten befinden sich nun auf dem Heimweg.";
                }

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box($title, $main, 0, 0, $sub, "support") .
                    "</div>";

            case "support_orphaned":
                $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; margin-top: 15px;'>";
                foreach (($data["units"] ?? []) as $t) {
                    $units_html .= BattleReportRenderer::render_unit_card($t, 0, 0, "", true);
                }
                $units_html .= "</div>";

                $main = "Das befreundete Königreich existiert nicht mehr. Deine Truppen sind sofort in deine Kaserne zurückgekehrt!$units_html";

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Unterstützung zurückgekehrt",
                        $main,
                        0, 0,
                        "Die Soldaten stehen dir ab sofort wieder zur Verfügung.",
                        "support"
                    ) .
                    "</div>";

            case "reinforce_self":
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $target_name = e($data["target_name"] ?? "Königreich");
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";

                $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 10px; margin-top: 15px; justify-content: center;'>";
                foreach (($data["units"] ?? []) as $u) {
                    $units_html .= "<div style='flex: 0 1 fit-content;'>" . BattleReportRenderer::render_unit_card($u, 0, 0, "", true) . "</div>";
                }
                $units_html .= "</div>";

                $main_text = "Deine Truppen sind erfolgreich bei deinem Königreich <b>$target_name</b> ($c_link) angekommen." . $units_html;

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Verstärkung angekommen",
                        $main_text,
                        0, 0,
                        "Die Soldaten stehen ab sofort zur Verteidigung bereit.",
                        "success"
                    ) .
                    "</div>";

            case "trade_accepted":
                $buyer_name = e($data["buyer_name"] ?? "Ein Spieler");
                $buyer_kname = e($data["buyer_kname"] ?? "seinem Königreich");
                $arrival_str = convert_sec_to_str((int)($data["arrival_time"] ?? 0));
                $cost = $data["cost"] ?? [];

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Handelsangebot angenommen",
                        "Der Spieler <b>$buyer_name</b> hat deine Warenlieferung aus $buyer_kname akzeptiert.",
                        0, 0,
                        "Deine Karawane bringt den Erlös in <b>$arrival_str</b> zurück.",
                        "neutral",
                        $cost
                    ) .
                    "</div>";

            case "market_offer_expired":
                $fee = (int)($data["listing_fee"] ?? 1);
                $loot = $data["loot"] ?? [];

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Marktplatz-Info",
                        "Ein Handelsangebot ist abgelaufen.",
                        0, 0,
                        "Die Ressourcen wurden sicher in dein Lager zurückgebracht und die Einstellgebühr von $fee " . ($fee === 1 ? "Münze" : "Münzen") . " wurde deinem Konto erstattet.",
                        "neutral",
                        $loot
                    ) .
                    "</div>";

            case "trade_aborted_target_lost":
                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Handel fehlgeschlagen",
                        "Das Ziel-Königreich existiert nicht mehr.",
                        0, 0,
                        "Deine Karawane hat umgedreht und bringt die Waren zurück.",
                        "error"
                    ) .
                    "</div>";

            case "trade_rerouted_main_kingdom":
                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Handels-Info: Karawane umgeleitet",
                        "Das ursprüngliche Ziel-Königreich hat den Besitzer gewechselt.",
                        0, 0,
                        "Deine Karawane wurde zu deinem Haupt-Königreich umgeleitet."
                    ) .
                    "</div>";

            case "trade_lost_no_kingdoms":
                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Warenlieferung verloren",
                        "Eine Warenlieferung ging verloren, da du über keine Königreiche mehr verfügst, die die Waren aufnehmen könnten.",
                        0, 0,
                        "",
                        "error"
                    ) .
                    "</div>";

            case "noob_protection":
                $reason = $data["reason"] ?? "noob";
                $opp_name = e($data["opponent_name"] ?? "Der Gegner");
                $kname = e($data["target_kname"] ?? "");
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $has_loc = (!empty($kname) && $tx > 0 && $ty > 0);
                $c_link = $has_loc ? "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>" : "";

                if ($reason === "new_kingdom") {
                    $title = "Angriff abgebrochen: Gründungsschutz";
                    $main_text = $has_loc
                        ? "Das Ziel-Königreich <b>$kname</b> ($c_link) steht noch unter Gründungsschutz!"
                        : "Das Ziel-Königreich steht noch unter Gründungsschutz!";
                    $sub_text = "Deine Truppen kehren unverrichteter Dinge um.";
                    $box_type = "neutral";
                } else {
                    $title = "Angriff abgebrochen: Noob-Schutz";
                    $main_text = $has_loc
                        ? "Deine Truppen erreichten <b>$kname</b> ($c_link). Da der Besitzer <b>$opp_name</b> unter Noob-Schutz steht, konnte der Angriff nicht durchgeführt werden!"
                        : "Der Gegner steht unter Noob-Schutz!";
                    $sub_text = "Deine Truppen machen sich unverrichteter Dinge auf den Heimweg.";
                    $box_type = "error";
                }

                return "<div class='battle-report'>" . BattleReportRenderer::render_outcome_box(
                        $title,
                        $main_text,
                        0, 0,
                        $sub_text,
                        $box_type
                    ) . "</div>";

            case "target_lost":
                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Ziel nicht mehr erreichbar",
                        "Dein Ziel wurde aufgegeben oder existiert nicht mehr.",
                        0, 0,
                        "Deine Truppen haben sofort den Rückweg angetreten."
                    ) . "</div>";

            case "outcome_box":
                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        $data["title"] ?? "Meldung",
                        $data["main_text"] ?? "",
                        $data["wall_before"] ?? 0,
                        $data["wall_after"] ?? 0,
                        $data["sub_text"] ?? "",
                        $data["result_type"] ?? "neutral",
                        $data["loot"] ?? []
                    ) .
                    "</div>";

            case "watchtower_alert":
                $kname = e($data["kingdom_name"] ?? "Königreich");
                $intel = (int)($data["intel_level"] ?? 0);
                $arrival_sec = (int)($data["arrival_seconds"] ?? 0);
                $time_str = ($arrival_sec > 0) ? convert_sec_to_str($arrival_sec) : "Unbekannt";

                $msg_date = (int)($data["msg_date"] ?? 0);
                $arrival_timestamp = (int)($data["arrival_time"] ?? ($msg_date > 0 ? $msg_date + $arrival_sec : 0));

                if ($arrival_timestamp > 0) {
                    $arrival_clock = date("H:i", $arrival_timestamp) . " Uhr";
                    $arrival_text = "um ca. <b>$arrival_clock</b> (in $time_str)";
                } else {
                    $arrival_text = "in ca. $time_str";
                }

                $html = "<div class='battle-report'>";
                $html .= "<div class='battle-column' style='background: rgba(231, 76, 60, 0.15); border-color: #e74c3c;'>";

                // Header
                $html .= "<div class='title-border'>WACHTURM-ALARM: $kname</div>";

                // Base Information (Level 0 to 2)
                $info_rows = [];
                if ($intel >= 1) {
                    $info_rows[] = "<b>Geschätzte Ankunft:</b> <span class='error'>$arrival_text</span>";
                } else {
                    $info_rows[] = "<b>Status:</b> <span class='error'>Feindliche Truppen im Anmarsch!</span>";
                }

                if ($intel >= 2 && !empty($data["source"])) {
                    $src = $data["source"];
                    $sx = (int)$src["x"];
                    $sy = (int)$src["y"];
                    $s_link = "<a href='map.php?startx=$sx&starty=$sy' data-on-click='mapJump' data-x='$sx' data-y='$sy'>$sx:$sy</a>";
                    $attacker_name = !empty($src["username"]) ? e($src["username"]) . " - " : "";

                    $info_rows[] = "<b>Herkunft des Angriffs:</b> " . $attacker_name . e($src["name"]) . " ($s_link)";
                }

                $html .= "<div style='background: rgba(0,0,0,0.4); padding: 10px 15px; border-radius: 4px; text-align: left; line-height: 1.6; margin: 0 5px;'>";
                $html .= implode("<br>", $info_rows);
                $html .= "</div>";

                // Level 3: Estimated Troop Strength
                if ($intel >= 3 && isset($data["total_units"])) {
                    $total = (int)$data["total_units"];

                    if ($total <= 25) {
                        $strength_label = "Späh- oder Plündertrupp";
                        $estimate_text = "unter 25 Einheiten";
                    } else if ($total <= 150) {
                        $strength_label = "Kleines Kontingent";
                        $estimate_text = "ca. 25 – 150 Einheiten";
                    } else if ($total <= 600) {
                        $strength_label = "Mittlere Streitmacht";
                        $estimate_text = "ca. 150 – 600 Einheiten";
                    } else if ($total <= 1800) {
                        $strength_label = "Große Streitmacht";
                        $estimate_text = "ca. 600 – 1.800 Einheiten";
                    } else if ($total <= 4500) {
                        $strength_label = "Großes Heer";
                        $estimate_text = "ca. 1.800 – 4.500 Einheiten";
                    } else if ($total <= 8500) {
                        $strength_label = "Gewaltige Streitmacht";
                        $estimate_text = "ca. 4.500 – 8.500 Einheiten";
                    } else {
                        $strength_label = "Verheerende Invasionsarmee";
                        $estimate_text = "über 8.500 Einheiten";
                    }

                    $html .= "<div class='report-section-title'>Geschätzte Truppenstärke</div>";
                    $html .= "<div style='text-align: left;'>";
                    $html .= "<div style='background: rgba(0,0,0,0.4); padding: 10px 15px; border-radius: 4px; margin: 0 5px;'> 
                        <b>$strength_label</b> <small style='opacity: 0.8;'>($estimate_text)</small>
                      </div>";
                    $html .= "</div>";
                }

                // Level 4: Identified Units
                if ($intel >= 4 && !empty($data["units"])) {
                    $html .= "<div class='report-section-title'>Gesichtete Einheiten</div>";
                    $html .= "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin: 0 5px;'>";
                    foreach ($data["units"] as $u) {
                        $html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                    }
                    $html .= "</div>";

                    // Level 5: Calculate battle power
                    if ($intel >= 5 && !empty($data["strength"])) {
                        $str = $data["strength"];
                        $html .= "<div class='report-section-title'>Kampfkraft des Gegners</div>";
                        $html .= "<div class='battle-strength' style='margin: 0 0 10px 0; justify-content: start;'>";
                        $html .= "<span style='gap: 20px; background: rgba(0,0,0,0.5); padding: 5px 15px; border-radius: 4px; margin: 0 5px;'>
                                    <span>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_ATTACK) . " <b>" . fnum($str["atk"]) . "</b></span>
                                    <span>" . get_resource_icon(ResourceTypes::RESOURCE_TYPE_DEFENSE) . " <b>" . fnum($str["def"]) . "</b></span></span>";
                        $html .= "</div>";
                    }
                }

                $html .= "</div></div>";

                return $html;

            case "world_event_missed":
                $status = $data["status"] ?? "boss_dead";
                $event_title = e($data["event_title"] ?? "Weltevent");

                $units_html = "";
                if (!empty($data["units"])) {
                    $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 10px; margin-top: 15px; justify-content: center;'>";
                    foreach ($data["units"] as $ru) {
                        $units_html .= BattleReportRenderer::render_unit_card($ru, 0, 0, "", true);
                    }
                    $units_html .= "</div>";
                }

                if ($status === "boss_dead") {
                    $title = $event_title;
                    $main = "Als deine Truppen das Zentrum erreichten, war das Monster bereits von anderen Herrschern besiegt worden! $units_html";
                    $sub = "Die Soldaten feiern den Sieg und kehren heim.";
                    $res_type = "neutral";
                } else if ($status === "no_attempts") {
                    $title = "Keine Versuche";
                    $main = "Deine Truppen sind angekommen, aber du hast bereits alle Versuche für dieses Event aufgebraucht! $units_html";
                    $sub = "Die Soldaten ziehen unverrichteter Dinge ab.";
                    $res_type = "error";
                } else { // "no_event"
                    $title = "Event-Bericht";
                    $main = "Deine Truppen haben das Zentrum erreicht, aber derzeit findet kein Event statt.";
                    $sub = "Die Soldaten treten unverrichteter Dinge den Rückweg an.";
                    $res_type = "neutral";
                }

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box($title, $main, 0, 0, $sub, $res_type) .
                    "</div>";

            case "mine_station_result":
                $status = $data["status"] ?? "started";
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $src_kname = e($data["src_kname"] ?? "Königreich");

                if ($status === "noob_protected") {
                    return "<div class='battle-report'>" .
                        BattleReportRenderer::render_outcome_box(
                            "Angriff abgebrochen: Noob-Schutz",
                            "Die Schürfer in dieser <b>Stufe-1-Mine</b> ($c_link) stehen unter Noob-Schutz! Deine Truppen kehren kampflos um.",
                            0, 0, "", "error"
                        ) .
                        "</div>";
                }

                if ($status === "full") {
                    $max_cap = (int)($data["max_capacity"] ?? 50);
                    $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin-top: 15px; justify-content: center;'>";
                    foreach (($data["units"] ?? []) as $u) {
                        $units_html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                    }
                    $units_html .= "</div>";

                    $msg_text = "Deine Truppen haben die <b>Mine</b> ($c_link) erreicht. Da die Kapazität von <b>$max_cap Einheiten</b> jedoch bereits vollständig belegt ist, konnten sie nicht schürfen und haben sofort den Rückmarsch nach <b>$src_kname</b> angetreten.$units_html";

                    return "<div class='battle-report'>" .
                        BattleReportRenderer::render_outcome_box(
                            "Minen-Kapazität erschöpft",
                            $msg_text,
                            0, 0, "Die Einheiten kehren ohne Beute zurück.", "error"
                        ) .
                        "</div>";
                }

                if ($status === "started") {
                    $sx = (int)($data["src_x"] ?? 0);
                    $sy = (int)($data["src_y"] ?? 0);
                    $h_link = "<a href='map.php?startx=$sx&starty=$sy' data-on-click='mapJump' data-x='$sx' data-y='$sy'>$sx:$sy</a>";

                    $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin-top: 15px; justify-content: center;'>";
                    foreach (($data["units"] ?? []) as $u) {
                        $units_html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                    }
                    $units_html .= "</div>";

                    $msg_text = "Deine Truppen aus <b>$src_kname</b> ($h_link) haben die <b>Mine</b> ($c_link) erreicht und bauen nun Ressourcen ab.$units_html";

                    return "<div class='battle-report'>" .
                        BattleReportRenderer::render_outcome_box(
                            "Schürfarbeiten begonnen",
                            $msg_text,
                            0, 0, "", "success"
                        ) .
                        "</div>";
                }

                if ($status === "partial") {
                    $stationed = $data["stationed_units"] ?? [];
                    $returned = $data["returned_units"] ?? [];
                    $total_stationed = array_sum(array_column($stationed, "count"));
                    $total_returned = array_sum(array_column($returned, "count"));

                    $stationed_html = "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin: 10px 0; justify-content: center;'>";
                    foreach ($stationed as $ts) {
                        $stationed_html .= BattleReportRenderer::render_unit_card($ts, 0, 0, "", true);
                    }
                    $stationed_html .= "</div>";

                    $return_html = "<div style='display: flex; flex-wrap: wrap; gap: 8px; margin: 10px 0; justify-content: center;'>";
                    foreach ($returned as $tr) {
                        $return_html .= BattleReportRenderer::render_unit_card($tr, 0, 0, "", true);
                    }
                    $return_html .= "</div>";

                    $msg_text = "Deine Truppen haben die <b>Mine</b> ($c_link) erreicht. Da die Mine fast voll war, 
                                 konnten nur <b>$total_stationed Einheiten</b> den Abbau aufnehmen.<br>Die restlichen <b>$total_returned Einheiten</b> befinden sich auf dem Rückmarsch nach <b>$src_kname</b>.<br>"
                        . "<div class='report-section-title' style='margin-top: 15px;'>Eingesetzte Schürfer</div>" . $stationed_html
                        . "<div class='report-section-title' style='margin-top: 15px;'>Rückkehrende Einheiten</div>" . $return_html;

                    return "<div class='battle-report'>" .
                        BattleReportRenderer::render_outcome_box(
                            "Mine teilweise belegt",
                            $msg_text
                        ) .
                        "</div>";
                }

                return "";

            case "mine_battle":
                $role = $data["role"] ?? "attacker";
                $outcome = $data["outcome"] ?? "conquered";
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";
                $attacker = e($data["attacker_name"] ?? "Gegner");
                $def_list = e($data["def_list"] ?? "die Besatzung");
                $mark_fictional = static fn(array $units): array => array_map(
                    static fn(array $u): array => array_merge($u, ["is_fictional" => true]),
                    $units
                );
                $atk_units = $mark_fictional($data["atk_units"] ?? []);
                $def_units = $mark_fictional($data["def_units"] ?? []);

                $html = "<div class='battle-report'>";

                $is_shared = !empty($data["is_shared_view"]);
                $atk_mine_label = $is_shared ? "Angreifer" : "Deine Streitmacht";
                $def_mine_label = $is_shared ? "Minen-Besatzung" : "Deine Minen-Truppen";

                if ($role === "attacker") {
                    if ($outcome === "conquered") {
                        $html .= BattleReportRenderer::render_vs_grid($atk_units, $def_units, $atk_mine_label, "Vertriebene Besatzung");
                        $html .= BattleReportRenderer::render_outcome_box(
                            "Mine erobert!",
                            "Deine Truppen haben die <b>Mine</b> ($c_link) von <b>$def_list</b> erfolgreich eingenommen und bauen die restlichen Rohstoffe ab!",
                            0, 0, "", "success"
                        );
                    } else { // repelled
                        $html .= BattleReportRenderer::render_vs_grid($atk_units, $def_units, $atk_mine_label, "Minen-Besatzung");
                        $html .= BattleReportRenderer::render_outcome_box(
                            "Angriff abgewehrt",
                            "Die Verteidiger von <b>$def_list</b> der Mine bei $c_link waren überlegen. Deine Truppen wurden kampflos zurückgedrängt.",
                            0, 0, "", "error"
                        );
                    }
                } else { // defender
                    if ($outcome === "evicted") {
                        $home_kname = e($data["home_kname"] ?? "deinem Königreich");
                        $hx = (int)($data["home_x"] ?? 0);
                        $hy = (int)($data["home_y"] ?? 0);
                        $h_link = ($hx > 0 && $hy > 0) ? " (<a href='map.php?startx=$hx&starty=$hy' data-on-click='mapJump' data-x='$hx' data-y='$hy'>$hx:$hy</a>)" : "";

                        $html .= BattleReportRenderer::render_vs_grid($def_units, $atk_units, $def_mine_label, "Übermacht");
                        $html .= BattleReportRenderer::render_outcome_box(
                            "Aus Mine vertrieben!",
                            "Deine Truppen aus <b>$home_kname</b>$h_link wurden aus der <b>Mine</b> ($c_link) von <b>$attacker</b> vertrieben! Sie mussten diese fluchtartig ohne Beute verlassen.",
                            0, 0, "Die Truppen kehren unversehrt heim.", "error"
                        );
                    } else { // defended
                        $html .= BattleReportRenderer::render_vs_grid($def_units, $atk_units, $def_mine_label, $attacker);
                        $html .= BattleReportRenderer::render_outcome_box(
                            "Mine verteidigt!",
                            "Ein Übernahmeversuch von <b>$attacker</b> bei $c_link wurde erfolgreich abgewehrt. Der Abbau geht ungehindert weiter!",
                            0, 0, "", "success"
                        );
                    }
                }

                $html .= "</div>";
                return $html;

            case "support_disbanded":
                $host_kname = e($data["host_kname"] ?? "deinem Königreich");
                $ally_name = e($data["ally_name"] ?? "einem Verbündeten");

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Verbündete Streitmacht aufgelöst",
                        "Die bei dir in <b>$host_kname</b> stationierten Truppen von <b>$ally_name</b> haben sich aufgelöst, da ihr Herrscher vernichtend geschlagen wurde und sein Reich unterging.",
                        0, 0,
                        "Die Einheiten stehen nicht mehr zur Verteidigung zur Verfügung.",
                        "error"
                    ) .
                    "</div>";

            case "guild_invite":
                $guild_name = e($data["guild_name"] ?? "einer Gilde");
                $invite_id = (int)($data["invite_id"] ?? 0);

                $buttons = "<br><br><div style='display: flex; gap: 10px; justify-content: center;'>
                    <button data-on-click='acceptGuildInvite' data-id='$invite_id'>Annehmen</button>
                    <button data-on-click='declineGuildInvite' data-id='$invite_id'>Ablehnen</button>
                </div>";

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Gilden-Einladung",
                        "Du wurdest eingeladen, der Gilde <b>$guild_name</b> beizutreten." . $buttons,
                        0, 0,
                        "Die Einladung ist 48 Stunden gültig."
                    ) .
                    "</div>";

            case "guild_invite_declined":
                $declined_by = e($data["declined_by"] ?? "Ein Spieler");
                $guild_name = e($data["guild_name"] ?? "deine Gilde");

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Einladung abgelehnt",
                        "Der Spieler <b>$declined_by</b> hat deine Einladung zu <b>$guild_name</b> abgelehnt.",
                        0, 0,
                        "",
                        "error"
                    ) .
                    "</div>";

            case "guild_recruitment_success":
                $member_name = e($data["member_name"] ?? "Ein neues Mitglied");

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Rekrutierung erfolgreich",
                        "Deine Einladung zur Gilde wurde von <b>$member_name</b> akzeptiert.",
                        0, 0,
                        "Heißt das neue Mitglied im Gilden-Rat willkommen!",
                        "success"
                    ) .
                    "</div>";

            case "guild_rank_changed":
                $rank_name = e($data["rank_name"] ?? "Mitglied");
                $changed_by = e($data["changed_by"] ?? "die Gildenführung");

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Rangänderung",
                        "Dein Rang in der Gilde wurde auf <b>$rank_name</b> geändert.",
                        0, 0,
                        "Veranlasst durch $changed_by"
                    ) .
                    "</div>";

            case "guild_kicked":
                $tag = e($data["guild_tag"] ?? "");
                $name = e($data["guild_name"] ?? "deiner Gilde");
                $tag_display = !empty($tag) ? "[$tag] " : "";

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Gildenausschluss",
                        "Du wurdest aus der Gilde <b>$tag_display$name</b> entfernt.",
                        0, 0,
                        "",
                        "error"
                    ) .
                    "</div>";

            case "guild_leadership_transferred":
                $reason = $data["reason"] ?? "leader_left";

                if ($reason === "leader_deleted") {
                    $old_leader = e($data["old_leader_name"] ?? "Der bisherige Anführer");
                    $main = "Der bisherige Gilden-Anführer <b>$old_leader</b> hat das Reich verlassen.<br><br><b>Du bist nun der neue Anführer der Gilde!</b>";
                    $sub = "Verwalte deine Mitglieder weise und führe sie zu Ruhm.";
                } else {
                    $main = "Der bisherige Gilden-Anführer hat die Gilde verlassen. <b>Du bist nun der neue Anführer!</b>";
                    $sub = "";
                }

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Gildenführung",
                        $main,
                        0, 0,
                        $sub,
                        "success"
                    ) .
                    "</div>";

            case "support_alliance_ended":
                $role = $data["role"] ?? "owner";
                $owner = e($data["owner_name"] ?? "Besitzer");
                $host = e($data["host_name"] ?? "Gastgeber");
                $target = e($data["target_name"] ?? "Königreich");
                $travel_str = convert_sec_to_str((int)($data["travel_time"] ?? 0));

                $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; margin-top: 15px;'>";
                foreach (($data["units"] ?? []) as $u) {
                    $units_html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                }
                $units_html .= "</div>";

                if ($role === "owner") {
                    $title = "Truppenrückzug: Allianz beendet";
                    $main = "Da die Allianz mit <b>$host</b> nicht mehr besteht, haben deine Truppen das Königreich <b>$target</b> verlassen und den Rückmarsch angetreten.$units_html";
                    $sub = "Ankunft in $travel_str";
                    $type = "support";
                } else {
                    $title = "Unterstützung verloren";
                    $main = "Aufgrund einer Beendigung der Gildenallianz haben die Truppen von <b>$owner</b> dein Königreich <b>$target</b> verlassen.$units_html";
                    $sub = "Deine Verteidigung wurde geschwächt.";
                    $type = "error";
                }

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box($title, $main, 0, 0, $sub, $type) .
                    "</div>";

            case "round_reset":
                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Runden-Reset erfolgt!",
                        "Ein Administrator hat die Welt neugestartet.<br>Alle Königreiche, Truppen und Ressourcen wurden zurückgesetzt. Viel Erfolg in der neuen Runde!",
                        0, 0,
                        "Frischer Start für alle Herrscher."
                    ) .
                    "</div>";

            case "chat_conversation_ended":
                $user = e($data["user_name"] ?? "Dein Chatpartner");
                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Konversation beendet",
                        "Der Spieler <b>$user</b> hat die Konversation mit dir gelöscht und den Chat beendet."
                    ) .
                    "</div>";

            case "daily_hero_received":
                $kname = e($data["kingdom_name"] ?? "deinem Königreich");
                $text = "<div style='margin: 10px; text-align: center;'><img src='images/icons/icon_hero.png' alt='Held'></div>";
                $text .= "Ein legendärer <b>Held</b> hat von deinen Taten gehört und sich entschlossen, deinem Königreich <b>$kname</b> beizutreten!";

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Göttliche Fügung",
                        $text,
                        0, 0,
                        "Er steht ab sofort in deiner Garnison zur Verfügung.",
                        "success"
                    ) .
                    "</div>";

            case "world_event_tier_unlocked":
                $dmg = fnum((int)($data["total_damage"] ?? 0), true);
                $coins = (int)($data["coins"] ?? 0);
                $gold = (int)($data["gold"] ?? 0);

                $rewards = [];
                if ($coins > 0) $rewards[] = get_resource_icon(ResourceTypes::RESOURCE_TYPE_COINS) . " <b>+$coins Münzen</b>";
                if ($gold > 0) $rewards[] = get_resource_icon(ResourceTypes::RESOURCE_TYPE_GOLD) . " <b>+" . fnum($gold) . "</b>";

                $rewards_html = !empty($rewards) ? implode(" und ", $rewards) : implode(" und ", $data["rewards_text"] ?? []);

                $text = "Dein Angriff auf den Welten-Boss hat eine neue Belohnungsstufe freigeschaltet:<br><br>" .
                    "<div style='text-align: center;'>$rewards_html</div><br>" .
                    "Die Schätze wurden deinen Lagern gutgeschrieben.";

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Event: Neue Stufe erreicht!",
                        $text,
                        0, 0,
                        "Gesamtschaden: $dmg",
                        "success"
                    ) . "</div>";

            case "world_event_spawned":
                $type = $data["event_type"] ?? "BOSS_HP";
                $m_name = e($data["monster_name"] ?? "Monstrum");
                $m_icon = e($data["monster_icon"] ?? "icon_lich");

                $text = "<div style='margin: 10px; text-align: center;'><img src='images/icons/$m_icon.png' alt=''></div>";
                $text .= ($type === "BOSS_HP")
                    ? "Ein gewaltiger Boss ist im <b>Auge des Sturms</b> erschienen! Alle Herrscher sind aufgerufen, ihre Truppen zu senden, um die Bestie gemeinsam zu fällen."
                    : "Im <b>Auge des Sturms</b> hat ein neues Event begonnen! Zeige deine Stärke und sichere dir Belohnungen anhand deines persönlich angerichteten Schadens.";
                $text .= " Jeder der mitmacht, erhält Belohnungen! Weitere Infos auf der Event-Seite.";
                $text .= "<div style='margin: 10px; text-align: center;'><button data-on-click='navigate' data-url='events.php'>Zum Event</button></div>";

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box("$m_name gesichtet!", $text) .
                    "</div>";

            case "world_event_boss_defeated":
                $m_name = e($data["monster_name"] ?? "Monster");
                $m_icon = e($data["monster_icon"] ?? "icon_lich");

                $text = "<div style='margin: 10px; text-align: center;'><img src='images/icons/$m_icon.png' alt=''></div>";
                $text .= "Ein gewaltiges Jubeln bricht in allen Reichen aus! Die Bestie <b>$m_name</b> wurde besiegt.<br><br>";
                $text .= "Alle Teilnehmer werden nach Ablauf des Zeitlimits für ihren Mut belohnt.";

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box("DAS MONSTER IST GEFALLEN!", $text, 0, 0, "", "success") .
                    "</div>";

            case "world_event_hp_reward":
                $kname = e($data["kingdom_name"] ?? "Königreich");
                $units_html = "<div style='display: flex; flex-wrap: wrap; gap: 10px; margin-top: 15px; justify-content: center;'>";
                foreach (($data["units"] ?? []) as $u) {
                    $units_html .= BattleReportRenderer::render_unit_card($u, 0, 0, "", true);
                }
                $units_html .= "</div>";

                $text = "Deine Truppen aus <b>$kname</b> waren am Sieg beteiligt! Du erhältst folgende Belohnungen:"
                    . $units_html . self::render_redirected_units_note($data["redirected_units"] ?? []);

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Event-Abschluss",
                        $text,
                        0, 0,
                        "",
                        "success",
                        $data["resources"] ?? []
                    ) .
                    "</div>";

            case "world_event_dmg_reward":
                $dmg = fnum((int)($data["total_damage"] ?? 0), true);
                $sub = ((int)($data["total_damage"] ?? 0) >= WORLD_EVENT_REWARD_MIN_TRESHOLD)
                    ? "Alle Belohnungen wurden deinen Lagern und deiner Schatzkammer bereits während deiner Angriffe gutgeschrieben."
                    : "Du hast die Mindest-Schadensschwelle für Belohnungen leider nicht erreicht.";

                $text = "Das Schadens-Event im <b>Auge des Sturms</b> ist beendet!<br>Für deinen Gesamtschaden von <b>$dmg</b> hast du folgende Gesamt-Prämien erzielt:";

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Event-Abschluss",
                        $text,
                        0, 0,
                        $sub,
                        "neutral",
                        $data["loot"] ?? []
                    ) .
                    "</div>";

            case "world_event_boss_escaped":
                $m_name = e($data["monster_name"] ?? "Die Bestie");
                $text = "Das Zeitlimit ist abgelaufen und das Monster <b>$m_name</b> konnte in die Schatten entkommen!";

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box(
                        "Event beendet",
                        $text,
                        0, 0,
                        "Ohne den finalen Schlag konnten keine Schätze geborgen werden. Bereitet euch besser auf das nächste Mal vor!",
                        "error"
                    ) .
                    "</div>";

            case "attack_aborted_guild":
                $opp_name = e($data["opponent_name"] ?? "Ein Mitspieler");
                $kname = e($data["target_kname"] ?? "Königreich");
                $tx = (int)($data["target_x"] ?? 0);
                $ty = (int)($data["target_y"] ?? 0);
                $c_link = "<a href='map.php?startx=$tx&starty=$ty' data-on-click='mapJump' data-x='$tx' data-y='$ty'>$tx:$ty</a>";

                $title = "Angriff abgebrochen: Gilden-Bündnis";
                $main = "Deine Truppen erreichten <b>$kname</b> ($c_link). Da <b>$opp_name</b> in der Zwischenzeit deiner Gilde beigetreten ist, wurde der Angriff abgebrochen.";
                $sub = "Deine Soldaten treten kampflos den Heimweg an.";

                return "<div class='battle-report'>" .
                    BattleReportRenderer::render_outcome_box($title, $main, 0, 0, $sub) .
                    "</div>";

            default:
                return $data["text"] ?? $data["message"] ?? "Keine Nachricht.";
        }
    }

    private static function resolve_pvp_outcome(mixed $out, string $role): array
    {
        if (is_array($out)) return $out;

        $is_atk = ($role === "attacker");

        return match ($out) {
            "unhindered" => [
                "title" => $is_atk ? "Kampfausgang: Ungehinderter Vorstoß" : "Kampfausgang: Feind vor den Toren",
                "main_text" => $is_atk
                    ? "Es waren keine feindlichen Truppen zur Verteidigung bereit."
                    : "Ein feindlicher Trupp wurde vor unseren Toren gesichtet und hat die Mauer attackiert.",
                "sub_text" => $is_atk
                    ? "Unsere Soldaten haben das Gebiet gesichert und kehren nun um."
                    : "Der Angreifer zog nach einer Machtdemonstration wieder ab.",
                "type" => $is_atk ? "success" : "neutral"
            ],
            "total_defeat" => [
                "title" => $is_atk ? "Kampfausgang: Totale Niederlage" : "Kampfausgang: Glorreicher Sieg",
                "main_text" => $is_atk
                    ? "Die Schlacht war ein totaler Fehlschlag!"
                    : "<span class='passed'>Die Angreifer wurden restlos vernichtet!</span>",
                "sub_text" => $is_atk
                    ? "Kein einziger Soldat kehrt lebend zurück."
                    : "Unsere Verteidigung hat standgehalten. Kein Angreifer überlebte den Ansturm.",
                "type" => $is_atk ? "error" : "success"
            ],
            "victory" => [
                "title" => $is_atk ? "Kampfausgang: Sieg" : "Kampfausgang: Niederlage",
                "main_text" => $is_atk
                    ? "Der Sieg ist unser! Die Verteidigung wurde durchbrochen."
                    : "<span class='error'>Das Königreich wurde überrannt!</span>",
                "sub_text" => $is_atk
                    ? "Die verbleibenden Truppen machen sich auf den Heimweg."
                    : "Deine Verteidigung wurde bis auf den letzten Mann aufgerieben.",
                "type" => $is_atk ? "success" : "error"
            ],
            "mutual_annihilation" => [
                "title" => "Kampfausgang: Gegenseitige Vernichtung",
                "main_text" => "<span class='error'>Beide Armeen wurden vollständig aufgerieben!</span>",
                "sub_text" => "Kein einziger Soldat auf beiden Seiten überlebte das Gefecht.",
                "type" => "neutral"
            ],
            default => [
                "title" => $is_atk ? "Kampfausgang: Rückzug" : "Kampfausgang: Abgewehrt",
                "main_text" => $is_atk
                    ? "Unser Angriff wurde zurückgeschlagen!"
                    : "<span class='passed'>Die Angreifer wurden erfolgreich abgewehrt!</span>",
                "sub_text" => $is_atk
                    ? "Die verbleibenden Truppen treten den Rückzug an."
                    : "Unsere Garnison hält die Stellung.",
                "type" => $is_atk ? "error" : "success"
            ]
        };
    }

    private static function resolve_conquest_data(mixed $cq): ?array
    {
        if (is_array($cq)) return $cq;
        if (!$cq) return null;

        return match ($cq) {
            "conquered_attacker" => [
                "title" => "Eroberung erfolgreich",
                "main_text" => "<b>Glorreicher Sieg!</b> Das Königreich wurde eingenommen und gehört nun dir.",
                "sub_text" => "Für die Eroberung hat sich ein <b>Eroberer</b> geopfert.",
                "type" => "success"
            ],
            "conquered_defender" => [
                "title" => "Königreich verloren",
                "main_text" => "<b>Das Schicksal hat sich gegen uns gewandt!</b> Unser Königreich wurde vom Gegner besetzt.",
                "sub_text" => "",
                "type" => "error"
            ],
            "conquered_defender_wiped" => [
                "title" => "Königreich verloren",
                "main_text" => "<b>Das Schicksal hat sich gegen uns gewandt!</b> Unser Königreich wurde vom Gegner besetzt.",
                "sub_text" => "Da dies dein letztes Dorf war, musst du an einem neuen Standort von vorne beginnen.",
                "type" => "error"
            ],
            "failed_attacker" => [
                "title" => "Eroberungsversuch",
                "main_text" => "Die Eroberung ist gescheitert. Unsere Truppen konnten die Kontrolle über das Stadtzentrum nicht sichern.",
                "sub_text" => "Die Soldaten ziehen sich zurück.",
                "type" => "error"
            ],
            default => null
        };
    }

    public function get_unread_guild_count(): int
    {
        $guild_id = $this->user->get_user_guild_id();
        if ($guild_id <= 0) {
            return 0;
        }

        $uid = $this->user->get_user_id();
        $query = "SELECT COUNT(*) FROM guild_chat 
              WHERE guild_id = ? 
              AND id > (SELECT last_guild_chat_id FROM users WHERE id = ?) 
              AND userid != ? 
              AND deleted = 0";

        return (int)$this->db->execute_query($query, [$guild_id, $uid, $uid])->fetch_row()[0];
    }

    public function show_messages_with_chatpartner(int $sender_id, string $chat_partner): string
    {
        $token = time() . "_" . rand(1000, 9999);
        $_SESSION["active_chat_token"] = $token;

        return "<div id='chat-loading-wrapper'>
                    <div id='chat-loading-overlay' class='chat-spinner-full'>
                        <div class='loading-spinner'></div>
                        <p>Nachrichten werden geladen...</p>
                    </div>
                    <div id='messages-section' 
                         data-chat-type='private' 
                         data-partner-id='$sender_id' 
                         data-partner-name='" . e($chat_partner) . "' 
                         data-token='$token' 
                         style='opacity: 0;'>
                    </div>
                </div>
                <div id='chat-tab-token' data-token='$token' style='display: none;'></div>";
    }

    public function get_private_history_html(int $sender_id): array
    {
        $limit = SHOW_MESSAGES_LIMIT;
        $result = $this->get_chat_history_paged($sender_id, null, $limit + 1);

        $has_more = count($result) > $limit;
        if ($has_more) array_shift($result);

        $html = "<button id='load-older-btn' data-on-click='loadOlderChat' data-partnerid='" . e($sender_id) . "' style='display: " . ($has_more ? 'block' : 'none') . "'>Ältere Nachrichten laden</button>";
        $html .= "<div id='chat-config' data-has-more='" . ($has_more ? 'true' : 'false') . "'></div>";

        if (empty($result)) {
            return [
                "html" => $html . "<div id='chat-empty-placeholder' class='info-box' style='margin: 0; justify-content: center;'>Schreibe eine Nachricht, um den Chat zu beginnen.</div>",
                "last_id" => 0
            ];
        }

        $msg_ids = array_column($result, "id");
        $reactions_map = self::fetch_reactions_for_ids("chat", $msg_ids, $this->user->get_user_id());
        $first_sender_message_displayed = false;
        $unread_message_ids = [];
        $last_id = 0;

        foreach ($result as $row) {
            $message_id = (int)$row["id"];
            if ($message_id > $last_id) $last_id = $message_id;

            if ((int)$row["senderid"] === $sender_id && !$row["hasread"] && !$first_sender_message_displayed) {
                $first_sender_message_displayed = true;
                $html .= "<div id='new-message-line' class='error'>Neue Nachrichten seit " . date("d.m.Y \u\m H:i:s", $row["date"]) . "</div>";
            }

            $html .= self::render_chat_bubble(
                "private", $message_id, (int)$row["senderid"], $row["sender"],
                $row["message"], (int)$row["date"], $this->user, null,
                $reactions_map[$message_id] ?? []
            );

            if (!$row["hasread"] && (int)$row["receiverid"] === $this->user->get_user_id()) {
                $unread_message_ids[] = $message_id;
            }
        }

        if (!empty($unread_message_ids)) {
            $placeholders = implode(",", array_fill(0, count($unread_message_ids), "?"));
            $this->db->execute_query("UPDATE messages SET hasread = 1 WHERE id IN ($placeholders)", $unread_message_ids);
        }

        return [
            "html" => $html,
            "last_id" => $last_id
        ];
    }

    public function get_chat_history_paged(int $sender_id, ?int $oldest_id = null, int $limit = 20): array
    {
        $uid = $this->user->get_user_id();

        if ($oldest_id === null) {
            $query = "SELECT * FROM messages 
                  WHERE ((senderid = ? AND receiverid = ?) OR (senderid = ? AND receiverid = ?)) 
                  AND deleted = 0 
                  ORDER BY id DESC LIMIT ?";
            $result = $this->db->execute_query($query, [$sender_id, $uid, $uid, $sender_id, $limit]);
        } else {
            $query = "SELECT * FROM messages 
                  WHERE ((senderid = ? AND receiverid = ?) OR (senderid = ? AND receiverid = ?)) 
                  AND deleted = 0 AND id < ?
                  ORDER BY id DESC LIMIT ?";
            $result = $this->db->execute_query($query, [$sender_id, $uid, $uid, $sender_id, $oldest_id, $limit]);
        }

        $messages = [];
        foreach ($result as $row) {
            $messages[] = $row;
        }

        return array_reverse($messages);
    }

    public function show_world_chat(): string
    {
        $html = "<div class='info-box event-error' style='display: none;'></div>";
        $html .= "
        <div id='chat-loading-wrapper'>
            <div id='chat-loading-overlay' class='chat-spinner-full'>
                <div class='loading-spinner'></div>
                <p>Welt-Chat wird geladen...</p>
            </div>
            <div id='messages-section' data-chat-type='world' style='opacity: 0;'>
            </div>
        </div>";

        $html .= "
            <div id='newmessage-section'>
                <form id='world-chat-form'>
                    <textarea id='message-input' name='text' rows='3' maxlength='" . MAX_MESSAGE_LENGTH . "' style='resize: vertical; margin-right: 10px;'></textarea>
                    " . self::render_emoji_picker() . "
                    <input type='button' data-on-click='sendWorldMessage' value='Absenden\n[ENTER]' />
                </form>
            </div>";

        return $html;
    }

    public function get_world_history_html(): array
    {
        $limit = MAX_WORLD_CHAT_MESSAGES_SHOWN;
        $result = $this->db->execute_query("SELECT * FROM world_chat WHERE deleted = 0 ORDER BY id DESC LIMIT ?", [$limit + 1]);
        $rows = $result->fetch_all(MYSQLI_ASSOC);

        $has_more = (count($rows) > $limit);
        if ($has_more) {
            array_pop($rows);
        }

        $rows = array_reverse($rows);

        $html = "<button id='load-older-btn' data-on-click='loadOlderWorldChat' style='display: " . ($has_more ? "block" : "none") . ";'>Ältere Nachrichten laden</button>";
        $html .= "<div id='chat-config' data-has-more='" . ($has_more ? "true" : "false") . "'></div>";

        $last_id = 0;

        if (empty($rows)) {
            $html .= "
            <div id='chat-empty-placeholder' class='info-box' style='margin: 0; justify-content: center;'>
                Im Welt-Chat wurde noch nichts geschrieben. Sei der Erste!
            </div>";
        } else {
            $msg_ids = array_column($rows, "id");
            $reactions_map = self::fetch_reactions_for_ids("world_chat", $msg_ids, $this->user->get_user_id());
            $last_read_id = (int)($this->db->execute_query(
                "SELECT last_world_chat_id FROM users WHERE id = ?", [$this->user->get_user_id()]
            )->fetch_column() ?? 0);
            $unread_line_shown = false;

            foreach ($rows as $row) {
                $last_id = (int)$row["id"];
                $is_me = ((int)$row["userid"] === $this->user->get_user_id());

                if ($last_read_id > 0 && !$is_me && $last_id > $last_read_id && !$unread_line_shown) {
                    $html .= "<div id='new-message-line' class='error'>Neue Nachrichten seit " . date("d.m.Y H:i", $row["date"]) . "</div>";
                    $unread_line_shown = true;
                }

                $html .= self::render_chat_bubble(
                    "world", $last_id, (int)$row["userid"], $row["username"],
                    $row["message"], (int)$row["date"], $this->user, null,
                    $reactions_map[$last_id] ?? []
                );
            }
        }

        if ($last_id > 0) {
            $this->db->execute_query("UPDATE users SET last_world_chat_id = ? WHERE id = ?",
                [$last_id, $this->user->get_user_id()]
            );
        }

        return [
            "html" => $html,
            "last_id" => $last_id
        ];
    }

    public function show_guild_chat(): string
    {
        $guild_id = $this->user->get_user_guild_id();

        if ($guild_id <= 0) {
            return "Du bist in keiner Gilde!";
        }

        return "<div class='info-box event-error' style='display: none;'></div>
            <div id='chat-loading-wrapper'>
                <div id='chat-loading-overlay' class='chat-spinner-full'>
                    <div class='loading-spinner'></div>
                    <p>Gilden-Chat wird geladen...</p>
                </div>
                <div id='messages-section' data-chat-type='guild' style='opacity: 0;'>
                </div>
            </div>
            <div id='newmessage-section'>
                <form id='guild-chat-form'>
                    <textarea id='message-input' name='text' rows='3' maxlength='" . MAX_MESSAGE_LENGTH . "' style='resize: vertical; margin-right: 10px;'></textarea>
                    " . self::render_emoji_picker() . "
                    <input type='button' data-on-click='sendGuildMessage' value='Absenden\n[ENTER]' />
                </form>
            </div>";
    }

    public function get_guild_history_html(bool $mark_read = true): array
    {
        $guild_id = $this->user->get_user_guild_id();
        $limit = MAX_GUILD_CHAT_MESSAGES_SHOWN;
        $u_id = $this->user->get_user_id();

        // Get the guild messages
        $result = $this->db->execute_query("SELECT * FROM guild_chat WHERE guild_id = ? AND deleted = 0 ORDER BY id DESC LIMIT ?", [$guild_id, $limit + 1]);
        $rows = $result->fetch_all(MYSQLI_ASSOC);

        $has_more = (count($rows) > $limit);
        if ($has_more) array_pop($rows);
        $rows = array_reverse($rows);

        $html = "<button id='load-older-btn' data-on-click='loadOlderGuildChat' style='display: " . ($has_more ? "block" : "none") . ";'>Ältere Nachrichten laden</button>";
        $html .= "<div id='chat-config' data-has-more='" . ($has_more ? "true" : "false") . "'></div>";

        $last_id = 0;

        if (empty($rows)) {
            $html .= "<div id='chat-empty-placeholder' class='info-box' style='margin: 0; justify-content: center;'>Schreibe eine Nachricht, um den Chat zu beginnen.</div>";
            return [
                "html" => $html,
                "last_id" => 0
            ];
        }

        $msg_ids = array_column($rows, "id");
        $reactions_map = self::fetch_reactions_for_ids("guild_chat", $msg_ids, $u_id);
        $last_read_id = (int)($this->db->execute_query(
            "SELECT last_guild_chat_id FROM users WHERE id = ?", [$u_id]
        )->fetch_column() ?? 0);
        $unread_line_shown = false;

        foreach ($rows as $row) {
            $last_id = (int)$row["id"];
            $is_me = ((int)$row["userid"] === $u_id);

            if ($last_read_id > 0 && !$is_me && $last_id > $last_read_id && !$unread_line_shown) {
                $html .= "<div id='new-message-line' class='error'>Neue Gilden-Nachrichten</div>";
                $unread_line_shown = true;
            }

            $html .= self::render_chat_bubble(
                "guild", $last_id, (int)$row["userid"], $row["username"],
                $row["message"], (int)$row["date"], $this->user, null,
                $reactions_map[$last_id] ?? []
            );
        }

        if ($mark_read && $last_id > 0) {
            $this->db->execute_query("UPDATE users SET last_guild_chat_id = ? WHERE id = ?", [$last_id, $u_id]);
        }

        return [
            "html" => $html,
            "last_id" => $last_id
        ];
    }

    public static function render_share_modal_form(string $header_html, array $hidden_fields, int $my_guild_id,
                                                   bool   $allow_copy = false): string
    {
        $hidden_html = "";
        foreach ($hidden_fields as $name => $value) {
            $hidden_html .= "<input type='hidden' name='" . e((string)$name) . "' value='" . e((string)$value) . "'>\n";
        }

        $guild_radio = ($my_guild_id > 0) ? "
        <label style='display: flex; align-items: center; gap: 6px;'>
            <input type='radio' name='share_target' value='guild' data-on-change='toggleShareTarget'>
            <span>Gilden-Chat</span>
        </label>" : "";

        $copy_btn = $allow_copy
            ? "<button type='button' id='btn-share-copy' data-on-click='copyShareReport'>" . self::wrap_emojis("📋") . " Kopieren</button>"
            : "";

        $copy_fallback = $allow_copy
            ? "<div id='share-copy-fallback' style='display: none; margin-top: 12px;'>
               <small style='display: block; opacity: 0.8; margin-bottom: 4px;'>Code zum Kopieren:</small>
               <input type='text' id='share-copy-output' readonly style='width: 100%;'>
           </div>"
            : "";

        return "
        <div style='padding: 10px; text-align: left; max-width: 440px; margin: 0 auto;'>
            <div style='text-align: center; margin-bottom: 15px;'>
                <span style='font-size: 16px; color: var(--link-color);'>" . self::wrap_emojis($header_html) . "</span>
            </div>
            <form id='form-share-coords' method='POST' action='ajax/share_coords_send.php' data-on-submit='submitShareCoords'>
                $hidden_html
                <label style='display: block; margin-bottom: 6px;'><b>Wo teilen?</b></label>
                <div style='display: flex; gap: 15px; margin-bottom: 15px; flex-wrap: wrap; justify-content: center;'>
                    <label style='display: flex; align-items: center; gap: 6px;'>
                        <input type='radio' name='share_target' value='world' checked data-on-change='toggleShareTarget'>
                        <span>Welt-Chat</span>
                    </label>
                    $guild_radio
                    <label style='display: flex; align-items: center; gap: 6px;'>
                        <input type='radio' name='share_target' value='private' data-on-change='toggleShareTarget'>
                        <span>Privatnachricht</span>
                    </label>
                </div>
                <div id='share-recipient-wrap' style='display: none; margin-bottom: 15px;'>
                    <label style='display: block; margin-bottom: 4px; font-size: 14px;'><b>Empfänger (Spielername):</b></label>
                    <div style='display: flex; gap: 6px; align-items: center;'>
                        <label for='share-recipient-input'></label>
                        <input type='text' name='recipient' id='share-recipient-input' placeholder='Name eingeben...' maxlength='" . MAX_USERNAME_LENGTH . "' style='flex: 1;'>
                        <button type='button' data-on-click='openOverlay' data-url='ajax/userlist.php' data-title='Spielerliste' style='white-space: nowrap; padding: 5px 10px;'>
                            Spielerliste
                        </button>
                    </div>
                </div>
                <div style='display: flex; justify-content: center; gap: 10px;'>
                    <input type='submit' id='btn-share-submit' value='In Chat einfügen'>
                    $copy_btn
                </div>
                $copy_fallback
            </form>
        </div>";
    }

    public static function is_valid_reaction_type(string $type): bool
    {
        return in_array($type, ["news", "world_chat", "chat", "guild_chat"], true);
    }

    public static function can_access_reaction_entity(string $type, int $id, User $user): bool
    {
        if (!self::is_valid_reaction_type($type) || $id <= 0) {
            return false;
        }

        $db = Database::get_instance()->get_connection();
        $uid = $user->get_user_id();
        $gid = $user->get_user_guild_id();

        return match ($type) {
            "news" => (bool)$db->execute_query("SELECT 1 FROM news WHERE id = ? LIMIT 1",
                [$id])->fetch_column(),
            "world_chat" => (bool)$db->execute_query("SELECT 1 FROM world_chat WHERE id = ? AND deleted = 0 LIMIT 1",
                [$id])->fetch_column(),
            "chat" => (bool)$db->execute_query("SELECT 1 FROM messages WHERE id = ? AND (senderid = ? OR receiverid = ?) AND deleted = 0 LIMIT 1",
                [$id, $uid, $uid])->fetch_column(),
            "guild_chat" => ($gid > 0) && $db->execute_query("SELECT 1 FROM guild_chat WHERE id = ? AND guild_id = ? AND deleted = 0 LIMIT 1",
                    [$id, $gid])->fetch_column(),
            default => false
        };
    }
}