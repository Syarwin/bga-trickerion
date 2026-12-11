#!/bin/bash
# Sets up an Ubuntu computer (x86_64 or aarch64, 22.04+) to play `composer bot` for
# BOT_FORCE_REMOTE=1: PHP 8.4 or later with mysqli and pcov, Composer, git, and the test
# database, MySQL 8.4.4 (Studio's version), run natively by start-db.sh. Needs sudo.
# Safe to run again: whatever is already there is kept.
#
#   ssh user@host 'bash -s' < tools/harness/setup-bot-linux.sh
#
# When sudo asks for a password there, run it in a terminal so sudo can ask:
#
#   scp tools/harness/setup-bot-linux.sh user@host: && ssh -t user@host 'bash setup-bot-linux.sh'
#
# Then, here: composer bot-remote set user@host
set -euo pipefail

MYSQL_VERSION=8.4.4
ROOT="${RC_MYSQL_HOME:-$HOME/.rc-test-mysql}"
# The ssh client's locale (en_GB.UTF-8 from a Mac) is often not installed there; C.UTF-8 always is
export LC_ALL=C.UTF-8
# sudo drops the environment, so the no-questions settings go on each apt-get line
apt_get() { sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a LC_ALL=C.UTF-8 apt-get "$@"; }

echo "== Packages"
if ! sudo -n true 2>/dev/null; then
    # Piped in through `bash -s`, there is no terminal for sudo's password prompt
    [ -t 0 ] || { echo "sudo wants a password: run it in a terminal there, see the top of setup-bot-linux.sh" >&2; exit 1; }
    sudo -v
fi
apt_get update -qq
apt_get install -y -qq software-properties-common curl ca-certificates xz-utils unzip git >/dev/null
# PHP: 8.4 when a source has it (kept on a box set up with it), else Ubuntu's own if 8.4 or
# later (26.04 ships 8.5, which ondrej's PPA does not build for), else 8.4 from ondrej's PPA (22.04, 24.04)
has_php84() { apt-cache show php8.4-cli >/dev/null 2>&1; }
distro_php() { apt-cache policy php | awk '/Candidate:/{sub(/^[0-9]+:/, "", $2); split($2, v, /[.+]/); print v[1] * 100 + v[2]}'; }
if has_php84; then
    PHP=php8.4
elif [ "$(distro_php)" -ge 804 ] 2>/dev/null; then
    PHP=php
else
    if ! grep -rqs ondrej/php /etc/apt/sources.list /etc/apt/sources.list.d/; then
        sudo add-apt-repository -y ppa:ondrej/php >/dev/null
        apt_get update -qq
    fi
    has_php84 || { echo "No PHP 8.4 for $(. /etc/os-release; echo "$PRETTY_NAME"), not even from ppa:ondrej/php" >&2; exit 1; }
    PHP=php8.4
fi
# libaio1t64 from Ubuntu 24.04 on, libaio1 before. libncurses6 for the mysql client: a server install may lack it
LIBAIO=libaio1t64
apt-cache show libaio1t64 >/dev/null 2>&1 || LIBAIO=libaio1
apt_get install -y -qq "$PHP-cli" "$PHP-mysql" "$PHP-mbstring" "$PHP-xml" "$PHP-pcov" "$LIBAIO" libnuma1 libncurses6 >/dev/null

echo "== Composer"
# getcomposer.org's, not Ubuntu's: 2.7 prints a deprecation notice on every call from PHP 8.4 on
if [ ! -x /usr/local/bin/composer ]; then
    tmp=$(mktemp -d)
    curl -fsSL https://getcomposer.org/installer -o "$tmp/installer.php"
    expected=$(curl -fsSL https://composer.github.io/installer.sig)
    actual=$(php -r "echo hash_file('sha384', '$tmp/installer.php');")
    [ "$expected" = "$actual" ] || { echo "Composer installer checksum mismatch" >&2; rm -rf "$tmp"; exit 1; }
    sudo php "$tmp/installer.php" --quiet --install-dir=/usr/local/bin --filename=composer
    rm -rf "$tmp"
fi

echo "== MySQL $MYSQL_VERSION"
# The glibc2.28 builds (~900 MB; no minimal one): the glibc2.17 builds' mysql client wants
# libncurses.so.5, which Ubuntu has not shipped since 24.04, and start-db.sh needs that client
old_client() { LD_LIBRARY_PATH="$ROOT/lib" ldd "$ROOT/mysql/bin/mysql" 2>/dev/null | grep -Eq '(ncurses|tinfo).* not found'; }
if [ -x "$ROOT/mysql/bin/mysqld" ] && old_client; then
    echo "Replacing the glibc2.17 build, whose client cannot run here"
    rm -rf "$ROOT/mysql"
fi
if [ ! -x "$ROOT/mysql/bin/mysqld" ]; then
    case "$(uname -m)" in
        x86_64|aarch64) file="mysql-$MYSQL_VERSION-linux-glibc2.28-$(uname -m).tar.xz" ;;
        *) echo "No MySQL build for $(uname -m)" >&2; exit 1 ;;
    esac
    mkdir -p "$ROOT/mysql"
    curl -fL --progress-bar "https://downloads.mysql.com/archives/get/p/23/file/$file" | tar xJf - -C "$ROOT/mysql" --strip-components=1
fi
# The tarball's mysqld wants libaio.so.1; Ubuntu 24.04 names it libaio.so.1t64
if ! ldconfig -p | grep -q 'libaio\.so\.1 '; then
    aio=$(ldconfig -p | awk '/libaio\.so\.1t64 /{print $NF; exit}')
    mkdir -p "$ROOT/lib"
    ln -sf "$aio" "$ROOT/lib/libaio.so.1"
fi
# start-db.sh takes the server from RC_MYSQLD; the bot's ssh runs a login shell, which reads ~/.profile
if ! grep -q RC_MYSQLD "$HOME/.profile" 2>/dev/null; then
    printf '\n# MySQL for the BGA test harness (tools/harness/start-db.sh)\nexport RC_MYSQLD="%s"\n' "$ROOT/mysql/bin/mysqld" >> "$HOME/.profile"
fi

echo "== Check"
[ -d "$ROOT/lib" ] && export LD_LIBRARY_PATH="$ROOT/lib"
php -r 'foreach (["mysqli", "mbstring", "pcov"] as $e) if (!extension_loaded($e)) { fwrite(STDERR, "PHP lacks $e\n"); exit(1); } echo "PHP ", PHP_VERSION, "\n";'
/usr/local/bin/composer --version 2>/dev/null | head -1
git --version
"$ROOT/mysql/bin/mysqld" --version
"$ROOT/mysql/bin/mysql" --version
echo "Ready, $(nproc) CPUs. Here: composer bot-remote set $(whoami)@<this host>"
