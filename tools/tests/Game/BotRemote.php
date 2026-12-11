<?php
declare(strict_types=1);

namespace BgaTools\Tests\Game;

/**
 * Plays `composer bot` on another computer over SSH, so that its CPU does
 * the work (see README, "The bot on another computer"). The computer is
 * remembered in `tools/bot-runs/remote.json` (gitignored).
 *
 * It is known by its SSH host key, not its address: when the address
 * remembered no longer answers with that key, the local network is scanned
 * for it and the new address remembered.
 *
 * A run sends the working tree there as a commit (tracked and untracked
 * files, not the ignored ones), plays the games with the seeds, run name and
 * code picked here, and brings the run's log lines and failure files back
 * into tools/bot-runs/, as if it had played here, with its coverage
 * report when it collected one ({@see BotCoverage}). Detached (`BOT_DETACH=1`),
 * it returns once the games have started there, and `sync` brings them back
 * later.
 */
final class BotRemote
{
    /** The name ssh files the host key under, whatever the address. */
    private const HOST_ALIAS = 'trickerion-bot-remote';

    /**
     * A bot run's processes there, for pgrep: the bot, ParaTest and its workers.
     * Only those whose working directory is this project's clone count
     * ({@see ownRuns()}): another project's bot (bga-robinsoncrusoe, bga-nemesisretaliation) on the same
     * computer runs the same commands, in its own clone.
     */
    private const RUN_PROCESSES = 'tools/bot.php|vendor/bin/paratest|paratest/bin/';

    /** Harness and bot settings that apply there too. */
    private const ENV = ['HARNESS_DB_SCHEMA', 'HARNESS_TRACE', 'HARNESS_SNAPSHOTS', 'HARNESS_KEEP_DB'];

    /** Set by the signal handler while a run plays there. */
    private static bool $stopRequested = false;

    /** Whether `composer bot` plays there: `BOT_FORCE_REMOTE=1`. */
    public static function enabled(): bool
    {
        return getenv('BOT_FORCE_REMOTE') === '1';
    }

    /** Whether the run is left playing there, for `sync` to bring back later: `BOT_DETACH=1`. */
    public static function detached(): bool
    {
        return getenv('BOT_DETACH') === '1';
    }

    /**
     * `composer bot-remote sync`: brings back every game in the log there that
     * the log here lacks, with its failure file, and every finished coverage
     * report this computer lacks: a run left playing there, or one whose end
     * this computer missed. Safe to repeat, also while a run still plays
     * there.
     *
     * @return list<array<string, mixed>> the games brought back
     */
    public static function sync(): array
    {
        $config  = self::locate(self::ready());
        $games   = self::pull($config);
        self::broughtBackCoverage(self::pullCoverage($config));
        $playing = self::capture(self::ssh($config, '[ -n "$(' . self::ownRuns($config['dir']) . ')" ] && echo yes || true'));
        self::broughtBack($games);
        if ($playing === 'yes') {
            echo "A run is still playing there: sync again later for the rest\n";
        }

        return $games;
    }

    /**
     * `composer bot-remote …`: `set user@host[:port]`, `forget`, `status`
     * (the default). `sync` goes through sync(), for bot.php's report.
     *
     * @param list<string> $args
     */
    public static function command(array $args): int
    {
        try {
            match ($args[0] ?? 'status') {
                'set'    => self::set($args[1] ?? throw new \RuntimeException('Which computer? composer bot-remote set user@host')),
                'forget' => self::forget(),
                'stop'   => self::stop(),
                'status' => null,
                default  => throw new \RuntimeException("Unknown command {$args[0]}: set user@host[:port], forget, status, stop or sync"),
            };
            if (($args[0] ?? null) === 'stop') {
                return 0;
            }
        } catch (\RuntimeException $e) {
            fwrite(STDERR, $e->getMessage() . "\n");

            return 1;
        }
        self::status();

        return 0;
    }

