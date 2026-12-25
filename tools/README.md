# Local BGA client (offline)

Trickerion's real PHP code runs against a fake BGA framework and a local MySQL
(`tools/harness/`), and BGA's own client code is served from a capture
(`tools/bga-client/`). Local only, never deployed.

## Before you start (once)

1. **PHP 8.4+ with `mysqli`, and MySQL 8.4.** On a Mac: `brew install mysql@8.4`. For another
   system, name a `mysqld` in `RC_MYSQLD` (see `harness/start-db.sh`). The database runs natively
   on port 3307 as `root`/`root`.
   **Linux (Debian/Ubuntu):** `sudo apt install php-cli php-mysql libaio1 libnuma1`, then get
   MySQL 8.4 as a tarball, which is the route `start-db.sh` expects: download the "Linux -
   Generic" 8.4 build from dev.mysql.com, unpack it as `~/mysql-8.4/` (so `~/mysql-8.4/bin/mysqld`
   exists), and run `tools/harness/start-db.sh`. It keeps its data in RAM (`/dev/shm`), so
   the tables are gone after a reboot and are created again on the next run. The distro's own
   `mysql-server` package is a poor fit: it is often 8.0, and on Ubuntu AppArmor stops `mysqld`
   from writing to a data folder in your home directory. If you use it anyway, put its
   `mysqld` on the `PATH` (it lives in `/usr/sbin`) or name it in `RC_MYSQLD`. For the
   capture in step 2 install Google Chrome from google.com/chrome (a `.deb`).
2. **A capture of BGA's client.** `tools/bga-client/cache/` is gitignored, so a fresh clone has
   none and `serve.sh` stops with "No capture". Either make one: `cd tools/bga-client &&
   npm install && npm run capture -- <Studio table URL>` (needs Chrome and a BGA Studio login,
   and opens a Trickerion table in it), or copy a teammate's `cache/<release>/` folder. A
   capture is only BGA's own client code, so one taken from another game's table works too.
   Capture again now and then: BGA's client changes.
3. **The built game files.** `modules/js/` and `trickerionlegendsofillusion.css` are served from
   the working tree and are gitignored: run `npm install && npm run build` in the project root
   first (or keep `npm run watch` running).
4. **`img/`.** It is not in git. Without your copy (from SFTP or a teammate) no pictures load.

## Run it

```bash
tools/harness/start-db.sh          # once per boot (brew install mysql@8.4 once); port 3307
tools/bga-client/serve.sh          # Ctrl+C stops the server and all its workers
# open http://127.0.0.1:8094/  -> pick players/options -> New table; one tab per player
```

- The game's `modules/js`, `img/` and `trickerionlegendsofillusion.css` are served from the
  working tree, so a rebuild plus a reload picks changes up. The CSS button in the debug
  bar reloads only the stylesheet.
- `var_dump()` + `die()` in an action shows in the XHR response, as on Studio.
- Table options on `/new`: `beginner` (110), `darkalley` (120), `prophecies` (125).
- `cache/<release>/` is BGA's client code (gitignored). The one here was captured from a
  Bomb Busters table and works as is (its game name is replaced). To capture from a
  Trickerion table instead: `npm install && npm run capture -- <Studio table url>`.
- The fake framework (`harness/framework.php`) only has what the game calls; "undefined
  method" means add it. Guesses about BGA's behaviour are marked `ASSUMPTION`.
  Private states are only tracked, not modelled (no per-player args).
- No consistency checks run after requests yet (`failed()` in server.php is the hook).

# Random-play bot (headless)

Whole games of random legal moves through the real PHP code on the fake BGA server
(`tests/Game/RandomPlayTest.php`, moves in `RandomPlayer.php`), at 2-4 players, beginner and
standard setups (Dark Alley not yet). After every request: `Checks/Validate.php` (rulebook
invariants), no exception, a page load writes nothing, someone is active.

```bash
composer install                    # once (PHPUnit + ParaTest, dev only, never deployed)
tools/harness/start-db.sh           # once per boot
BOT_SEEDS=1-10 composer bot         # 6 games per seed; also `7`, `3,9`, `new:20`
composer bot -- --filter '3p beginner,'
composer bot-report                 # every game in tools/bot-runs/runs.jsonl, by code
```

A failure writes `tools/bot-runs/failures/<game>-<code>.txt` with every move and a `Replay:`
line; a seed replays the same game only on the same code. `tools/replay-failures.sh <pattern>`
replays every failure matching a pattern.

**Replaying the moves of a failure** (after a fix, or any code change): a seed rerun makes the bot
pick moves again, and a changed game can send it elsewhere, so a pass proves little. Instead:

```bash
composer bot-replay -- tools/bot-runs/failures/2p-standard-seed7782-<code>.txt
```

It sends the file's recorded moves to the current code. The last line tells which of three it is:

- `REPLAY: the failure is still there, at move N`: the bug is not fixed.
- `REPLAY DIVERGED: ...`: a recorded move is now refused or arrives in another state, so the
  fix changed the game before the bug; the file no longer proves anything (play new seeds).
- `REPLAY: all N moves played, no failure` (OK): the bug is gone for this exact game.

Dice and shuffles come from the seed, the move number and the action (`Harness::$requestSeed`),
so code that draws random numbers elsewhere does not change the game. Only files whose header has
a `Replay mode: moves` line replay exactly; older ones will most likely diverge. A replay adds
nothing to `runs.jsonl` and writes no failure file. It uses its own schema (`bga_harness_tr_replay`).

**Another computer** (ported from Nemesis/Robinson, `tests/Game/BotRemote.php`): once
`composer bot-remote set user@host`, then `BOT_FORCE_REMOTE=1 BOT_DETACH=1 BOT_SEEDS=new:1000
composer bot` leaves it playing there (the clone is `~/bga-trickerion`, its own schema and SSH
alias, so it can share the machine with the other projects), `composer bot-remote sync` brings
the games back, `composer bot-remote stop` stops it. PhpStorm run configurations: Bot (local),
Bot (remote) [detached], Bot sync/stop/coverage (remote), ParaTest.

**Pavel's botfarm** (optional: everything above works without it). `composer bot-farm` plays the
same games on Pavel's computers instead, and needs `bga-botfarm` next to this repository:

```bash
BOT_SEEDS=new:100 composer bot-farm                       # 100 seeds the farm has never played
composer bot-farm -- --only '3p beginner,'                # extra arguments go to `farm run`
```

The farm writes its games into the same `tools/bot-runs/`, a failure with the same file, so
`composer bot-report`, `composer bot-replay` and `tools/replay-failures.sh` work on them too.
`farm failures trickerion` groups the failures, and `farm cluster replay <id>` plays a group again
there. The farm doesn't know the games of `composer bot` until `farm import trickerion`.
`botfarm.json` describes this game to the farm. `tools/botfarm-kit/` is a copy of the farm's kit: the
bot needs it, with or without the farm, so don't remove it, and don't change it here.
