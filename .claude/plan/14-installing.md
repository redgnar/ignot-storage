# 14 — installing: an image, a release, and what has to be done

**Status: approved and built on 2027-01-02.** What the building changed is [at the end](#what-the-building-corrected). Package E of the [review](11-architecture-review.md), chosen by the owner. How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when somebody who has only the image and one page starts both doors with a database of their own, schedules the commands, brings in the next version without stopping readers, and sees from `app:diagnose` that nothing is missing.

Today the image in `docker/Dockerfile` has PHP, RoadRunner and the tools of development, but not the application: `docker-compose.yml` mounts the sources. There is no tag and no release, and the version in `docs/openapi.yaml` has been `0.1.0` from the beginning.

## 1. The image

- **The same `Dockerfile` gets a second stage.** Both stand on one base with PHP, its extensions and RoadRunner. `dev` adds Composer and pcov, and `production` the application: `src`, `config`, `public`, `bin`, `migrations`, `.rr.yaml` and the locked
  dependencies without those for development.
- **The cache is made while the image is built**, for `APP_ENV=prod`. So "clear and warm up with every release" has nobody left who can forget it.
- **It runs as a user without rights.** It writes to the directory for files, when files are kept in one, and to the temporary directory.
- **No setting of a development machine is in it.** Without an `.env`, Symfony reads `.env.dist`, which has `APP_ENV=dev` and a `DATABASE_URL` with a password. The image has neither file, only a generated one that says `prod`. So a forgotten `DATABASE_URL` is an
  error, and not an attempt to reach another database.
- **One image for everything**: each door and each command is the same image with other settings or another command.

## 2. Start

```sh
docker run -e DOOR=public     -e DATABASE_URL=… -e FILE_STORAGE_URL=… -p 8000:8000 ignot-storage:0.2.0
docker run -e DOOR=management -e TRUSTED_CALLERS=key -e APPLICATION_KEYS=… -e DATABASE_URL=… -e FILE_STORAGE_URL=… -p 10.0.0.5:8001:8000 ignot-storage:0.2.0
docker run -e DATABASE_URL=…  ignot-storage:0.2.0 bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
docker run -e DATABASE_URL=… -e FILE_STORAGE_URL=… ignot-storage:0.2.0 bin/console app:migrations:run --watch
```

- **The doors stay closed without their settings**, as now: no `DOOR` is the public one, and a management door without `TRUSTED_CALLERS` does not start.
- **Starting a door never changes the database.** Two that start at once would do it at the same time, and a server that only reads would need the right to change tables. It is a step of its own.
- **The commands are scheduled by whatever the installation already has.** The page shows it with lines for cron, for the seven commands in the table of [`docs/architecture.md`](../../docs/architecture.md#what-has-to-run) as far as RoadRunner does not run them itself. There
  is no scheduler in the image: it would run once in every copy of it.
- On one machine without containers both doors would want the same ports for the metrics, for RoadRunner's own connection and for the health below. Each of them has a setting, and the page names the three together.

## 3. Health without a worker

`GET /health` is answered by a worker, so it waits while all four are busy, for instance with a long change of a type. Whoever restarts a server that does not answer then kills that change.

- **RoadRunner answers at a port of its own**, from its plugin `status`, without asking a worker:

  | Address | `200` when | For |
  |---|---|---|
  | `:2114/health?plugin=http` | at least one worker is ready or working | restarting the container |
  | `:2114/ready?plugin=http` | at least one worker is free, and the server is not shutting down | sending it requests |

  This is what its documentation says. The block proves it with four workers that are all held, and with one that dies.
- The setting is `HEALTH_ADDRESS`. Like the metrics it belongs to neither door, and without the setting only the machine itself reaches it.
- **Neither asks the database.** A database that is gone would make every server unhealthy at once, and restarting them helps nobody. The metrics show it, and `app:diagnose` cannot run without it.
- **`GET /health` stays** as it is: it shows that the application starts, which is what an installation wants to know once.

## 4. Releases

- **Three numbers, and the first stays 0 until the owner says that the addresses are settled.** The middle one grows when whoever upgrades has to do something, or when something that worked is refused. The last one grows for everything else.
- **`CHANGELOG.md` says for each release what has to be done**, in the order in which it is done, and then what is new. It is written in the merge request that causes it, under "Next".
- **`make release-check VERSION=0.2.0`** refuses a version that is not the one in the OpenAPI document and not in `CHANGELOG.md`, and a tree with changes in it. It publishes nothing.
- **A tag starts the publishing.** A workflow for tags `v*` runs the check and `make ci`, builds the image, tries it as below and only then hands it to the registry of the repository. **Setting the tag is the owner's**, and so is allowing the workflow to
  write there. Without a tag it never runs.
- **`make image-check`** builds the image and uses it as a stranger would: a database without tables, the migrations, both doors with a key, a type, an object, a profile, a token, the object read at the public door, both addresses of the health, one run of every
  command, and `app:diagnose` with nothing missing. It is a part of `make ci`, because a gate that is not there does not exist.

## 5. Upgrading

The page `docs/installing.md` has one order, for one server and for several:

1. Read what `CHANGELOG.md` asks for, for every version in between.
2. Copy the database, and then the files, with the purge stopped.
3. Stop the commands.
4. Bring the tables up to date, with the **new** image.
5. Replace the servers one after the other, the public ones first: they write nothing.
6. Start the commands again, in the new image. Run `app:types:check` and `app:diagnose`.
7. Use what is new only when **every** server has the new version. A server of before does not know the tables of a changed type.

- **New rule for the code: the migrations of a release only add.** A server of the release before goes on working between steps 4 and 5. What is not needed any more is dropped one release later. It holds from the first release.
- **The way back** is the former image, as long as step 7 has not been taken. After that it is the copy of step 2.
- **Bringing a copy back** is a list of its own: stop everything, database, files, `app:changes:restart` from plan 12, the management door, the erasures, then the public door, and the purge last. Today these steps are spread over the documentation.

**What was erased is back after that**, and the record of it went with the newer database. So the list has to be kept outside, and no command is needed for it:

- **Keep**: a small script follows [`/changes/{type}`](../../docs/reading-objects.md#what-changed-since) of every `erasable` type, and writes the type, the id and the time of each `"operation": "erase"` to a place that is not in the same backup. Not the audit: that is asked object by object, and only
  some types have one.
- **Erase again**: `DELETE /objects/{type}/{id}?erase=true` for each of the list, while only the management door is open. It can be repeated, and `404` is an object that the copy does not have. `409` needs a person: in the copy something still points at the object, or its type was not `erasable` yet.
- **What was erased after the script last looked is lost to it.** So it looks every few minutes, or the application that erases keeps the ids itself.
- After `app:changes:restart` the script begins again like every follower, and keeps its old list.

A test holds the settings and commands on the page to those the code knows, as `DocumentedCommandsTest` does for the table.

## Blocks

| | Block | Size |
|---|---|---|
| 1 | Health at a port of its own | small |
| 2 | The production stage, and `make image-check` | medium |
| 3 | `docs/installing.md`: starting, scheduling, upgrading, bringing a copy back | small |
| 4 | `CHANGELOG.md`, `make release-check`, the workflow for a tag | small |

- **Order**: as in the table. 1 can be built beside 2, and is added to the check by whichever comes second. 3 and 4 need 2, and can be built side by side.
- It needs nothing of plans 12 and 13. Built first, they get their entries in `CHANGELOG.md` from the beginning. The step with the mark is added by whichever of 12 and 14 comes second.
- **All four can be built and merged without anything being published.** Left for the owner afterwards: allowing the workflow to write to the registry, whether the image there is public, and the first tag.

## What it gives up

- **`make ci` gets longer** by building and trying an image. The jobs of the pipeline end after 35 minutes, so the block measures it and gives it a job of its own when it has to.
- **The step between two releases is not tried** until there are two. Then `image-check` can start the former image on the tables of the new one, which is the only real proof that migrations only add.
- **The image holds one version of PHP**, the lowest that is supported. The other one is only tested.
- Nobody is told that a new version exists.

## Left out on purpose

- **Files for one way of running containers.** They would be ours to keep right for clusters nobody here runs. The page names what such a file has to say: two doors, one command that stays, the scheduled ones, two addresses for the health.
- **PostgreSQL or a proxy in the image**, and a proxy's configuration. The page says what the proxy has to do: TLS, limits for requests and connections, whole answers taken from the store, and no query in its log.
- Packages for operating systems, signed images, several architectures: when somebody asks.

## What the building corrected

**Health**, with RoadRunner 3.5.1:

- Both addresses do what the table says: with four workers held, `/health` was `200` and `/ready` `503`, and a worker that was killed was replaced while `/health` stayed `200`. Each answered within some milliseconds. `HealthTest` holds it, with workers that are stopped by a signal.
- **While it stops, `/health` stays `200`** and only `/ready` turns to `503`, so nobody kills a server that is finishing its work. New requests are refused at once, and a held one was answered after 50 s. So the page says to take a server out of the proxy first, and to give `docker stop` more than its 10 seconds.
- **When no worker can be started any more, RoadRunner ends** with `1`. So `/health` hardly ever fails by itself: what restarts the container matters as much as the probe.

**The image** has 276 MB, of which 84 are RoadRunner and 50 the application with its dependencies.

- **`bin/console cache:clear` needs a `DATABASE_URL`**, because what notes the run of a command gets a connection before every command. The build names one that leads nowhere, for that line only.
- **Composer unpacks directories that everybody can write to.** The check found them, and they lose that right.
- **A door without `DATABASE_URL` starts**, and RoadRunner calls it ready. It answers everything with `500`, also `GET /health`, and its log names the variable. So the page has whoever installs it ask `GET /health` once.
- **The check runs with a file system nobody can write to**, but for `/files` and `/tmp`.
- **"`app:diagnose` with nothing missing" proved nothing**: in a new store nothing is overdue. The check makes its type three days old, sees three commands missed, runs all there are, and only then expects that there is nothing to do.
- **No job of its own.** The image takes 46 s to build from nothing, with the images under it at hand, and the check 16 s.

**The page**

- Its commands were run as they are written, with other ports and names. Bringing a copy back and erasing again was done once with a database of two erasable types, and each of `204`, `404` and both reasons for `409` came as the plan says.
- **An access token that was ended early opens the store again after a copy is brought back.** The plan forgot it, and the page has a step for it. Profiles are those of the copy too.
- The page does not name a command that gives the changes a mark, because there is none yet. It says to tell every follower to start again.
- **Two servers at one address are not refused.** The plan only said that both doors would want the same ports. RoadRunner 3.5.1 lets both listen, on Linux and for the same user, and says nothing: with a public and a management door at port 8000, 12 of 20 requests were answered by the management door. The page and the changelog warn of it. Whether the store should refuse it is open.
- No document named the versions of the databases. The page names those the tests run against, and a test compares them.

Found by the first review:

- **A password with two encoded characters broke the connection**, because Symfony took what is between two `%` for a parameter.
- **`GET /health` is `200` with a wrong password and with files that cannot be kept.** `app:files:check`, run in the door itself, finds all of it but a directory that is only readable, so no new command was needed.
- A stop of more than 30 s ended with `1`, though the held request was answered. RoadRunner's limit is now the 10 minutes the page gives Docker.
- A version that is published is not published again, and a registry that cannot be asked stops the workflow too.

**Releases**

- `release.yml` calls `ci.yml` instead of repeating its jobs, so both supported versions of PHP have to pass. It was checked with `actionlint`, and **has never run**: it takes a tag.
- "Next" in `CHANGELOG.md` is the first release. Its number is the owner's: `docs/openapi.yaml` says `0.1.0`, and nothing was released under that.
