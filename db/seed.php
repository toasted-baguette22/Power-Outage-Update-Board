<?php
declare(strict_types=1);

/**
 * Create the schema and load the Assignment 1 sample records.
 *
 *   php db/seed.php            create tables + seed (only if the table is empty)
 *   php db/seed.php --reset    delete the database file first, then seed
 *
 * Times are generated relative to "now" so durations and estimates look realistic.
 */

require __DIR__ . '/../src/bootstrap.php';

if (in_array('--reset', $argv ?? [], true)) {
    $file = Config::dbPath();
    foreach ([$file, $file . '-wal', $file . '-shm'] as $f) {
        if (is_file($f)) {
            unlink($f);
        }
    }
}

Database::migrate();
$pdo = Database::connect();

$zones = [
    'A' => 'Zone A - North Hostels',
    'B' => 'Zone B - Academic Block',
    'C' => 'Zone C - Faculty Housing',
    'D' => 'Zone D - Market Road',
    'E' => 'Zone E - Medical Centre',
];
$services = [
    'water' => 'Water pumps', 'lifts' => 'Elevators', 'signals' => 'Traffic signals', 'medical' => 'Medical / clinic',
    'wifi' => 'Internet / Wi-Fi', 'lights' => 'Street lighting', 'cold' => 'Cold storage',
];

$pdo->beginTransaction();
$z = $pdo->prepare('INSERT OR IGNORE INTO zones (code, name) VALUES (:c, :n)');
foreach ($zones as $c => $n) {
    $z->execute([':c' => $c, ':n' => $n]);
}
$s = $pdo->prepare('INSERT OR IGNORE INTO services (key, label) VALUES (:k, :l)');
foreach ($services as $k => $l) {
    $s->execute([':k' => $k, ':l' => $l]);
}

if ((int) $pdo->query('SELECT COUNT(*) FROM outages')->fetchColumn() > 0) {
    $pdo->commit();
    echo "Outages table already has data - nothing seeded. Use --reset to start over.\n";
    exit(0);
}

$ago = fn(int $m): string => gmdate('Y-m-d\TH:i:s\Z', time() - $m * 60);
$ahead = fn(int $m): string => gmdate('Y-m-d\TH:i:s\Z', time() + $m * 60);