    /**
     * Plays the run there. Stopped here (Ctrl-C, PhpStorm's Stop), it stops
     * the run there too and still brings back every game finished so far.
     *
     * @param list<string> $args ParaTest's
     * @param bool $coverage whether it collects coverage there (`composer bot-coverage`)
     * @param-out bool $stopped whether it was stopped here
     * @return int the bot's exit status there, 130 when stopped
     */
    public static function run(string $seeds, string $run, array $args, bool $coverage = false, ?bool &$stopped = null): int
    {
        $stopped = self::$stopRequested = false;
        try {
            $config = self::locate(self::ready());
            $dir    = escapeshellarg($config['dir']);
            self::mustRun(self::ssh($config, "test -d {$dir}/.git || git init -q {$dir}"), 'Cannot create the clone there');
            $commit = self::snapshot();
            self::mustRun(sprintf(
                'GIT_SSH_COMMAND=%s git -C %s push -q --force %s %s',
                escapeshellarg(implode(' ', array_map('escapeshellarg', ['ssh', ...self::sshOptions()]))),
                escapeshellarg(self::root()),
                escapeshellarg(sprintf('ssh://%s:%d%s', self::destination($config), $config['port'], $config['dir'])),
                escapeshellarg("{$commit}:refs/bot/sync"),
            ), 'Cannot send the code');
        } catch (\RuntimeException $e) {
            fwrite(STDERR, $e->getMessage() . "\n");

            return 1;
        }

        // As ranges: 5000 listed seeds are 25 KB, past what Windows' sshd takes as a command line
        $env = ['BOT_SEEDS' => compactSeeds(BotRuns::parseSeeds($seeds)), 'BOT_RUN' => $run, 'BOT_CODE' => BotRuns::code()];
        foreach (self::ENV as $name) {
            if (getenv($name) !== false) {
                $env[$name] = getenv($name);
            }
        }
        $exports = implode(' ', array_map(fn(string $name, string $value) => $name . '=' . escapeshellarg($value), array_keys($env), $env));
        // Twice its threads unless asked otherwise: a game waits on MySQL between requests,
        // so ParaTest's one per thread leaves the CPU a fifth idle (16 games: 222 s, at twice 173 s)
        $processes = preg_grep('/^(-p|--processes)(=|$)/', $args) === [] ? '--processes=$(( $(nproc) * 2 )) ' : '';
        $bot       = 'php tools/bot.php ' . ($coverage ? '--coverage ' : '') . $processes . implode(' ', array_map('escapeshellarg', $args));
        $output    = escapeshellarg("tools/bot-runs/{$run}.log");
        // The header bot.php prints there only reaches the log when detached
        printf(
            "Run %s on code %s, seeds %s%s: playing on %s (%s)\n",
            $run,
            BotRuns::code(),
            compactSeeds(BotRuns::parseSeeds($seeds)),
            $coverage ? ', coverage' : '',
            $config['target'],
            $config['address'],
        );
        $command = self::ssh($config, implode("\n", [
            'set -e',
            'trap \'echo "Failed there with status $?: $BASH_COMMAND" >&2\' ERR',
            "cd {$dir}",
            // Stopping a run here leaves it playing there (no terminal, no signal): its
            // workers would drop the new run's schemas, which have the same names
            'pids=$(' . self::ownRuns($config['dir']) . ')',
            'if [ -n "$pids" ]; then kill $pids; echo "Stopped the run still playing there"; sleep 2; fi',
            "git checkout -q -f --detach {$commit}",
            'git clean -fdq',
            'composer install --no-interaction --no-progress 2>&1 | grep -v -e "^Installing dependencies" -e "^Nothing to install" -e "^Generating autoload" -e "looking for funding" -e "composer fund" || true',
            'test -f vendor/bin/paratest',
            // Checked before a detached run starts, not in its log afterwards
            ...($coverage ? [
                'php -r \'exit(extension_loaded("pcov") || extension_loaded("xdebug") ? 0 : 1);\''
                . ' || { echo "No coverage driver there: install pcov in WSL (README, \"The bot on another computer\")" >&2; exit 1; }',
            ] : []),
            'sh tools/harness/start-db.sh',
            "export {$exports}",
            ...(self::detached() ? [
                // In a session of its own, so that it outlives this connection
                'mkdir -p tools/bot-runs',
                "setsid {$bot} > {$output} 2>&1 < /dev/null &",
                // WSL shuts the distro down ~15 s after its last Windows-side client ends,
                // whatever still runs in it (instanceIdleTimeout made no difference). A wsl.exe
                // started through WMI is outside this connection's processes: it stays
                // attached until the bot ends. A plain Linux computer needs none of this.
                'if [ -n "${WSL_DISTRO_NAME:-}" ]; then'
                . ' powershell.exe -NoProfile -Command "exit (Invoke-CimMethod -ClassName Win32_Process -MethodName Create'
                . ' -Arguments @{CommandLine=\'wsl.exe -d $WSL_DISTRO_NAME -e tail --pid=$! -f /dev/null\'}).ReturnValue"'
                . ' || echo "Cannot keep WSL awake: the run may stop once this connection ends"; fi',
                "echo \"Left playing there, its output in {$config['dir']}/tools/bot-runs/{$run}.log\"",
            ] : [
                "exec {$bot}",
            ]),
        ]));

        // A stop is only noted in the handler; the loop acts on it. Kept through
        // bringBack(), so a second stop cannot cut that short.
        pcntl_async_signals(true);
        $onStop = function (): void {
            self::$stopRequested = true;
        };
        pcntl_signal(SIGINT, $onStop);
        pcntl_signal(SIGTERM, $onStop);

        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
        $stopSent = false;
        do {
            if (self::$stopRequested && !$stopSent) {
                self::stopThere($config);
                $stopSent = true;
            }
            $state = proc_get_status($process);
            usleep(200_000);
        } while ($state['running']);
        proc_close($process);
        // The same Ctrl-C may have ended ssh before the loop saw it
        $stopped = self::$stopRequested;
        if ($stopped && !$stopSent) {
            self::stopThere($config);
        }
        if (self::detached() && !$stopped && $state['exitcode'] === 0) {
            echo "composer bot-remote sync brings its games back, whenever\n";
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_signal(SIGTERM, SIG_DFL);

            return 0;
        }

        self::bringBack($config, $state['exitcode']);
        pcntl_signal(SIGINT, SIG_DFL);
        pcntl_signal(SIGTERM, SIG_DFL);

        return $stopped ? 130 : $state['exitcode'];
    }

