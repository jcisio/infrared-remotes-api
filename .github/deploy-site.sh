#!/usr/bin/env bash
set -euo pipefail
umask 077

site=$1
stage=$2
case "$site" in
    ir-live.jcisio.com|ir.jcisio.com) ;;
    *) printf 'Unknown deployment site\n' >&2; exit 1 ;;
esac
web="$HOME/$site"
private="$HOME/infrared-remotes-private"
manifest="$private/$site.deploy-files"
catalog="$stage/infrared-remotes-private/catalog.sqlite3"
target="$private/$site.sqlite3"
[[ -d $web && -w $web && -r $catalog ]]

server=
restore=no
cleanup() {
    local status=$? file
    if [[ -n $server ]]; then
        kill "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
    fi
    rm -f -- "$catalog" || true
    if [[ $restore == yes ]]; then
        printf 'Deployment failed. Restoring the previous files.\n' >&2
        if [[ -f $stage/previous.sqlite3 ]]; then
            mv -fT -- "$stage/previous.sqlite3" "$target"
        else
            rm -f -- "$target"
        fi
        while IFS= read -r -d '' file; do
            if [[ -e $stage/previous/$file || -L $stage/previous/$file ]]; then
                if ! cp -a -- "$stage/previous/$file" "$stage/restore-file" ||
                    ! mv -fT -- "$stage/restore-file" "$web/$file"; then
                    printf 'Could not restore %s from %s/previous.\n' "$file" "${stage##*/}" >&2
                fi
            else
                rm -f -- "$web/$file" || printf 'Could not remove %s.\n' "$file" >&2
            fi
        done < "$stage/affected"
    fi
    exit "$status"
}
trap cleanup EXIT

