#!/usr/bin/env bash
# Every check `just test` runs, in order, stopping at the first failure.
#
# In a terminal: a checklist of every step, each turning into a green ✓ or a red ✗ while a test count runs beside
# Pest. Under a ✗ come at most 10 short lines saying what to fix.
# Elsewhere (an agent, CI, a pipe): nothing while steps pass, then "ok", or "FAIL <step>" and the same short lines.
# The full output of a failing step is in storage/logs/test.log.
set -uo pipefail
cd "$(dirname "$0")/.."

# laravel/pao gives Pint, PHPStan and Pest a compact JSON summary when it sees an agent. Turn it on for every caller
# so failures have one shape to read.
export AI_AGENT="${AI_AGENT:-just-test}"

events="$(mktemp)"
log="storage/logs/test.log"
total_file="storage/framework/testing/test-total"
# A database for this run only, so two runs at once (a person and an agent) cannot break each other.
mysql_db="lsf_test_$$"
max_lines=10
tty=0; [ -t 1 ] && tty=1

cleanup() {
    rm -f "$events"
    mysql -h127.0.0.1 -uroot -e "DROP DATABASE IF EXISTS $mysql_db" >/dev/null 2>&1 || true
}
trap cleanup EXIT

# Turns the JSON summary of Pint, PHPStan or Pest into one line per error, pointing at the test or source line.
report() {
    php -r '
        [$_, $events, $max] = $argv;
        $out = stream_get_contents(STDIN);
        $json = null;
        foreach (array_reverse(explode("\n", $out)) as $line) {
            $line = trim($line);
            if (str_starts_with($line, "{") && is_array($d = json_decode($line, true))) { $json = $d; break; }
        }
        $first = fn ($s) => trim(strtok((string) $s, "\n"));
        $rel = fn ($f) => str_replace(getcwd()."/", "", (string) $f);
        // Where each failed test is in tests/, from the event log, for failures Pest reports inside vendor/.
        $where = [];
        preg_match_all("/testFailed name=\x27(.*?)\x27.*?details=\x27.*?(tests\/[^:|\x27]+\.php:\d+)/", (string) @file_get_contents($events), $m, PREG_SET_ORDER);
        foreach ($m as [, $name, $at]) { $where[$name] ??= $at; }
        $lines = [];
        switch ($json["tool"] ?? null) {
            case "pest":
                foreach ([...($json["failures"] ?? []), ...($json["error_details"] ?? [])] as $f) {
                    $method = substr(strrchr("::".($f["test"] ?? ""), ":"), 1);
                    $at = $rel($f["file"] ?? "?").":".($f["line"] ?? "?");
                    if (! str_starts_with($at, "tests/")) { $at = $where[$method] ?? $at; }
                    $name = trim(preg_replace("/ +/", " ", str_replace(["__pest_evaluable_", "_"], ["", " "], $method)));
                    $lines[] = "$at $name: ".$first($f["message"] ?? "");
                }
                break;
            case "pint":
                foreach ($json["files"] ?? [] as $f) { $lines[] = $rel($f["path"] ?? "?")." needs style fixes (run: just lint)"; }
                break;
            case "phpstan":
                foreach ($json["error_details"] ?? [] as $file => $errors) {
                    foreach ($errors as $e) { $lines[] = $rel($file).":".($e["line"] ?? "?")." ".$first($e["message"] ?? ""); }
                }
                foreach ((array) ($json["general_errors"] ?? []) as $e) { $lines[] = $first($e); }
                break;
            default:
                $lines = array_values(array_filter(array_map("trim", explode("\n", $out)), fn ($l) => $l !== "" && ! str_starts_with($l, "npm notice")));
                $errors = preg_grep("/error/i", $lines);
                if ($errors) { $lines = array_values($errors); }
        }
        $more = count($lines) - (int) $max;
        foreach (array_slice($lines, 0, (int) $max) as $l) { echo mb_strimwidth($l, 0, 200, "…"), "\n"; }
        if ($more > 0) { echo "+$more more\n"; }
    ' -- "$events" "$max_lines"
}

# --- checklist drawing (terminal only) -----------------------------------------------------------------------------

