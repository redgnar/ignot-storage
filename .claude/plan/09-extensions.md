# 09 — extensions: unique values, search, many writes at once, fuller restoring

**Status: approved on 2027-01-01.** Requirements: [`docs/prd.md`](../../docs/prd.md), stage 6: "chosen by what real use has asked for". How a block is executed is in `CLAUDE.md`, "Executing a plan".

**The scope was proposed by the agent and approved by the owner as it stands.** These four are what the example application could not do properly.

Done when the example gives no contract a number another one has, hands a counterparty over in one step, finds a name by a part of it, and brings a deleted counterparty back with everything that was deleted with it.

## 1. Unique values

Two people who save at the same moment can give one number to two contracts. Whoever looks first and writes then cannot prevent it, only the store can.

```json
"unique": [["number"], ["unit", "file_number"]]
```

- **Each entry names 1 to 3 `filterable` fields of the type itself** that no two objects may have the same values in. At most 8 entries.
- **Who has no value in one of the fields is not compared**, so any number of contracts can be without a number.
- **The comparison is exact**, as in a filter: `A-1` and `a-1` are two numbers.
- **A write that takes a value somebody has is `409`**, with the finding `object.value_taken` at the field and the id of the object that has it. That is safe to say, because only trusted applications write.
- **A deleted object gives its values back.** Restoring it is `409` when another one has taken them.
- **It can be added to a type that has objects** with `PUT /types/{name}`. When some of them share a value, nothing changes and the answer names up to 10 such groups. Taking one away is in place too.
- **A migration can add one or change its fields.** Objects that share a value are then among the failed ones, and the migration is `blocked`.

A unique index of the database does the work, so it holds for every writer, whatever server it uses.

## 2. Many writes at once

Handing a counterparty over means writing it and its contracts. A failure in the middle leaves half of them behind.

```http
POST /writes

{"writes": [
  {"put":    {"type": "counterparty", "id": "0195…c1", "content": {"…": "…"}, "expected_revision": 4}},
  {"put":    {"type": "contract", "id": "0195…a1", "content": {"…": "…"}}},
  {"delete": {"type": "counterparty", "id": "0195…c2"}}
]}
```

- **All of it is kept, or nothing.** The objects can be of several types. Each of them is named once.
- **Every write obeys the rules it has alone**: the whole content, `expected_revision`, `on_delete`. A refusal has every finding, such as `/writes/3/put/content/number`.
- **References are checked against the state after all the writes.** An object can point at one that is made beside it, and one can be deleted when everything that pointed at it is led elsewhere in the same request.
- **The answer is `200` with the revision of each object.** Each has its own revision and its own entry in the audit and in the changes.
- **Sending it again changes nothing**, like every write.
- **At most 1000 objects change**, those a deletion takes along included, and the request has at most 4 MiB.
- **They are saved in the order sent.** So whoever gives a unique value up stands before whoever takes it. Two objects cannot swap theirs in one request.

## 3. Fuller restoring

Restoring a counterparty brings back the counterparty alone. What was deleted with it stays deleted, references that were cleared stay empty, and nothing says so. An object deleted before a migration often cannot come back at all.

- **`POST …/revisions/{revision}/restore?with=deleted`** also brings back what the same deletion took along and sets the references it cleared. Everything or nothing, within the limits of block 2.
- **What somebody has dealt with since is left alone**: an object that was erased, and one that was changed after its reference was cleared. The answer names them, and it names them without `with=deleted` too, so nobody takes a part for the whole.
- **The store has to remember which changes belong to one deletion.** It does not today. So this works for deletions made after the upgrade; for earlier ones the answer says that it is not known. Only objects of `versioned` types can come back, as now.
- **`PUT /objects/{type}/{id}?restore=true` brings a deleted object back with content that is sent.** It is the way out when its last revision does not fit the type any more: read the revision, correct what is named, send it. Without the parameter a deleted object stays `410`, so no program brings one back by accident. An erased one never comes back.

## 4. Search by a part of a text

A filter compares whole values, so `Kowalski Transport` is not found by `kowal`.

```
name contains 'kowal' and status == 'active'
```

