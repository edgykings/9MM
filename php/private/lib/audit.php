<?php
/**
 * Activity log: who changed what in the admin panel, and when.
 * Entries are only ever added (there is no delete in the admin panel).
 * Passwords, the setup code and the Farvision key are never written here.
 */

function audit_db(): PDO {
    static $ready = false;
    $pdo = db();
    if (!$ready) {
        $pdo->exec('CREATE TABLE IF NOT EXISTS audit (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            at TEXT NOT NULL,
            actor TEXT NOT NULL,
            area TEXT NOT NULL,
            action TEXT NOT NULL,
            summary TEXT NOT NULL,
            details TEXT,
            ip TEXT
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS audit_at ON audit(at)');
        $ready = true;
    }
    return $pdo;
}

/** Add one entry. $details: list of "what changed" lines. */
function audit_log(string $actor, string $area, string $action, string $summary, array $details = []): void {
    try {
        audit_db()->prepare('INSERT INTO audit (at, actor, area, action, summary, details, ip) VALUES (?,?,?,?,?,?,?)')
            ->execute([date('Y-m-d H:i:s'), $actor ?: 'unknown', $area, $action, mb_substr($summary, 0, 300),
                       $details ? json_encode(array_slice($details, 0, 60), JSON_UNESCAPED_UNICODE) : null,
                       mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64)]);
    } catch (Throwable $e) {
        error_log('[audit] ' . $e->getMessage()); // never block the admin because of the log
    }
}

/** Everything an admin action can change, captured before the action runs. */
function audit_snapshot(): array {
    return [
        // Saved values on top of the defaults, read fresh (not the cached copy), so a first
        // save only logs what was really changed.
        'content'  => array_replace(default_content(), json_load('content')),
        'settings' => array_replace_recursive(default_settings(), json_load('settings')),
        'users'    => array_map(fn($u) => $u['email'], users()),
    ];
}

/** Friendly names for what admins edit. Unknown keys fall back to the key itself. */
function audit_label(string $path): string {
    static $L = [
        'hero_eyebrow' => 'Hero: line above the headline', 'hero_title' => 'Hero: headline', 'hero_subtitle' => 'Hero: line under the headline',
        'metro_note' => 'Metro note', 'three_sides_open' => '"Three sides open" line', 'price_note' => 'Price note', 'terrace_text' => 'Terrace text',
        'amenities_count' => 'Amenity count', 'phone' => 'Phone number', 'email' => 'Email address', 'whatsapp' => 'WhatsApp number',
        'site_address' => 'Site address', 'map_query' => 'Google Maps search', 'developer_address' => 'Realmark address', 'developer_phone' => 'Realmark phone',
        'rera_number' => 'RERA number', 'disclaimer' => 'Disclaimer', 'privacy_text' => 'Privacy policy', 'copyright' => 'Copyright line', 'site_credit' => 'Website credit', 'autoreply_subject' => 'Thank-you email subject', 'autoreply_body' => 'Thank-you email message', 'autoreply_on' => 'Thank-you email to visitors',
        'banner_text' => 'Top banner text', 'banner_link' => 'Top banner link', 'blog_url' => 'Blog link', 'main_site_url' => 'Main website link',
        'faq' => 'FAQ', 'homes' => 'Residences', 'gallery' => 'Gallery', 'plans' => 'Floor plans', 'legacy' => 'Brand Legacy', 'reviews' => 'Customer reviews',
        'near_images' => 'NEAR images', 'social' => 'Social links', 'masterplan' => 'Master plan image', 'masterplan_final' => 'Master plan marked final',
        'mp_map' => 'Master plan on aerial view', 'map_image' => 'Location map screenshot', 'brochure' => 'Brochure PDF',
        'hero_video' => 'Hero video', 'hero_video_mobile' => 'Hero video (phones)', 'hero_poster' => 'Hero video still',
        'walkthrough_video' => 'Walkthrough film', 'walkthrough_poster' => 'Walkthrough film still', 'video_url' => 'Walkthrough YouTube link',
        'show_prices' => 'Show prices', 'banner_on' => 'Top banner', 'form_paused' => 'Enquiry form paused', 'show_todo_tags' => 'Yellow "missing content" tags',
        'sold_out' => 'Sold out', 'tracking' => 'Ad tracking', 'gtm_id' => 'Google Tag Manager ID', 'meta_pixel_id' => 'Meta Pixel ID', 'ga4_id' => 'GA4 ID',
        'ai_labels' => '"Artist\'s impression" tags', 'reviews_on' => 'Customer reviews section',
    ];
    $parts = explode('.', $path);
    $out = [];
    foreach ($parts as $i => $p) {
        if (ctype_digit($p)) { $out[] = '#' . ((int)$p + 1); continue; }
        $out[] = $L[$p] ?? str_replace('_', ' ', $p);
    }
    return implode(' › ', $out);
}

