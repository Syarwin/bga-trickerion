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
