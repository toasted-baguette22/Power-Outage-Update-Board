<?php
declare(strict_types=1);

require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Http.php';
require_once __DIR__ . '/Security.php';
require_once __DIR__ . '/Validator.php';
require_once __DIR__ . '/OutageRepository.php';

/** Shape a DB row for the JSON API (no email or owner token is ever exposed). */
function outage_to_api(array $r, string $me): array
{
    $mine = hash_equals((string) $r['owner_token'], $me);
    $desk = Security::isDesk();
    $status = (string) $r['status'];
    $confirmedByMe = (bool) $r['confirmed_by_me'];
    return [
        'id'            => (int) $r['id'],
        'zone'          => ['code' => $r['zone_code'], 'name' => $r['zone_name']],
        'reporter'      => $r['reporter_name'],
        'severity'      => $r['severity'],
        'services'      => $r['services'] ?? [],
        'description'   => $r['description'],
        'startedAt'     => $r['started_at'],
        'status'        => $status,
        'confirmations' => (int) $r['confirmations'],
        'confirmedByMe' => $confirmedByMe,
        'etrAt'         => $r['etr_at'],
        'etrNote'       => $r['etr_note'],
        'restoredAt'    => $r['restored_at'],
        'mine'          => $mine,
        'email'         => ($mine || $desk) ? $r['email'] : null,   // contact details only for owner/desk
        'can'           => [
            'edit'    => $mine && $status === 'reported',
            'delete'  => ($mine && $status === 'reported') || $desk,
            'confirm' => !$confirmedByMe && $status !== 'restored',
            'update'  => $desk && $status !== 'restored',
        ],
    ];
}
