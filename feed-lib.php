<?php
// Home feed: "All" (campus_feed) and "My clubs" (club_feed). Load after auth.php and events-lib.php.

function feed_kinds() {
    return array(
        'announcement' => array('Announcement', 'megaphone'),
        'reminder'     => array('Reminder', 'bell'),
        'important'    => array('Important', 'alert'),
    );
}

// The "My clubs" tab: newest announcements and events from the clubs this person is an active member of.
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

// ================= "All" (the campus feed) =================
// The same feed for everyone, whether or not they have joined a club: upcoming events, popular announcements
// and newly created clubs from across campus, mixed together. Members-only posts and events appear only
// for people who are in that club, and invite-only clubs stay out of sight for everyone else.
// The "My clubs" tab (club_feed) is the filtered view of just their own clubs.

// Does this person belong to at least one approved club? (decides which feed the home page shows)
function user_has_clubs($conn, $userId) {
    $r = db_run($conn,
        "SELECT 1 AS x FROM club_members m JOIN clubs c ON c.id = m.club_id AND c.status = 'approved'
         WHERE m.user_id = ? AND m.status = 'active' LIMIT 1",
        "i", array((int)$userId));
    return !empty($r['rows']);
}

// Mixed list for $type = 'all' ('event' | 'post' | 'club' narrow it to one kind). Same paging as club_feed().
function campus_feed($conn, $userId, $limit, $offset = 0, $type = 'all') {
    $uid = (int)$userId;
    $identity = club_identity_ready($conn);
    $events = array();
    $posts = array();
    $clubs = array();

    // upcoming events in the next 30 days, soonest first (events_query already hides members-only events from non-members)
    if ($type === 'all' || $type === 'event') {
        $end = event_now();
        $end->modify('+30 days');
        $er = events_query($conn, $uid,
            EVENT_END_SQL . " >= ? AND e.start_at < ?",
            "ss", array(event_now_sql(), $end->format('Y-m-d H:i:s')), "e.start_at ASC, e.id ASC", 40);
        foreach ($er['rows'] as $r) {
            $r['type'] = 'event';
            $r['ts'] = (int)($r['created_ts'] ?? 0);
            $r['trending'] = true;
            $events[] = $r;
        }
    }

    // popular announcements from the last 30 days: more comments and newer rank higher
    // (public ones, plus members-only ones from clubs this person is in)
    if ($type === 'all' || $type === 'post') {
        $cc = mysqli_query($conn, "SHOW COLUMNS FROM club_posts LIKE 'kind'");
        $ready = ($cc && mysqli_num_rows($cc) > 0);
        $tc = mysqli_query($conn, "SHOW TABLES LIKE 'club_post_comments'");
        $cmtReady = ($tc && mysqli_num_rows($tc) > 0);
        $mine = "SELECT club_id FROM club_members WHERE user_id = ? AND status = 'active'";
        $pTypes = ($identity ? "i" : "") . ($ready ? "i" : "");
        $pArgs = array();
        if ($identity) $pArgs[] = $uid;
        if ($ready)    $pArgs[] = $uid;
        $pr = db_run($conn,
            "SELECT p.id, p.club_id, p.body, UNIX_TIMESTAMP(p.created_at) AS ts" . ($ready ? ", p.title, p.kind, p.visibility" : "") . ",
                    " . ($cmtReady ? "(SELECT COUNT(*) FROM club_post_comments pc WHERE pc.post_id = p.id)" : "0") . " AS comments,
                    c.name AS club_name" . ($identity ? ", c.logo AS club_logo" : "") . ", u.username, u.first_name, u.last_name, u.photo" . vsel($conn) . "
             FROM club_posts p
             JOIN clubs c ON c.id = p.club_id AND c.status = 'approved'" . ($identity ? " AND (c.invite_only = 0 OR c.id IN (" . $mine . "))" : "") . "
             LEFT JOIN users u ON u.id = p.user_id
             WHERE p.created_at > (NOW() - INTERVAL 30 DAY)" . ($ready ? " AND (p.visibility = 'public' OR p.club_id IN (" . $mine . "))" : "") . "
             ORDER BY p.created_at DESC LIMIT 120",
            $pTypes, $pArgs);
        $now = time();
        foreach ($pr['rows'] as $r) {
            $r['type'] = 'post';
            $r['trending'] = true;
            $hours = max(0, ($now - (int)$r['ts']) / 3600);
            $r['score'] = (1 + 2 * (int)$r['comments']) / pow($hours + 6, 1.3);
            $posts[] = $r;
        }
        usort($posts, function ($a, $b) { return $b['score'] <=> $a['score']; });
        $posts = array_slice($posts, 0, 40);
    }

    // clubs created most recently that anyone can join
    if ($type === 'all' || $type === 'club') {
        $cr = db_run($conn,
            "SELECT c.id, c.name, c.category, c.description, UNIX_TIMESTAMP(c.created_at) AS ts" . ($identity ? ", c.logo" : "") . ",
                    (SELECT COUNT(*) FROM club_members x WHERE x.club_id = c.id AND x.status = 'active') AS members
             FROM clubs c
             WHERE c.status = 'approved'" . ($identity ? " AND c.invite_only = 0" : "") . "
               AND c.id NOT IN (SELECT club_id FROM club_members WHERE user_id = ?)
             ORDER BY c.created_at DESC, c.id DESC LIMIT 15",
            "i", array($uid));
        foreach ($cr['rows'] as $r) {
            $r['type'] = 'club';
            $r['club_id'] = $r['id'];
            $r['trending'] = true;
            $clubs[] = $r;
        }
    }

    // take one of each kind in turn so no kind buries the others
    $items = array();
    $lists = array($events, $posts, $clubs);
    $more = true;
    for ($i = 0; $more; $i++) {
        $more = false;
        foreach ($lists as $l) {
            if (isset($l[$i])) { $items[] = $l[$i]; $more = true; }
        }
    }
    return array_slice($items, (int)$offset, (int)$limit);
}

