<?php
/**
 * One-time migration script: Link old projects to new user IDs
 * Maps projects from old Supabase user_ids to new self-hosted user_ids by matching common patterns
 */
require_once __DIR__ . '/config.php';

header('Content-Type: text/html; charset=utf-8');

$pdo = getDB();

echo "<h2>🔧 Project User Migration</h2>";

// Get all unique user_ids from projects that don't match any users
$stmt = $pdo->query("
    SELECT DISTINCT p.user_id, COUNT(*) as project_count 
    FROM projects p 
    LEFT JOIN users u ON p.user_id = u.id 
    WHERE u.id IS NULL 
    GROUP BY p.user_id
");
$orphanedIds = $stmt->fetchAll();

echo "<h3>Orphaned project user_ids (no matching user):</h3>";
echo "<ul>";
foreach ($orphanedIds as $row) {
    echo "<li><code>{$row['user_id']}</code> — {$row['project_count']} Projekte</li>";
}
echo "</ul>";

// Get all registered users
$stmt = $pdo->query("SELECT id, email, google_id, created_at FROM users ORDER BY created_at");
$users = $stmt->fetchAll();

echo "<h3>Registered users:</h3>";
echo "<ul>";
foreach ($users as $u) {
    echo "<li><code>{$u['id']}</code> — {$u['email']} (Google ID: " . ($u['google_id'] ?: 'none') . ")</li>";
}
echo "</ul>";

// Auto-migrate: If there's only 1 orphaned user_id and 1 registered user, map them
if (count($orphanedIds) >= 1 && count($users) >= 1) {
    echo "<h3>Migration Links:</h3>";
    echo "<p>Klicke auf einen Link um die Projekte zu übertragen:</p>";

    foreach ($orphanedIds as $orphan) {
        foreach ($users as $u) {
            $oldId = urlencode($orphan['user_id']);
            $newId = urlencode($u['id']);
            echo "<p><a href='?migrate=1&old_id={$oldId}&new_id={$newId}'>Übertrage {$orphan['project_count']} Projekte von <code>{$orphan['user_id']}</code> → <code>{$u['email']}</code></a></p>";
        }
    }
}

// Handle migration
if (isset($_GET['migrate']) && isset($_GET['old_id']) && isset($_GET['new_id'])) {
    $oldId = $_GET['old_id'];
    $newId = $_GET['new_id'];

    $stmt = $pdo->prepare("UPDATE projects SET user_id = ? WHERE user_id = ?");
    $stmt->execute([$newId, $oldId]);
    $count = $stmt->rowCount();

    echo "<h3 style='color: green;'>✅ {$count} Projekte übertragen!</h3>";
    echo "<p>Von <code>{$oldId}</code> → <code>{$newId}</code></p>";
    echo "<p><a href='https://let-me-dive-in.com'>Zurück zur App</a></p>";
}
?>