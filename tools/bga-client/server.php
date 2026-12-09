<?php
/**
 * The local BGA client, as a router for PHP's built-in server:
 *
 *     PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8094 tools/bga-client/server.php
 *
 * then open http://127.0.0.1:8094/. BGA's own client files come from the
 * newest capture in tools/bga-client/cache/ (capture.mjs; never committed), or
 * the release named in BGA_CLIENT_RELEASE; the game is the
 * harness's table in the `bga_harness_tr_client` schema of the test database
 * (tools/harness/start-db.sh). Nothing is fetched from BGA. See doc/plans/R4.md.
 *
 * A player's actions run through the harness (`Harness::act()`). Their
 * notifications reach the acting tab in the action's own reply, and every tab
 * through a server-sent event stream (`/local/events`), which holds one of
 * the server's workers per open tab: hence the workers. Calls the game does
 * not need (wakeup, chat) are answered with an empty success and logged.
 *
 * Trickerion has no consistency checks to run after a request yet: `failed()` is
 * the place to hang them (`$h->afterRequest`, `$h->afterNotifications`).
 *
 * The browser tests (tests/, `npm test`) run their own server, apart from
 * this one: `BGA_CLIENT_SCHEMA` is its database, `BGA_CLIENT_STATE` the
 * folder of its table.json, prefs.json, failures.json and rand.json, and
 * `BGA_CLIENT_TEST=1` opens the `/harness/*` calls they set tables up with,
 * and `BGA_CLIENT_ENV=prod` makes it a production table, as in the PHP tests
 * (the default is a Studio one).
 */
declare(strict_types=1);

use Bga\GameFramework\Table;
use Bga\GameFramework\UserException;
use BgaTools\Client\Capture;
use BgaTools\Client\Packets;
use BgaTools\Client\Prefs;
use BgaTools\Client\Shell;
use BgaTools\Client\Tableview;
use BgaTools\Harness\Harness;

$root     = dirname(__DIR__, 2);
$cacheDir = __DIR__ . '/cache';
$stateDir = getenv('BGA_CLIENT_STATE') ?: $cacheDir;
require_once __DIR__ . '/Capture.php';
require_once __DIR__ . '/Prefs.php';
$capture  = Capture::load($cacheDir, getenv('BGA_CLIENT_RELEASE') ?: null);
$game     = 'trickerionlegendsofillusion';
$path     = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

