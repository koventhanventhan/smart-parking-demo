<?php
declare(strict_types=1);
require __DIR__ . '/../src/FeeCalculator.php';

/*
 * Smart Parking Demo System — independent demo by Goventhan Gunaratnam.
 * Standalone PHP + SQLite so it runs anywhere with:  php -S localhost:8080 -t public
 * Production mapping: Laravel + MySQL central API, C#/.NET site service for
 * ANPR cameras and barriers (see dotnet/ and laravel/ folders, README.md).
 */

$dbPath = __DIR__ . '/../database/demo.sqlite';
$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$db->exec("CREATE TABLE IF NOT EXISTS locations (
    id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL,
    capacity INTEGER NOT NULL, hourly_rate REAL NOT NULL,
    grace_minutes INTEGER NOT NULL DEFAULT 15, daily_cap REAL NOT NULL DEFAULT 50)");
$db->exec("CREATE TABLE IF NOT EXISTS trips (
    id INTEGER PRIMARY KEY AUTOINCREMENT, plate TEXT NOT NULL,
    location_id INTEGER NOT NULL, duration_minutes INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'active', anpr_confidence REAL NOT NULL DEFAULT 99,
    fee REAL NOT NULL DEFAULT 0)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_trips_plate_status ON trips(plate, status)");
$db->exec("CREATE TABLE IF NOT EXISTS payments (
    id INTEGER PRIMARY KEY AUTOINCREMENT, trip_id INTEGER NOT NULL,
    amount REAL NOT NULL, method TEXT NOT NULL, reference TEXT NOT NULL,
    idempotency_key TEXT NOT NULL UNIQUE)");
$db->exec("CREATE TABLE IF NOT EXISTS events (
    id INTEGER PRIMARY KEY AUTOINCREMENT, message TEXT NOT NULL)");
$db->exec("CREATE TABLE IF NOT EXISTS sync_queue (
    id INTEGER PRIMARY KEY AUTOINCREMENT, event_type TEXT NOT NULL, payload TEXT NOT NULL)");
$db->exec("CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)");

function seed(PDO $db): void
{
    $count = (int) $db->query('SELECT COUNT(*) FROM locations')->fetchColumn();
    if ($count > 0) return;
    $loc = $db->prepare('INSERT INTO locations (name, capacity, hourly_rate) VALUES (?, ?, ?)');
    $locationIds = [];
    foreach ([['JLT', 220, 10], ['Al Qasba', 350, 5], ['The Beach JBR', 480, 20], ['Global Village', 900, 10]] as $row) {
        $loc->execute($row);
        $locationIds[] = (int) $db->lastInsertId(); // ids keep rising after a reset, so never hard-code 1, 2, 3
    }
    $trip = $db->prepare('INSERT INTO trips (plate, location_id, duration_minutes, status, anpr_confidence) VALUES (?, ?, ?, ?, ?)');
    $trip->execute(['DXB A 12345', $locationIds[0], 75, 'active', 98.4]);
    $trip->execute(['SHJ B 67890', $locationIds[1], 20, 'active', 97.1]);
    $trip->execute(['DXB C 54321', $locationIds[2], 140, 'active', 99.2]);
    $db->exec("INSERT OR IGNORE INTO settings (key, value) VALUES ('offline', '0')");
    logEvent($db, 'Demo seeded. ANPR cameras connected.');
}

function isOffline(PDO $db): bool
{
    $v = $db->query("SELECT value FROM settings WHERE key = 'offline'")->fetchColumn();
    return $v === '1';
}

function logEvent(PDO $db, string $message, bool $queueIfOffline = true): void
{
    $db->prepare('INSERT INTO events (message) VALUES (?)')->execute([$message]);
    if ($queueIfOffline && isOffline($db)) {
        $db->prepare('INSERT INTO sync_queue (event_type, payload) VALUES (?, ?)')
           ->execute(['event', json_encode(['message' => $message])]);
    }
}

