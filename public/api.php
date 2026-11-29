<?php
declare(strict_types=1);

/**
 * JSON API front controller.
 *
 *   GET    api.php/session               csrf token, role, lookups, settings
 *   POST   api.php/login                 {passcode}            -> desk role
 *   POST   api.php/logout
 *   GET    api.php/summary               dashboard numbers
 *   GET    api.php/outages               ?zone=&status=&service=&q=&sort=
 *   POST   api.php/outages               create a report
 *   GET    api.php/outages/{id}          one report + timeline
 *   PUT    api.php/outages/{id}          reporter edits own report (while "reported")
 *   DELETE api.php/outages/{id}          reporter (while "reported") or desk
 *   POST   api.php/outages/{id}/confirm  "I see this too"
 *   POST   api.php/outages/{id}/updates  desk status / note / recovery estimate
 */

require __DIR__ . '/../src/bootstrap.php';

Http::apiHeaders();

try {
    Security::start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    // Path after "api.php/" (PATH_INFO, with a REQUEST_URI fallback).
    $path = $_SERVER['PATH_INFO'] ?? '';
    if ($path === '') {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
        $pos = strpos($uri, 'api.php');
        $path = $pos === false ? '' : substr($uri, $pos + 7);
    }
    $seg = array_values(array_filter(explode('/', $path), fn($s) => $s !== ''));

    $pdo = Database::connect();
    $repo = new OutageRepository($pdo);
    $me = Security::ownerToken();

    if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        Security::requireCsrf();
    }

    $allow = static function (array $methods) use ($method): void {
        if (!in_array($method, $methods, true)) {
            header('Allow: ' . implode(', ', $methods));
            throw new HttpException(405, 'method_not_allowed', 'Method not allowed.');
        }
    };
    $idFrom = static function (string $s): int {
        if (!ctype_digit($s) || strlen($s) > 9) {
            throw new HttpException(404, 'not_found', 'Report not found.');
        }
        return (int) $s;
    };
    $mustFind = static function (int $id) use ($repo, $me): array {
        $row = $repo->find($id, $me);
        if ($row === null) {
            throw new HttpException(404, 'not_found', 'Report not found.');
        }
        return $row;
    };

    $zoneCodes = array_column($repo->zones(), 'code');
    $serviceKeys = array_column($repo->services(), 'key');

    switch ($seg[0] ?? '') {
        case 'session':
            $allow(['GET']);
            Http::json([
                'csrfToken' => Security::csrfToken(),
                'role'      => Security::isDesk() ? 'desk' : 'visitor',
                'deskEnabled' => Config::get('DESK_PASSCODE') !== '',
                'zones'     => $repo->zones(),
                'services'  => $repo->services(),
                'settings'  => [
                    'verifyThreshold'      => Config::verifyThreshold(),
                    'duplicateWindowHours' => Config::duplicateWindowHours(),
                ],
                'serverTime' => Validator::nowUtc(),
            ]);

        case 'login':
            $allow(['POST']);
            $body = Http::readJson();
            $pass = $body['passcode'] ?? null;
            if (!is_string($pass) || $pass === '' || strlen($pass) > 200) {
                throw new HttpException(422, 'validation_failed', 'Enter the passcode.', ['passcode' => 'Passcode is required.']);
            }
            Security::login($pass);
            Http::json(['role' => 'desk', 'csrfToken' => Security::csrfToken()]);

        case 'logout':
            $allow(['POST']);
            Security::logout();
            Http::json(['role' => 'visitor', 'csrfToken' => Security::csrfToken()]);

        case 'summary':
            $allow(['GET']);
            Http::json(['data' => $repo->summary(), 'serverTime' => Validator::nowUtc()]);

        case 'outages':
            $id = isset($seg[1]) ? $idFrom($seg[1]) : null;
            $action = $seg[2] ?? null;
            if (count($seg) > 3) {
                throw new HttpException(404, 'not_found', 'Unknown endpoint.');
            }

            /* ----- collection ----- */
            if ($id === null) {
                $allow(['GET', 'POST']);
                if ($method === 'GET') {
                    [$filters, $errors] = Validator::listFilters($_GET, $zoneCodes, $serviceKeys);
                    if ($errors) {
                        throw new HttpException(422, 'validation_failed', 'Invalid filter value.', $errors);
                    }
                    $rows = $repo->list($filters, $me);
                    Http::json([
                        'data' => array_map(fn($r) => outage_to_api($r, $me), $rows),
                        'meta' => ['count' => count($rows), 'total' => $repo->total()],
                        'serverTime' => Validator::nowUtc(),
                    ]);
                }
                // POST: create
                [$clean, $errors] = Validator::reportNew(Http::readJson(), $zoneCodes, $serviceKeys);
                if ($errors) {
                    throw new HttpException(422, 'validation_failed', 'Please fix the highlighted fields.', $errors);
                }
                if (!$clean['allow_duplicate']) {
                    $dup = $repo->findDuplicate($clean['zone'], $clean['started_at'], Config::duplicateWindowHours());
                    if ($dup) {
                        throw new HttpException(409, 'duplicate', 'An active report already exists for this zone around the same time.', [], [
                            'existing' => [
                                'id' => (int) $dup['id'], 'zoneName' => $dup['zone_name'],
                                'startedAt' => $dup['started_at'], 'status' => $dup['status'],
                            ],
                        ]);
                    }
                }
                $newId = $repo->create($clean, $me);
                header('Location: api.php/outages/' . $newId);
                Http::json(['data' => outage_to_api($mustFind($newId), $me)], 201);
            }

            /* ----- single report ----- */
            if ($action === null) {
                $allow(['GET', 'PUT', 'DELETE']);
                $row = $mustFind($id);
                $api = outage_to_api($row, $me);

                if ($method === 'GET') {
                    $api['timeline'] = array_map(
                        fn($t) => ['type' => $t['event_type'], 'message' => $t['message'], 'at' => $t['created_at']],
                        $repo->timeline($id)
                    );
                    Http::json(['data' => $api, 'serverTime' => Validator::nowUtc()]);
                }
                if ($method === 'PUT') {
                    if (!$api['can']['edit']) {
                        throw new HttpException(403, 'forbidden', $api['mine']
                            ? 'This report is already verified and can no longer be edited.'
                            : 'You can only edit reports you created.');
                    }
                    [$clean, $errors] = Validator::reportEditable(Http::readJson(), $serviceKeys);
                    if ($errors) {
                        throw new HttpException(422, 'validation_failed', 'Please fix the highlighted fields.', $errors);
                    }
                    $repo->updateReport($id, $clean);
                    Http::json(['data' => outage_to_api($mustFind($id), $me)]);
                }
                // DELETE
                if (!$api['can']['delete']) {
                    throw new HttpException(403, 'forbidden', $api['mine']
                        ? 'This report is already verified and can only be removed by the utility desk.'
                        : 'You can only delete reports you created.');
                }
                $repo->delete($id);
                Http::json(null, 204);
            }

            /* ----- actions on a report ----- */
            if ($action === 'confirm') {
                $allow(['POST']);
                $row = $mustFind($id);
                if ($row['status'] === 'restored') {
                    throw new HttpException(409, 'closed', 'This outage is already restored.');
                }
                if (!$repo->confirm($id, $me, Config::verifyThreshold())) {
                    throw new HttpException(409, 'already_confirmed', 'You have already confirmed this report.');
                }
                Http::json(['data' => outage_to_api($mustFind($id), $me)]);
            }
            if ($action === 'updates') {
                $allow(['POST']);
                Security::requireDesk();
                $row = $mustFind($id);
                if ($row['status'] === 'restored') {
                    throw new HttpException(409, 'closed', 'This outage is already restored.');
                }
                [$clean, $errors] = Validator::deskUpdate(Http::readJson(), $row);
                if ($errors) {
                    throw new HttpException(422, 'validation_failed', 'Please fix the highlighted fields.', $errors);
                }
                $repo->applyDeskUpdate($id, $clean, $row);
                Http::json(['data' => outage_to_api($mustFind($id), $me)]);
            }
            throw new HttpException(404, 'not_found', 'Unknown endpoint.');

        default:
            throw new HttpException(404, 'not_found', 'Unknown endpoint.');
    }
} catch (HttpException $e) {
    Http::error($e);
} catch (Throwable $e) {
    error_log('[outage-board] ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    Http::error(new HttpException(500, 'server_error', 'Something went wrong on the server. Please try again.'));
}