// [zone, reporter, severity, services, description, startedMinAgo, status, confirmations, etr, etrNote, restoredMinAgo, timeline[[minAgo,type,text]]]
$samples = [
    ['A', 'Hira Malik', 'full', ['water', 'lifts'], 'Whole hostel block dark since evening. Water tank not refilling and lifts stopped.',
        190, 'crew', 5, $ahead(90), 'Transformer replacement at sub-station A2.', null, [
            [190, 'reported', 'Reported by Hira Malik.'],
            [172, 'verified', 'Reached 3 neighbour confirmations - auto-verified.'],
            [120, 'crew', 'Repair crew dispatched to sub-station A2.'],
            [60, 'note', 'Faulty transformer found. Replacement unit on the way.']]],
    ['B', 'Usman Tariq', 'partial', ['wifi'], 'Computer lab corridor lost power. Rest of the block seems fine.',
        75, 'reported', 1, null, '', null, [
            [75, 'reported', 'Reported by Usman Tariq.']]],
    ['C', 'Dr. Sana Rauf', 'full', ['water', 'cold'], 'Faculty housing lost power during the storm. Fridges are warming up.',
        400, 'restored', 6, $ago(80), 'Line fault between poles 14 and 15.', 45, [
            [400, 'reported', 'Reported by Dr. Sana Rauf.'],
            [385, 'verified', 'Reached 3 neighbour confirmations - auto-verified.'],
            [330, 'crew', 'Crew on site, tracing line fault.'],
            [200, 'note', 'Fault located between poles 14 and 15. Estimated fix within two hours.'],
            [45, 'restored', 'Power restored. Please report if flickering continues.']]],
    ['D', 'Bilal Ahmed', 'partial', ['signals', 'lights'], 'Traffic lights at the market crossing are off and street lights are out on the east side.',
        30, 'verified', 3, null, '', null, [
            [30, 'reported', 'Reported by Bilal Ahmed.'],
            [18, 'verified', 'Reached 3 neighbour confirmations - auto-verified.']]],
    ['E', 'Nurse Ayesha Khan', 'full', ['medical', 'cold', 'lifts'], 'Clinic running on backup generator only. Vaccine fridge needs mains power soon.',
        55, 'crew', 4, $ahead(120), 'Priority feeder - medical site. Crew bringing mobile generator as backup.', null, [
            [55, 'reported', 'Reported by Nurse Ayesha Khan.'],
            [48, 'verified', 'Verified by utility desk (priority site).'],
            [35, 'crew', 'Priority crew dispatched.']]],
    ['A', 'Zainab Iqbal', 'partial', ['wifi', 'lights'], 'Only the east wing of the hostel lost power for a short while.',
        1500, 'restored', 3, null, '', 1380, [
            [1500, 'reported', 'Reported by Zainab Iqbal.'],
            [1470, 'verified', 'Reached 3 neighbour confirmations - auto-verified.'],
            [1380, 'restored', 'Breaker reset by crew. Power restored.']]],
    ['B', 'Prof. Imran Shah', 'full', ['lifts', 'wifi', 'cold'], 'Academic block outage during exams. Lecture halls and labs affected.',
        2900, 'restored', 8, $ago(2760), 'Cable fault, spare section being installed.', 2700, [
            [2900, 'reported', 'Reported by Prof. Imran Shah.'],
            [2880, 'verified', 'Reached 3 neighbour confirmations - auto-verified.'],
            [2820, 'crew', 'Crew dispatched.'],
            [2700, 'restored', 'Power restored to the academic block.']]],
];

$insO = $pdo->prepare(
    'INSERT INTO outages (zone_code, reporter_name, email, severity, description, started_at, status, etr_at, etr_note, restored_at, owner_token, created_at, updated_at)
     VALUES (:z, :n, \'\', :sev, :d, :st, :status, :etr, :etrn, :rest, :owner, :cr, :cr)'
);
$insS = $pdo->prepare('INSERT INTO outage_services (outage_id, service_key) VALUES (:id, :k)');
$insC = $pdo->prepare('INSERT INTO confirmations (outage_id, voter_token, created_at) VALUES (:id, :v, :at)');
$insT = $pdo->prepare('INSERT INTO timeline_events (outage_id, event_type, message, created_at) VALUES (:id, :t, :m, :at)');

foreach ($samples as [$zone, $name, $sev, $svc, $desc, $startedAgo, $status, $conf, $etr, $etrNote, $restoredAgo, $events]) {
    $insO->execute([
        ':z' => $zone, ':n' => $name, ':sev' => $sev, ':d' => $desc, ':st' => $ago($startedAgo), ':status' => $status,
        ':etr' => $etr, ':etrn' => $etrNote, ':rest' => $restoredAgo === null ? null : $ago($restoredAgo),
        ':owner' => 'seed-' . bin2hex(random_bytes(8)),   // nobody's session owns seeded rows
        ':cr' => $ago($startedAgo),
    ]);
    $id = (int) $pdo->lastInsertId();
    foreach ($svc as $k) {
        $insS->execute([':id' => $id, ':k' => $k]);
    }
    for ($i = 0; $i < $conf; $i++) {
        $insC->execute([':id' => $id, ':v' => 'seed-voter-' . $id . '-' . $i, ':at' => $ago($startedAgo)]);
    }
    foreach ($events as [$minAgo, $type, $text]) {
        $insT->execute([':id' => $id, ':t' => $type, ':m' => $text, ':at' => $ago($minAgo)]);
    }
}
$pdo->commit();
echo 'Seeded ' . count($samples) . " outage reports into " . Config::dbPath() . "\n";
