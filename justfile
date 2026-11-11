# Laravel Software Factory. Run `just` to list everything.
#
#   just dev          start everything (server processes, queue, Vite, logs)
#   just check        everything CI would run
#   just lsf <args>   the lsf CLI, e.g. `just lsf factory list`

set shell := ["bash", "-cu"]

php := "php"

default:
    @just --list --unsorted

# --- setup -----------------------------------------------------------------------------------------------------

# Install PHP and JS dependencies
install:
    composer install
    npm install

# Create .env from the example if it does not exist, then generate the app key
env:
    @test -f .env && echo ".env already exists, not touching it" || (cp .env.example .env && {{php}} artisan key:generate && echo ".env created")

# Run pending migrations
migrate:
    {{php}} artisan migrate

# Rebuild the local database from scratch and seed it (admin@admin.com / asdfasdf). Destroys local data.
fresh:
    {{php}} artisan migrate:fresh --seed

# --- run -------------------------------------------------------------------------------------------------------

# Everything for development (app processes, queue, Vite, logs). Stop other copies of Reverb or Horizon first.
dev:
    composer run dev

# Queue workers (Horizon)
horizon:
    {{php}} artisan horizon

# Reverb websocket server (port 8081 here)
reverb:
    {{php}} artisan reverb:start

# Scheduler: runs lsf:reconcile and lsf:cron every minute. Needed for recovery and scheduled prompts.
schedule:
    {{php}} artisan schedule:work

# Vite dev server
vite:
    npm run dev

# Tail the application log
logs:
    {{php}} artisan pail

# What is running for this project, and which ports are open
status:
    #!/usr/bin/env bash
    echo "-- ports"
    for p in 8081 6379 3306 11434; do nc -z 127.0.0.1 $p 2>/dev/null && echo "$p open" || echo "$p closed"; done
    echo "-- horizon"; {{php}} artisan horizon:status 2>&1 | grep -v '^$' || true
    echo "-- processes started from this folder"
    found=0
    for pid in $(pgrep -f "artisan (horizon$|reverb:start|schedule:work|dev)"); do
        if [ "$(lsof -p $pid 2>/dev/null | awk '/ cwd /{print $NF}')" = "$PWD" ]; then
            echo "$pid $(ps -o command= -p $pid | sed 's/.*artisan/artisan/' | cut -c1-60)"; found=1
        fi
    done
    [ $found = 1 ] || echo "none"

# --- quality ---------------------------------------------------------------------------------------------------

# Run the tests. Pass a filter or path: `just test --filter=Authorization`
test *args:
    {{php}} artisan test {{args}} --parallel

# Fix code style (Pint)
lint:
    ./vendor/bin/pint

# Check code style without changing files
lint-check:
    ./vendor/bin/pint --test

# Static analysis (PHPStan). Two known errors live in starter-kit config files.
stan:
    ./vendor/bin/phpstan analyse --memory-limit=1G

# Type-check the Vue code
types:
    npx vue-tsc --noEmit

# Production build of the front end
build:
    npm run build

# Everything: style, types, tests, build (stan is listed separately because of the known starter-kit errors)
check: lint-check types test build

# --- lsf -------------------------------------------------------------------------------------------------------

# Signs in first when needed. Examples: `just lsf init`, `just lsf factory create billing`, `just lsf open`
lsf *args:
    @test -f "$HOME/.lsf/config.json" || just login
    packages/lsf-cli/bin/lsf {{args}}

# Save CLI server settings (~/.lsf/config.json) using a fresh token for a local user and this app's APP_URL
login email="admin@admin.com":
    packages/lsf-cli/bin/lsf login --url="$(grep '^APP_URL=' .env | cut -d= -f2- | tr -d '"')" --token="$({{php}} artisan lsf:token {{email}})"

# Make `lsf` available in every project: links the CLI into ~/.local/bin (make sure that is on your PATH)
link-cli:
    mkdir -p "$HOME/.local/bin"
    ln -sf "$PWD/packages/lsf-cli/bin/lsf" "$HOME/.local/bin/lsf"
    @echo "Linked. Run: lsf init (from any project)"

# Issue an API token for a user (prints it once)
token email="admin@admin.com":
    {{php}} artisan lsf:token {{email}}

# Give a user access to a project: `just grant someone@example.com <project-uuid> owner`
grant email project role="member":
    {{php}} artisan lsf:grant {{email}} {{project}} --role={{role}}

# Settle runs and conversation turns that a stopped worker left behind
reconcile:
    {{php}} artisan lsf:reconcile

# Fire scheduled prompts that are due this minute
cron:
    {{php}} artisan lsf:cron

# --- tools -----------------------------------------------------------------------------------------------------

# Interactive Laravel shell
tinker:
    {{php}} artisan tinker

# List this app's routes (pass a filter: `just routes --path=factories`)
routes *args:
    {{php}} artisan route:list --except-vendor {{args}}

# Models available in local Ollama (use these for testing, not the :cloud ones)
models:
    ollama list