- **A text field says `"searchable": true`**, up to 255 characters, also in a structure or a list. It can be switched on and off in place.
- **Neither case nor accents matter**: `lodz` finds `Łódź`, and `żółw` finds `Zolw`. For each such field the store keeps a second column with the folded text, by rules of its own and not of the database, so all three find the same.
- **It is a condition like the others**, joined with `and`, `or` and `not`, and it works in the filter of an access profile. A hidden or masked field cannot be searched, as it cannot be filtered by.
- **There is no index for it.** Measured with 1.5 million texts of about 30 characters, a fragment that few have, from memory:

  | PostgreSQL | MariaDB | SQLite |
  |---|---|---|
  | 0.2 s | 0.9 s | 0.5 s |

  A trigram index brought PostgreSQL to 3 ms, for 151 MB and 17 seconds of building. MariaDB has none, and a table of our own would hold some 30 rows for each text. That is not worth it at this size. Far above it, or when the table does not fit into memory, the limit of five seconds answers `503`.

## Decided here

- **A taken value is `409` and not `422`**: the document is right, and only the state of the store is in its way.
- **Upgrading needs nothing from the operator but the usual migration of the database.** Types without the new options are read and written as before.
- **All servers are updated before the first type uses `unique` or `searchable`**, as for stage 5: an older one would not fill the folded column.

## Blocks

1. **Unique values**: definition, index, refusal, change in place, migration, `app:types:check`.
2. **Many writes at once**: `POST /writes`, locks in one order for everybody, measured with writers beside it.
3. **Fuller restoring**: what belongs to one deletion, `with=deleted`, `PUT …?restore=true`.
4. **Search**: the folded column, `contains`, profiles, filling the column for objects that are there.
5. **Proof**: the example uses all four; 1.5 million contracts on PostgreSQL and MariaDB; a review by three reviewers.

One pull request for the whole stage.

## What it gives up

- **A large request holds up other writers of the same types** until it is committed. How long is measured in block 2; when 1000 objects take too long, the limit gets lower.
- **More than 1000 objects are not handed over in one step.** In the example one counterparty has about 2500 contracts, so that takes several requests, each of them whole.
- **Each searchable field takes its space twice.**

## Deliberately left out

- Results ordered by how well they match, typing errors, and words in another form. That is the work of a search engine.
- Unique values in a structure or a list, or across types.
- Restoring and uploading files in `POST /writes`, and writes chosen by a filter instead of by their ids.
- **The other candidates**: filters through a reference, counts and sums, [HTTP caching](07-http-caching.md), archiving, tools for AI agents, a second protocol, pinned references, an expected version for types and profiles. None of them is in the way of these four.

## What the building corrected

### Block 1

- **The index alone cannot say who has the value.** PostgreSQL ends the transaction with the refused statement. So the store looks for the holder before it writes, and when the index still refuses, after the transaction. The look before is for objects written in one transaction (block 2):
  nobody else sees those, and the request would end with `503`.
- **An index refuses values before the definition says so**, and for a moment after it stopped saying so. That cannot be avoided without stopping all writes while the index is built. Such a write is `409` with the holder too, and the finding says that a change of the type is not finished.
  After an interrupted change it stays like that until the change, or the former definition, is sent again. `app:types:check` shows the index as `Left`.
- **Duplicates are looked for twice**: before anything is touched, and when the index cannot be built because a value came to be shared meanwhile. Indexes built by then go at once, or the former definition would refuse what it allows. A value that was shared for a moment only does not end the change: three attempts.
- **PostgreSQL leaves an index half built** when it finds a duplicate, and by its documentation such an index can go on refusing values. It is dropped before the answer.
- **On PostgreSQL a unique index can go before the switch**, as a lookup does: when it is taken away and its three texts get longer than an index can hold. Broken off there, right before the switch, the former definition misses its index until something is sent again. MariaDB has room for three texts of 255, because the index is without the id.
- **Each value is named, not each object**: the answer of `PUT /types/{name}` has up to 10 values, each with how many objects share it and the first 10 ids.
- **Another `unique` is a minor version**, unlike other lookups: it says which objects there can be.
- **A migration compares the objects when all are copied**, in the new tables, so values that only the steps make equal are found. All of the objects that share one fail, each with another one named, in portions of 5000. One that fails for another reason has no new content, so it is not compared yet.
- **A dry run does not compare objects with each other**, because it looks at the first 10 000 only. The documentation says so.
- **The pointer of several fields names the first of them**, and the message all.
- **The two orders `["a", "b"]` and `["b", "a"]` are the same rule**, and both in one definition are refused.
- **Measured with a million objects** (`MillionUniqueTest`, on a shared development machine): one field becomes unique in 1.3 to 1.8 s on all three databases, two fields together in 2 to 3 s, and in 17 s on MariaDB. A change refused for its duplicates takes up to 2 s.
  In a migration, 100 000 objects that share a value fail in 4 s on PostgreSQL, 27 s on MariaDB and 2 s on SQLite, a million of them in 33, 72 and 13 s.