/** A file from one of the allowed folders, with a type the browser accepts for ES modules. */
function serveFile(string $file): void
{
    if (!is_file($file)) {
        http_response_code(404);
        error_log('404 ' . $_SERVER['REQUEST_URI']);

        return;
    }
    $types = [
        'js' => 'text/javascript', 'mjs' => 'text/javascript', 'css' => 'text/css', 'json' => 'application/json',
        'html' => 'text/html', 'webp' => 'image/webp', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'svg' => 'image/svg+xml',
        'gif' => 'image/gif', 'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg',
    ];
    header('Content-Type: ' . ($types[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
    readfile($file);
}

/** `$rel` under `$base`, or null when it climbs out. */
function under(string $base, string $rel): ?string
{
    $file = realpath($base . '/' . $rel);

    return $file !== false && str_starts_with($file, realpath($base) . '/') ? $file : null;
}

/**
 * The harness on the table, with the PHP tests' checks after every request
 * ({@see failed()}), and the `bga_rand()` values a test queued
 * (`/harness/queueRand`): each request is its own process, so what one
 * leaves unused is kept for the next.
 */
function harness(string $root, string $stateDir): Harness
{
    require_once $root . '/tools/harness/bootstrap.php';
    require_once __DIR__ . '/Shell.php';
    require_once __DIR__ . '/Tableview.php';
    require_once __DIR__ . '/Packets.php';
    putenv('HARNESS_TRACE=0');

    $h = new Harness($root, 'Bga\\Games\\trickerionlegendsofillusion', getenv('BGA_CLIENT_ENV') ?: 'studio', getenv('BGA_CLIENT_SCHEMA') ?: 'bga_harness_tr_client');
    $h->keepNotifications  = false;

    // The same game whatever runs it: each request seeded from the table's seed and move number
    $table          = is_file("{$stateDir}/table.json") ? json_decode((string) file_get_contents("{$stateDir}/table.json"), true) : null;
    $h->requestSeed = isset($table['seed']) ? (int) $table['seed'] : null;

    $randFile = "{$stateDir}/rand.json";
    $queued   = is_file($randFile) ? (json_decode((string) file_get_contents($randFile), true) ?: []) : [];
    if ($queued !== []) {
        $h->queueRand(...$queued);
        register_shutdown_function(fn() => file_put_contents($randFile, json_encode($h->unusedRand())));
    }

    return $h;
}

/** A check's failures: logged, and added to `failures.json`, which the browser tests read. */
function failed(string $stateDir, string $when, array $failures): void
{
    if ($failures === []) {
        return;
    }
    error_log("CHECK {$when}: " . json_encode($failures));
    $file = "{$stateDir}/failures.json";
    $all  = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    $all[] = ['when' => $when, 'failures' => $failures];
    file_put_contents($file, json_encode($all, JSON_PRETTY_PRINT));
}

function json(array $data): void
{
    header('Content-Type: application/json');
    echo json_encode($data);
}

// ── Static files ────────────────────────────────────────────────────────────

if (preg_match('#^/bga/([^/]+)/(.+)$#', $path, $m)) {
    $file = $m[1] === $capture->release ? under("{$capture->dir}/theme", $m[2]) : null;
    if ($file === null && preg_match('#/lang_' . $game . '\.js$#', $m[2])) {
        // The game's own translations, which a capture of another game's table lacks: none
        header('Content-Type: text/javascript');
        echo 'define({});';

        return;
    }
    serveFile($file ?? '');

    return;
}
if (str_starts_with($path, '/game-libs/')) {
    // importEsmLib()'s libraries, at the version the game asks for
    serveFile(under("{$capture->dir}/game-libs", substr($path, strlen('/game-libs/'))) ?? '');

    return;
}
if ($path === '/blank' || $path === '/web/scripterror') {
    // BGA's main-site frame and its script error reports: nothing the game needs
    http_response_code(200);

    return;
}
if (str_starts_with($path, '/gamemedia/')) {
    // The game's box art on the loading screen
    // A capture borrowed from another game has none of this one's: a blank pixel, not a 404
    $file = under("{$capture->dir}/gamemedia", substr($path, strlen('/gamemedia/')));
    if ($file === null) {
        header('Content-Type: image/gif');
        echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');

        return;
    }
    serveFile($file);

    return;
}
if (preg_match('#^/data/avatar/.*?(\d+)\.jpg$#', $path, $m)) {
    // Every player has BGA's default avatar
    serveFile("{$capture->dir}/avatar/default_{$m[1]}.jpg");

    return;
}
if ($path === '/local/shim.js') {
    serveFile(__DIR__ . '/shim.js');

    return;
}
if (preg_match('#^/game/+(.+)$#', $path, $m)) {
    $allowed = preg_match('#^(modules/|img/|fonts/|' . $game . '\.css$)#', $m[1]) === 1;
    serveFile($allowed ? (under($root, $m[1]) ?? '') : '');

    return;
}

// ── Pages ───────────────────────────────────────────────────────────────────

if ($path === '/' || $path === '/index.html') {
    header('Content-Type: text/html');
    echo '<!doctype html><meta charset="utf-8"><title>BGA client (local)</title><h1>Local BGA client</h1>'
        . '<form action="/new"><label>Players <select name="players"><option selected>2</option><option>3</option><option>4</option></select></label> '
        . '<label>Beginners\' setup <select name="beginner"><option value="1" selected>Yes</option><option value="0">No</option></select></label> '
        . '<label>Dark alley <select name="darkalley"><option value="0" selected>No</option><option value="1">Yes</option></select></label> <button>New table</button></form>';
    if (is_file("{$stateDir}/table.json")) {
        foreach (json_decode(file_get_contents("{$stateDir}/table.json"), true)['players'] as $pid) {
            echo "<p><a href=\"/tableview?as={$pid}\">Open as {$pid}</a></p>";
        }
    }

    return;
}

/** The ids of the PHP tests' players (PlaysTheGame). @return list<int> */
function playerIds(int $count): array
{
    return range(2371001, 2371000 + max(2, min(4, $count)));
}

/** The table options a form or a test sets, by name; the rest are their defaults (gameoptions.json). @return array<int, int> */
function optionsOf(array $from): array
{
    $ids = ['beginner' => 110, 'darkalley' => 120, 'prophecies' => 125];
    $out = [];
    foreach ($ids as $name => $id) {
        if (isset($from[$name])) {
            $out[$id] = (int) $from[$name];
        }
    }

    return $out;
}

/**
 * A new table of `$count` players, who keep their saved preferences. Its check failures and
 * queued rand values start empty.
 *
 * @return list<int> the players, in table order
 */
function newTable(string $root, string $stateDir, int $count, array $options, int $seed): array
{
    @unlink("{$stateDir}/failures.json");
    @unlink("{$stateDir}/rand.json");
    $h       = harness($root, $stateDir);
    $players = playerIds($count);
    $h->cacheSetups     = false;
    $h->requestSeed     = null;
    $h->userPreferences = (new Prefs("{$stateDir}/prefs.json"))->gamePrefs($players);
    $h->createTable($players, $options, $seed);
    file_put_contents("{$stateDir}/table.json", json_encode(['players' => $players, 'seed' => $seed]));

    return $players;
}

if ($path === '/new') {
    $players = newTable($root, $stateDir, (int) ($_GET['players'] ?? 2), optionsOf($_GET), random_int(1, PHP_INT_MAX));
    header('Location: /tableview?as=' . $players[0]);

    return;
}

// ── Test set-ups: the browser tests' way into the harness (tests/fixtures.ts) ─

if (str_starts_with($path, '/harness/')) {
    if (getenv('BGA_CLIENT_TEST') !== '1') {
        http_response_code(404);

        return;
    }
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    try {
        switch (substr($path, strlen('/harness/'))) {
            case 'new':
                // Preferences first: the game reads some at setup
                $prefs = new Prefs("{$stateDir}/prefs.json");
                foreach (playerIds((int) ($body['players'] ?? 2)) as $pid) {
                    foreach ($body['prefs'] ?? [] as $id => $value) {
                        $prefs->set($pid, ctype_digit((string) $id) ? (int) $id : (string) $id, (int) $value);
                    }
                }
                json(['players' => newTable($root, $stateDir, (int) ($body['players'] ?? 2), optionsOf($body), (int) ($body['seed'] ?? 1))]);
                break;
            case 'debug':
                // A Studio debug function, as the PHP tests' `$h->debug()` runs it
                $h = harness($root, $stateDir);
                $h->attachTable();
                $h->debug((int) $body['pid'], (string) $body['function'], array_map('strval', $body['args'] ?? []));
                json(['ok' => true]);
                break;
            case 'queueRand':
                $file = "{$stateDir}/rand.json";
                $queued = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
                file_put_contents($file, json_encode([...$queued, ...array_map('intval', $body['values'] ?? [])]));
                json(['ok' => true]);
                break;
            case 'lastPacket':
                // What a tab of `pid` has once every packet has reached it
                $h = harness($root, $stateDir);
                $h->attachTable();
                json(['packetId' => (new Packets($capture->tableId))->lastFor((int) ($_GET['pid'] ?? 0))]);
                break;
            case 'page':
                // What a page load gets, and the state the table is in: for a test's checks
                $h = harness($root, $stateDir);
                $h->attachTable();
                $pid = (int) ($_GET['pid'] ?? 0);
                // At 99, BGA's own end of the game, there is no state to build a page's args from
                json(['stateId' => $h->stateId()] + ($h->stateId() === 99
                    ? ['gamedatas' => json_decode(json_encode($h->read(fn(Table $game) => (new \ReflectionMethod($game, 'getAllDatas'))->invoke($game, $pid), $pid)), true), 'args' => null]
                    : $h->loadPage($pid)));
                break;
            case 'failures':
                json(['failures' => is_file("{$stateDir}/failures.json") ? json_decode((string) file_get_contents("{$stateDir}/failures.json"), true) : []]);
                break;
            default:
                http_response_code(404);
        }
    } catch (\Throwable $e) {
        http_response_code(500);
        json(['error' => $e::class . ': ' . $e->getMessage()]);
    }

    return;
}

if ($path === '/tableview' || $path === '/table') {
    $h = harness($root, $stateDir);
    $h->attachTable();
    $playerId = (int) ($_GET[$path === '/table' ? 'pid' : 'as'] ?? json_decode((string) file_get_contents("{$stateDir}/table.json"), true)['players'][0]);
    // As Studio: the game frame, opened on its own, goes to the page that frames it
    if ($path === '/table' && ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '') === 'document') {
        header("Location: /tableview?as={$playerId}");

        return;
    }
    header('Content-Type: text/html; charset=utf-8');
    $shell = new Shell($h, $capture, $game, new Prefs("{$stateDir}/prefs.json"));
    echo $path === '/table' ? $shell->page($playerId) : (new Tableview($h, $shell, $game, $capture))->page($playerId);

    return;
}

// ── Actions and notifications ───────────────────────────────────────────────

/** The player a call is made as: BGA's client adds `testuser` to every call on Studio. */
function caller(): int
{
    return (int) ($_GET['testuser'] ?? $_POST['testuser'] ?? throw new \RuntimeException('No testuser in the call'));
}

if (preg_match("#^/{$game}/{$game}/((?:act|debug_)\\w+)\\.html$#", $path, $m)) {
    $h        = harness($root, $stateDir);
    $playerId = caller();
    $lock     = (string) ($_GET['lock'] ?? '');
    // What BGA's client adds to every call; the rest are the action's own
    $args     = array_diff_key($_GET + $_POST, array_flip(['lock', 'table', 'noerrortracking', 'testuser', 'dojo_preventCache']));
    $packets  = new Packets($capture->tableId);

    $h->attachTable();
    $before         = $packets->last();
    $h->beforeFlush = function (Table $game, array $pending) use ($lock): array {
        // BGA's framework tells every client who is active after each move of a multiactive state
        // 99, BGA's own end of the game, has no state class to ask; the harness
        // enters it without the state change every client gets
        if ($game->gamestate->getCurrentMainStateId() === 99) {
            if (!in_array(99, array_map(fn(array $n) => $n['type'] === 'gameStateChange' ? (int) $n['args']['id'] : 0, $pending), true)) {
                $pending[] = ['player' => null, 'type' => 'gameStateChange', 'log' => '', 'args' => ['id' => 99, 'name' => 'gameEnd', 'type' => 'manager', 'args' => [], 'active_player' => '']];
            }
        } elseif ($game->gamestate->isMultiactiveState()) {
            $pending[] = ['player' => null, 'type' => 'gameStateMultipleActiveUpdate', 'log' => '', 'args' => $game->gamestate->getActivePlayerList()];
        }

        // The acting client unlocks its interface on the first notification with its lock
        return $lock === '' ? $pending : array_map(fn(array $n) => $n + ['lock_uuid' => $lock], $pending);
    };
    try {
        if (str_starts_with($m[1], 'debug_')) {
            // The Debug button sends arguments by name; the harness takes them in order
            $ordered = [];
            foreach ((new \ReflectionMethod("{$h->gameNamespace}\\Game", $m[1]))->getParameters() as $param) {
                if (!isset($args[$param->getName()])) {
                    break;
                }
                $ordered[] = $args[$param->getName()];
            }
            $h->debug($playerId, $m[1], $ordered);
        } else {
            $h->act($playerId, $m[1], $args);
        }
    } catch (\Throwable $e) {
        // As BGA answers: a UserException is the player's mistake, anything else is "Unexpected error"
        error_log("ERROR {$m[1]} by {$playerId}: " . $e::class . ': ' . $e->getMessage());
        // Where it came from: the first frames of the game's own code
        error_log(implode("\n", array_slice(explode("\n", $e->getTraceAsString()), 0, 8)));
        json(['status' => 0, 'error' => $e->getMessage(), 'expected' => $e instanceof UserException ? 1 : 0, 'code' => 100]);

        return;
    }
    json(['status' => 1, 'data' => null, 'local_packets' => $packets->after($playerId, $before)]);

    return;
}

if (str_ends_with($path, '/notificationHistory.html')) {
    // On a page load: the log so far (`history` 1, written to the log only); later, packets the client missed
    $h = harness($root, $stateDir);
    $h->attachTable();
    $from = max(1, (int) ($_GET['from'] ?? 1));
    json(['status' => 1, 'data' => ['valid' => 1, 'data' => (new Packets($capture->tableId))->after(
        caller(),
        $from - 1,
        ($_GET['history'] ?? '0') === '1' ? 'history' : 'sequence',
    )]]);

    return;
}

if ($path === '/local/events') {
    // Server-sent events: every packet for `pid` after `after` (or after the
    // last one sent, when the browser reconnects), for 20 s; then the browser
    // reconnects by itself, so no worker is held by a closed tab for long.
    $h = harness($root, $stateDir);
    $h->attachTable();
    $playerId = (int) $_GET['pid'];
    $after    = (int) ($_SERVER['HTTP_LAST_EVENT_ID'] ?? $_GET['after'] ?? 0);
    $packets  = new Packets($capture->tableId);
    // php -S buffers 4 KB of output by default: a packet would wait for the next ones
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-store');
    echo "retry: 100\n\n";
    flush();
    $until = microtime(true) + 20;
    while (microtime(true) < $until && !connection_aborted()) {
        foreach ($packets->after($playerId, $after) as $packet) {
            $after = max($after, $packet['packet_id']); // a move's private packets come first, its public one may be older
            echo "id: {$after}\ndata: " . json_encode($packet, JSON_UNESCAPED_SLASHES) . "\n\n";
        }
        echo ":\n\n"; // a closed tab shows only on a write
        flush();
        usleep(50_000);
    }

    return;
}

// ── Preferences ─────────────────────────────────────────────────────────────

if ($path === '/table/table/changePreference.html' || $path === '/table/table/changeGlobalPreference.html') {
    // Kept per player across page loads and tables, as BGA keeps a user's (tools/bga-client/Prefs.php)
    harness($root, $stateDir);
    $id    = (string) ($_GET['id'] ?? $_POST['id'] ?? '');
    $id    = ctype_digit($id) ? (int) $id : $id;
    $value = (int) ($_GET['value'] ?? $_POST['value'] ?? 0);
    (new Prefs("{$stateDir}/prefs.json"))->set(caller(), $id, $value);
    $reload = is_int($id) && Prefs::needsReload($root, $id);
    json(['status' => 1, 'data' => ['status' => $reload ? 'reload' : 'ok', 'pref_id' => $id, 'value' => $value]]);

    return;
}
if ($path === "/{$game}/{$game}/onGameUserPreferenceChanged.html") {
    // The game's own hook: not implemented here
    json(['status' => 1, 'data' => null]);

    return;
}

// ── Everything else the page calls: answered empty, and logged ─────────────
if ($path === '/table/table/chatHistory.html') {
    json(['status' => 1, 'data' => ['type' => $_GET['type'] ?? 'table', 'id' => $_GET['id'] ?? '', 'status' => 'ok', 'history' => []]]);

    return;
}

error_log('STUB ' . $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI']);
if (str_ends_with($path, '.html')) {
    json(['status' => 1, 'data' => []]);

    return;
}
http_response_code(404);