/** Create a trip from an ANPR read. Returns [ok, message]. */
function anprEntry(PDO $db, string $plate, int $locationId, float $confidence): array
{
    $plate = strtoupper(trim($plate));
    if ($plate === '') return [false, 'Entry blocked: plate is empty.'];
    $locStmt = $db->prepare('SELECT id FROM locations WHERE id = ?');
    $locStmt->execute([$locationId]);
    if (!$locStmt->fetch()) return [false, "Entry blocked: unknown location_id {$locationId}. Send a location name instead."];
    $stmt = $db->prepare("SELECT id FROM trips WHERE plate = ? AND status != 'exited'");
    $stmt->execute([$plate]);
    if ($stmt->fetch()) {
        $msg = "Duplicate trip blocked for {$plate}.";
        logEvent($db, $msg);
        return [false, $msg];
    }
    $status = $confidence < 80 ? 'review' : 'active';
    $db->prepare('INSERT INTO trips (plate, location_id, status, anpr_confidence) VALUES (?, ?, ?, ?)')
       ->execute([$plate, $locationId, $status, $confidence]);
    $msg = $status === 'review'
        ? "Low ANPR confidence ({$confidence}%) for {$plate}: sent to manual review."
        : "ANPR entry created for {$plate}. Barrier opened.";
    logEvent($db, $msg);
    return [true, $msg];
}

seed($db);
$flash = '';

/* ---- JSON API (used by the C# site service) ---- */
if (($_GET['api'] ?? '') === 'entry' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    // Prefer a location NAME ("JLT") over an id: ids change after a demo reset.
    $locationId = (int) ($body['location_id'] ?? 0);
    if (!empty($body['location'])) {
        $stmt = $db->prepare('SELECT id FROM locations WHERE name = ?');
        $stmt->execute([(string) $body['location']]);
        $locationId = (int) ($stmt->fetchColumn() ?: 0);
    }
    [$ok, $msg] = anprEntry($db, (string)($body['plate'] ?? ''), $locationId, (float)($body['confidence'] ?? 99));
    header('Content-Type: application/json');
    echo json_encode(['ok' => $ok, 'message' => $msg]);
    exit;
}