    /**
     * Ends the run there: the games being played are lost, the finished ones
     * are in its log already.
     *
     * @param array<string, mixed> $config
     */
    /**
     * A shell command there that prints this project's bot processes, one pid
     * a line: {@see RUN_PROCESSES} running in `$dir`, the clone. Every one of
     * them runs there (bot.php cds into it before ParaTest, and the workers
     * inherit it), so another project's run is never touched.
     */
    private static function ownRuns(string $dir): string
    {
        return 'for p in $(pgrep -f ' . escapeshellarg(self::RUN_PROCESSES) . '); do'
            . ' [ "$(readlink /proc/$p/cwd)" = ' . escapeshellarg($dir) . ' ] && echo $p; done; true';
    }

    /**
     * `composer bot-remote stop`: stops this project's run playing there,
     * detached or one whose end this computer missed. Its finished games stay
     * in the log there, for `sync`.
     */
    private static function stop(): void
    {
        $config = self::locate(self::ready());
        $out    = self::capture(self::ssh($config, implode("\n", [
            'pids=$(' . self::ownRuns($config['dir']) . ')',
            'if [ -n "$pids" ]; then kill $pids; echo stopped; fi',
        ]))) ?? throw new \RuntimeException("Cannot log in to {$config['target']}");
        echo $out === 'stopped'
            ? "Stopped the run on {$config['target']}: composer bot-remote sync brings back its finished games\n"
            : "Nothing plays on {$config['target']}\n";
    }