- **A migration looks for shared values once**, after the review. Each portion used to group the whole table again, which would have been more than an hour for a million duplicates on MariaDB. What is found stands in a temporary table of the connection, and the portions are read from it.
  A portion takes up to 0.5 s and is a transaction of its own. After a kill the search is made again, without those that are recorded already.
- **A refused change gives the former definition back what it took**, after the review. Unique indexes of it are not dropped before nothing can refuse the change any more: in the moments without them, two writers could have stored the same value. Other indexes and the columns are made again.
- **The temporary table can be gone while the process is there**, found by the second review: a run that watches gets a new connection when it loses one, and looked for the table on that. So the connection is asked each time whether it has it.
- **Names in a query that no field can have** begin with `_`. Fields called `one`, `other` and `objects` broke the search for shared values, found by the review.

### Block 2

- **Deletions did not take their locks in the order of writes.** A deletion locked the object first and what points at it afterwards, a write its own object first and then its target. So a deletion could meet a write of an object that goes with it, and the database stopped one of them.
  Nobody saw it, because that one was tried again, after a second on PostgreSQL. Now whoever points comes before what he points at, for everybody, and the types have one order that follows from their references.
- **The counters of the changes were taken with each object.** With objects of several types they would have been taken in the order of the request, and held while the other objects were written. They are taken at the end now, by the names of the types, so a deletion holds others up for a shorter time too.
- **The registry rows of new objects are written first, by their ids.** Two requests that make the same objects in opposite order would wait for each other otherwise.
- **One lock of MariaDB was a lock on everything.** From 1000 ids on it makes a table of the list and locks every row it compares with it, and from about half of the objects of a type on it reads the whole table and waits for rows nobody named.
  A single write with so many references had that too. Found by the measurement: a write of another object took 5 seconds and was refused, in two of eleven runs.
- **The order cannot hold for everything.** Objects of one type that point at each other, and types that do, are still written one by one in the order of their references. Objects that somebody creates between the locks and the writing are locked late.
  The next try answers those.
- **An object that is put is out of reach for the deletions beside it.** It has the content that was sent. To take it along would throw away what the caller has just sent, and to clear it would change it behind his back. So a content that still points at something deleted is refused, also when it is the one the object has already.
- **The statuses of a write alone do not fit several.** `410`, `412` and `404` say something about one address. Here the answer is `409` when only what is stored is in the way, and `422` as soon as one finding is about the request, so that whoever gets a `409` knows that looking again can help.
- **Values have a limit too**: 100 000 in the request, and as many in the contents it replaces, deletes or clears. Small values take up to a hundred times their length in memory, so 4 MiB of them would not fit into a worker. One content still has at most 50 000, as alone.
- **The 1000 count what is named, also when it does not change**, because it is locked and read all the same.
- **References and files are looked for only when everything else is right**, as for a write alone. So a request can be refused twice, for different things.
- **Unique values follow the order of the request**, because an index compares with every single statement: one that is given up is free for the writes after it. Two objects cannot swap theirs, which the final state would allow. To allow it, the values would have to go first and come again, in two statements for each object.
  Two objects that want the same value make the request wrong (`422`). A holder that gives it up later does not (`409`), and the finding says so.
- **Who has a value is looked up by the indexes there are**, not by the definition. Otherwise two objects of one request that share a value which only an unfinished change makes unique would end with `503` forever.
- **What the index refuses is tried again first**, and only the third refusal is answered from the indexes. The second look finds all that is taken, and not only what the index met first. So a single write that an unfinished change refuses takes three tries.
- **A reference that is cleared frees no value that somebody else could take in the same request**: whoever has the same value points at the deleted object too, and is refused for that.
- **A file cannot move to another object in the same request.** It belongs to the first one that names it, and to nobody else afterwards.
- **Saying which deletion is refused by what took 19 seconds for 1000 of them**, and 2 when the fields that point at a type are asked for once.
- **Saving several objects knows nothing of HTTP**: `SaveObjects` checks and saves, `DeleteTogether` does what a deletion does to others, and `WriteObjects`, `DeleteObject` and the write of one object use both. Block 3 can too.