/* ---- Form actions ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $tripId = (int) ($_POST['trip_id'] ?? 0);
    $trip = null;
    if ($tripId > 0) {
        $stmt = $db->prepare('SELECT t.*, l.hourly_rate, l.grace_minutes, l.daily_cap, l.name AS location_name
                              FROM trips t JOIN locations l ON l.id = t.location_id WHERE t.id = ?');
        $stmt->execute([$tripId]);
        $trip = $stmt->fetch() ?: null;
    }
    $due = $trip ? FeeCalculator::fee((int)$trip['duration_minutes'], (float)$trip['hourly_rate'], (int)$trip['grace_minutes'], (float)$trip['daily_cap']) : 0.0;

    switch ($action) {
        case 'entry':
            [, $flash] = anprEntry($db, (string)($_POST['plate'] ?? ''), (int)($_POST['location_id'] ?? 1), (float)($_POST['confidence'] ?? 99));
            break;
        case 'advance':
            if ($trip) {
                $db->prepare('UPDATE trips SET duration_minutes = duration_minutes + 30 WHERE id = ?')->execute([$tripId]);
                $flash = $trip['plate'] . ': time advanced by 30 minutes.';
                logEvent($db, $flash);
            }
            break;
        case 'pay':
            if ($trip) {
                if ($trip['status'] === 'paid') {
                    $flash = 'Duplicate payment blocked for ' . $trip['plate'] . '.';
                } elseif (($_POST['method'] ?? '') === 'card_decline') {
                    $flash = 'Card declined for ' . $trip['plate'] . '. Trip stays unpaid; retry available.';
                } else {
                    $key = 'pay-trip-' . $tripId; // idempotency key: retries reuse it
                    $ref = 'PAY-' . strtoupper(substr(md5($key), 0, 8));
                    $db->prepare('INSERT OR IGNORE INTO payments (trip_id, amount, method, reference, idempotency_key) VALUES (?, ?, ?, ?, ?)')
                       ->execute([$tripId, $due, (string)($_POST['method'] ?? 'card'), $ref, $key]);
                    $db->prepare("UPDATE trips SET status = 'paid', fee = ? WHERE id = ?")->execute([$due, $tripId]);
                    $flash = 'Payment confirmed for ' . $trip['plate'] . ': AED ' . number_format($due, 2) . ' (' . $ref . ').';
                }
                logEvent($db, $flash);
            }
            break;
        case 'exit':
            if ($trip) {
                if ($trip['status'] === 'review') {
                    $flash = 'Exit blocked for ' . $trip['plate'] . ': plate is in manual review.';
                } elseif ($trip['status'] !== 'paid' && $due > 0) {
                    $flash = 'Exit blocked for ' . $trip['plate'] . ': payment pending AED ' . number_format($due, 2) . '.';
                } else {
                    $db->prepare("UPDATE trips SET status = 'exited', fee = ? WHERE id = ?")
                       ->execute([$trip['status'] === 'paid' ? $trip['fee'] : 0, $tripId]);
                    $flash = 'Exit barrier opened for ' . $trip['plate'] . '. Trip closed.';
                }
                logEvent($db, $flash);
            }
            break;
        case 'approve_review':
            if ($trip) {
                $corrected = strtoupper(trim((string)($_POST['corrected_plate'] ?? $trip['plate'])));
                $db->prepare("UPDATE trips SET plate = ?, status = 'active' WHERE id = ?")->execute([$corrected, $tripId]);
                $flash = 'Manual review approved. Plate confirmed as ' . $corrected . '.';
                logEvent($db, $flash);
            }
            break;
        case 'toggle_offline':
            $next = isOffline($db) ? '0' : '1';
            $db->prepare("INSERT INTO settings (key, value) VALUES ('offline', ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value")->execute([$next]);
            $flash = $next === '1' ? 'Connection lost. Local system keeps working; events will queue.' : 'Connection restored.';
            logEvent($db, $flash, false);
            break;
        case 'sync':
            if (isOffline($db)) {
                $flash = 'Sync failed: still offline.';
            } else {
                $n = (int) $db->query('SELECT COUNT(*) FROM sync_queue')->fetchColumn();
                $db->exec('DELETE FROM sync_queue');
                $flash = "Synced {$n} queued events in order. No duplicates created.";
            }
            logEvent($db, $flash, false);
            break;
        case 'reset':
            foreach (['trips', 'payments', 'events', 'sync_queue', 'locations'] as $t) $db->exec("DELETE FROM {$t}");
            seed($db);
            $flash = 'Demo data reset.';
            break;
    }
}

$locations = $db->query('SELECT * FROM locations ORDER BY id')->fetchAll();
$trips = $db->query('SELECT t.*, l.name AS location_name, l.hourly_rate, l.grace_minutes, l.daily_cap
                     FROM trips t JOIN locations l ON l.id = t.location_id ORDER BY t.id DESC')->fetchAll();
$events = $db->query('SELECT * FROM events ORDER BY id DESC LIMIT 12')->fetchAll();
$active = array_filter($trips, fn($t) => $t['status'] !== 'exited');
$revenue = array_sum(array_map(fn($t) => (float)$t['fee'], array_filter($trips, fn($t) => in_array($t['status'], ['paid', 'exited'], true))));
$queue = (int) $db->query('SELECT COUNT(*) FROM sync_queue')->fetchColumn();
$offline = isOffline($db);
function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Smart Parking Demo System — Goventhan Gunaratnam</title>
<style>
body{font-family:system-ui,Arial,sans-serif;margin:0;background:#0f172a;color:#e2e8f0}
.wrap{max-width:1080px;margin:0 auto;padding:24px}
h1{margin:0 0 4px}.sub{color:#94a3b8;margin-bottom:18px}
.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:18px}
.card{background:#1e293b;border:1px solid #334155;border-radius:12px;padding:16px}
.stat b{font-size:26px;display:block}.stat span{color:#94a3b8;font-size:13px}
.flash{background:#14532d;border:1px solid #22c55e;padding:12px 16px;border-radius:10px;margin-bottom:16px}
.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
input,select,button{padding:10px 12px;border-radius:8px;border:1px solid #475569;background:#0f172a;color:#e2e8f0}
button{background:#2563eb;border-color:#2563eb;color:#fff;font-weight:600;cursor:pointer}
button.ghost{background:#1e293b}
.trip{margin-bottom:12px}.plate{font-size:20px;font-weight:800;letter-spacing:1px}
.badge{border:1px solid #475569;border-radius:999px;padding:3px 10px;font-size:12px;text-transform:uppercase}
.meta{color:#94a3b8;margin:6px 0 10px}
.log{font-size:14px}.log div{padding:4px 0;border-bottom:1px solid #334155}
@media(max-width:700px){.stats{grid-template-columns:repeat(2,1fr)}}
</style>
</head>
<body>
<div class="wrap">
<h1>Smart Parking Demo System</h1>
<div class="sub">Independent demo by Goventhan Gunaratnam · ANPR entry/exit · fee engine · payment validation · offline sync · Status: <?= $offline ? 'OFFLINE' : 'ONLINE' ?></div>

<?php if ($flash): ?><div class="flash"><?= h($flash) ?></div><?php endif; ?>

<div class="stats">
  <div class="card stat"><b><?= count($active) ?></b><span>Active vehicles</span></div>
  <div class="card stat"><b>AED <?= number_format($revenue, 2) ?></b><span>Collected</span></div>
  <div class="card stat"><b><?= count(array_filter($active, fn($t) => $t['status'] === 'active')) ?></b><span>Unpaid trips</span></div>
  <div class="card stat"><b><?= $queue ?></b><span>Sync queue</span></div>
</div>

<div class="card" style="margin-bottom:16px">
  <h3>ANPR Entry</h3>
  <form method="post" class="row">
    <input type="hidden" name="action" value="entry">
    <input name="plate" placeholder="Plate e.g. DXB D 11111" required>
    <select name="location_id">
      <?php foreach ($locations as $l): ?><option value="<?= h($l['id']) ?>"><?= h($l['name']) ?> (AED <?= h($l['hourly_rate']) ?>/hr)</option><?php endforeach; ?>
    </select>
    <input name="confidence" type="number" step="0.1" min="0" max="100" value="98.5" title="ANPR confidence %">
    <button type="submit">Simulate ANPR Entry</button>
  </form>
  <form method="post" class="row" style="margin-top:10px">
    <button class="ghost" name="action" value="toggle_offline"><?= $offline ? 'Go Online' : 'Simulate Offline' ?></button>
    <button class="ghost" name="action" value="sync">Sync Queue</button>
    <button class="ghost" name="action" value="reset">Reset Demo</button>
  </form>
</div>

<?php foreach ($trips as $t):
  $due = FeeCalculator::fee((int)$t['duration_minutes'], (float)$t['hourly_rate'], (int)$t['grace_minutes'], (float)$t['daily_cap']); ?>
<div class="card trip">
  <div class="row" style="justify-content:space-between">
    <span class="plate"><?= h($t['plate']) ?></span><span class="badge"><?= h($t['status']) ?></span>
  </div>
  <div class="meta"><?= h($t['location_name']) ?> · <?= h($t['duration_minutes']) ?> minutes · ANPR <?= h($t['anpr_confidence']) ?>% ·
    Fee due: AED <?= number_format($t['status'] === 'active' || $t['status'] === 'review' ? $due : (float)$t['fee'], 2) ?>
    (<?= h($t['grace_minutes']) ?> min grace, then AED <?= h($t['hourly_rate']) ?>/hour, cap AED <?= h($t['daily_cap']) ?>)</div>
  <?php if ($t['status'] === 'review'): ?>
  <form method="post" class="row">
    <input type="hidden" name="trip_id" value="<?= h($t['id']) ?>">
    <input name="corrected_plate" value="<?= h($t['plate']) ?>">
    <button name="action" value="approve_review">Approve / Correct Plate</button>
  </form>
  <?php elseif ($t['status'] !== 'exited'): ?>
  <form method="post" class="row">
    <input type="hidden" name="trip_id" value="<?= h($t['id']) ?>">
    <button class="ghost" name="action" value="advance">+30 minutes</button>
    <select name="method"><option value="card">Card</option><option value="wallet">Wallet</option><option value="cash">Cash</option><option value="card_decline">Card (decline test)</option></select>
    <button name="action" value="pay">Pay</button>
    <button class="ghost" name="action" value="exit">Exit Barrier</button>
  </form>
  <?php endif; ?>
</div>
<?php endforeach; ?>

<div class="card log">
  <h3>Event / Audit Log</h3>
  <?php foreach ($events as $e): ?><div><?= h($e['message']) ?></div><?php endforeach; ?>
</div>
</div>
</body>
</html>