// one card in the feed
function render_feed_item($it) {
    $clubId = (int)$it['club_id'];
    $tile   = 't' . ($clubId % 3);
    $when   = time_ago($it['ts']);
    $trend  = !empty($it['trending']);   // set by the campus feed ("All"); the "My clubs" feed leaves it off

    if ($it['type'] === 'club') {
        $n    = (int)$it['members'];
        $desc = trim(preg_replace('/\s+/u', ' ', (string)($it['description'] ?? '')));
        $desc = str_cut($desc, 300);
        ?>
        <article class="hf" data-type="club">
            <a class="hf-open" href="club?id=<?php echo $clubId; ?>" aria-label="Open club: <?php echo e($it['name']); ?>"></a>
            <div class="hf-head">
                <a class="hf-club" href="club?id=<?php echo $clubId; ?>">
                    <?php echo club_tile_html($it, 'sm', 'span'); ?>
                    <span><strong><?php echo e($it['name']); ?></strong><em>
                        <span class="hf-kind k-new"><?php echo event_icon('users'); ?>New club</span>
                        <span class="hf-dot">&middot;</span><?php echo e($when); ?>
                        <span class="hf-dot">&middot;</span><?php echo e($it['category']); ?>
                    </em></span>
                </a>
            </div>
            <?php if ($desc !== '') { ?><p class="hf-text"><?php echo e($desc); ?></p><?php } ?>
            <div class="hf-foot">
                <span class="hf-by"><span><?php echo $n === 0 ? 'Be the first to join' : $n . ' member' . ($n === 1 ? '' : 's'); ?></span></span>
            </div>
        </article>
        <?php
        return;
    }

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
                        <?php if ($trend && (int)($it['comments'] ?? 0) > 0) { $cn = (int)$it['comments']; ?><span class="hf-dot">&middot;</span><span class="hf-note"><?php echo $cn; ?> comment<?php echo $cn === 1 ? '' : 's'; ?></span><?php } ?>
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
            <?php
            // an event can have no hosting club; then the card shows who posted it, with no club link
            $hasClub = ($clubId > 0);
            $hostName = $hasClub ? (string)$it['club_name'] : event_host_name($it);
            ?>
            <<?php echo $hasClub ? 'a class="hf-club" href="club?id=' . $clubId . '"' : 'div class="hf-club is-static"'; ?>>
                <?php echo club_tile_html(array('id' => $hasClub ? $clubId : $id, 'name' => $hostName, 'logo' => $it['club_logo'] ?? null), 'sm', 'span'); ?>
                <span><strong><?php echo e($hostName); ?></strong><em>
                    <?php echo $trend ? 'Upcoming event' : 'New event ' . '<span class="hf-dot">&middot;</span>' . e($when); ?>
                    <?php if ($members) { ?><span class="hf-dot">&middot;</span><span class="hf-note"><?php echo event_icon('lock'); ?>Members only</span><?php } ?>
                    <?php if ($state === 'live') { ?><span class="hf-dot">&middot;</span><span class="hf-note hf-live">Live now</span>
                    <?php } elseif ($soon !== '') { ?><span class="hf-dot">&middot;</span><span class="hf-note"><?php echo e($soon); ?></span><?php } ?>
                </em></span>
            </<?php echo $hasClub ? 'a' : 'div'; ?>>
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

// ================= club suggestions (home page, before they've joined a club) =================

// Up to $n clubs anyone can request to join, most popular first, skipping any club this person already
// belongs to or has asked to join. Invite-only clubs are never suggested.
function suggest_clubs($conn, $userId, $n = 4) {
    $identity = club_identity_ready($conn);
    $r = db_run($conn,
        "SELECT c.id, c.name, c.category, c.description" . ($identity ? ", c.logo" : "") . ",
                (SELECT COUNT(*) FROM club_members x WHERE x.club_id = c.id AND x.status = 'active') AS members
         FROM clubs c
         WHERE c.status = 'approved'" . ($identity ? " AND c.invite_only = 0" : "") . "
           AND c.id NOT IN (SELECT club_id FROM club_members WHERE user_id = ?)
         ORDER BY members DESC, c.created_at DESC, c.id DESC LIMIT " . max(1, (int)$n),
        "i", array((int)$userId));
    return $r['rows'];
}

// The row of cards: logo, name, category and size, and a Join button that works without leaving the page
// (the dashboard script sends it to join-club.php; without JavaScript it falls back to the normal join form).
function render_club_suggestions($clubs, $heading = 'Clubs to join') {
    if (!$clubs) return;
    ?>
    <section class="cs" id="clubSuggest" aria-label="<?php echo e($heading); ?>">
        <div class="cs-head">
            <h3><?php echo e($heading); ?></h3>
            <div class="cs-tools">
                <span class="cs-nav" hidden>
                    <button type="button" data-dir="-1" aria-label="Previous clubs">&#8249;</button>
                    <button type="button" data-dir="1" aria-label="More clubs">&#8250;</button>
                </span>
                <a href="clubs">Browse all</a>
            </div>
        </div>
        <div class="cs-row">
            <?php foreach ($clubs as $c) { $m = (int)$c['members']; ?>
                <form class="cs-card" method="POST" action="clubs" data-club="<?php echo (int)$c['id']; ?>">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="club_id" value="<?php echo (int)$c['id']; ?>">
                    <input type="hidden" name="action" value="join">
                    <a class="cs-main" href="club?id=<?php echo (int)$c['id']; ?>">
                        <?php echo club_tile_html($c, '', 'span'); ?>
                        <strong><?php echo e($c['name']); ?></strong>
                        <em><?php echo e($c['category']); ?> &middot; <?php echo $m; ?> member<?php echo $m === 1 ? '' : 's'; ?></em>
                    </a>
                    <button type="submit" class="btn-sm btn-dark cs-join">Join</button>
                </form>
            <?php } ?>
        </div>
        <p class="cs-note" id="csNote" aria-live="polite">Clubs approve new members, so you'll get a notification once you're in.</p>
    </section>
    <?php
}


// ================= getting-started checklist (home page) =================

// The four first steps for a new account, each marked done from what's already in the database.
// Returns array of steps: key, title, text, done, href, cta, note (small extra line, optional).
function getting_started_steps($conn, $user) {
    $uid = (int)$user['id'];

    // 1. a club: asking to join counts, because getting approved isn't up to them
    $cm = db_run($conn,
        "SELECT status FROM club_members WHERE user_id = ? ORDER BY (status = 'active') DESC LIMIT 1",
        "i", array($uid));
    $clubDone = !empty($cm['rows']);
    $clubNote = ($clubDone && $cm['rows'][0]['status'] === 'pending') ? 'Request sent. Waiting for the club owner to accept.' : '';

    // 2. profile: photo, bio, course or year, and interests (links stay optional)
    $missing = array();
    if (empty($user['photo']))     $missing[] = 'a photo';
    if (empty($user['bio']))       $missing[] = 'a bio';
    if (empty($user['course']) && empty($user['year_level'])) $missing[] = 'your course';
    if (empty($user['interests'])) $missing[] = 'interests';
    $profileDone = !$missing;
    $profileNote = '';
    if ($missing) {
        $last = array_pop($missing);
        $profileNote = 'Still to add: ' . ($missing ? implode(', ', $missing) . ' and ' : '') . $last . '.';
    }

    // 3. an event they RSVP'd to
    $rs = db_run($conn, "SELECT 1 AS x FROM event_rsvps WHERE user_id = ? LIMIT 1", "i", array($uid));
    $rsvpDone = !empty($rs['rows']);

    // 4. a project: they started one, applied to one, or joined one
    $pj = db_run($conn, "SELECT 1 AS x FROM project_members WHERE user_id = ? LIMIT 1", "i", array($uid));
    $projDone = !empty($pj['rows']);

    return array(
        array('key' => 'club',    'title' => 'Join your first club',        'text' => 'Get announcements and events from people who share your interests.', 'done' => $clubDone,    'href' => 'clubs',        'cta' => 'Find a club',     'note' => $clubNote),
        array('key' => 'profile', 'title' => 'Complete your profile',       'text' => 'A photo and a few details help others know who you are.',            'done' => $profileDone, 'href' => 'edit-profile', 'cta' => 'Edit profile',    'note' => $profileNote),
        array('key' => 'event',   'title' => 'Sign up for an event',        'text' => 'See what\'s on this month and tap Going on one that looks fun.',     'done' => $rsvpDone,    'href' => 'events',       'cta' => 'Browse events',   'note' => ''),
        array('key' => 'project', 'title' => 'Find teammates for a project', 'text' => 'Start a project or apply to one that needs your skills.',            'done' => $projDone,    'href' => 'projects',     'cta' => 'See projects',    'note' => ''),
    );
}

// The card. Renders nothing once every step is done.
function render_getting_started($steps) {
    $total = count($steps);
    $done = 0;
    $next = -1;
    foreach ($steps as $i => $s) {
        if ($s['done']) { $done++; } elseif ($next < 0) { $next = $i; }
    }
    if ($done >= $total) return;
    $pct = (int)round($done / $total * 100);
    ?>
    <section class="gs" id="gettingStarted" aria-labelledby="gsTitle">
        <div class="gs-mini" id="gsMini" hidden>
            <span class="gs-mini-label">Get started</span>
            <span class="gs-mini-sep" aria-hidden="true">&middot;</span>
            <span class="gs-mini-count"><?php echo $done; ?> of <?php echo $total; ?></span>
            <div class="gs-mini-bar" aria-hidden="true"><i style="width:<?php echo $pct; ?>%"></i></div>
            <button type="button" class="gs-show" id="gsShow" aria-expanded="false" aria-controls="gsFull" aria-label="Show the getting started checklist, <?php echo $done; ?> of <?php echo $total; ?> done">Show</button>
        </div>
        <div class="gs-full" id="gsFull">
        <div class="gs-top">
            <div>
                <h2 id="gsTitle">Get started</h2>
                <p><?php echo $done === 0 ? 'Four quick steps to get the most out of Camigo.' : ($done === 1 ? 'Nice start. ' : 'Keep going. ') . ($total - $done) . ' to go.'; ?></p>
            </div>
            <button type="button" class="gs-hide" id="gsHide" aria-expanded="true" aria-controls="gsFull" aria-label="Collapse the getting started checklist">Hide</button>
        </div>
        <div class="gs-bar-row">
            <div class="gs-bar" role="progressbar" aria-valuemin="0" aria-valuemax="<?php echo $total; ?>" aria-valuenow="<?php echo $done; ?>" aria-label="Getting started progress">
                <i style="width:<?php echo $pct; ?>%"></i>
            </div>
            <span class="gs-count"><?php echo $done; ?> of <?php echo $total; ?></span>
        </div>
        <ul class="gs-list">
            <?php foreach ($steps as $i => $s) { ?>
                <li class="gs-item<?php echo $s['done'] ? ' is-done' : ''; ?><?php echo $i === $next ? ' is-next' : ''; ?>">
                    <span class="gs-mark" aria-hidden="true"><?php echo $s['done'] ? event_icon('check') : ($i + 1); ?></span>
                    <div class="gs-body">
                        <strong><?php echo e($s['title']); ?><span class="gs-sr"><?php echo $s['done'] ? ' (done)' : ''; ?></span></strong>
                        <?php if (!$s['done']) { ?><em><?php echo e($s['text']); ?></em><?php } ?>
                        <?php if ($s['note'] !== '') { ?><em class="gs-note"><?php echo e($s['note']); ?></em><?php } ?>
                    </div>
                    <?php if (!$s['done']) { ?>
                        <a class="btn-sm <?php echo $i === $next ? 'btn-dark' : 'btn-ghost'; ?> gs-go" href="<?php echo e($s['href']); ?>"><?php echo e($s['cta']); ?></a>
                    <?php } ?>
                </li>
            <?php } ?>
        </ul>
        </div>
    </section>
    <?php
}