- **Others wait little, so the limit stays at 1000.** In seconds, through the service with four workers, on a machine that others kept busy (`make test-scale`, `ThousandWritesTest`):

  | 1000 objects in one request | PostgreSQL | MariaDB |
  |---|---|---|
  | created | 1.6 | 1.0 |
  | changed | 4.1 | 2.3 |
  | sent again | 2.2 | 1.1 |
  | changed, with 88 entries of a list each | 8.8 | 4.9 |
  | the same with 4 MiB | 10.2 | 9.5 |
  | deleted one by one | 4.9 | 5.6 |
  | one deleted that takes 999 along | 4.3 | 2.6 |
  | 1000 deletions refused, each with what is in its way | 2.8 | 2.1 |
  | **the longest write of another object of the type meanwhile** | **0.18** | **0.13** |

  Only the counters hold up the whole type, and they are taken at the end.
- **Whoever writes one of the objects of the request waits to its end**, and gets a `503` after 5 seconds. So does a definition that is to change. That happens with objects of about 100 values, not with small ones.
- **A worker with 256 MB took 4 MiB with 1000 objects of 92 entries each**, twice in a row, and deleted them all.
- **A request can point at more objects than a statement takes parameters**, found by the review: 70 000 targets of the type that is written were one list, and a `500` on PostgreSQL. They are locked in portions, in the same order.

### Block 3

- **The same deletion is that of one named object.** A request can delete several, and each has its own, with what it takes along. What is named itself never belongs to another one, also when that would have taken it along. An object that loses references to both belongs to both.
- **It is always the last deletion of the object**, whether the object is still deleted or not. So whoever restored it alone can ask for the rest afterwards, and sending the request again changes nothing.
- **Only what is below the object comes back.** An object in the middle does not bring back what it depends on, or what else went with that.
- **The answer is `200` with a body, no longer `204`**: there was no place to name anything.
- **What cannot come back and what is in the way are two things.** Erased, changed since, never kept: left out and named, with all that depends on it. A content that does not fit, a target that is not there, a value that is taken: nothing is restored.
  Types without revisions are in the first group, or one of them would block the whole restoring for good.
- **A deletion that is not known refuses `with=deleted`.** The object alone would be a part that looks like the whole. Without the parameter it is restored, and the answer says that it is not known.
- **It is known when the last deletion that is remembered is the last revision without content.** So types from before the upgrade need nothing but the database migration, and an object deleted before it is told from one that took nothing along.
- **Nothing is removed by an erasure.** What is remembered are ids, revision numbers and names of types. The registry and the changes keep the first two as well, and without them the answer could not say that something was erased.
- **A migration must not be undone by a reference that comes back.** The former content is from before the migration. It is taken only when it is the present one but for the references, otherwise the object counts as changed.
  This is looked at before anything is restored: at first the former content of an object that only lost a reference had to fit, and one migration made `with=deleted` a `409` for good.
- **A lost reference can stay lost though its object is untouched**, when its target was erased or changed since. It has a reason of its own, `restore.target_not_back`. An object that is not `versioned` is named `restore.nothing_kept` without knowing whether it lost anything to this group: what it lost is not stored.
- **The contents have a limit of their own, 16 MiB together.** Unlike in a deletion they are all in the memory, and 1000 objects of 4 MiB would fit the other two limits.
- **Two cleared references of one object come back in the reverse order only**, the last deletion first. The plan asked for an object that was not changed since, and the second deletion is a change.
- **The group is computed before the locks**, because it says what to lock, and each revision is compared after them. When one is another, the answer is `503`: try again.
- **`?restore=true` for an object that is not deleted is an ordinary write.** A refusal would have made the second of two identical requests fail.
- **Measured with 1000 objects that are restored together** (`make test-scale`, through the service, on a shared development machine): 4.7 s on PostgreSQL and 4.1 s on MariaDB, about twice as long as their deletion. The longest write of another object of the type took 0.08 s meanwhile.
- **Most of the time of a restoring was reading the same definition again**, 6 ms for each object, and more once for each revision of a former version. An object that 990 others point at took 9.5 s to restore alone, and 1.4 s since the parsed definitions are kept in the memory of a worker, by their text, at most 64 of them and 1 MiB of text: 100 fields with 100 options each took 22 times their length. With the references it was 21 s, and is 5 s. A restoring of the revisions in portions would save the rest and is not built: nobody else waits meanwhile but who writes these very objects.

### Block 4

