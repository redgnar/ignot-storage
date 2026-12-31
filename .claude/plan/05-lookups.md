# 05 — lookups, lists that stay fast

**Status: approved on 2026-12-31**, and block 3 added by the owner the same day. Asked for on 2026-12-31, after the example client showed the gap (`03-example-client.md`, "What it showed so far", 1).

Done when the active contracts of a unit by their end come in the time of any other list, with 1.5 million contracts, on every database, and when such a lookup can be added to a type that
is already full of objects.

## What it is

A type says which lists have to be fast, and the store keeps an index for each:

```json
"lookups": [
  {"equal": ["unit", "status"], "sort": "ends_on"}
]
```

- **`equal`**: 1 to 3 fields that are compared with one value. **`sort`**: the field the list is ordered by, or by which a range is asked for. Without it the order is that of the ids, and then
  `equal` needs two fields, because one has its index already.
- One lookup serves both directions, a range of `sort`, and every list that uses only the first of its fields. So their order matters, and the documentation says so.
- **It changes the speed and never the answer.** Every filter and order allowed without it stays allowed, and no list names a lookup: the database chooses.
- Every field in it is `filterable`, stands in the type itself, and appears once. Structures and lists have tables of their own, and one index cannot reach over two.

## What was measured

On 2026-12-31, on copies of the 1.5 million contracts of the example. The first 51 active contracts of one unit, joined with their registry; on PostgreSQL without the join.

| | without | with | building the index |
|---|---|---|---|
| PostgreSQL 18, by the end | 595 ms | 0.2 ms | 2 s, 4 s without stopping writes; 97 MB |
| MariaDB 11.8, by the end | 43 s | 3 ms | 14 s; 133 MB |
| SQLite 3.45, by the end | 409 ms | 0.1 ms | 3 s |

- MariaDB ran with its default memory, which is far smaller than the table. More would help the first column. It chose the index by itself in every case.
- One key on MariaDB has at most 3072 bytes: three texts of 243 characters with a number and the id fit.
- **A write costs 0.01 to 0.03 ms more for each lookup**, on every database: rows of the shape of a contract, one at a time, into a table of 200 000 with eight indexes, the same rows with
  and without the lookup in turns. PostgreSQL 0.18 and 0.19 ms, MariaDB 0.27 and 0.29, SQLite 0.08 and 0.10 for a new row. Changing the status alone was 0.25 and 0.25, 0.18 and 0.21, 0.01 and 0.03.

## Decided by the owner

1. **At most 8 lookups in a type, and 650 characters in the fields of one**, counted as for `filterable`. MariaDB allows 64 indexes on a table, and 32 fields can have one already.
2. **They are changed by `PUT /types/{name}/lookups` with the whole set**, answered with `204`. Sending it again changes nothing, or finishes what was interrupted. Defining the type again with other
   lookups stays `409`, so nobody changes them by accident.
3. **A change of lookups makes no new version of the type.** No object and no revision is read differently. The PRD counts a new index as a minor version, and that line changes.
4. **Writes go on while the index is built.** PostgreSQL needs `CREATE INDEX CONCURRENTLY` for that, which can leave a broken index behind: the next attempt drops it first. SQLite has one writer, so
   there the others wait.

## Blocks

### 1. Lookups in the definition

`lookups` in the document of a type, its rules with a finding at each wrong entry, the index beside the others in the table of the type, `docs/type-definition.md` and OpenAPI. `make test-scale` reads
a page of each kind through a lookup and fails when the database does not use it. The contract of the example gets the lookup above.

### 2. Lookups of a type that has objects

The `PUT` above, with the states a build can break off in. The example measures the list before and after on the 4.5 million objects that are already there.

### 3. Keeping indexes and statistics fresh

A database chooses an index by its statistics, so an old picture of a table can make a list slow although its lookup is there.

- **What happens already:** PostgreSQL counted the tables of the example about 40 times while they were filled, and MariaDB has it switched on. SQLite never does it by itself.
- **A command for cron, `app:tables:refresh`**, once a night: it renews the statistics of every table of every type, on every database, and says which table took how long. It changes no data.
- **The statistics are renewed at once** when a lookup was built in a type that has objects.
- ~~**Rebuilding an index is asked for, and never done by itself**: the same command with `--rebuild` and a type.~~ Measured first, and left out: see what the building corrected.

## Deliberately left out

- A lookup over a structure or a list, or through a reference.
- Unique values: "no two contracts with one number" is a rule about data, not about speed. It is 8 on the list of the example.
- Advice which lookup is missing. A list slower than a limit could be logged; that is for the stage about operation.
- Dropping the index of a single field that a lookup makes needless.

## Order

Started at once, on top of the chain with files, because both change the tables of a type and the documentation of a definition. Merged after it. The example's block 2, "Looking up", comes after this one.

## What the building corrected

### Block 1

- **Two lookups with the same fields in the same order are one**, wherever `sort` begins, because one index serves both. The second is a finding.
- **650 characters and not the 700 that were agreed.** 700 came from MariaDB alone. PostgreSQL allows 2704 bytes in a key, so an object whose texts are full of rare characters got `500`.
  The first test missed it, because PostgreSQL compresses a text of one character before it looks at the size.
- **A lookup of one field is a finding too**, instead of an index nobody needs.
- **An index is named after its fields**, not after its place in the list, so that block 2 can add and remove one without touching the others.

### Block 2

- **Measured over HTTP on the 4.5 million objects of the example**, on PostgreSQL: the first 50 active contracts of the unit that has the most of them, 35 080, by their end. About 630 ms before and
  20 ms after, in both directions, with the same bytes in the answer. The `PUT` took 3.6 s, and none of 120 lists read meanwhile took over 32 ms.
- **Whoever waits for the lock on definitions asks for it again and again**, instead of waiting inside one query. On PostgreSQL the build waits for every query that is older than it, so a definition
  sent meanwhile was waited for by the build and waited for it: the database ended one of them, and often the build. Found by the review; a test holds it.
- **Statistics on SQLite broke the next migration.** `ANALYZE` creates a table that DBAL cannot read, and a migration reads the whole schema first. That table is filtered out now. The defect is older
  than lookups: the documentation already told to run `ANALYZE`. The second run of the suite on the same file found it.
- **On MariaDB an older transaction holds up more than the change**: every query of the type waits behind it, for up to 5 seconds. The documentation says so.

### Block 3

- **No `--rebuild`.** On a copy of the 1.5 million contracts on PostgreSQL, a third got another status and end, in ten portions. The index of the lookup grew from 97 to 151 MB, all indexes from 998 to
  1139 MB, and the list took 0.08 ms before the rebuild and after it. Rebuilding that index took 3.5 s. It is about space, so whoever needs the space does it with the tool of the database.
- **A table whose index is being built is left out on PostgreSQL.** The build waits for a query that waits for the table, so the refresh broke builds, and builds broke the refresh. Found by the review.
- **The command names types and not tables**, with one time for all tables of a type. Which tables a type has is a matter of the adapter.
