<?php
// Home feed ("From your clubs"). Load after auth.php and events-lib.php.

function feed_kinds() {
    return array(
        'announcement' => array('Announcement', 'megaphone'),
        'reminder'     => array('Reminder', 'bell'),
        'important'    => array('Important', 'alert'),
    );
}

// Newest announcements and events from the clubs this person is an active member of.
// Members-only items are included, because the person is in those clubs.
function club_feed($conn, $userId, $limit, $offset = 0, $type = 'all') {
    $items = array();
    $need  = (int)$limit + (int)$offset;   // each source is fetched far enough to fill this page after merging

    // announcements (works before and after club-announcements.sql)
    if ($type !== 'event') {
    $cc = mysqli_query($conn, "SHOW COLUMNS FROM club_posts LIKE 'kind'");
    $ready = ($cc && mysqli_num_rows($cc) > 0);
    $cols = $ready ? ", p.title, p.kind, p.visibility" : "";

    $pr = db_run($conn,
        "SELECT p.id, p.club_id, p.body, UNIX_TIMESTAMP(p.created_at) AS ts" . $cols . ",
                c.name AS club_name" . (club_identity_ready($conn) ? ", c.logo AS club_logo" : "") . ", u.username, u.first_name, u.last_name, u.photo" . vsel($conn) . "
         FROM club_posts p
         JOIN clubs c ON c.id = p.club_id AND c.status = 'approved'
         JOIN club_members m ON m.club_id = p.club_id AND m.user_id = ? AND m.status = 'active'
         LEFT JOIN users u ON u.id = p.user_id
         ORDER BY p.created_at DESC LIMIT " . $need,
        "i", array((int)$userId));
    foreach ($pr['rows'] as $r) { $r['type'] = 'post'; $items[] = $r; }
    }

    // events that are still ahead, newest posted first
    if ($type !== 'post') {
    $er = events_query($conn, $userId,
        EVENT_END_SQL . " >= ? AND e.club_id IN (SELECT club_id FROM club_members WHERE user_id = ? AND status = 'active')",
        "si", array(event_now_sql(), (int)$userId), "e.created_at DESC", $need);
    foreach ($er['rows'] as $r) { $r['type'] = 'event'; $r['ts'] = (int)($r['created_ts'] ?? 0); $items[] = $r; }
    }

    usort($items, function ($a, $b) { return (int)$b['ts'] <=> (int)$a['ts']; });
    return array_slice($items, (int)$offset, (int)$limit);
}

