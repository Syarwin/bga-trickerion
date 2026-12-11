#!/usr/bin/env bash
# Replays every bot failure whose file matches a pattern, to check a fix.
#
#   tools/replay-failures.sh [--print] <pattern> [code]
#
# <pattern>  grep -E regex looked for in tools/bot-runs/failures/*.txt
#            (e.g. 'already has a Larva on their Character')
# [code]     only the failures recorded on this code (e.g. 5a33116f64); default: all
# --print    print the grouped `composer bot` commands instead of running them
#
# A seed failing on several codes plays once. Seeds sharing the same settings (variant,
# BOT_BRANCH, BOT_CANT_LOSE) go into one `composer bot` run, so ParaTest plays them in
# parallel. Run from anywhere.
set -euo pipefail

print=0
if [[ ${1:-} == --print ]]; then print=1; shift; fi
pattern=${1:?usage: tools/replay-failures.sh [--print] <pattern> [code]}
code=${2:-}

cd "$(dirname "$0")/.."
dir=tools/bot-runs/failures
glob="$dir/*${code:+-$code}.txt"

# shellcheck disable=SC2086
files=$(grep -lE -- "$pattern" $glob 2>/dev/null || true)
if [[ -z $files ]]; then
  echo "No failure files match '$pattern'${code:+ on code $code}." >&2
  exit 1
fi

# "Replay: BOT_SEEDS=<seed> <rest>" -> one "BOT_SEEDS=<s1,s2,...> <rest>" per <rest>, smallest first
commands=$(echo "$files" | xargs grep -h '^Replay:' \
  | sed -E 's/^Replay: BOT_SEEDS=([0-9]+) (.*)$/\2|\1/' \
  | awk -F'|' '!seen[$0]++ {s[$1]=s[$1] (s[$1]?",":"") $2; n[$1]++} END{for(k in s) print n[k] "|BOT_SEEDS=" s[k] " " k}' \
  | sort -t'|' -k1,1n | cut -d'|' -f2-)

total=$(echo "$files" | wc -l | tr -d ' ')
groups=$(echo "$commands" | wc -l | tr -d ' ')
echo "$total failure files, $groups groups" >&2

if (( print )); then
  echo "$commands"
  exit 0
fi

i=0
summary=()
while read -r cmd; do
  i=$((i + 1))
  printf '\n===== group %d/%d: %s\n' "$i" "$groups" "${cmd##*filter }"
  out=$(eval "$cmd" </dev/null 2>&1 | tee /dev/stderr | grep -E '^Code ' || true)
  summary+=("${cmd##*filter } ${out:-(no summary: see output above)}")
done <<< "$commands"

printf '\n===== summary\n'
printf '%s\n' "${summary[@]}"