    private static function stopThere(array $config): void
    {
        echo "\nStopping the run on {$config['target']}\n";
        exec(self::ssh($config, 'pids=$(' . self::ownRuns($config['dir']) . '); [ -n "$pids" ] && kill $pids; sleep 1'));
    }

    private static function set(string $target): void
    {
        if (!preg_match('/^(?:([^@\s]+)@)?([^:@\s]+)(?::(\d+))?$/', $target, $m)) {
            throw new \RuntimeException("Not user@host[:port]: {$target}");
        }
        $port = (int) (($m[3] ?? '') ?: 22);
        $keys = self::hostKeys($m[2], $port);
        if ($keys === []) {
            throw new \RuntimeException("No SSH server answers at {$m[2]}:{$port}");
        }
        $config = [
            'target'  => $m[1] === '' ? $m[2] : "{$m[1]}@{$m[2]}",
            'user'    => $m[1],
            'host'    => $m[2],
            'port'    => $port,
            'address' => $m[2],
            'keys'    => $keys,
            'dir'     => '',
        ];
        self::save($config);

        $out = self::capture(self::ssh($config, 'echo "$HOME"; for t in git php composer; do command -v "$t" >/dev/null || echo "missing $t"; done'))
            ?? throw new \RuntimeException("Cannot log in to {$config['target']}: see README, \"The bot on another computer\"");
        $lines         = explode("\n", $out);
        $config['dir'] = array_shift($lines) . '/bga-trickerion';
        if ($lines !== []) {
            self::save($config);
            throw new \RuntimeException("Reached {$config['target']}, but WSL lacks: " . implode(', ', str_replace('missing ', '', $lines)) . ': composer bot-remote set again once installed');
        }
        self::save($config);
    }

    private static function forget(): void
    {
        @unlink(self::file());
        @unlink(self::knownHosts());
    }

    private static function status(): void
    {
        $config = self::config();
        if ($config === null) {
            echo "No other computer remembered\n";

            return;
        }
        printf(
            "BOT_FORCE_REMOTE=1 plays on %s (last seen at %s), clone in %s\n",
            $config['target'],
            $config['address'],
            $config['dir'] ?: '-',
        );
    }

    /**
     * The config with an address that answers with the remembered host key:
     * the last one, the host as given, or one found on the local network.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function locate(array $config): array
    {
        foreach (array_unique([$config['address'], $config['host']]) as $address) {
            if (array_intersect(self::hostKeys($address, $config['port']), $config['keys']) !== []) {
                $config['address'] = $address;
                self::save($config);

                return $config;
            }
        }

        echo "{$config['target']} does not answer at {$config['address']}: looking for it on the local network\n";
        $list = tempnam(sys_get_temp_dir(), 'rc-bot-hosts');
        file_put_contents($list, implode("\n", self::localAddresses()) . "\n");
        $out = self::capture(sprintf('ssh-keyscan -T 2 -p %d -f %s 2>/dev/null', $config['port'], escapeshellarg($list))) ?? '';
        unlink($list);
        foreach (explode("\n", $out) as $line) {
            $parts = explode(' ', $line, 2);
            if (count($parts) === 2 && in_array($parts[1], $config['keys'], true)) {
                // `[address]:port` off port 22
                $config['address'] = preg_replace('/^\[(.*)\]:\d+$/', '$1', $parts[0]);
                self::save($config);
                echo "Found it at {$config['address']}\n";

                return $config;
            }
        }

        throw new \RuntimeException("{$config['target']} is not on the local network: is it awake, with its SSH server running? without BOT_FORCE_REMOTE, composer bot plays here");
    }

    /** @return list<string> `type key` of each host key the address answers with */
    private static function hostKeys(string $address, int $port): array
    {
        $out  = self::capture(sprintf('ssh-keyscan -T 3 -p %d %s 2>/dev/null', $port, escapeshellarg($address))) ?? '';
        $keys = [];
        foreach (explode("\n", $out) as $line) {
            $parts = explode(' ', $line, 2);
            if (count($parts) === 2 && !str_starts_with($line, '#')) {
                $keys[] = $parts[1];
            }
        }

        return $keys;
    }