function audit_show($v): string {
    if (is_bool($v)) return $v ? 'on' : 'off';
    if ($v === null || $v === '') return '(blank)';
    if (is_array($v)) return '(' . count($v) . ' items)';
    $v = preg_replace('/\s+/', ' ', (string)$v);
    return mb_strlen($v) > 70 ? '"' . mb_substr($v, 0, 67) . '…"' : '"' . $v . '"';
}

/** Lines describing how $a became $b ("Phone number: "…" → "…""). */
function audit_diff($a, $b, string $path = ''): array {
    // Text boxes send Windows line breaks; the same text with other line breaks is not a change.
    if (is_string($a)) $a = str_replace("\r\n", "\n", $a);
    if (is_string($b)) $b = str_replace("\r\n", "\n", $b);
    if ($a === $b) return [];
    $isList = fn($x) => is_array($x) && ($x === [] || array_keys($x) === range(0, count($x) - 1));
    if (is_array($a) && is_array($b)) {
        // Lists of things (gallery, FAQ, legacy…): say what was added or removed, then field changes.
        if ($isList($a) && $isList($b) && count($a) !== count($b)) {
            $lines = [audit_label($path) . ': ' . count($a) . ' → ' . count($b) . ' items'];
            for ($i = 0; $i < min(count($a), count($b)); $i++) $lines = array_merge($lines, audit_diff($a[$i], $b[$i], "$path.$i"));
            return $lines;
        }
        $lines = [];
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
            $lines = array_merge($lines, audit_diff($a[$k] ?? null, $b[$k] ?? null, $path === '' ? (string)$k : "$path.$k"));
        }
        return $lines;
    }
    $label = audit_label($path);
    $long = (is_string($a) && mb_strlen($a) > 70) || (is_string($b) && mb_strlen($b) > 70);
    if ($long) return [$label . ': text edited (' . mb_strlen((string)$a) . ' → ' . mb_strlen((string)$b) . ' characters)'];
    if (is_string($b) && preg_match('~^uploads/~', $b)) return [$label . ': new file uploaded'];
    return [$label . ': ' . audit_show($a) . ' → ' . audit_show($b)];
}

/** Area shown in the log for each admin action. */
function audit_area(string $action): string {
    $map = ['content' => 'Content', 'switches' => 'Switches', 'tracking' => 'Ad tracking',
            'password' => 'Account', 'add_user' => 'Account', 'remove_user' => 'Account',
            'retry' => 'Leads', 'retry_all' => 'Leads'];
    return $map[$action] ?? 'Images & files';
}

/** Called once a POST action has finished: logs what actually changed. */
function audit_after_action(string $actor, string $action, array $before): void {
    if ($action === '') return;
    $after = audit_snapshot();
    $f = $_SESSION['flash'] ?? null;
    $failed = is_array($f) && ($f[0] ?? '') === 'err';
    $msg = is_array($f) ? (string)($f[1] ?? '') : '';
    $lines = array_merge(audit_diff($before['content'], $after['content']), audit_diff($before['settings'], $after['settings']));

    switch ($action) {
        case 'password':
            if (!$failed) audit_log($actor, 'Account', $action, 'Changed own password');
            return;
        case 'add_user':
            foreach (array_diff($after['users'], $before['users']) as $u) audit_log($actor, 'Account', $action, "Added admin user $u");
            return;
        case 'remove_user':
            foreach (array_diff($before['users'], $after['users']) as $u) audit_log($actor, 'Account', $action, "Removed admin user $u");
            return;
        case 'retry':
            audit_log($actor, 'Leads', $action, 'Retried lead #' . (int)($_POST['id'] ?? 0) . ' to Farvision' . ($msg ? ": $msg" : ''));
            return;
        case 'retry_all':
            audit_log($actor, 'Leads', $action, $msg ?: 'Retried failed leads to Farvision');
            return;
    }
    if (!$lines) {
        if ($failed) audit_log($actor, audit_area($action), $action, 'Tried to save, nothing changed: ' . $msg);
        return; // saved without changing anything: nothing to log
    }
    $summary = count($lines) === 1 ? $lines[0] : count($lines) . ' changes in ' . audit_area($action);
    if ($failed && $msg) $summary .= ' (with a warning: ' . $msg . ')';
    audit_log($actor, audit_area($action), $action, $summary, $lines);
}