- **`searchable` has nothing to do with `filterable`.** A text can be one without the other, because a search needs no index.
- **At most 32 searchable fields** in the type, and in each structure and list. MariaDB keeps up to 40 bytes of each column on the page of the row: with 100 fields and a folded column for each, a row of short texts does not fit. 90 did. 32 is the number of filterable fields too.
- **The column is `_folded_` and the name of the field**, a text without a limit, because folding can make a text longer. No name of a field begins with `_`.
- **Only the accents of Latin, Greek and Cyrillic go.** Marks of other scripts make other letters, so they stay. By the same rule `й` is `и`, which a Russian reader may not expect. Every `i` is one, with or without its dot.
- **PHP takes accents apart only with an extension the image does not have**, so the library that was there already as a dependency of another one is named in `composer.json`.
- **`given.…` cannot stand after `contains`** in the filter of a profile. The value of a parameter is compared by what the field can have, and a part of a text is no such value.
- **The column is filled in three steps**: for the objects that are there, beside the writers; for what they wrote meanwhile, in rounds, while more than 500 changes are left; and for the rest inside the switch, while nobody writes. Without the last one a test finds objects that have no folded text, or an old one.
- **Switched off, the column goes after the switch.** Whoever found the type before it can meet that, in a list and wherever the filter of a profile searches a text: the audit, the revisions, a file, the referrers. One object and a list are then read again by the new version, and everything else is answered with `503`, for one reason in one place (`FormerColumn`). Any other missing column stays a `500`: the table is damaged, and trying again would not help.
- **When the rules change, nothing finds the stale texts.** A release has to say it, and switching `searchable` off and on again repairs them. `app:types:check` compares no content, and a version of the rules for each type would have to be kept and migrated for something that may never happen. `FoldedTextTest` fails when a rule changes.
- **Every conformance test ends with a look at all folded columns**, so a write that forgets one fails wherever it is tested.
- **Measured with a million objects** (`MillionSearchedTest`, on a shared development machine, texts of 29 characters, pages of 50). The numbers of section 4 were for a bare table:

  | What is looked for, and the order | PostgreSQL | MariaDB | SQLite |
  |---|---|---|---|
  | one or nobody has it, by `id` | 0.06 s | 0.5 s | 0.2 s |
  | the same by another field | 0.06 s | 2.5 s | 1.1 s |
  | a hundred have it, by `id`, by another field | 0.06, 0.06 s | 0.3, 1.3 s | 0.1, 0.6 s |
  | everybody has it, any order | 0.01 s | 0.01 s | 0.01 s |
  | one or nobody has it in a structure, by `id`, by another field | 0.06, 0.06 s | 2.2, 3 s | 0.6, 3.1 s |
  | one or nobody has it in a list, any order | 0.06 s | 0.5 s | 0.1 to 0.2 s |
  | everybody has it in a list, by `id`, by another field | 0.01, 0.01 s | 0.01, 10 s | 0.3, 1.4 s |
  | one has it in either of two places, by `id`, by another field | 0.3, 0.3 s | 2.9, 6 s | 0.7, 6 s |

  **So on MariaDB two kinds of a search end with `503` at that size**, both in the order of another field: a frequent text in a list, and a rare one in either of two places (`name contains … or address.city contains …`, 6 s). In the order of `id` every search fits into the five seconds.
- **The structures of an object are read before its registry row.** The other way round MariaDB took 5 s by `id` and 15 s by another field for a text in a structure. To look for it in the structure alone, as in a list, is undone by MariaDB, and forcing it makes a frequent text slow instead.
- **Three fields of a million objects become searchable together in about 110 s** on PostgreSQL and MariaDB, and in 45 to 75 s on SQLite, where nobody writes meanwhile.

### Block 5

- **The largest counterparty is asked for**: `make example LARGEST=2500`. Without it nobody has more than a few contracts, and a handover is one request.
- **The counterparty goes with the last contracts.** So a handover that breaks off is continued by asking for it again, from any browser, and nothing has to be remembered. The same form sent twice leads to the card, and when the store goes away in the middle the page still says how many contracts went.
- **Contracts of other units stay with them.** The plan said "everything that has to move", and a contract another unit concluded does not.
- **The name of the contract that has the number is read with the profile of whoever types**, in a request of its own. The store names only the id.
- **Addresses became `versioned`**, or they could not come back with their counterparty. An existing register of the example has to be made anew for that: `make example-clean`.
- **The register is made with `POST /writes`**, 500 objects at a time, several requests side by side. 1100 to 2500 objects a second were written on a shared development machine.
- **More than 65 535 files cannot be asked for.** A page that opens more than 10 000 is refused with `400` before they are read, and a write names missing files and targets with `422`: tried with 70 000 of each on PostgreSQL.