    /** @return list<string> every other address on this computer's IPv4 networks, at most /22 around it */
    private static function localAddresses(): array
    {
        preg_match_all('/inet (\d+\.\d+\.\d+\.\d+) netmask 0x([0-9a-f]{8})/', (string) shell_exec('ifconfig'), $matches, PREG_SET_ORDER);
        $addresses = [];
        foreach ($matches as [, $ip, $mask]) {
            if (str_starts_with($ip, '127.') || str_starts_with($ip, '169.254.')) {
                continue;
            }
            $own    = ip2long($ip);
            $prefix = max(22, substr_count(decbin((int) hexdec($mask)), '1'));
            $size   = 1 << (32 - $prefix);
            $first  = $own & ~($size - 1);
            for ($a = $first + 1; $a < $first + $size - 1; $a++) {
                if ($a !== $own) {
                    $addresses[] = long2ip($a);
                }
            }
        }

        return $addresses;
    }

    /** The working tree as a commit on HEAD, through a copy of the index: the real one is left alone. */
    private static function snapshot(): string
    {
        $root  = escapeshellarg(self::root());
        $index = tempnam(sys_get_temp_dir(), 'rc-bot-index');
        $real  = trim((string) shell_exec("git -C {$root} rev-parse --git-path index"));
        copy(str_starts_with($real, '/') ? $real : self::root() . '/' . $real, $index);
        $git = 'GIT_INDEX_FILE=' . escapeshellarg($index) . " git -C {$root}";
        try {
            self::mustRun("{$git} add -A", 'Cannot snapshot the working tree');
            $tree = self::capture("{$git} write-tree") ?? throw new \RuntimeException('Cannot snapshot the working tree');
        } finally {
            unlink($index);
        }

        return self::capture("git -C {$root} commit-tree {$tree} -p HEAD -m 'composer bot, played on another computer'")
            ?? throw new \RuntimeException('Cannot snapshot the working tree');
    }

    /**
     * The run's games, once it ended there, with any other game the log here
     * still lacks.
     *
     * @param array<string, mixed> $config
     */
    private static function bringBack(array $config, int $status): void
    {
        try {
            self::broughtBackCoverage(self::pullCoverage($config));
        } catch (\RuntimeException $e) {
            fwrite(STDERR, $e->getMessage() . ": composer bot-remote sync tries again\n");
        }
        try {
            $games = self::pull($config);
        } catch (\RuntimeException $e) {
            fwrite(STDERR, $e->getMessage() . ": composer bot-remote sync tries again\n");

            return;
        }
        if ($games === []) {
            echo "No games came back from {$config['target']} (exit status {$status})\n";

            return;
        }
        self::broughtBack($games);
    }

    /**
     * Each line of the log there that the log here lacks, onto the log here,
     * and their failure files. The files come first, so that a failed fetch
     * leaves the lines for the next sync. A failure file still missing here
     * for a line already here (an earlier sync lost it) is fetched again.
     *
     * @param array<string, mixed> $config
     * @return list<array<string, mixed>> their games
     */
    private static function pull(array $config): array
    {
        $there = self::capture(self::ssh($config, 'cat ' . escapeshellarg($config['dir'] . '/tools/bot-runs/runs.jsonl') . ' 2>/dev/null || true'))
            ?? throw new \RuntimeException("Cannot read the log on {$config['target']}");
        $log   = BotRuns::dir() . '/runs.jsonl';
        $here  = is_file($log) ? array_flip(file($log, FILE_IGNORE_NEW_LINES)) : [];
        $lines = $games = $files = [];
        foreach (explode("\n", $there) as $line) {
            // A line still being written there does not decode yet
            $game = json_decode($line, true);
            if (!is_array($game)) {
                continue;
            }
            $new  = !isset($here[$line]);
            $file = $game['file'] ?? null;
            if (is_string($file) && !is_file(self::root() . '/' . $file)) {
                $files[$file] = $new;
            }
            if (!$new) {
                continue;
            }
            $here[$line] = true;
            $lines[]     = $line;
            $games[]     = $game;
        }

        $missing = self::pullFiles($config, array_keys($files));
        // A new game's file must come, or its line waits for the next sync;
        // an old line's file may since have been deleted there
        $lost = array_values(array_filter($missing, fn(string $file) => $files[$file]));
        if ($lost !== []) {
            throw new \RuntimeException(sprintf('Cannot bring %d failure files back, e.g. %s', count($lost), $lost[0]));
        }
        if ($missing !== []) {
            printf("%d failure files of games synced earlier are not there any more, e.g. %s\n", count($missing), $missing[0]);
        }
        if ($lines === []) {
            return [];
        }
        if (!is_dir(BotRuns::dir())) {
            mkdir(BotRuns::dir(), 0777, true);
        }
        file_put_contents($log, implode("\n", $lines) . "\n", FILE_APPEND | LOCK_EX);

        return $games;
    }

