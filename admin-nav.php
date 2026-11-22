<?php
// Tabs shared by the admin pages. Expects $conn and $adminActive ('verifications', 'clubs', 'projects' or 'events').
$__vc = verify_pending_count($conn);
$__cc = 0;
$__r = db_run($conn, "SELECT COUNT(*) AS n FROM clubs WHERE status = 'pending'");
if ($__r['ok'] && $__r['rows']) $__cc = (int)$__r['rows'][0]['n'];
// warn if notifications.type is an ENUM: new notification types would fail to save
$__enumWarn = false;
$__c = @mysqli_query($conn, "SHOW COLUMNS FROM notifications LIKE 'type'");
if ($__c && ($__col = mysqli_fetch_assoc($__c))) {
    $__enumWarn = (strpos(strtolower((string)($__col['Type'] ?? '')), 'enum(') === 0);
}
?>
<?php if ($__enumWarn) { ?>
<div role="alert" style="margin:0 0 14px;padding:12px 14px;border-radius:10px;background:#fff4e5;color:#7a4a00;border:1px solid #f0c987;font-size:14px;line-height:1.45">
    <strong>Some notifications may not be saving.</strong> The <code>notifications.type</code> column is an ENUM. Run <code>notifications-type-fix.sql</code> in phpMyAdmin once, and this message will go away.
</div>
<?php } ?>
<nav class="admin-tabs" aria-label="Admin sections">
    <a href="admin-verifications"<?php echo ($adminActive === 'verifications') ? ' class="on" aria-current="page"' : ''; ?>>Verifications<?php if ($__vc > 0) { ?><span class="n"><?php echo $__vc; ?></span><?php } ?></a>
    <a href="admin-clubs"<?php echo ($adminActive === 'clubs') ? ' class="on" aria-current="page"' : ''; ?>>Clubs<?php if ($__cc > 0) { ?><span class="n"><?php echo $__cc; ?></span><?php } ?></a>
    <a href="admin-projects"<?php echo ($adminActive === 'projects') ? ' class="on" aria-current="page"' : ''; ?>>Projects</a>
    <a href="admin-events"<?php echo ($adminActive === 'events') ? ' class="on" aria-current="page"' : ''; ?>>Events</a>
</nav>