Measured through HTTP with 1.5 million contracts and 600 000 counterparties, after the service was started again, on a machine that others used too. MariaDB had a buffer pool of 2 GB, and its database 9 GB; that of PostgreSQL had 7.8 GB. Medians, in seconds:

| | PostgreSQL | MariaDB |
|---|---|---|
| the lists and cards the example shows | 0.04 to 0.10 | 0.04 to 0.08 |
| the page before a handover of 2500 contracts, which counts them | 0.48 | 0.41 |
| search for a part of a name nobody has, by name, by `id` | 0.07, 0.06 | 1.0, 0.2 |
| a whole name that a few have, by name, by `id` | 0.07, 0.07 | 1.2, 0.2 |
| a part many have, by name | 0.04 to 0.09 | 0.07 to 0.16 |
| the same search by somebody who sees one unit | 0.01 to 0.07 | 0.01 to 1.0 |
| a create refused for a taken number | 0.009 | 0.006 |
| a handover with 2500 contracts, three requests, through the page | 6.8 | 4.2 |
| the longest write of another contract meanwhile | 0.11 | 0.04 |
| deleting a counterparty with 998 addresses, restoring all of it | 1.6, 1.6 | 0.9, 1.0 |
| the longest write of another counterparty meanwhile | 0.09 | 0.05 |
| deleting one that 990 others point at | 2.6 | 1.9 |
| restoring it alone, then setting the references again | 1.3, 4.2 | 0.9, 3.0 |
| 1000 new contracts in one `POST /writes`, with and without `unique` | 1.5, 1.5 | 0.9, 0.7 |
| 1000 contracts given new numbers, with and without `unique` | 2.7, 2.7 | 1.3, 1.2 |
| `unique` switched on for the contracts, the longest write meanwhile | 3.3 to 3.9, 0.04 | 7.2, 0.10 |
| `searchable` switched on for the counterparties, the longest write meanwhile | 58, 0.59 | 26, 0.15 |

- **No write failed beside any of this**, and `app:types:check` found no difference afterwards.
- **`unique` costs a large write next to nothing**: less than the runs differ among themselves on PostgreSQL, and 0.1 to 0.2 s for 1000 contracts on MariaDB.
- **The size of the register hardly matters for anything but a rare search.** With 100 000 contracts all other numbers were nearly the same, and the search for what nobody has took 0.02 s on PostgreSQL and 0.05 s on MariaDB.
- **On MariaDB a rare text takes five times as long in the order of the name as by `id`.** The example keeps the order of the name, because a second is bearable.
- **What was slow was not the database** but the definition of a type, parsed for each object that lost a reference ([block 3](#block-3)). Restoring a counterparty with 998 addresses took 5 s before that was mended.

### Putting the blocks together

- **The blocks write through one place** (`ObjectRows`), so many writes at once and a restoring fold their texts without a line of their own. The look at all folded columns after each conformance test did not see it, because the new tests had no searchable field. With every text of those tests made searchable, once and by hand, all of them still passed. `SearchUniqueAndRestoringTest` keeps what matters.
- **What comes back follows the definition of now**: it is found by a field that became searchable since, and a value that is to be unique since and that somebody else has refuses the whole group.
- **MariaDB does not list a table at the moment an `ALTER TABLE` ends**, found by the last review: many writes at once and a restoring look for its indexes before they touch it, and 8 of 3000 were answered with `500` while `searchable` was switched on and off. They read a row of it first now, so the change waits for them, and 5600 went through.
- **A page is read in two steps now: the ids, then the objects.** MariaDB looked up each object while it searched and sorted. A rare text in a structure, in the order of another field, took 6 s and takes less than 3. Ordinary lists take as long as before where that was a few milliseconds, and a third less where many objects are sorted: a tag that nine hundred thousand have, by another field, 3.4 s instead of 5.9.
- **The registry stays in the query for the ids**, though nothing is read from it. Without it MariaDB begins with the objects and not with the entries: a frequent text in a list, in the order of another field, came within 0.01 s instead of 12, but a rare one took 3 to 5 s instead of 0.5. `EXISTS` in place of `IN` did the same. Most searches are for something rare, so neither was taken.
- **Left out: to look first whether a text in a list is frequent.** Up to 1000 matches are found within 0.6 s, and with that the right way is known. It costs every search that time, also one that another condition has made small already, and about 50 lines.

