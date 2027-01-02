# Architecture

What somebody needs to work on the service and to understand how it runs. How it is installed and upgraded is in [`installing.md`](installing.md). The rules the code keeps are in [`CLAUDE.md`](../CLAUDE.md),
the reasons behind them in [`.claude/plan/`](../.claude/plan/).

## Layers

| Layer | Holds |
|---|---|
| `src/Domain` | what a type, a field, a value and an object are, and which of them are refused |
| `src/Application` | one class per use case, the filter language, and the ports a use case needs |
| `src/Infrastructure` | the ports implemented, on Doctrine DBAL and on Flysystem |
| `src/UserInterface` | one class per endpoint, and the one place that turns an exception into an answer |

Dependencies point inwards only, and `make deptrac` refuses the others. `config/services.yaml` is the only place that
names the implementation of a port.

## How data is stored

`types` and `type_versions` hold the definitions, each version with the changes that were made before it and what became of the fields of the one before, `type_references` says which field of which type points at which type, `migration_jobs` how far each migration is, `store_mark` what [tells a store that was brought back](#a-store-that-was-brought-back) from what it was before, and `list_shapes` and `list_counts` [what lists compare](#what-lists-compare). Everything that grows with objects is generated for each type:

| Table of a type `book` | One row for |
|---|---|
| `data_book_objects` | each object, also a deleted one: its revision, who wrote it and when, and the `owner_id` of one that is deleted with another. It is `owner_v2_id` in version 2, and so on |
| `data_book_v1` | the content of each object, a column for each field, and `_folded_title` beside a `searchable` text `title`, here and in the tables of structures and lists |
| `data_book_v1_cover` | each object: its structure `cover`, a column for each field. All of them are empty when the object has none |
| `data_book_v1_authors` | each entry of the list `authors`: a column for each field, or `value`. `_position` is its place, counted from 0 |
| `data_book_changes` | each change, numbered in the order of the commits: the revision it made and, when the type is `audited`, who made it and which fields it touched |
| `data_book_revisions` | the content after every change, as JSON; only when the type is `versioned` |
| `data_book_deletions` | each object that a deletion deleted, or that lost a reference to one of those: which deletion it was, the revision it made, and for one that went with another that one. Ids and numbers only, so an erasure leaves it |
| `data_book_migrated` | what a migration made of the content of a revision, written before the first change after it; only when the type is `versioned` and was migrated |
| `data_book_owners` | what a deleted object that is not erased depended on, when the active version has no field for it: an erasure of that one still finds it. Only when the type was migrated |
| `data_book_rejected` | each object that did not pass the last migration, and what is wrong with it; only when there was one |
| `data_book_files` | each uploaded file: the field it is for, its name, media type, size and hash, the object that has it, and who uploaded it; only when the type has a `file` field |

- **Whoever writes or deletes takes his locks in one order**, described [below](#who-locks-what). A deletion takes `FOR UPDATE` on the rows of the registry, and looks again for what points at them once they are locked. A write takes
  `FOR NO KEY UPDATE` on PostgreSQL, so that others can point at the object meanwhile.
- **A filterable field has an index on its value and the id**, which is the order of a page. No other field has one. A [lookup](type-definition.md#lookups) has one on its fields and the id, and each entry of [`unique`](type-definition.md#unique-values) a unique one on its fields alone.
- **A search reads `_folded_…`**, the text as `FoldedText` writes it: without case and accents, by rules of the store and not of the database. No field can have such a name, because names begin with a letter. No index is on it.
- **An index is named `ix1_` and the table**, numbered in it, because no table can have such a name. That of a lookup begins with `lk` and a hash of its fields, and a unique one with `uq`.
- **An object and its lists are read in one transaction of the level `REPEATABLE READ`**, one query for each list and page.
- Moments are kept in UTC, to the second.
- `TypeDefinition` is read from the database on every request, so a type and every change of it are known to every worker at once. A write reads it inside its transaction.
- **An index of a lookup is built while objects are written** on PostgreSQL and MariaDB. With SQLite, every write waits for it, and is refused with `503` after 5 seconds.
  It is built first, then the definition is saved, and at last the indexes nobody needs go. So whatever breaks off, a definition never names a lookup without an index.
  Until the end one worker is busy with it, and no other type can be defined or changed.
- On PostgreSQL that build waits for every transaction that is older, a dump of the database too, and gives up after a minute with `503`.
  The lock on definitions belongs to the connection, so a pooler between the service and the database has to keep a connection for the whole session.
- **On MariaDB, change lookups while nothing long runs on that type.** An older transaction that has read the table holds the change up, and every query of the type waits with it, for up to 5 seconds.

### Who locks what

Two writers that need the same things in opposite orders would wait for each other until the database stops one of them. So there is one order for everybody, whether one object is written or a thousand:

1. **the gates of the types** that are written, by their names: nobody changes their definitions until the end;
2. **the registry rows, each type before those it points at**, and within a type by the ids. `LockingOrder` says the order of the types. What an object points at is locked in the same pass;
3. **the files** that are named, by type and id;
4. **the rows of new objects**, by type and id, before any content;
5. **the counters of the changes**, by the names of the types, when everything else is written. From there to the end of the transaction all other writes to these types wait, so that no reader of `/changes` passes a number that is not committed yet.

Three meetings are still possible, and are tried again up to three times: objects of one type that point at each other, or types that do, written one by one; objects somebody else creates between the locks and the writing;
and what a deletion finds only after it has locked. After the third time the answer is `503`.

### Many writes at once

`POST /writes` keeps its locks until all of it is committed, and one worker is busy with it. Measured with 1000 objects, through the service with four workers, on a machine that others kept busy: on PostgreSQL and MariaDB it took 1 to 6 seconds, and up to 10 with 88 entries of a list in each object.

- **Who writes another object of the same types hardly waits**: 0.2 seconds at most.
- **Who writes one of the same objects waits to the end**, and gets a `503` after 5 seconds. So does a change of the definition of one of the types.
- **With SQLite every write waits**, because it has one writer.

`make test-scale DB=…` with `FILTER=ThousandWritesTest` measures it again.

### Changing a type

[A change in place](type-definition.md#changing-a-type) goes through steps, each of which can be repeated, and `ChangeType` holds their order:

1. New columns and tables are added, limits widened, and a new structure gets its row for every object, 10 000 at a time. What an interrupted change left behind goes first. The texts of a field that becomes `searchable` are folded, 2000 rows at a time.
2. Indexes are built. Before the first step and here, objects that share a value which would be unique end the change. In the second case the tables and indexes are made again as the former definition has them.
3. **The definition is switched** in one transaction. Nobody writes objects of the type during it (`TypeGate`), and objects written since the first step get their rows in a new structure, and their texts folded. When there are more than 500 of them, most are caught up with before.
4. Foreign keys of new tables are added, and indexes and folded texts nobody needs go.

- **Everything is asked for with a short wait, again and again for 10 seconds**, because whoever comes after a waiting `ALTER TABLE` waits behind it. Then the answer is `503`.
- **A text that is not `filterable` any more and gets longer than 255 characters loses its index before the switch**, because longer ones do not fit into it. So does a lookup that goes and whose texts together outgrow it, and on PostgreSQL an index of `unique`. One of `unique` goes only when nothing can refuse the change any more. When the change breaks off there, the index is missing until the change, or the former definition, is sent again.
- **A unique index refuses values from the moment it is there**, and who writes reads the former definition until the switch. So what the index refuses three times is looked up by the indexes of the table and not by the definition, after the transaction,
  because PostgreSQL has ended it. `POST /writes` looks by the indexes before it writes. The answer is `409` with the object that has the value, never a failure.
- **What is wider than the definition says stays.** A text that is not `filterable` any more keeps its `varchar` on MariaDB, and one that becomes `filterable` stays a `text` on PostgreSQL. A field that is required can stand in a column that allows `NULL` after an interrupted change. The values are checked before they are written.
- **A read that began before the switch can meet what only the new definition allows**, and is answered with `503`.

| | PostgreSQL | MariaDB | SQLite |
|---|---|---|---|
| a new column, a longer `varchar` | at once | at once | at once |
| a column that has to allow `NULL` | at once | the table is written again while objects are written | the column is copied |
| a text that becomes `filterable` | nothing but the index | the table is copied while objects are written, which takes MariaDB 11.2 | nothing but the index |
| who writes objects meanwhile | goes on | goes on | waits for the whole change, and is refused with `503` after 5 seconds |

### When the folding changes

The rules are in `FoldedText`, and the characters behind them come from PHP and from the library that takes accents apart. `FoldedTextTest` fails when an example of each kind is folded differently. **Texts that are stored already stay as the former rules made them**, and `app:types:check` does not notice, because it compares columns and not content.

So a release with other rules has to say so, and name the characters. Those who have such texts switch `searchable` off and on again, for each field. Everybody else needs nothing.

### Checking the tables

**`bin/console app:types:check`** compares the tables, columns, indexes and foreign keys of every type with its definition, changes no table of a type, writes a line for each difference and for each blocked migration, whose type nobody can write to, and ends with `1` when there is one.

- **It knows what may be there**: a column that takes more than it has to, the tables of a migration that runs, and those of the former version until they are dropped. Tables and indexes of others are passed over, when their names are not of this kind.
- **What an interrupted change left is a difference**, and goes away when the change is sent again. So is a type whose creation was interrupted.
- Any other one was made by somebody else. A column that is missing, or refuses values, breaks writes: bring it back from a copy, or by hand as a new type of the same definition would have it.
- A type that is being changed at the moment is not checked, and that is no error. While one is checked, no type can be changed; with SQLite nobody writes either.

### Migrating a type

[A migration](type-definition.md#migrating-a-type) is an aggregate (`Migration`) with its row in `migration_jobs`, and `AdvanceMigration` does the next thing its state asks for:

1. `POST …/migrations` takes the type over in one transaction: writes that have begun end first, and those that come later are refused.
2. The tables of the next version are made, without indexes and foreign keys.
3. **Objects are copied by their ids, in portions**: up to 500 in a transaction, or fewer when their new contents reach 4 MiB or 2 seconds are over. Each transaction also moves the place the job has got to. The place is looked at again inside it, so no portion is written twice.
   When all are copied, those that share a value which is unique in the next version fail, up to 5000 in a transaction. They are looked for once, into a temporary table of the connection, so the database user has to be allowed one.
4. Indexes and foreign keys are built, one after another, and the objects of both versions are counted.
5. **The type is switched** in one transaction, which waits for writes that have begun, at most half a second at a time.
6. The former tables are dropped after 7 days. Until then they still have the content of objects that are deleted meanwhile, and nobody can read it through the store. An object that is erased goes from them at once.

#### In this order

Before the first `PUT /types/{name}` and the first migration, **every server and the command run a version that knows both**. A server of an earlier one goes on writing while objects are copied, and those writes are lost.

1. **Room**: as much free space as the tables `data_book_v1…` of the version have, and what the database needs for its log. The objects are there twice for a week; the registry, the revisions and the changes are not. `app:types:check` finds no difference.
2. **The program that migrates [runs](#what-has-to-run)**: `app:migrations:run`. Without it a migration stays `waiting`, and its type cannot be written.
3. **A dry run.** It looks at the first 10 000 objects at most, so later ones can still be in the way. Look at `emptied`, at the findings, and at `profiles`: what they close stays closed until each of them is saved again after the switch.
4. **Whoever writes the type is told**: nothing of it can be written from the `202` until the end, and how long that is depends on the number of objects.
5. `POST …/migrations`, and `GET …/migrations/{id}` until it is `switched`. When it is `blocked`, or `obstacle` says the same for long, read on below.
6. **The profiles that were named are saved again**, and clients that name the changed fields go on with the new names.
7. **The former tables are dropped after 7 days** by the same program. Only then is their space free. There is no way back to them through the store, so a backup from before the migration is the only one.

#### What to know about it

- **Several `app:migrations:run` can run at once**: each type is worked on by one of them, held by a lock that is free again when the process dies.
- **It can be stopped at any moment.** `SIGTERM` ends it after what it is doing, a portion of objects or one index, and with `0`. Killed, it loses the portion it was at. The next run goes on from there.
- **One that breaks off is tried again by the next run**, after those that did not. The command writes why to its error output, without the messages of the database, which can have values in them, and ends with `1`, and `obstacle` of the migration says it too until the next step works. So it does when the process died without a word.
- **The command gives itself 256 MB**, as a worker has, when PHP would give it less. With `--watch` it goes on after a lost connection.
- **`--objects-per-second=2000` leaves the database time for others.** The type stays read-only for longer.
- **It also drops the former tables**, and needs no other job for that. `app:tables:refresh` would be the nightly one, but it changes no data, and only whoever holds the lock of a type may touch its tables.
- **An operator who finds a migration `blocked`** reads `obstacle` and `failed_objects`, and abandons it. Nothing is written until then.
- A long transaction of somebody else holds up neither the copying nor the switch. It holds up dropping the former tables, which is tried again by every run.
- **A read asks for the active version in the same query as the objects**, and begins again when it is not the one it was made for. So nobody gets the content of one version with the revision of another.
- A reference has no foreign key to the version of its target: it points at the registry, which stays. So other types notice nothing.
- With SQLite the lock is a file next to the database, `…-migration-` and the name of the type. It stays, empty.

**A million objects took 4 to 5 minutes** on a developer's machine, with four fields, a structure and a list of two entries each, and the command used about 50 MB.
Meanwhile no page of the type took longer than 50 ms, the moment of the switch included. A write of another type took up to 220 ms on PostgreSQL and up to 20 ms on MariaDB.
**1.5 million contracts of the [example](../examples/contract-register/README.md#a-type-that-changes) took 14 minutes with PostgreSQL and 13 with MariaDB**, about 2000 in a second, with six readers and two writers of other types at work.
On PostgreSQL 95 of 100 reads took at most 66 ms while objects were copied and 71 ms before, and the longest 186 ms. A write of another type waited up to 1.4 seconds, once, just after the switch. The database grew from 6.2 to 7.7 GB for the week, and its log took another GB while objects were copied.
With SQLite, which has one writer at a time, every write of the store waits while an index is built, and is refused with `503` after 5 seconds.

## From a request to the database

A list shows the whole way: `ListObjectsAction` takes the query string, `ListParameters` checks it against the
fields of the type, `SelectionParser` and `FilterParser` turn the selection and the filter into trees, `ObjectQueryCompiler` turns the query into SQL with
bound parameters, and `DbalObjectReader` runs it within the time a page may take. A page in the order of a field is read
in up to three parts, each of them from an index.

What a selection opens is read by `OpenedObjects`, level by level: one query for all objects of a type on a level, one more for each of their lists,
one for the files something is shown of, one for the ids of what depends on up to 100 of them, and one for the length of the texts before those are read. All of it happens in one transaction, within the same time.

## How it is served

RoadRunner keeps PHP workers running, and each of them answers many requests one after another. The settings are in
[`.rr.yaml`](../.rr.yaml).

- **A service keeps nothing about a request.** One that has to implements `ResetInterface`, or is tagged `kernel.reset`. Two things stay between requests: `CountLists` counts [what lists compare](#what-lists-compare), and `ParsedDefinitions` has the definitions of types that were read last. Both have a limit. `WorkerTest` compares the
  answers of one worker with those of fresh ones.
- After an exception that is not a refusal, the worker starts over with a new container.
- A worker checks its connection to the database before each request and replaces a lost one. A database that neither answers nor refuses holds every request up there, also `/health`.
- **A worker may use 256 MB.** One that needs more dies, the request gets a `500` with an empty body, and a new worker takes its
  place. Plan the memory of the machine as the number of workers times this.
- **A setting can be changed at the start**, such as `rr serve -o http.pool.num_workers=16`.
- `make up` starts a new worker for each request, so that changed code is seen at once. That is slow, and for
  development only.
- The [image](installing.md) has its cache in it, and its user can write to `/files` and `/tmp` only.
- **After the first `PUT /types/{name}` or migration there is no going back to a version without them**: it does not know the tables and columns of a later version of a type. Only a [copy](installing.md#making-a-copy) from before helps.
- `GET /health` says that the application starts and a worker answers, and nothing about the database. **It waits for a free worker like any other request**, so it is no probe: [another port](#alive-and-ready) has those.
- **There is no access log.** It would have whole addresses, with the values in filters and with [tokens for a file](access.md#for-one-file). Whoever sets `logs.channels.http.level` to `info`, or logs in
  a proxy, has to leave the query out.
- What RoadRunner refuses itself, such as a body above `max_request_size`, is answered in plain text. So is an upload when the temporary directory is full, and that with `400`.

### Alive and ready

RoadRunner answers at a port of its own, `2114`, without asking a worker. `HEALTH_ADDRESS`, such as `0.0.0.0:2114`, opens it to others than the machine itself. Neither door has it.

| Address | All workers are busy | It is stopping | Ask it to decide |
|---|---|---|---|
| `/health?plugin=http` | `200` | `200` | whether to restart the server |
| `/ready?plugin=http` | `503` | `503` | whether to send it requests |

- **Neither knows about the database.** Without it every server would be restarted, and none would be better for it.
- **A server that is stopping takes no new request, and answers those it has**, however long they take. So whoever stops it has to wait longer than its longest request. A change of a type that builds an index can take minutes, and Docker kills after 10 seconds unless `docker stop --timeout` says otherwise.
- A worker that dies is replaced. When none can be started, RoadRunner ends with `1`, so something has to start it again.

## What has to run

Each command is started with `bin/console`, as the user the service runs as, and with its database and its storage of files. [Lines for cron](installing.md#scheduling) are in `installing.md`. How often is up to whoever schedules them, and this is what fits:

| Command | How often | Missed after | Without it |
|---|---|---|---|
| `app:migrations:run` | every minute, or kept running with `--watch` | 10 minutes | a [migration](#migrating-a-type) stays `waiting`, and its type cannot be written |
| `app:files:purge` | every few minutes | 1 hour | the bytes of [files that were removed](#files-that-go-away) stay |
| `app:tables:refresh` | once a night | 2 days | the database may choose [the wrong index](#databases) |
| `app:access-tokens:purge` | once a night | 2 days | [tokens](#access-tokens) that have ended stay in their table |
| `app:types:check` | once a day | 2 days | nobody learns that [a table differs](#checking-the-tables) from its type |
| `app:files:check` | once a day | 2 days | nobody learns that [bytes are missing](#files-that-go-away) |
| `app:metrics:upkeep` | RoadRunner keeps it running | 10 minutes | the [metrics](#metrics) of migrations and files stand still |

[`app:diagnose`](#what-to-do-about-it) names those that were missed or ended with an error.

## Metrics

RoadRunner shows numbers about every request in the format of Prometheus at `/metrics` of a port of its own, `9180`. Neither door has them.

- **The port asks nobody who they are, and shows the names of all types.** So only the machine itself reaches it, until `METRICS_ADDRESS`, such as `0.0.0.0:9180`, opens it: to the network of the one
  who collects, and no further. Docker Compose publishes it to the developer's machine only, and `METRICS_PORT` changes the number there.
- **No id, value, person, token or address is in it.** `type` is the name of a type that is there and that whoever asked may know of, and is empty otherwise: when the request was refused before its type was looked up, when the
  address names none, as that of `/writes` and its waiting for locks, and with `401`. `route` is the name `bin/console debug:router` shows, and empty for an address that leads nowhere.
- **Each route, type and status has 14 lines**, once there was such a request. A type that many routes are used for has a few hundred.

| Metric | Labels | What it says |
|---|---|---|
| `storage_request_duration_seconds` | `route`, `type`, `status` | how long a worker was busy with each request, as a histogram. Its `_count` is the number of requests. A download ends when the last byte is sent |
| `storage_database_seconds_total` | `route`, `type` | how much of that was the database |
| `storage_database_queries_total` | `route`, `type` | how many queries there were |
| `storage_request_objects` | `route`, `type` | how many objects a page of `list_objects` had, or a request changed, a deletion or a restore with everything that went with it, as a histogram. One that was refused or changed nothing is not in it |
| `storage_write_lock_seconds` | `type` | how long a write of an object, or an upload, took to get its locks, as a histogram: the waiting for others, and about a millisecond or less when there is none. A write that waits for another to create the same object is not seen here, nor one on MariaDB that waits while an index of the type is finished: both are in the seconds of the database |
| `storage_write_repeats_total` | `type` | how often a write was run again because another got in its way |
| `storage_writes_abandoned_total` | `type` | how many writes gave up with `503` |
| `storage_migration_objects` | `type`, `progress` | how many objects of a migration that is not over are `left`, `copied`, or `failed` to pass |
| `storage_migration_state` | `type`, `state` | 1 for the state it is in: `waiting`, `copying`, `completing` or `blocked`. All are 0 when it is over |
| `storage_files_to_remove` | `type` | how many files the next purge would remove, or soon after |
| `storage_upkeep_measured_timestamp_seconds` | | when the last three were measured |
| `rr_http_request_total` | `status` | every request, also those that no worker answered |
| `rr_http_request_duration_seconds` | `status` | how long each took, with the waiting for a worker and the way to the client |
| `rr_http_requests_queue` | | requests that are not answered yet. Without `rr_http_workers_working` of them, the rest waits for a worker |
| `rr_http_total_workers`, `rr_http_workers_ready`, `rr_http_workers_working`, `rr_http_workers_invalid` | | how many workers there are, and what they do |
| `rr_http_workers_memory_bytes` | | the memory of all of them together |

- **Those that begin with `rr_` are of RoadRunner**, which has more of them about each worker and itself. A request that broke its worker is only there.
- **Measuring delays no answer.** A worker sends its numbers after the answer, waits for no reply, and keeps nothing. When nobody takes them they are lost, and it tries again after 10 seconds. Without RoadRunner nothing is measured.
- **Migrations and files are measured every 30 seconds by a process that RoadRunner keeps running**, `app:metrics:upkeep`, because no request tells of them and the commands that work on them run anywhere.
  It needs about as much memory as a worker. RoadRunner starts it again 30 seconds after it died. When `storage_upkeep_measured_timestamp_seconds` is minutes old, those numbers are old too.
- All doors and machines of a store show the same migrations and files, so take their `max`, and the `sum` of everything else.
- Numbers begin at 0 when RoadRunner starts.
- **Two doors on one machine, outside containers, need [different addresses](installing.md#starting)**: `METRICS_ADDRESS`, [`HEALTH_ADDRESS`](#alive-and-ready), and `RPC_ADDRESS`, `tcp://127.0.0.1:6001` by default, where workers hand their numbers over. Whoever reaches that one controls RoadRunner.

A job for Prometheus:

```yaml
scrape_configs:
  - job_name: ignot-storage
    static_configs:
      - targets: ["storage-management:9180", "storage-public:9180"]
```

And questions to ask it:

| Question | Query |
|---|---|
| which lists take the most time in all | `topk(5, sum by (type) (rate(storage_request_duration_seconds_sum{route="list_objects"}[1h])))` |
| which share of it is the database | `sum by (route, type) (rate(storage_database_seconds_total[5m])) / sum by (route, type) (rate(storage_request_duration_seconds_sum[5m]))` |
| do writes wait for each other | `histogram_quantile(0.95, sum by (type, le) (rate(storage_write_lock_seconds_bucket[5m])))` |
| are there too few workers | `rr_http_requests_queue - rr_http_workers_working > 0` |

## What lists compare

Metrics say that lists of a type are slow. `list_shapes` says which ones: a row for everything that lists of a type compare and sort by, without the values.

- **Lists that differ only in values or in the order of their conditions are one row**, and so are those with an `in` of two values or fifty. `shape` has the condition, that of the access profile, and the order, as JSON that `ShapeDocument` reads.
- A row has the number of `calls`, their `total` and `longest` time in microseconds, the sum of the `logarithms` of those times, and the first and the last use. `exp(logarithms / calls)` is a typical time, which a few very slow ones hardly move.
- **The numbers are about the last 30 days**: every ten days a third of them is taken away. When the lookups of a type change, the times begin again, because they say nothing about the new ones. That a list was asked for is not forgotten: `last_at` stays.
- **The time is that of reading the page**, without what a `select` opens: that is read by ids or by the owner, whatever the list compares. A list that took too long counts with the time it had. One that was refused does not count.
- **Each worker counts in memory, and writes at most every 30 seconds**, after a request that asked the database was answered. The first list of a new worker is written at once. What a worker has not written is lost when it stops, or starts over after a failure, and a worker without requests waits with it.
- Writing waits for a lock for a fifth of a second, on MariaDB for one, and tries again 30 seconds later. Without the database the counts wait in the worker, and the log says so.
- **A type keeps 200 shapes, each until 30 days after its last use**, and between two writes a few more. When there are more, the rarest go, and a new one starts where they were: many odd lists cannot drive a frequent one out. `left_out_at` in `list_counts` says when that last happened, and `since` how long
  the lists of the type are counted.
- **A row belongs to a major version**, because a migration can remove a field or give its name to another. Those of the former version go when there are counts of the new one.
- **No endpoint shows any of it, whoever asks.** A shape says what somebody searches for, and the condition of a profile can name a field that is hidden from its readers.

[`app:diagnose`](#what-to-do-about-it) reads them.

**A request that takes longer than `SLOW_REQUEST_SECONDS`, 1 by default, is a line in the log**:

```
[warning] Slow: list_objects contract 200 took 1.92 s, 1.90 s of it in 4 queries. The list: status == ? and unit == ?, sort ends_on, with the condition of a profile, 1.89 s.
```

It has no value either, and does not say what the profile compares, because more people read a log than the database. A download is slow when its client is.

## What to do about it

**`bin/console app:diagnose` says what does not run, what is slow and what nobody uses**, the most expensive first, or that there is nothing to do:

```
These lists are slow, the most expensive first:
- contract: status == ? and unit == ?, in the order of ends_on. It took 0.44 s typically and 1.90 s at most, 1 240 times, 9 minutes in all.
  It needs a lookup of unit and status in the order of ends_on, which is in the request below.

To be sent to the management door. Each has all the lookups of its type:

PUT /types/contract/lookups
{"lookups":[{"equal":["unit","status"],"sort":"ends_on"}]}
```

- **It changes nothing and waits for nobody.** It ends with `1` when something does not work, and with `0` when something is only slow. `--format=json` gives the same facts to a program.
- **It names fields and conditions that profiles hide**, and no value of an object. So it is for who may also read the database.
- **A list is slow when it typically takes 0.2 s, and is judged after 20 calls**: with so many, one that began with empty caches and took a thousand times as long makes the typical time less than half as long again. The others are only counted.
- **A proposal is a lookup that reads the list from its first object to its last**, with nothing to sort or to pass over. Where there is none, it says which condition is in the way. Where the index is there already, or the type has fewer than 10 000 objects, the cause is another one. What only a part of the list would gain from is not proposed.
- **A list with [`contains`](reading-objects.md#a-part-of-a-text) gets none**, because no index finds a part of a text. What makes it faster is another condition that few objects meet, and the order of the ids.
- **Of several fields that are compared with one value, the one comes first that costs most in all lists of the type**, because the lookup then may serve more of them.
- **"Nobody uses it" is said after 30 days in which all lists of the type were counted**, and not while it is migrated. For a lookup they begin when the lookups change, for a field with each version of the type. What a profile, a lookup, a reference or `unique` needs is used. What a worker counted and could not write before it stopped is missing, so look twice before you give up something that is used once a month.
- A lookup nobody uses is left out of the request. A field that is `filterable` or `searchable` for nobody is only named, because changing it takes the whole definition.

**It knows from `command_runs` when each command of the store ran last**, and says so when that is too long ago, or when it ended with an error. Commands that go on leave their time once a minute. After an update from a version without this table, those that run once a day are missed until they have run.

## A store that was brought back

A `last` of `/changes` is the mark of the store, the version of the type before the point and the number of the change: `v2.222`, or `3f09a1c7.v2.222`. A store has no mark until `app:changes:restart` gives it one, and another one with each run.

- **The mark and the version are read before the number, and the objects after them.** So what ends in between is found by the next request, which is refused.
- There is one mark for all types, because a copy of a database brings them back together.
- **Nothing in a database says that it was brought back**, so the command is [a step for whoever does it](installing.md#bringing-a-copy-back).

## Two doors

The service is started twice, each time with a port of its own, and the setting `DOOR` says which of the two it is:

| `DOOR` | For | What it answers |
|---|---|---|
| `public`, also when it is not set | whoever only reads | `GET` on `/objects`, `/files`, `/types` and `/changes`; everything else is `404`, also what exists at the other door |
| `management` | applications inside the network | everything |

- **At both doors reading needs a [token](access.md).**
- **The management door asks who calls**, before every request but `/health`. `TRUSTED_CALLERS` says how:
  - `network` believes everybody who reaches it, so only the network protects it;
  - `key` asks for the header `Application-Key`, and answers `401` without a known one. `APPLICATION_KEYS` holds the name of each application and the SHA-256 of its key:
    `billing:9f86d0…,archive:60303a…`. Make a key with `openssl rand -hex 32`, and its hash with `printf %s "$KEY" | sha256sum`. A key has to be random, because its hash is a fast one.
- **The service does not start with a setting it cannot use**: another door, a management door without `TRUSTED_CALLERS`, `key` without keys, or keys with `network`, or an entry of `ALLOWED_ORIGINS` that no browser sends.
- **A page of another origin reads at the public door when `ALLOWED_ORIGINS` names it**, as the browser writes it: `https://register.example.org`, without a path and without the usual port. `*` is refused, and so is a part of a name.
  - Every answer of the application has `Access-Control-Allow-Origin` with that one origin, refusals included. What RoadRunner answers alone, such as to a body that is too large, has none, and the page sees only that the request failed.
  - A browser asks with `OPTIONS` first, and gets the same answer for every address. It remembers it for ten minutes.
  - Cookies are never allowed: the page sends its token itself.
  - **The management door never answers such a page**, and does not read the setting.
  - **It protects nobody from a stolen token**: whoever is no browser ignores origins.
- **Whoever upgrades from a version without doors has to set `DOOR=management` and `TRUSTED_CALLERS`.** Without the first the store answers `/health` and refuses every write, and without the second it does not start.
- **Every route says which door it belongs to** in its `defaults`, and `DoorKeeper` is the only place that reads it. `DoorsTest` fails for a route that says nothing.
- **`/changes` is at both doors**, because it names every object of a type only to a profile that [reaches them all](access.md#what-a-token-opens).

### Access tokens

`profiles` holds the [profiles](access.md) as documents, and `access_tokens` the SHA-256 of each token with what it stands for. A foreign key removes the tokens of a profile that is deleted.

**`bin/console app:access-tokens:purge`** removes the tokens that have ended. They open nothing before that either.

**The clocks of all machines that share a database have to agree**: one sets the end of a token, and another compares it.

### Who reads

`ReaderResolver` turns the token into a `Reader`, with one query for the token and its profile together. Every action that reads asks for it first, so nothing about a request is judged before the token.

- **Every request refused with `401` or `403` writes one line** of the level `info`, with the reason and, where it is known, the name of the profile. It has no token, value, person or address. Nothing limits these lines, so limit requests in the proxy.
- **`VisibleTypes` is the only place that decides what a reader reaches.** Every use case that reads gets its types from there: a `VisibleType` is a type together with the condition its objects have to meet,
  with the values of the token in it.
- **The type in a `VisibleType` has only the fields the reader sees**: `TypeRule::shown()` leaves the hidden ones out and puts a `MaskedField` around the masked ones. The whole type cannot be reached from it.
  Whatever looks for a hidden field finds none, and a `MaskedField` is no `SimpleField`, so nothing can be compared with one. Only the condition of the profile is read against the whole type.
- **A masked value stays in the database**: `ObjectQueryCompiler::shown()` selects the part that may be seen. A revision is one JSON document, so `ObjectContentParser::shown()` drops and masks while it is read.
  `MaskedField` has the rule for both, and refuses a part that is longer.
- **The ports that read an object, its revisions, its audit or its files ask for a `VisibleType`, not for a type**, so none of it can be read without that decision. `/changes` gets its type from `VisibleTypes` too. `ObjectQueryCompiler` is the only place that turns the condition into SQL.
- `VisibleType::everything()` is for writes and for the upkeep of files.
- **`tests/EveryRoute.php` says what each route shows, and a new endpoint fails the tests until it is there**: as one that reads with a token, whatever its method is, or as one that needs none, with what it answers.
  `EveryRouteTest` asks those that read in a store with hidden types, fields, objects and files and in the same store without them, at both doors, and compares status, headers and body.
  `ReadingNeedsATokenTest` holds the list to the code: only an action that gets a `Reader` reads.
- `EveryReadingUseCaseTest` walks the use cases the same way. `RowsTest` tries every form of a filter on every way to an object, and `FieldsTest` a field of every kind, hidden and masked, in every place.

## Where files are kept

The bytes of a file are under `{type}/{id}` in the storage `FILE_STORAGE_URL` names: a directory, or a bucket of S3. [`.env.dist`](../.env.dist) shows how it is written.
The database knows everything else about a file. **The variable has to be set**: without it everything works but files.

- **With a directory, every machine that serves needs the same one.** Give it one of its own, not the root of a volume: one `lost+found` it cannot read stops the check.
  Its directory `.unfinished` belongs to it: without that the purge takes it for another one, and fails until the next upload.
- **A row is written before the first byte**, in the state `uploading`, and becomes `stored` after the last. An upload that broke off is one that stayed `uploading`.
- **A download keeps its worker until the last byte is sent.** Four slow clients, or one with a token for one file, are enough to block a public door with four workers. So put a proxy in front of it
  that takes whole answers from the store and limits the connections of each client.
- An exchange with S3 in which nothing moves for 20 seconds is given up, because a worker waits for it. Nothing is tried again. A slow one goes on.
- Bytes that are missing in the storage are `500` and a line in the log.
- RoadRunner receives a whole request before a worker gets it, and writes the file to the temporary directory of the system. Plan its space as the number of uploads at once times 64 MB.
- **With S3 a download is written there too, about twice.** Add 128 MB for each worker. A worker that is killed leaves its files behind, so keep that directory inside the container.
- `http.max_request_size` in `.rr.yaml` has to stay above the largest file. It holds for every endpoint.

### Files that go away

A file [nothing can need any more](writing-objects.md#files) is `removing` from that moment: nobody can download it or name it. **Its bytes go with the next purge**, at the earliest 2 hours after the upload,
because the same file, sent twice, could still be on its way.

- **`bin/console app:files:purge`** removes the bytes, and then the row. It can be stopped at any moment, and be run twice at once.
  It ends early, with an error, when failures have taken a minute.
- With SQLite, every write waits while the purge removes a file, and is refused with `503` after 5 seconds. So prefer a directory there.
- It also removes files no object has named within 24 hours of their upload. It writes a line about each, because afterwards nobody can tell whose it was.
- **`bin/console app:files:check`** changes nothing. It keeps the path of every file in memory: a million took 185 MB, and PHP gives a
  command 128 MB, so start it with `php -d memory_limit=1G bin/console …` where there are many. It finds:
  - files no object has named yet. Many from one caller are a mistake in that system;
  - files that should have been removed over a day ago: the purge does not run, or the storage refuses to delete;
  - files whose bytes are missing. Bring the bytes back from a copy, under `{type}/{id}`, or let the caller upload the same file again;
  - bytes the database does not know. They came from outside, or the database was brought back from an older copy. **Those under `.unfinished/` are of an upload whose process was
    killed**, and can be deleted by hand.
- Both end with an error when something is wrong; files nobody has named are not an error for the check.
- **Copies are out of reach of the purge**: what is in a backup, or in a bucket that keeps old versions, has to be removed there.

## Databases

PostgreSQL, MariaDB and SQLite are held to the same behaviour by the conformance suite. They differ in this:

- A list that takes over five seconds is given up on PostgreSQL and MariaDB. SQLite has no such limit.
- **On MariaDB, a value that very many entries of a list have is slow to find in the order of another field.** Among a million objects, a page of
  a tag that a hundred thousand have took 0.5 s, and 0.06 s on PostgreSQL. In the order of the ids it took 0.01 s on both.
  One that nine hundred thousand have took 3.4 s. So do not make such a condition the filter of a [profile](access.md): give the object a field of its own for it.
- **The filter of a profile is a condition of every list**, so think of it when you choose [lookups](type-definition.md#lookups). Among 1.5 million contracts on PostgreSQL, the first page of the active ones of a unit, by
  their end, took 0.44 s, and 0.04 s with a lookup of unit, status and end. Lists without a further condition took 0.03 to 0.06 s, whatever the size of the unit. The token itself costs one small query.
- **On MariaDB, `or` between conditions on lists takes longer with each of them**, when few entries meet them: two took up to 3 s, ten over
  five. `in` asks for several values of one field at once.
- SQLite has one writer at a time for the whole file. Reading does not hold it up, because a migration sets the journal to `WAL`;
  the files `-wal` and `-shm` next to the database belong to it.
- **`bin/console app:tables:refresh`** renews the statistics by which a database chooses an index, and writes a line for each type
  with the time it took. It changes no data, and can be stopped at any moment. SQLite never does this by itself: among a million objects, one filtered and sorted
  page took 7.3 s without statistics and 0.24 s with them. There, every write waits while a table is counted, and **the workers have to be restarted afterwards**, because a connection
  that is open does not see the new statistics. On PostgreSQL, a table whose index is being built is left out.
- **Indexes are not rebuilt**, because it saves space and no time. After a third of 1.5 million contracts had changed on PostgreSQL, the index of a lookup had grown from 97 to 151 MB,
  and its list still took 0.1 ms. To get the space back, use `REINDEX INDEX CONCURRENTLY`.
- **Making a copy and bringing it back** has an order: [`installing.md`](installing.md#making-a-copy).

## Checks

`make ci` is every gate, and the pipeline runs nothing else. While working, run the narrowest target that covers the change;
`make` lists them.

`make test-storage` holds both kinds of storage to the same behaviour, on a directory and on an S3 server in Compose.

`make test-scale DB=postgresql` fills a type with a million objects and another one with a million changes, prints the plan and
the time of several pages, and fails when one of them does not use an index. It also migrates a million objects, and prints how long others wait beside it. It takes minutes, so it is run by hand.

`make image-check` builds the image for production and uses it as a stranger would: with an empty database, both doors, an object with a file, every command, and nothing but `/files` and `/tmp` that can be written. It takes about a minute, and less when the image is built already.

`make test-memory` sends 20 000 requests of many kinds to one worker, with ever new shapes of lists and names of types that do not exist, and fails when the worker, or the process that measures migrations and files,
needs over 4 MB more after them than after the first 2 500. It takes minutes too. Run it after a change to what stays in memory between requests.

## Releases

- **A version is three numbers, and the first is 0 for now.** The middle one grows when whoever upgrades has to do something, or when something that worked is refused. The last one grows for everything else.
- **[`CHANGELOG.md`](../CHANGELOG.md) is written with each change**, under "Next": first what has to be done, in its order, then what is new.
- **The database migrations of a release only add.** Servers of the release before go on working with the new tables while they are [replaced](installing.md#upgrading). What nothing needs any more is dropped one release later.
- **Before a release**, "Next" becomes the version and its date, and the version goes into `config/packages/nelmio_api_doc.yaml` and, with `make docs`, into `docs/openapi.yaml`. `make release-check VERSION=0.2.0` says what is missing, and publishes nothing.
- **A tag such as `v0.2.0` publishes.** `release.yml` checks the version, runs everything `ci.yml` runs, tries the image, and then pushes that very image to the registry of the repository. A version that is there already is never replaced. Should the registry answer `denied` at the very first release, it does not say whether the package is missing or only closed, and the workflow stops: look at the packages of the repository, and when there is none, push this first image by hand with `docker push`.