// one card in the feed
function render_feed_item($it) {
    $clubId = (int)$it['club_id'];
    $tile   = 't' . ($clubId % 3);
    $when   = time_ago($it['ts']);

    if ($it['type'] === 'post') {
        $kinds = feed_kinds();
        $kind  = $it['kind'] ?? 'announcement';
        if (!isset($kinds[$kind])) $kind = 'announcement';
        $members = (($it['visibility'] ?? 'public') === 'members');
        $title   = (string)($it['title'] ?? '');
        // keep paragraph breaks, tidy the rest; the card clamps it and "See more" opens the rest
        $text    = str_replace(array("\r\n", "\r"), "\n", (string)$it['body']);
        $text    = preg_replace('/[ \t]+/u', ' ', $text);
        $text    = preg_replace('/\n{3,}/', "\n\n", $text);
        $text    = str_cut(trim($text), 1500);
        $link    = 'club?id=' . $clubId . '&post=' . (int)$it['id'] . '#post-' . (int)$it['id'];   // opens the club page on this exact post
        ?>
        <article class="hf" data-type="post">
            <a class="hf-open" href="<?php echo e($link); ?>" aria-label="Open this announcement in <?php echo e($it['club_name']); ?>"></a>
            <div class="hf-head">
                <a class="hf-club" href="club?id=<?php echo $clubId; ?>">
                    <?php echo club_tile_html(array('id' => $clubId, 'name' => $it['club_name'], 'logo' => $it['club_logo'] ?? null), 'sm', 'span'); ?>
                    <span><strong><?php echo e($it['club_name']); ?></strong><em>
                        <span class="hf-kind k-<?php echo e($kind); ?>"><?php echo event_icon($kinds[$kind][1]); ?><?php echo e($kinds[$kind][0]); ?></span>
                        <span class="hf-dot">&middot;</span><?php echo e($when); ?>
                        <?php if ($members) { ?><span class="hf-dot">&middot;</span><span class="hf-note"><?php echo event_icon('lock'); ?>Members only</span><?php } ?>
                    </em></span>
                </a>
            </div>
            <?php if ($title !== '') { ?><h3 class="hf-title"><a href="<?php echo e($link); ?>"><?php echo e($title); ?></a></h3><?php } ?>
            <p class="hf-text" data-hf-text><?php echo e($text); ?></p>
            <div class="hf-foot">
                <?php if (user_gone($it)) { ?>
                <span class="hf-by">
                    <span class="faces"><span class="face"><?php echo avatar_inner($it); ?></span></span>
                    <span>By <?php echo name_badge($it); ?></span>
                </span>
                <?php } else { ?>
                <span class="hf-by">
                    <a class="hf-author" href="profile?u=<?php echo e(urlencode($it['username'])); ?>"><span class="faces"><span class="face"><?php echo avatar_inner($it); ?></span></span></a>
                    <span>By <a class="hf-author" href="profile?u=<?php echo e(urlencode($it['username'])); ?>"><?php echo e(full_name($it)); ?></a><?php echo verified_badge($it); ?></span>
                </span>
                <?php } ?>
            </div>
        </article>
        <?php
        return;
    }

    // event
    $id      = (int)$it['id'];
    $state   = event_state($it);
    $s       = event_dt($it['start_at']);
    $going   = (int)$it['going'];
    $cap     = ($it['capacity'] !== null) ? (int)$it['capacity'] : 0;
    $full    = ($cap > 0 && $going >= $cap);
    $meGoing = ((int)$it['me_going'] > 0);
    $members = (($it['visibility'] ?? 'public') === 'members');
    $soon    = event_when_label($it);
    $faces   = $it['faces'] ?? array();
    $desc    = str_replace(array("\r\n", "\r"), "\n", trim((string)($it['description'] ?? '')));
    $desc    = preg_replace('/\s*\n\s*/u', ' ', $desc);
    $desc    = str_cut($desc, 400);
    ?>
    <article class="hf" data-type="event">
        <a class="hf-open" href="event?id=<?php echo $id; ?>" aria-label="Open event: <?php echo e($it['title']); ?>"></a>
        <div class="hf-head">
            <a class="hf-club" href="club?id=<?php echo $clubId; ?>">
                <?php echo club_tile_html(array('id' => $clubId, 'name' => $it['club_name'], 'logo' => $it['club_logo'] ?? null), 'sm', 'span'); ?>
                <span><strong><?php echo e($it['club_name']); ?></strong><em>
                    New event <span class="hf-dot">&middot;</span><?php echo e($when); ?>
                    <?php if ($members) { ?><span class="hf-dot">&middot;</span><span class="hf-note"><?php echo event_icon('lock'); ?>Members only</span><?php } ?>
                    <?php if ($state === 'live') { ?><span class="hf-dot">&middot;</span><span class="hf-note hf-live">Live now</span>
                    <?php } elseif ($soon !== '') { ?><span class="hf-dot">&middot;</span><span class="hf-note"><?php echo e($soon); ?></span><?php } ?>
                </em></span>
            </a>
        </div>

        <div class="hf-event">
            <a class="date-badge" href="event?id=<?php echo $id; ?>" aria-label="<?php echo e($s->format('l, F j')); ?>">
                <small><?php echo e($s->format('M')); ?></small>
                <b><?php echo e($s->format('j')); ?></b>
            </a>
            <div class="hf-ev-main">
                <h3 class="hf-title"><a href="event?id=<?php echo $id; ?>"><?php echo e($it['title']); ?></a></h3>
                <div class="ev-meta">
                    <span><?php echo event_icon('clock'); ?><?php echo e($s->format('D') . ' · ' . event_time_range($it)); ?></span>
                    <span><?php echo event_icon('pin'); ?><?php echo e($it['location']); ?></span>
                </div>
                <?php if ($desc !== '') { ?><p class="hf-text hf-ev-desc"><?php echo e($desc); ?></p><?php } ?>
            </div>
        </div>

        <div class="hf-foot">
            <div class="ev-going">
                <?php if ($faces) { ?>
                    <span class="faces"><?php foreach ($faces as $f) { ?><span class="face"><?php echo avatar_inner($f); ?></span><?php } ?></span>
                <?php } ?>
                <span><?php echo $going === 0 ? 'Be the first to join' : $going . ($cap > 0 ? ' / ' . $cap : '') . ' going'; ?></span>
            </div>
        </div>
    </article>
    <?php
}