names=()
green=$'\033[32m'; red=$'\033[31m'; dim=$'\033[2m'; yellow=$'\033[33m'; reset=$'\033[0m'

# Rewrites line $1 of the checklist; the cursor stays on the line below the list.
draw() {
    local up=$(( ${#names[@]} - $1 ))
    printf '\033[%dA\r\033[K%s\033[%dB\r' "$up" "$2" "$up"
}

# Keeps the running step's line showing the finished-test count out of the last full run's total.
ticker() {
    local i="$1" total="" done
    if [ -f "$total_file" ]; then total="/$(cat "$total_file")"; fi
    while :; do
        done="$(grep -c testFinished "$events" 2>/dev/null || true)"
        if [ "${done:-0}" -gt 0 ]; then draw "$i" "  ${yellow}…${reset} ${names[$i]} ${dim}${done}${total}${reset}"; fi
        sleep 0.3
    done
}

# --- steps ---------------------------------------------------------------------------------------------------------

pest_mysql() {
    mysql -h127.0.0.1 -uroot -e "CREATE DATABASE IF NOT EXISTS $mysql_db" || return 1
    # Not parallel: parallel runs on MySQL deadlock.
    DB_CONNECTION=mysql DB_DATABASE="$mysql_db" php artisan test --log-teamcity "$events"
}

# Runs steps given as "name|command" in order. Stops at the first failure.
run() {
    local steps=("$@") i cmd out status pid start count
    for s in "${steps[@]}"; do names+=("${s%%|*}"); done
    if [ $tty = 1 ]; then for n in "${names[@]}"; do printf '  %s· %s%s\n' "$dim" "$n" "$reset"; done; fi

    for i in "${!steps[@]}"; do
        cmd="${steps[$i]#*|}"
        : > "$events"
        start=$SECONDS; pid=""
        if [ $tty = 1 ]; then draw "$i" "  ${yellow}…${reset} ${names[$i]}"; ticker "$i" & pid=$!; fi
        out="$(eval "$cmd" 2>&1)"; status=$?
        if [ -n "$pid" ]; then kill "$pid" 2>/dev/null; wait "$pid" 2>/dev/null; fi
        count="$(grep -c testFinished "$events" 2>/dev/null || true)"

        if [ $status -eq 0 ]; then
            if [ "${names[$i]}" = "Pest on SQLite" ] && [ "${count:-0}" -gt 0 ]; then echo "$count" > "$total_file"; fi
            if [ $tty = 1 ]; then
                local extra=""; [ "${count:-0}" -gt 0 ] && extra=" $count tests"
                draw "$i" "  ${green}✓${reset} ${names[$i]}${dim}${extra} $((SECONDS - start))s${reset}"
            fi
            continue
        fi

        printf '%s\n' "$out" > "$log"
        if [ $tty = 1 ]; then
            draw "$i" "  ${red}✗ ${names[$i]}${reset}"
            for (( j = i + 1; j < ${#names[@]}; j++ )); do draw "$j" "  ${dim}- ${names[$j]} (not run)${reset}"; done
            printf '%s\n' "$out" | report | sed 's/^/    /'
            printf '    %sfull output: %s%s\n' "$dim" "$log" "$reset"
        else
            echo "FAIL ${names[$i]}"
            printf '%s\n' "$out" | report
            echo "full output: $log"
        fi
        exit 1
    done
    [ $tty = 1 ] || echo "ok"
}

if [ $# -gt 0 ]; then
    filter="$(printf '%q ' "$@")"
    run "Pest on SQLite ($*)|php artisan test --log-teamcity \"\$events\" --parallel $filter"
    exit 0
fi

run \
    "Style (Pint)|./vendor/bin/pint --test" \
    "Vue types|./node_modules/.bin/vue-tsc --noEmit --pretty false" \
    "PHPStan|./vendor/bin/phpstan analyse --memory-limit=1G --no-progress" \
    "Pest on SQLite|php artisan test --log-teamcity \"\$events\" --parallel" \
    "Pest on MySQL|pest_mysql" \
    "Build|./node_modules/.bin/vp build"
