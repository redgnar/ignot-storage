#!/bin/sh
# Uses the image given as $1 as a stranger would, with a database of its own. make image-check builds the image first.
set -eu

image=$1
name=ignot-image-check-$$
database="postgresql://app:app@$name-database:5432/storage?charset=utf8"
answer=$(mktemp)

clean() {
    docker rm --force --volumes $name-database $name-management $name-public > /dev/null 2>&1 || true
    docker volume rm --force $name-files > /dev/null 2>&1 || true
    docker network rm $name > /dev/null 2>&1 || true
    rm -f "$answer"
}
trap clean EXIT
trap 'exit 1' INT TERM

fail() {
    echo "FAILED: $1" >&2
    shift
    for log in "$@"; do docker logs --tail 30 "$log" >&2 || true; done
    exit 1
}

# Nothing but /files and /tmp can be written, so that whatever wants more is found here.
container() {
    docker run --network $name --read-only --tmpfs /tmp --memory 1g --env DATABASE_URL="$database" --env FILE_STORAGE_URL=file:///files/storage --volume $name-files:/files "$@"
}

console() {
    container --rm "$image" bin/console "$@"
}

# What is waited for, and the command that succeeds when it is there.
await() {
    what=$1
    shift
    tries=60
    until "$@" > /dev/null 2>&1; do
        tries=$((tries - 1))
        [ $tries -gt 0 ] || fail "$what does not come" $name-management $name-public
        sleep 1
    done
}

# The expected status, the door, the method, the address and the body.
request() {
    expected=$1 door=$2 method=$3 address=$4
    shift 4
    status=$(curl --silent --show-error --max-time 30 --output "$answer" --write-out '%{http_code}' --request "$method" \
        --header 'Caller-Identity: image-check' "$@" "http://$(docker port $name-"$door" 8000/tcp | head -1)$address")
    [ "$status" = "$expected" ] || fail "$method $address at the $door door answered $status and not $expected: $(cat "$answer")" $name-"$door"
}

health() {
    docker exec $name-"$1" wget -q -O /dev/null "http://127.0.0.1:2114/$2?plugin=http"
}

echo 'What is in it'
docker run --rm "$image" sh -euc '
    for unwanted in .env .env.dist .env.local .git .github .claude tests examples docs docker Makefile; do
        [ ! -e /app/$unwanted ] || { echo "$unwanted is in the image"; exit 1; }
    done
    for tool in composer pie; do ! command -v $tool || exit 1; done
    ! php -m | grep -qx pcov || { echo "pcov is in the image"; exit 1; }
    [ ! -e /app/vendor/phpunit ] || { echo "The dependencies for development are in the image"; exit 1; }
    [ "$(id -u)" != 0 ] || { echo "It runs as root"; exit 1; }
    found=$(find /app ! -type l \( -user "$(id -u)" -o -group "$(id -g)" -o -perm -002 \))
    [ -z "$found" ] || { echo "Its user can write $(echo "$found" | head -3)"; exit 1; }
' || fail 'It has what it should not have'

echo 'A forgotten DATABASE_URL'
if docker run --rm "$image" bin/console doctrine:migrations:migrate --no-interaction > "$answer" 2>&1; then fail 'It was no error'; fi
grep -q 'not found: "DATABASE_URL"' "$answer" || fail "It is not named: $(cat "$answer")"

echo 'A database without tables, and the migrations'
docker network create $name > /dev/null
docker volume create $name-files > /dev/null
docker run --detach --name $name-database --network $name --memory 512m --tmpfs /var/lib/postgresql --env POSTGRES_USER=app --env POSTGRES_PASSWORD=app --env POSTGRES_DB=storage postgres:18-alpine > /dev/null
await 'The database' docker exec $name-database pg_isready -h 127.0.0.1 -U app -d storage
console doctrine:migrations:migrate --no-interaction --allow-no-migration --quiet

echo 'Both doors'
key=$(openssl rand -hex 32)
container --detach --name $name-management --publish 127.0.0.1::8000 --env DOOR=management --env TRUSTED_CALLERS=key --env APPLICATION_KEYS="check:$(printf %s "$key" | sha256sum | cut -d ' ' -f 1)" "$image" > /dev/null
container --detach --name $name-public --publish 127.0.0.1::8000 --env DOOR=public "$image" > /dev/null
for door in management public; do
    await "The $door door" health $door ready
    health $door health || fail 'It is not alive' $name-$door
    request 200 $door GET /health
    docker exec $name-$door sh -c 'bin/console app:files:check && test -w /files/storage' > /dev/null || fail 'Its settings are wrong' $name-$door
done

echo 'A type, an object with a file, a profile and a token'
id=0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11
type='{"name": "book", "description": "A book.", "fields": [
    {"name": "title", "kind": "text", "max_length": 50, "classification": "public", "description": "Its title.", "filterable": true},
    {"name": "cover", "kind": "file", "classification": "public", "description": "Its cover."}]}'
request 401 management POST /types --json "$type"
request 201 management POST /types --header "Application-Key: $key" --json "$type"
request 201 management PUT "/files/book/$id?field=cover" --header "Application-Key: $key" --form 'file=@LICENSE;type=text/plain'
request 201 management PUT /objects/book/$id --header "Application-Key: $key" --json "{\"title\": \"Solaris\", \"cover\": \"$id\"}"
request 201 management PUT /profiles/reader --header "Application-Key: $key" --json '{"description": "Sees all.", "types": {"book": {"classifications": {"public": "show"}}}}'
request 201 management POST /access-tokens --header "Application-Key: $key" --json '{"profile": "reader", "actor": "image-check"}'
token=$(sed -E 's/.*"token": ?"([^"]+)".*/\1/' "$answer")

echo 'Read at the public door'
request 401 public GET /objects/book/$id
request 200 public GET /objects/book/$id --header "Authorization: Bearer $token"
grep -q Solaris "$answer" || fail 'The object is not there'
request 200 public GET /files/book/$id --header "Authorization: Bearer $token"
cmp -s "$answer" LICENSE || fail 'The file is another one'
request 404 public PUT /objects/book/$id --header "Application-Key: $key" --json '{"title": "Changed"}'

echo 'Every command, which app:diagnose misses before'
# A new store misses nothing yet.
docker exec $name-database psql --quiet -U app -d storage -c "UPDATE types SET created_at = created_at - interval '3 days'"
if console app:diagnose > "$answer" 2>&1; then fail "No command is missed: $(cat "$answer")"; fi
for command in app:tables:refresh app:types:check app:files:purge; do
    grep -q "$command" "$answer" || fail "$command is not missed: $(cat "$answer")"
done
for command in $(console list app --raw | cut -d ' ' -f 1); do
    case $command in
        app:metrics:upkeep | app:diagnose) ;;
        *) console "$command" > "$answer" 2>&1 || fail "$command: $(cat "$answer")" ;;
    esac
done
console app:diagnose > "$answer" 2>&1 || fail "$(cat "$answer")" $name-management
grep -q '^There is nothing to do' "$answer" || fail "$(cat "$answer")"

echo 'A stop'
for door in management public; do
    docker stop --timeout 30 $name-$door > /dev/null
    [ "$(docker inspect --format '{{.State.ExitCode}}' $name-$door)" = 0 ] || fail 'It did not stop by itself' $name-$door
done

echo "The image $image can be used. It has $(docker image inspect --format '{{.Size}}' "$image" | awk '{printf "%d", $1 / 1000000}') MB."
