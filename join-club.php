<?php
// One-tap "Join" from the dashboard's club suggestions. Returns JSON: { ok, state, message }.
// Same rules as clubs.php: joining is a request that stays 'pending' until the club owner accepts it,
// and invite-only clubs can't be joined from here.
session_start();
header('Content-Type: application/json; charset=utf-8');

function join_reply($code, $ok, $state, $message) {
    http_response_code($code);
    echo json_encode(array('ok' => $ok, 'state' => $state, 'message' => $message));
    exit();
}

if (!isset($_SESSION['username']) || !empty($_SESSION['needs_profile'])) {
    join_reply(401, false, 'error', 'Please log in again.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    join_reply(405, false, 'error', 'Invalid request.');
}

require("db.php");
require("auth.php");

$me = get_user_row($conn, $_SESSION['username']);
if (!$me) {
    join_reply(401, false, 'error', 'Please log in again.');
}

$id = (int)($_POST['club_id'] ?? 0);
if (!csrf_ok() || $id <= 0) {
    join_reply(403, false, 'error', 'Your session expired. Please refresh and try again.');
}
if (club_is_invite_only($conn, $id)) {
    join_reply(200, false, 'error', 'That club is invite-only.');
}

$r = db_run($conn,
    "INSERT IGNORE INTO club_members (club_id, user_id, role, status)
     SELECT id, ?, 'member', 'pending' FROM clubs WHERE id = ? AND status = 'approved'",
    "ii", array($me['id'], $id));

if ($r['ok'] && $r['affected'] > 0) {
    notify_join_request($conn, $id, $me);
    join_reply(200, true, 'requested', 'Request sent. The club owner will review it.');
}
if ($r['ok']) {
    // already requested, already in, or the club is gone: either way nothing more to do here
    join_reply(200, true, 'requested', "You've already requested or joined that club.");
}
join_reply(500, false, 'error', "Joining clubs isn't set up yet. Please try again later.");