# Installing

From the image to a store that serves, how it gets the next version, and what to do with a copy of it. How it works inside is in [`architecture.md`](architecture.md).

## What you need

- **The image.** No release is published yet, so build it from a checkout: `docker build --file docker/Dockerfile --target production --tag ignot-storage:local .`
- **A database**: PostgreSQL 18 or MariaDB 11.8, which the tests run against, or a file of SQLite. SQLite has [one writer at a time](architecture.md#databases). The user of the database creates and drops tables, because each type has its own.
- **A place for files**: a directory that every server shares, or a bucket of S3.
- **A proxy in front of each door that others reach.** The store has no TLS, and [a slow download holds a worker](architecture.md#where-files-are-kept). So the proxy has to speak TLS, take whole answers from the store, limit the requests
  and connections of each client, and leave the query of an address out of its log.
- 256 MB of memory for each worker and for the process that measures, so 1.3 GB for a server with its four workers.

## Settings

All of them are environment variables. The image has no `.env`.

| Setting | What it says | Without it |
|---|---|---|
| `DATABASE_URL` | `postgresql://user:password@host:5432/name?charset=utf8`, `mysql://user:password@host:3306/name?charset=utf8mb4` for MariaDB, or `sqlite:////files/store.db`. The user and the password are URL-encoded: `p@ss` is `p%40ss` | every command ends with an error. A door starts, and answers everything with `500` |
| `FILE_STORAGE_URL` | `file:///files/storage`, or `s3://key:secret@bucket?region=eu-central-1`. The key and the secret are URL-encoded, and `&endpoint=https://…` is for a server that is not of AWS | everything works but files |
| `DOOR` | `public`, which only reads, or `management` | `public` |
| `TRUSTED_CALLERS` | `key`, or `network` to believe everybody who reaches the management door | the management door does not start |
| `APPLICATION_KEYS` | for `key`: the name of each application and the SHA-256 of its key, [`billing:9f86d0…,archive:60303a…`](architecture.md#two-doors) | the same |
| `ALLOWED_ORIGINS` | which [web pages of other origins](architecture.md#two-doors) may read at the public door: `https://register.example.org,https://partner.example.net` | no such page reads |
| `METRICS_ADDRESS` | where the [metrics](architecture.md#metrics) are | `127.0.0.1:9180` |
| `HEALTH_ADDRESS` | where it says whether it is [alive and ready](architecture.md#alive-and-ready) | `127.0.0.1:2114` |
| `RPC_ADDRESS` | where workers hand over what they measured. Whoever reaches it controls RoadRunner | `tcp://127.0.0.1:6001` |
| `SLOW_REQUEST_SECONDS` | a request that takes longer is a line in the log | `1` |

## Starting

The settings that all have in common are in a file, `storage.env`, that only its owner can read:

```
DATABASE_URL=postgresql://storage:secret@database.internal:5432/storage?charset=utf8
FILE_STORAGE_URL=file:///files/storage
```

Create the tables first. No door does it, because two that start at once would both try.

```sh
docker run --rm --env-file storage.env --volume storage-files:/files ignot-storage:local bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
```

Then the two doors, each on an address that only those reach who should, and the command that migrates objects:

```sh
docker run --detach --restart unless-stopped --name storage-public --env-file storage.env --volume storage-files:/files \
  --env DOOR=public --publish 127.0.0.1:8000:8000 ignot-storage:local
docker run --detach --restart unless-stopped --name storage-management --env-file storage.env --volume storage-files:/files \
  --env DOOR=management --env TRUSTED_CALLERS=key --env APPLICATION_KEYS=billing:9f86d0… --publish 127.0.0.1:8001:8000 ignot-storage:local
docker run --detach --restart unless-stopped --name storage-migrations --env-file storage.env --volume storage-files:/files \
  ignot-storage:local bin/console app:migrations:run --watch
```

**Then ask each door whether its settings are right.** `GET /health` is `200` also with a wrong password of the database and with files it cannot keep: it only says that the application starts. This asks both, with what the door itself was given:

```sh
docker exec storage-public sh -c 'bin/console app:files:check && test -w /files/storage'
docker exec storage-management sh -c 'bin/console app:files:check && test -w /files/storage'
```

- It ends with `0` when the database answers, its tables are there, and the files can be read and written. Otherwise it names what is wrong, or says nothing when only the writing is refused.
- With S3 leave `test -w` out. That a key may not write is then seen at the first upload.
- Everything runs as the user 10001, and writes to `/files` and `/tmp` only. A volume of Docker belongs to it by itself. A directory of the machine, `--volume /srv/storage:/files`, has to be given to it first: `sudo install -d -o 10001 -g 10001 /srv/storage`.
- **The probes** are [two addresses at another port](architecture.md#alive-and-ready): `/health?plugin=http` for restarting, `/ready?plugin=http` for sending requests. Whatever asks from outside the container needs `HEALTH_ADDRESS=0.0.0.0:2114`, in a network that only it reaches.
- **Without containers, two doors on one machine need four different addresses**, and nothing says so when they have not: RoadRunner lets both listen at the same one, and each request goes to either. At the same port, **the public address would be answered by the management door** now and then.
  So start one of them with another `METRICS_ADDRESS`, `HEALTH_ADDRESS` and `RPC_ADDRESS`, and with `rr serve -o http.address=127.0.0.1:8001`. `ss -ltn` has to show each address once.
- Without the image, run `bin/console cache:clear` with `APP_ENV=prod` after every change of the code: nothing notices it.
- **A system that runs containers has to be told**: two doors, one command that stays, the scheduled ones below, and two addresses for the health.

## Scheduling

[What each command is for](architecture.md#what-has-to-run). One machine runs them for all servers. As lines for cron:

```
STORE=docker run --rm --env-file /etc/storage.env --volume storage-files:/files ignot-storage:local
*/5 * * * *  $STORE bin/console app:files:purge
10 2 * * *   $STORE bin/console app:tables:refresh
20 2 * * *   $STORE bin/console app:access-tokens:purge
30 2 * * *   $STORE bin/console app:types:check
40 2 * * *   $STORE bin/console app:files:check
50 6 * * *   $STORE bin/console app:diagnose
```

- Each ends with something other than `0` when it finds something wrong, so let somebody hear of it.
- **`app:diagnose` says which of the others did not run.** It says so when one is overdue, so about a new store it says nothing yet.
- RoadRunner keeps `app:metrics:upkeep` running by itself.

## Upgrading

One order, for one server and for several:

1. Read in [`CHANGELOG.md`](../CHANGELOG.md) what every version in between asks for.
2. [Make a copy](#making-a-copy).
3. Stop the commands, also `storage-migrations`.
4. Bring the tables up to date, with the **new** image: the same `doctrine:migrations:migrate` as above.
5. Replace the servers one after the other, those of the public door first.
6. Start the commands again, in the new image. Run `app:types:check` and `app:diagnose`.
7. Use what is new only when **every** server has the new version. One of before does not know the tables of a type that was changed with it.

- **A server of the release before goes on working between steps 4 and 5**, because the tables only get more.
- **A server that stops refuses new requests at once**, and answers those it has. So take it out of the proxy first, or let the proxy try another one. With a single server there is a gap of some seconds.
- **Give it time**: `docker stop --timeout 600 storage-management`. Docker kills after 10 seconds otherwise, and a change of a type can take minutes. A stop that takes longer than these 10 minutes, `endure.grace_period` in `.rr.yaml`, ends with `1`.
- **The way back is the former image**, without step 7. After step 7 it is the copy.

## Making a copy

1. Stop `app:files:purge`.
2. Copy the database, and **after** it the files. Otherwise a file the copied database still names can be in neither copy.
3. Start the purge again.

What is erased later stays in the copy. So keep a list, outside everything that is copied with the store:

- A small program [follows the changes](connecting.md#a-service-that-keeps-a-copy) of every `erasable` type, and writes down the type, the id and the time of each change whose `operation` is `erase`. What was erased together with an object is there too, each under its own type.
- **What was erased after it last looked is missing if the store is lost then.** So let it look every few minutes, or let the application that erases write the ids down itself.

## Bringing a copy back

1. **Stop everything**: both doors and every command.
2. Bring the database back, and the files of the same copy.
3. Bring the tables up to date, when the image is newer than the copy.
4. Start the management door, for nobody but you, and `app:migrations:run --watch`.
5. **Erase again what the list has**, each with the key of an application and the name of whoever does it:

   ```sh
   curl -i -X DELETE 'http://127.0.0.1:8001/objects/customer/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11?erase=true' \
     -H "Application-Key: $KEY" -H 'Caller-Identity: me'
   ```

   `204` is done, also the second time, and `404` is an object the copy does not have. **`409` needs a person**: in the copy something still points at the object, its type is not `erasable` there, or it is being migrated.
6. **End the access tokens that were ended early since**, because those that are in the copy open the store again. Deleting a profile and creating it again ends all of its tokens. When the copy is older than a day, none is left. Look at the profiles too: they are those of the copy.
7. **Run** `bin/console app:changes:restart` before anybody else gets in. Whoever follows [`/changes`](reading-objects.md#what-changed-since) then gets `409` and begins again. Without it they miss changes, because new ones get numbers that were already given out. The program that keeps the list of what was erased keeps the old list too.
8. Open the management door to the applications, and let them repeat what they wrote since the copy. Open the public door.
9. **Start the purge last.** Files that were named after the copy are unnamed in it, and the purge removes those that are older than 24 hours.