    /**
     * Brings `$files` (paths from the repo root) back, a batch per ssh call:
     * the script travels on a Windows command line (see ssh()), which cmd.exe
     * cuts at 8191 characters, so one call for a 500-failure run never ran
     * tar there. The pipeline's status is the local tar's, which is 0 on an
     * empty stream, so success is checked by the files themselves.
     *
     * @param array<string, mixed> $config
     * @param list<string> $files
     * @return list<string> the files still missing here
     */
    private static function pullFiles(array $config, array $files): array
    {
        $prefix = 'cd ' . escapeshellarg($config['dir']) . ' && tar cf -';
        // base64 grows the script by 4/3; leave room for ssh()'s own wrapping
        $budget = 4500;
        $batch  = [];
        $length = strlen($prefix);
        $send   = function () use ($config, $prefix, &$batch, &$length): void {
            // No mustRun(): a file missing there fails tar, and is reported below
            passthru(self::ssh($config, $prefix . ' ' . implode(' ', $batch)) . ' | tar xf - -C ' . escapeshellarg(self::root()));
            $batch  = [];
            $length = strlen($prefix);
        };
        foreach ($files as $file) {
            $arg = escapeshellarg($file);
            if ($batch !== [] && $length + 1 + strlen($arg) > $budget) {
                $send();
            }
            $batch[] = $arg;
            $length += 1 + strlen($arg);
        }
        if ($batch !== []) {
            $send();
        }

        return array_values(array_filter($files, fn(string $file) => !is_file(self::root() . '/' . $file)));
    }

    /**
     * Each coverage report finished there (its `never-run.txt` written) that
     * this computer lacks, without its raw `coverage.php`: large, and its
     * paths are the ones there. `never-run.txt` comes last, so that a failed
     * fetch leaves the report for the next sync.
     *
     * @param array<string, mixed> $config
     * @return list<string> their runs
     */
    private static function pullCoverage(array $config): array
    {
        $there = self::capture(self::ssh($config, 'cd ' . escapeshellarg($config['dir'] . '/tools/bot-runs/coverage') . ' 2>/dev/null && ls -d */never-run.txt 2>/dev/null || true'))
            ?? throw new \RuntimeException("Cannot list the coverage reports on {$config['target']}");
        $runs = $paths = [];
        foreach (array_filter(explode("\n", $there)) as $line) {
            $run = dirname($line);
            if (!is_file(BotCoverage::dir($run) . '/never-run.txt')) {
                $runs[] = $run;
                array_push($paths, escapeshellarg("{$run}/html"), escapeshellarg("{$run}/never-run.txt"));
            }
        }
        if ($runs === []) {
            return [];
        }

        if (!is_dir(BotCoverage::dir())) {
            mkdir(BotCoverage::dir(), 0777, true);
        }
        self::mustRun(
            self::ssh($config, 'cd ' . escapeshellarg($config['dir'] . '/tools/bot-runs/coverage') . ' && tar czf - ' . implode(' ', $paths)) . ' | tar xzf - -C ' . escapeshellarg(BotCoverage::dir()),
            'Cannot bring the coverage reports back',
        );

        return $runs;
    }