// ================= full-length posts =================
// The dashboard card (.hf), for the club page's Announcements and the project page's Progress updates.
// Same look as the dashboard feed; the one difference is that the text is never cut short
// (no line clamp, no "See more"), so the whole post is always visible.

// Post text tidied up the way the dashboard does it (paragraph breaks kept, stray spaces and
// blank runs removed), but never truncated. $links = true also makes http(s) links clickable.
function feed_text_html($text, $links = false) {
    $t = str_replace(array("\r\n", "\r"), "\n", (string)$text);
    $x = preg_replace('/[ \t]+/u', ' ', $t);
    if ($x !== null) $t = $x;
    $x = preg_replace('/\n{3,}/', "\n\n", $t);
    if ($x !== null) $t = $x;
    $h = e(trim($t));
    if ($links) {
        $h = preg_replace_callback('~https?://[^\s<]+~i', function ($m) {
            $url = $m[0];
            $tail = '';
            while ($url !== '' && strpos('.,;:!?)', substr($url, -1)) !== false) {
                $tail = substr($url, -1) . $tail;
                $url = substr($url, 0, -1);
            }
            return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer nofollow">' . $url . '</a>' . $tail;
        }, $h);
    }
    return $h;
}

// One full-length card. Options:
//   dom_id       id attribute (optional)            class        extra class names (optional)
//   tile         HTML of the square mark at the left of the header
//   name         the line next to it (club or project name, plain text)
//   meta         array of HTML bits for the quiet line under the name, joined with the dashboard's dots
//   title        headline (plain text, optional)    text_html    the post text, already safe HTML
//   author       a row with username / first_name / last_name / photo (LEFT JOINed users)
//   author_href  profile link, or '' for no link    actions      HTML shown at the right of the footer (optional)
//   extra_html   HTML shown under the footer (optional; the club page puts the comments here)
function feed_post_full($o) {
    $tile    = (string)($o['tile'] ?? '');
    $name    = (string)($o['name'] ?? '');
    $meta    = isset($o['meta']) && is_array($o['meta']) ? $o['meta'] : array();
    $title   = (string)($o['title'] ?? '');
    $text    = (string)($o['text_html'] ?? '');
    $author  = isset($o['author']) && is_array($o['author']) ? $o['author'] : array();
    $href    = (string)($o['author_href'] ?? '');
    $actions = (string)($o['actions'] ?? '');
    $domId   = (string)($o['dom_id'] ?? '');
    $extra   = (string)($o['class'] ?? '');
    $more    = (string)($o['extra_html'] ?? '');   // optional block under the footer (comments)
    $linked  = (!user_gone($author) && $href !== '');
    ?>
    <article<?php if ($domId !== '') { ?> id="<?php echo e($domId); ?>"<?php } ?> class="hf hf-full<?php echo $extra !== '' ? ' ' . e($extra) : ''; ?>" data-type="post">
        <div class="hf-head">
            <div class="hf-club is-static">
                <?php echo $tile; ?>
                <span><strong><?php echo e($name); ?></strong><em><?php echo implode('<span class="hf-dot">&middot;</span>', $meta); ?></em></span>
            </div>
        </div>
        <?php if ($title !== '') { ?><h3 class="hf-title"><?php echo e($title); ?></h3><?php } ?>
        <p class="hf-text"><?php echo $text; ?></p>
        <div class="hf-foot">
            <?php if (!$linked) { ?>
            <span class="hf-by">
                <span class="faces"><span class="face"><?php echo avatar_inner($author); ?></span></span>
                <span>By <?php echo name_badge($author); ?></span>
            </span>
            <?php } else { ?>
            <span class="hf-by">
                <a class="hf-author" href="<?php echo e($href); ?>"><span class="faces"><span class="face"><?php echo avatar_inner($author); ?></span></span></a>
                <span>By <a class="hf-author" href="<?php echo e($href); ?>"><?php echo e(full_name($author)); ?></a><?php echo verified_badge($author); ?></span>
            </span>
            <?php } ?>
            <?php echo $actions; ?>
        </div>
        <?php echo $more; ?>
    </article>
    <?php
}

// ================= dashboard side rail =================

