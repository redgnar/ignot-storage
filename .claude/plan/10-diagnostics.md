# 10 — diagnostics: what works, what is slow, and what to do about it

**Status: approved on 2027-01-01.** Asked for by the owner on 2027-01-01: observability and metrics, "so that one can diagnose what works and what has to be improved because it is not efficient". How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when somebody who does not know the code finds the slow list of the example with one command, adds the lookup it proposes, and sees in the numbers that it helped.

Today the store says nothing about its speed. It logs refused tokens, lost files and broken migrations, and whoever asks why something is slow has to look into the database.

## 1. Metrics

RoadRunner serves them in the format of Prometheus, at a port of its own that belongs to neither door. Any common tool can collect and draw them.

| What is measured | By |
|---|---|
| how many requests, how long each took and how it ended | route, type, status |
| how much of that was the database, and how many queries | route, type |
| how long a write waited for others, was run again, or gave up with `503` | type |
| how many objects a page or a deletion had | route, type |
| how many workers are busy, their memory, requests that wait for one | — |
| how far a migration is, and files that wait to be removed | type |

- **No id, value, person, token or address is in a metric**, only names of routes and types. That also keeps their number small.
- **Measuring never breaks or delays a request.** When it fails, the request goes on.

## 2. What is slow, and the advice

Metrics say that lists of contracts are slow. They do not say which ones. So the store also counts the **shapes** of its lists: what is compared and in which order, without the values.

```
contract   unit == ? and status == ?   sort ends_on   1 240 times   0.44 s typical   1.9 s longest
```

- **Each worker counts in memory and adds to one table every half a minute**, after an answer was sent, so reading does not wait for writing. A worker that is killed loses half a minute.
- At most 200 shapes for each type are kept, for 30 days. The condition of an access profile is part of the shape, because it is part of the query.
- **A request that takes longer than a limit, 1 second unless set otherwise, writes one line to the log**: route, type, shape, time, and how much of it was the database. No values.

**`bin/console app:diagnose`** reads all of it and answers in plain sentences, the most expensive first:

| It says | For example |
|---|---|
| which list needs a [lookup](../../docs/type-definition.md#lookups), ready to be sent | `contract`: add `{"equal": ["unit", "status"], "sort": "ends_on"}`, used 1 240 times, 9 minutes in all |
| which lookup or `filterable` nobody has used for 30 days | each of them slows every write down |
| which list no lookup can help, and why | a condition on a list in the order of another field |
| what somebody has to run | statistics were not refreshed for 9 days; a migration has waited for 2 hours; the purge does not run |
| that there is nothing to do | every list of the last 30 days took less than 0.2 s |

- It changes nothing, and proposes only what it can derive from a shape and the definition.
- `--format=json` gives the same to a program, and the command ends with `1` when something does not work, as opposed to being slow. So it can be watched like `app:types:check`.
- For that, each of the store's own commands leaves the time of its last run behind.

## Blocks

1. **Metrics**: the port, the numbers above, a limit of names, a test that no value gets into them.
2. **Shapes and the log of slow requests.**
3. **`app:diagnose`**, and its proof on the 1.5 million contracts of the example: the slow list is found, the proposed lookup is added, the list gets fast. What measuring costs is measured too: no more than 2 % of a request's time.

One pull request of its own, built beside stage 6.

## What it gives up

- **Whoever wants charts and alarms needs a tool that collects the metrics.** The documentation has an example for it. The command works without one.
- A shape tells that somebody asks for contracts by unit and status. That is why it is at neither door, and only on the machine of the store.

## Deliberately left out

- **Traces through several systems** (OpenTelemetry). Worth it when a request goes through several services and somebody collects them. The store would be one step in them.
- Screens of its own, alarms, and lookups that are added without asking.

## What the building corrected

### Block 1

- **RoadRunner counts a part of it by itself**: requests by status and their duration, busy and free workers, their memory, and the requests inside it. Those that wait for a worker are the requests inside it without the ones being worked on.
  The store counts only what RoadRunner cannot know: route, type, database, objects, locks. RoadRunner's numbers also have what never reaches a worker or broke it.
- **The metrics are declared in `.rr.yaml`**, and not by the workers when they start, as the bundle would do it: with the connection to RoadRunner lost, a worker would not have started.
- **The client of the library is not used.** It waits for the answer to every number, without a limit, so a RoadRunner that hangs would have stopped the workers. `OneWayConnection` writes all numbers of a request at once, after the answer
  was sent, waits for nothing, and stays away for 10 seconds when that fails. What it could not hand over is lost.
- **Nothing is collected over several requests.** It would save little, a killed worker would lose it, and a histogram takes one value at a time anyway.
- **Migrations and files are measured by a process of its own**, `app:metrics:upkeep`, which RoadRunner runs beside the workers and which reads the database every 30 seconds. The commands that work on them run outside RoadRunner, often on another machine,
  and a worker would know only what it saw last. Every type gets its number each time, also 0, and another metric says when that was, so an old number can be told from a new one. It costs the memory of one more worker, about 37 MB.
- **A type is a label only when this request found it and its reader may know of it.** Every other name is an empty label: one that is not there, one the profile does not reach, every `401`, and the request that creates the type.
- **Waiting is the time of the queries that ask for a lock**, because no database tells a client how long it waited. Without anybody in the way it is less than a millisecond. It is measured for writes of objects only. A change of a type that waits is seen in the
  duration of its route.
- **"Objects a page or a deletion had" became every write**, a deletion with all that goes with it. Other lists, such as `/changes`, are not in it.
- **A name of a type is visible to whoever reaches the port**, so only the machine itself does unless `METRICS_ADDRESS` says otherwise.

What it costs, on PostgreSQL with one worker, 2000 rounds of two requests in turn against the code before it, in microseconds (median). "Again" is a second server with the code before it, so its difference is what chance does:

| | time before | time after | again | CPU of the worker before | after | again |
|---|---|---|---|---|---|---|
| `/health` | 1 575 | 1 357 (−13.8 %) | 1 350 (−14.3 %) | 1 236 | 1 196 (−3.3 %) | 1 130 (−8.6 %) |
| an object | 6 571 | 6 630 (+0.9 %) | 6 620 (+0.7 %) | 4 844 | 4 928 (+1.7 %) | 4 841 (−0.1 %) |
| a page of 20 | 8 929 | 8 967 (+0.4 %) | 8 927 (−0.0 %) | 6 519 | 6 599 (+1.2 %) | 6 485 (−0.5 %) |
| a page of 100 | 12 190 | 12 257 (+0.5 %) | 12 112 (−0.6 %) | 9 712 | 9 850 (+1.4 %) | 9 638 (−0.8 %) |
| a write | 8 877 | 9 027 (+1.7 %) | 8 901 (+0.3 %) | 5 147 | 5 342 (+3.8 %) | 5 144 (−0.1 %) |

- **Nobody who asks waits more than 2 % longer**: 0.4 to 1.7 %. Chance alone made up to 0.7 %, and on `/health`, which is over in 1.4 ms and asks no database, far more than there was to measure. Against the second server its computing time grew by 66 microseconds, which is 6 %.
- **A worker is busy a little longer than that**, because it sends its numbers after the answer: 80 to 200 microseconds for each request, which for a write is 3.8 % of its computing time. That counts only when all workers are busy all the time.
  Sending takes about 80 of them, and most of the rest is counting queries. Measuring every row of a result would add about a quarter, so only SQLite does it, which finds them while they are fetched.
- So **block 2 has little room left on writes**. It should take its numbers from `RequestMeasures` and not measure again.

Found by the review, and by measuring the running store:

- **The lock that writes of one type wait for most was missing**: the row of the type, which numbers the changes and is held until the commit. Twelve writers at once had waited about 15.6 seconds, and the metric said 1.03.
  Statements are recognised by their text, so a test holds that row and lets a write run into it: it fails when somebody words the statement differently.
- **RoadRunner does not start a service again that died**, unless `remain_after_exit` is set too. Now it does after 30 seconds. So the command catches only what the database can cause: after an `Error` a new process is the better start, and it does not die more often than it would measure.

Left for the blocks after it:

- `RequestMeasures` has the route, the type, the time and the share of the database of every request, which is what the log of slow requests needs. The shape of a list has to be added to it.
- When each of the store's own commands ran last is not measured yet. The plan has it in block 3.

### Block 2

- **A shape is stored as a small tree and not as the line the plan shows**, so that block 3 reads it back and need not take a text apart. The line is made from it, for the log.
- **Lists that a `select` opens have no shape.** They are read by ids or by the owner, which has its index already, so no lookup could help them. For the same reason the time of a list is that of its page without what it opens. The pages of `/changes`, revisions and the audit are not counted either: they cannot be filtered by a field.
- **`in` with two values or fifty is one shape, and not the same as `==`**: a lookup gives the order of its last field for one value only. Alternatives that differ only in their values are one alternative, marked as several.
- **The 200 shapes are defended by a weight.** With "the most calls stay", a shape that begins to be used would be thrown out every time against those that are there for weeks. With "the newest stay", odd ones would push it out. So a new shape takes the place and the weight of the lightest one.
  A frequent one stays this way however many odd ones there are, and `calls` still says only what was counted. A worker does the same with the 300 shapes it can hold at once.
- **A shape belongs to the major version of its type.** A migration can take a field away or give its name to another, and then an old shape would be advice about the wrong field. In a minor version no field goes, but one can stop being `filterable`, which block 3 has to check. Counting starts anew after a migration, as do the lookups.
- **The typical time is the geometric mean.** It needs one more number that workers can add to, and no list of times or table of steps.
- **A worker writes its first list at once**, or `make up`, where every request has a new worker, would never count anything. After that it is every 30 seconds.
- **Counts that could not be written stay in the worker**, and are not lost as the plan allows. They are bounded anyway. Lost is what a worker holds when it stops or starts over after a failure.
- **On SQLite there is one lock for all writers**, so the counts of a worker are one statement, and wait for a fifth of a second only.
- **The line in the log says that a profile has a condition, and not which**: it can name a field that is hidden from its readers, and more people read a log than the database. The table has it.
- **Warnings of the framework's logger go nowhere in production**, found by running it. The line goes to the log of the store, as refused tokens do.

What the whole stage costs until here, measured as in block 1:

| | time before | time after | again | CPU of the worker before | after | again |
|---|---|---|---|---|---|---|
| `/health` | 1 668 | 1 415 (−15.2 %) | 1 387 (−16.9 %) | 1 286 | 1 254 (−2.5 %) | 1 154 (−10.3 %) |
| an object | 7 008 | 7 085 (+1.1 %) | 7 026 (+0.3 %) | 5 096 | 5 184 (+1.7 %) | 5 035 (−1.2 %) |
| a page of 20, filtered and sorted | 8 915 | 9 022 (+1.2 %) | 8 939 (+0.3 %) | 6 542 | 6 738 (+3.0 %) | 6 507 (−0.5 %) |
| a page of 100 | 11 719 | 11 821 (+0.9 %) | 11 762 (+0.4 %) | 9 431 | 9 600 (+1.8 %) | 9 396 (−0.4 %) |
| a write | 8 166 | 8 273 (+1.3 %) | 8 181 (+0.2 %) | 4 765 | 4 982 (+4.5 %) | 4 791 (+0.5 %) |

- **Nobody who asks waits more than 2 % longer**: 0.9 to 1.3 %, of which chance makes up to 0.4 %. `/health` is too short to tell.
- **Making a shape and counting it takes 8 to 15 microseconds**, after the answer, for an ordinary list. For the largest filters the store accepts it takes 1.6 to 5.3 milliseconds. Writing 20 shapes down takes about 2.5 milliseconds on every database, and 300, the most there can be, 10 to 20. SQLite is locked for no longer than that. It happens once in 30 seconds, measured on its own and not part of the table.

What block 3 has to know:

- `since` in `list_counts` is when counting began for a major version, and `left_out_at` when a shape was last left out. "Nobody has used it for 30 days" holds only when the first is that old and the second is not within that time. A type without a row had no list that was counted.
- A `reference` that is `filterable` can also be used by `/referrers` and by deletions, which are not counted.
- A condition of a profile is joined to the filter with `and`, so a lookup should have the fields of both. For who is not told of a hidden field, `app:diagnose` has to say that the advice names one.
- Rows older than 30 days stay until some worker writes again, so it has to look at `last_at`.

### Block 3

- **A proposal has to serve the whole list**: an index on all fields that are compared with one value, in any order, and after them exactly the one of the order. Anything else would be a lookup that may help and may not. So a list with one more condition gets none, and hears which condition is in the way, even where a lookup would shorten it.
- **Which field comes first does not matter to the list itself, so it is chosen for the others**: the one that costs most in all lists of the type that compare it with one value.
- **Since a `PUT` replaces all lookups, there is one request for a type and not one for a list.** It has the lookups that are there, without the unused ones, and with what all slow lists of the type need.
- **When the lookups change, the times of the lists begin again**, which the plan forgot. The numbers of 30 days would have called the list slow for weeks after it became fast. What a worker still had in its memory from before is added without its time. That a list was asked for is kept: otherwise a change would make the other lookups look unused.
- **For the same reason the numbers fade**: every ten days a third is taken away. Before, a shape that is used every day kept all it ever counted, and "the last 30 days" was not true of it.
- **20 calls are the least that lead to advice.** A list that begins with empty caches can take a thousand times as long. Among 20 that moves the geometric mean by 1.41, among 5 by 4.
- **A type with fewer than 10 000 objects gets no lookup.** Reading all of them takes less than a list may, so the slowness is the database's.
- **"Nobody uses it" is careful by leaving things out**: not after a gap in the counting, not while a type is migrated, and not for a field a profile, a lookup or a reference needs. A lookup that begins with a reference may serve `/referrers` and deletions together with a profile, which nobody counts, so it is not called unused then.
- **The time of a run is kept by a listener for all commands**, and by the two that go on by themselves. A command of the store that is missing in the list fails a test. A command nobody needs is not missed: one for files without a type that has files, one for tokens before one has ended, one for migrations before one waits.
- After an update the commands that run once a day are missed until they have run. That is true: the store does not know better.
- **A migration that is blocked, or breaks off whenever it is tried, is in the list too**, though its command runs.

The proof, on PostgreSQL with the register of the example and its lookup for contracts taken away. The generated contracts were copied with other ids and ends until there were enough. The list is that of the contracts of a unit with one status by their end, asked 50 times: for 25 units, active ones and drafts.

| Contracts | the list before, median of the whole request | what `app:diagnose` said |
|---|---|---|
| 300 000 | 0.12 to 0.19 s, looked at without measuring | not asked |
| 900 000 | 0.24 s, at most 0.54 s | nothing to do: the list itself typically took less than 0.2 s |
| 2 700 000 | 0.57 s, at most 1.77 s | slow, 0.46 s typically, and the lookup of unit and status by end |

With 2.7 million its request was sent as it was printed and answered `204` after 6.0 s. The same 50 lists then took 0.025 s, at most 0.031 s, and the command said that there is nothing to do. It took 0.9 s itself, with the start of its container.

**So the smaller registers are not slow enough to prove anything**, which is why there are more contracts than the 1.5 million of the plan. The limit of 0.2 s is the plan's own, and was left as it is.

Found by the second review, in block 2:

- **A type whose last shape had to leave the memory of a worker was not marked**, so this block could have called a used lookup unused. What had to go is now handed over by type and version.
- **The counts were also tried after `/health`**, which took 5 s with the database away. They wait for a request that asked the database. That a worker asks its connection before every request is from before, and stays: with a frozen database `/health` waits for that.
- An empty `SLOW_REQUEST_SECONDS` refused every request. It counts as not set.

What stage 6 changed here, when it was merged into this branch:

- **`contains` has a reason of its own, `part_of_a_text`.** "It is not one value" would be true, and would not say that the texts are read one after another and what makes that faster. It does not count as a use of `filterable`, because it needs none.
- **The fields of `unique` have to stay `filterable`**, and a list that compares all of them with one value needs no lookup: its index leaves one object at most.
- **`saveAll()` says how many objects it changed.** One request writes several, and some of them are as they were. Nobody else knows that without reading them again, and their contents would not fit in the memory together.
- **`/writes` has no `type` in the metrics**, like every address that names none. To name each of its types would count one request several times.
- **A field nobody searches is named like one nobody compares**: every write also pays for `searchable`. It is only named, as no request of `app:diagnose` has a whole definition.
- **The wait for the end of an `ALTER TABLE` on MariaDB is time of the database, not of the locks.** Any statement that reads the table first can wait there, so its SQL does not tell. With the table locked for 2 s, a `PUT` and a `/writes` took 2.0 s, and the metrics had them in the seconds of the database.
- **The large requests of the example need nothing of their own.** Filling its register took 79 of them for 17 782 objects, none over 500 objects, with 4.6 queries for each object. Six took over 1 s and are in the log as slow, which is true.

Found by the review of this block:

- A command whose storage cannot be used was not noted, because it could not even be made. It gets the storage when it needs it.
- The same lookups in another order started the times again, and the first fading replaced the longest time by the mean.
- "It has the index it needs" is known from the definition alone. It now says which command tells whether the index is there.

Asked for by the owner on the same day, **whether a worker leaks**: `make test-memory` sends 20 000 requests of twelve kinds to one worker in the mode for production, a quarter of them lists with a new shape. The worker had 31.6 MB before the first, 49.6 after 2 500, 51.1 after 10 000 and 51.1 after 20 000.
The process that measures migrations and files had 39.1 MB at all three, measuring every second. With a leak put into the worker on purpose, one small object for each list, it grew by 10.5 MB and the test failed.

Since stage 6 a worker keeps the definitions it has read, so the test also changes the type, each time to another text, writes several objects at once and searches. On PostgreSQL the worker had 31.5 MB before the first request, 54.6 after 2 500, 54.8 after 10 000 and 55.7 after 20 000; the other process had 40.4 at all three. It takes 13 minutes instead of 4, because each of the 1 333 changes of the type reads the whole schema.