prune_rollbacks() {
    local rollback name entry kept=0
    local -a completed=()
    for rollback in "$private/deploy-$site-"*; do
        name=${rollback#"$private/deploy-$site-"}
        [[ $name =~ ^[0-9a-f]{40}\.[[:alnum:]]{6}$ && -d $rollback && ! -L $rollback ]] || continue
        # A verified deploy has saved rollback files and moved the staging manifest and database out.
        [[ -d $rollback/previous && -f $rollback/affected && ! -e $rollback/files
            && ! -e $rollback/infrared-remotes-private/catalog.sqlite3 ]] || continue
        completed+=("$rollback")
    done
    (( ${#completed[@]} > 2 )) || return 0

    while IFS= read -r -d '' entry; do
        if (( kept < 2 )); then
            kept=$((kept + 1))
            continue
        fi
        rollback=${entry#* }
        if rm -rf -- "$rollback"; then
            printf 'Pruned old rollback %s.\n' "${rollback##*/}"
        else
            printf 'Could not prune old rollback %s.\n' "${rollback##*/}" >&2
        fi
    done < <(find "${completed[@]}" -maxdepth 0 -printf '%T@ %p\0' | LC_ALL=C sort -z -nr)
}

check_site() {
    local address=$1
    curl -q -fsS --max-time 15 "$address/" | cmp -s - "$stage/public/index.html" || return 1
    curl -q -fsS --max-time 15 "$address/device-search.js" | cmp -s - "$stage/public/device-search.js" || return 1
    curl -q -fsS --max-time 15 "$address/device-search.css" | cmp -s - "$stage/public/device-search.css" || return 1
    curl -q -fsS --max-time 15 "$address/v1/catalog" |
        php -r '$data = json_decode(stream_get_contents(STDIN), true); exit(empty($data["archive_revision"]) ? 1 : 0);' || return 1
    curl -q -fsS --max-time 15 "$address/v1/device-types" |
        php -r '$data = json_decode(stream_get_contents(STDIN), true); exit(empty($data["device_types"]) ? 1 : 0);' || return 1
    curl -q -fsS --max-time 15 "$address/v1/devices?brand=Samsung&model=HW-H7500" |
        php -r '$data = json_decode(stream_get_contents(STDIN), true); exit(in_array(265203, array_column($data["devices"] ?? [], "id"), true) ? 0 : 1);' || return 1
    curl -q -fsS --max-time 15 "$address/v1/devices/261443/profile" |
        php -r '$data = json_decode(stream_get_contents(STDIN), true); exit(count($data["device"]["commands"] ?? []) === 171 ? 0 : 1);' || return 1
    curl -q -fsS --max-time 15 "$address/v1/devices/265203/profile" |
        php -r '$data = json_decode(stream_get_contents(STDIN), true); exit(empty($data["device"]["commands"]) ? 1 : 0);'
}

curl -q -sS --max-time 10 --retry 5 --retry-all-errors --retry-delay 10 \
    --retry-max-time 65 --output /dev/null "https://$site/"
while IFS= read -r -d '' file; do php -l "$file" >/dev/null; done \
    < <(find "$stage/public" -type f -name '*.php' -print0)

port=$(php -r '
    $socket = stream_socket_server("tcp://127.0.0.1:0") or exit(1);
    echo parse_url("tcp://" . stream_socket_get_name($socket, false), PHP_URL_PORT);
')
php -S "127.0.0.1:$port" -t "$stage/public" "$stage/public/index.php" > "$stage/stage.log" 2>&1 &
server=$!
for attempt in 1 2 3 4 5; do
    if curl -q -fsS --max-time 2 "http://127.0.0.1:$port/v1/catalog" >/dev/null 2>&1; then break; fi
    sleep 1
done
if ! check_site "http://127.0.0.1:$port"; then
    printf 'Staged release failed its checks.\n' >&2
    cat "$stage/stage.log" >&2
    exit 1
fi
printf 'Staged release passed checks with the catalog copy.\n'

# Track deployed paths privately so removing a repo file leaves other site files alone.
find "$stage/public" -type f -printf '%P\0' | LC_ALL=C sort -z > "$stage/files"
previous_files=/dev/null
if [[ -f $manifest ]]; then previous_files=$manifest; fi
LC_ALL=C sort -zu "$previous_files" "$stage/files" > "$stage/affected"
LC_ALL=C comm -z -23 "$previous_files" "$stage/files" > "$stage/removed"
mkdir "$stage/previous"
while IFS= read -r -d '' file; do
    if [[ -e $web/$file || -L $web/$file ]]; then
        if [[ -d $web/$file ]]; then
            printf 'Expected a file at %s\n' "$file" >&2
            exit 1
        fi
        mkdir -p -- "$(dirname -- "$stage/previous/$file")"
        cp -a -- "$web/$file" "$stage/previous/$file"
    fi
done < "$stage/affected"

if [[ -f $target ]]; then ln -- "$target" "$stage/previous.sqlite3"; fi
restore=yes
mv -fT -- "$catalog" "$target"
while IFS= read -r -d '' file; do
    mkdir -p -- "$(dirname -- "$web/$file")"
    install -m 644 -- "$stage/public/$file" "$stage/publish-file"
    mv -fT -- "$stage/publish-file" "$web/$file"
done < "$stage/files"
while IFS= read -r -d '' file; do rm -f -- "$web/$file"; done < "$stage/removed"

# The brand directory cache is tied to the published SQLite file.
for attempt in 1 2 3 4 5; do
    if check_site "https://$site" &&
        curl -q -fsS --max-time 60 "https://$site/v1/brands?q=sung" |
        php -r '$data = json_decode(stream_get_contents(STDIN), true); exit(in_array("Samsung", $data["brands"] ?? [], true) ? 0 : 1);'; then
        printf 'Warmed brand autocomplete for %s.\n' "$site"
        break
    fi
    if [[ $attempt == 5 ]]; then
        printf 'Live HTTPS checks failed for %s.\n' "$site" >&2
        exit 1
    fi
    sleep 3
done
mv -fT -- "$stage/files" "$manifest"
restore=no
printf 'Verified https://%s. Rollback files are in %s/previous.\n' "$site" "${stage##*/}"
prune_rollbacks