    /** @param list<string> $runs */
    private static function broughtBackCoverage(array $runs): void
    {
        foreach ($runs as $run) {
            printf("Brought back the coverage of run %s: %s/html/index.html, %s/never-run.txt\n", $run, BotCoverage::dir($run), BotCoverage::dir($run));
        }
    }

    /** @param list<array<string, mixed>> $games */
    private static function broughtBack(array $games): void
    {
        printf(
            "Brought back %d games and %d failure files\n",
            count($games),
            count(array_filter($games, fn(array $game) => is_string($game['file'] ?? null))),
        );
    }

    /**
     * The remembered computer, once `set` has finished.
     *
     * @return array<string, mixed>
     */
    private static function ready(): array
    {
        $config = self::config() ?? throw new \RuntimeException('No computer remembered: composer bot-remote set user@host');
        if ($config['dir'] === '') {
            throw new \RuntimeException('Its setup is not finished: composer bot-remote set ' . $config['target']);
        }

        return $config;
    }

    /**
     * Runs `$script` in WSL's bash. It goes over as base64, piped into bash,
     * because Windows' sshd hands the command to its default shell through a
     * Windows command line, which mangles quotes. Wrapped in braces, the
     * script is read in full before it runs, so nothing in it can read the
     * rest of it as its own input. No terminal (`-t`): with one, Windows'
     * sshd runs the command in a console host whose output never comes back.
     *
     * @param array<string, mixed> $config
     */
    private static function ssh(array $config, string $script): string
    {
        return implode(' ', array_map('escapeshellarg', [
            'ssh',
            '-p',
            (string) $config['port'],
            ...self::sshOptions(),
            self::destination($config),
            'echo ' . base64_encode("{\n{$script}\n}\n") . ' | base64 -d | bash -l',
        ]));
    }

    /**
     * The host key is checked against the remembered one under a fixed name,
     * so a new address needs no new known_hosts entry. One connection is
     * shared by every command of a run: one password prompt at most.
     *
     * @return list<string>
     */
    private static function sshOptions(): array
    {
        return [
            '-o', 'HostKeyAlias=' . self::HOST_ALIAS,
            '-o', 'UserKnownHostsFile=' . self::knownHosts(),
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'CheckHostIP=no',
            '-o', 'ConnectTimeout=10',
            '-o', 'ControlMaster=auto',
            '-o', 'ControlPath=/tmp/rc-bot-%C',
            '-o', 'ControlPersist=120',
        ];
    }

    /** @param array<string, mixed> $config */
    private static function destination(array $config): string
    {
        return $config['user'] === '' ? $config['address'] : "{$config['user']}@{$config['address']}";
    }

    /** @return ?array<string, mixed> */
    private static function config(): ?array
    {
        $config = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;

        return is_array($config) ? $config : null;
    }

    /** @param array<string, mixed> $config */
    private static function save(array $config): void
    {
        if (!is_dir(BotRuns::dir())) {
            mkdir(BotRuns::dir(), 0777, true);
        }
        file_put_contents(self::file(), json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        file_put_contents(self::knownHosts(), implode('', array_map(fn(string $key) => self::HOST_ALIAS . " {$key}\n", $config['keys'])));
    }

    /** Its stdout, trimmed, or null when it fails. */
    private static function capture(string $command): ?string
    {
        exec($command, $out, $status);

        return $status === 0 ? trim(implode("\n", $out)) : null;
    }

    private static function mustRun(string $command, string $error): void
    {
        passthru($command, $status);
        if ($status !== 0) {
            throw new \RuntimeException($error);
        }
    }

    private static function file(): string
    {
        return BotRuns::dir() . '/remote.json';
    }

    private static function knownHosts(): string
    {
        return BotRuns::dir() . '/remote_known_hosts';
    }

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