// Events in the next 7 days from my clubs (members-only included) or that I RSVP'd to, grouped by day.
function rail_week($conn, $userId) {
    $end = event_now();
    $end->modify('+7 days');
    $r = events_query($conn, $userId,
        "e.start_at < ? AND " . EVENT_END_SQL . " >= ? AND (e.club_id IN (SELECT club_id FROM club_members WHERE user_id = ? AND status = 'active') OR e.id IN (SELECT event_id FROM event_rsvps WHERE user_id = ?))",
        "ssii", array($end->format('Y-m-d H:i:s'), event_now_sql(), (int)$userId, (int)$userId),
        "e.start_at ASC", 50);

    $today = event_now()->format('Y-m-d');
    $tom = event_now(); $tom->modify('+1 day'); $tomorrow = $tom->format('Y-m-d');

    $days = array();
    foreach ($r['rows'] as $ev) {
        $d = event_dt($ev['start_at']);
        $key = $d->format('Y-m-d');
        if (!isset($days[$key])) {
            $label = ($key === $today) ? 'Today' : (($key === $tomorrow) ? 'Tomorrow' : $d->format('l'));
            $days[$key] = array('label' => $label, 'date' => $d->format('M j'), 'dow' => ($key === $today) ? 'Today' : $d->format('D'), 'num' => $d->format('j'), 'is_today' => ($key === $today), 'events' => array());
        }
        $days[$key]['events'][] = $ev;
    }
    return $days;
}

// Join requests waiting on clubs I own.
function rail_requests($conn, $userId) {
    $r = db_run($conn,
        "SELECT m.id AS mid, m.club_id, c.name AS club_name,
                u.username, u.first_name, u.last_name, u.course, u.year_level, u.photo" . vsel($conn) . "
         FROM club_members m
         JOIN clubs c ON c.id = m.club_id AND c.status = 'approved'
         JOIN club_members o ON o.club_id = m.club_id AND o.user_id = ? AND o.role = 'owner' AND o.status = 'active'
         JOIN users u ON u.id = m.user_id
         WHERE m.status = 'pending'
         ORDER BY m.joined_at ASC LIMIT 20",
        "i", array((int)$userId));
    return $r['rows'];
}

// A few clubs I haven't joined, favouring the categories of the clubs I'm already in.
function rail_discover($conn, $userId, $myCategories) {
    $cats = array_values(array_unique(array_filter($myCategories)));
    $types = "i";
    $params = array((int)$userId);
    $order = "members DESC";
    if ($cats) {
        $order = "(c.category IN (" . implode(',', array_fill(0, count($cats), '?')) . ")) DESC, members DESC";
        $types .= str_repeat("s", count($cats));
        $params = array_merge($params, $cats);
    }
    $r = db_run($conn,
        "SELECT c.id, c.name, c.category" . (club_identity_ready($conn) ? ", c.logo" : "") . ",
                (SELECT COUNT(*) FROM club_members x WHERE x.club_id = c.id AND x.status = 'active') AS members
         FROM clubs c
         WHERE c.status = 'approved'" . (club_identity_ready($conn) ? " AND c.invite_only = 0" : "") . " AND c.id NOT IN (SELECT club_id FROM club_members WHERE user_id = ?)
         ORDER BY " . $order . ", c.id DESC LIMIT 50",
        $types, $params);
    return $r['rows'];
}


// One club picked for the day and shown to everyone who hasn't joined it.
// The seed is today's date, so it stays the same all day and changes tomorrow.
function rail_featured($conn, $userId) {
    $seed = (int)date('Ymd');
    $r = db_run($conn,
        "SELECT c.id, c.name, c.category, c.description" . (club_identity_ready($conn) ? ", c.logo" : "") . ",
                (SELECT COUNT(*) FROM club_members x WHERE x.club_id = c.id AND x.status = 'active') AS members
         FROM clubs c
         WHERE c.status = 'approved'" . (club_identity_ready($conn) ? " AND c.invite_only = 0" : "") . " AND c.id NOT IN (SELECT club_id FROM club_members WHERE user_id = ?)
         ORDER BY RAND(" . $seed . ") LIMIT 1",
        "i", array((int)$userId));
    if (empty($r['rows'])) return null;
    $club = $r['rows'][0];
    $txt = trim((string)($club['description'] ?? ''));
    if (function_exists('mb_strimwidth')) {
        $club['blurb'] = mb_strimwidth($txt, 0, 130, '...', 'UTF-8');
    } else {
        $club['blurb'] = (strlen($txt) > 130) ? substr($txt, 0, 127) . '...' : $txt;
    }
    return $club;
}