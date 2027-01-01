# 08 — changing a type that has objects

**Status: built.** Approved on 2026-12-31. Requirements: [`docs/prd.md`](../../docs/prd.md), "Types and migrations". How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when a type with 1.5 million objects gets a change that no old document would pass, nothing is lost, everybody can read meanwhile, and a run that is killed anywhere goes on where it was.

## Two kinds of change

The store tells them apart itself, from the difference between the two definitions.

| Change | How | Version |
|---|---|---|
| a new field, structure or list that is not required; wider limits, such as a longer text or a new option; `filterable`; a description or a classification | in place, with `PUT /types/{name}`, answered when it is done | minor |
| everything else: a field goes, gets another name, kind, place or narrower limits, or becomes required; `versioned` or `audited` is switched | a migration | major |

`PUT /types/{name}` with a change of the second kind changes nothing. It answers with a finding at each difference that needs a migration.

## A migration

```http
POST /types/counterparty/migrations

{
  "definition": { "…": "the new one, as a whole" },
  "steps": [
    {"rename": {"from": "phone", "to": "phone_number"}},
    {"set":    {"field": "full_name", "value": "old.first_name ~ ' ' ~ old.last_name"}},
    {"cast":   {"field": "size", "on_error": "null"}},
    {"remove": {"field": "legacy_code"}}
  ],
  "dry_run": true
}
```

- **Every difference needs its step**, and a step without a difference is refused. So nobody loses a field through a forgotten line. A field that stays the same is copied without one.
- **`dry_run` changes nothing** and says how many of the first 10 000 objects pass, and what is wrong with those that do not.
- **Without it, a job is made** and the answer is `202`. `GET` says how far it is, and `DELETE` abandons it as long as it has not switched. One job for a type at a time.

| Step of the job | What happens | Who is stopped |
|---|---|---|
| 1. new tables | `data_counterparty_v2` and its parts, without indexes | nobody |
| 2. copying | by id, in portions, each with its place in one transaction | who writes objects of this type: `409` that names the migration. Readers go on |
| 3. indexes and checks | built after the copy, because that is faster; the number of objects is compared | the same |
| 4. switching | one transaction: the new version is the active one | everybody, for a moment |
| 5. later | the old tables stay for 7 days and are dropped by the nightly command | nobody |

- **An object that does not pass stops the switch and nothing else.** The job copies the rest and lists every such object with its findings. Then the migration is abandoned, the objects or the steps are corrected, and it starts again.
- **After the switch there is no way back but another migration.** The old tables are there for a person to look things up.

## Decided here, unless the owner objects

- **Nobody writes objects of the type while it is copied**, as the PRD says for the first version. How long that is will be measured in block 5. Deleting an object that something of this type points at waits too, if it would change one.
- **The job is run by a command**, `app:migrations:run`, started by cron or kept running, and not by Symfony Messenger as the PRD proposes. There is one kind of job, its state is in its own table anyway, and a
  second mechanism would have to agree with it.
- **An older revision stays as it was written**, and is shown with the definition of its own version. Restoring it is a write like any other: it is checked against the active version and refused with every finding when it does not fit.
- **A migration makes no revision and no entry in the audit or in `/changes`**, because no person changed an object. Who keeps copies sees the new version in the definition of the type. To be checked against the example's copy for searching.
- **Access profiles are held to the new definition.** A dry run and a definition say which profiles name a field that goes. A profile that no longer fits lets nobody see the type until it is corrected.
- **`versioned` can be switched on by a migration**, which keeps the present state of every object as its first revision. It cannot be switched off, because the revisions would be lost.
- **The target of a reference stays.** To point at another type is a new field.

## Blocks

1. **In place**: `PUT /types/{name}`, telling the kinds of change apart, new columns, parts and indexes on every database, minor versions, revisions read with the definition of their own version.
2. **Steps and dry run**: the notation, its check against both definitions, the changes of kind the PRD lists, computed values, the report.
3. **The job**: the tables, the command, `202`, state, abandoning, going on after being killed, switching, removing old tables.
4. **What lives beside it**: restoring older revisions, switching options on, profiles, tokens, references and files; `app:types:check`, which compares the database with the definitions.
5. **Proof**: a migration of 1.5 million contracts of the example, with readers beside it, killed at every step; the example shows a changed type; a review by three reviewers.

## What it gives up

- **Twice the space of a type for a week.**
- **A type cannot be written for as long as its copy takes.** Whoever cannot wait adds a new field in place, fills it with ordinary writes, and removes the old one later.
- **Objects that point at each other in two types** are migrated one type after the other. In between, both forms are there.

## Deliberately left out

- Writing during a migration, archived objects, more than one active version, going back after the switch, and changes of kind that are not in the list of the PRD.

## What the building corrected

### Block 1

- **More is in place than the table above says**: `required` can be taken away, and the order of fields, options and media types can change. Both leave every stored value as it is.
- **Another precision or scale of a decimal needs a migration**, also a higher one, because the column is written again. So does a text that is to be filtered by and has no `max_length`, or one over 255: it needs a narrower limit first.
- **"Answered when it is done" is not "at once".** Measured with a million objects of two fields, in seconds:

  | | PostgreSQL | MariaDB | SQLite |
  |---|---|---|---|
  | a new field | 0.1 | 0.1 | 0.1 |
  | `required` taken away | 0.1 | 0.8 | 1.6 |
  | a text becomes `filterable` | 1.2 | 4.5 | 1.8 |
  | a number becomes `filterable` | 0.6 | 1.5 | 1.5 |
  | a longer text that is `filterable` | 0.1 | 0.1 | 0.1 |
  | a new structure | 2.9 | 4.4 | 2.6 |

- **A new structure costs a row for every object**, because reading joins its table. The rows are written before the switch, and what was written meanwhile is added in the transaction of the switch.
- **Writers have to stop for the moment of the switch.** A write that had read the former definition could otherwise be saved after it, without its row in a new structure. So a write reads the definition inside its transaction,
  behind a lock that the switch takes alone. A lock on a row was not enough on PostgreSQL: it lets new writers pass one that waits, so the switch might never get it.
- **A new table gets its foreign key at the end.** With it from the beginning, somebody who knows only the former definition could not delete an object. `ON DELETE CASCADE` would have solved that, but MariaDB refuses to change such a table while it is written.
- **MariaDB has to be 11.2 or later** for a text that becomes `filterable`: the table is copied while objects are written.
- **A text that outgrows its index loses it before the switch**, or its first long value would be `500`. When the change breaks off there, the former definition has a field without its index, so the same definition sent again and
  `PUT …/lookups` prepare the tables too. Found by the review, as was an index over two changed fields that was dropped twice.
- **So does a lookup whose texts outgrow it together**, although each still fits into an index of its own: three texts of 200 that get 255 characters while their lookup goes. MariaDB refused the change with an error every time,
  and PostgreSQL refused long values between the switch and the end. Found by the review of the pull request.
- **What an interrupted change left too wide can be in the way.** On MariaDB a lookup counts the whole length of its columns, so one that the active definition allows was refused with an error. There the columns of texts to filter by
  get exactly the length of the definition. No value can be longer, because writes keep to the active definition all the time. Found by the same review.
- **On MariaDB all columns of a table are changed by one statement.** One after another, a column got longer while another was still as wide as an interrupted change had left it, and a lookup over both did not fit. That was refused with an error each time.
  It also copies the table once and not once for each column: 3.6 seconds instead of 10.6 for four columns of 300 000 rows. It still runs with `LOCK = NONE`, whatever the columns need. Found by the last review.
- **A new lookup may name a new field.** The comparison held the new lookups against the former fields at first. Found by a test about something else.
- **What an interrupted change left goes with the next one**, except for what is only wider than needed: a longer column on PostgreSQL, or one that allows `NULL`. `app:types:check` of block 4 has to allow for both, and for a text column with an index on PostgreSQL.
- **No worker kept a definition**: it is read from the database on every request. `WorkerTest` holds it for a change made by somebody else.
- **A read that began before the switch can fail**, when it meets a value only the new definition allows. It is `503`, and is repeated.

Left for the blocks after it:

- Switching `filterable` off can leave an access profile whose filter names the field. Block 4 has to say so, as for a field that goes.
- The answer about a revision does not say which version it was written in. It is stored.
- `Differences` are what block 2 checks the steps against. Every one has its kind, its place in the new definition and the path of its field.

### Block 2

- **`move` came back from the PRD.** The plan had left it out, and without it a field that goes into a structure would have to be computed. No field comes into a list or leaves one, because every entry has its own values.
- **The PRD had `add` where the plan has `set`**, and named two versions and the new kind in the steps. The new definition says all of that already. The PRD follows the plan now.
- **Not every difference has a step.** `versioned` and `audited` switched on and `erasable` either way are in the definition, and nothing is left to say about them. Switching `versioned` or `audited` off is refused, because the history would be lost. For `audited` the plan had not said so.
- **Each step is checked alone first**, and against the differences only when nothing is wrong with any of them. Otherwise one misspelt name would be several findings.
- **`cast` also stands for "it may not fit any more"**: a narrower limit, a removed option, `required`, another scale and another `on_delete` keep the kind. `set` can take its place there, but not when the kind changes, because the PRD has no changes of kind of one's own.
- **A new list or file cannot be required.** No step makes one, so it is added first and becomes required with a later migration.
- **A computed value makes no structure for an object that had none**, unless nothing else is in it. Otherwise a new required field in an optional address would have given everybody an address.
- **`on_error: null` is never for a file.** Bytes that nobody names any more would be purged after a while.
- **`null` of a list says nothing about what is in its entries.** One price that did not fit left out the whole list, although the step of the price said `reject`. For a list of structures it is about the number of entries only now. A file inside an entry was dropped the same way, so `null` is refused for such a list too. Both found by the review.
- **A computed value that comes to nothing is counted.** `old.first ~ ' ' ~ old.last` without a first name is empty, and the last name was lost without a word when both fields go. The meaning stays, and `emptied` says how many objects lost something. So it does when the structure of the field is not made for an object. Found by the review.
- **A new object goes through the same reading as one that somebody sent**, as JSON. So the two never disagree about what passes, and the digits and the time zones are those of PHP on every database.
- **An option that goes needs somebody to decide about its values**: `null`, an object that does not pass, or `set` with a condition.
- **A limit on one formula was not enough.** A list with 1000 entries computes it 1000 times, and the texts of one object could fill the memory. All formulas share one limit for each object.
- **The dry run stops after 10 seconds** besides the 10 000 objects, because a worker answers nobody else meanwhile. It asks for the time before every object, and reads 20 of them at once.
  Measured with 10 000 objects of 12 texts and a list of 3 entries, casts and a computed value among the steps: 5.1 seconds on SQLite, 5.3 on MariaDB, 6.0 on PostgreSQL, and 48 MB at most.
- **References are looked for without a lock**, and only those the object did not have before. What it pointed at already cannot have been deleted.
- **Without `dry_run` the answer is `422` at `/dry_run`**, also when it is not there at all. `202` would have promised a job.
- **`erasable` was held to the types above only.** A type that becomes erasable has to have erasable types below it too, which `PUT` did not meet because it refuses to switch the option.
- **The language of the formulas and the filters share the reading of the expression** (`ExpressionTree`) and nothing else. Neither ever evaluates one with Symfony: both take the nodes they know, and each part is made of its own closure.

Left for the blocks after it:

- The dry run does not say which access profiles a migration would break. That is block 4, with the rest about profiles.
- A cast that empties a field is only counted. Which objects lost what is in the old tables, for as long as they are kept.

### Block 3

- **The migration is an aggregate of its own** (`Migration`), with its row in `migration_jobs`. The type only knows which one has it, and refuses writes by that. Every write asks the type inside its transaction, so there is one place to refuse.
- **No nightly command drops the former tables.** `app:tables:refresh` changes no data, and `app:files:purge` knows nothing of types. `app:migrations:run` holds the lock of the type already, so it does it too.
- **An object that does not pass has one way out, abandoning.** Its state is `blocked`. The PRD has no way to correct it in place, because nobody writes the type meanwhile.
- **There are two more reasons to be blocked.** Another type can be changed while objects are copied, so that the new definition does not fit it any more. And an object can be deleted that a computed reference points at: nothing of the active version points at it, so nobody
  refuses the deletion. The switch looks for it once more.
- **What an object is deleted with is a column of the registry**, which stays when the version changes. A migration can make another reference the owner, so each version has a column of its own.
- **A reader could mix two versions.** It read the definition first and the objects afterwards, and the revision stays the same across a migration. Now the active version is asked for in the same query, and a read that finds another one begins again, once.
- **A page cursor in the order of the ids goes on, one in the order of a field does not.** The values can be others, or of another kind, and a list would leave out objects without a word. So it carries the major version.
- **Files of a field that goes can wait for the former tables, except in a versioned type.** There older revisions name them, so they stay. Otherwise they are kept as `left`, open to nobody, and are removed with the tables.
- **An error in the middle of a statement that changes tables cannot be told from success**, so each step asks the database what is there and goes on. Every statement of a job was the last one of a run in a test, on every database, and readers were checked after each.
- **What is lost is counted while objects are copied**, in the transaction of each portion, so a run that is killed counts nothing twice.
- **Portions are 500 objects, 2 seconds or as many as fit in memory**, whichever comes first.
- **A portion was limited by what was read, not by what was written.** 500 objects with a text of 19 000 characters were one statement of 19 MB, which MariaDB does not take, and the type stayed read-only for good. One text copied into many fields did not fit in the memory at all.
  Now a portion ends when its new contents have 4 MiB, a statement has no more either, and an object that gets larger than one that can be written does not pass. It could not have been sent back, and a much larger one would not go through a packet of MariaDB. Found by the review.
  What is read together has a limit of its own, 4 000 000 characters: ten texts of a million characters of four bytes were more than the command has room for, and more than a worker has in a dry run.
- **A migration that fails on every run says so itself**, in `obstacle`, and goes after the others. Whether a run died is known only by the next one: it finds that the migration was begun and got no further. Found by the review.
- **What a migration made of an object was in no revision**, so the next change lost it, and a deleted object could not come back when its revisions did not fit the type any more.
  Now the first change after a migration keeps it, in a table of its own beside the revisions and under the number of the newest one. A revision of its own would be a change nobody made. A column would have to be added to a table that is already large, and be empty in nearly every row. Found by the review.
- **What a former migration made of a revision can fit worse than what was written.** A field that is renamed and renamed back, or comes and goes, left a deleted object that could not come back at all. So it counts first only while its version is the active one.
- **Content that fits can still be wrong**: after two names were swapped, old values fit under each other's names. So older content is restored only where every field it fills is still the same one, traced through what each version says its fields became. Giving the values their names of now would undo more deletions, but no version says whether a value was also cast or computed again.
- Measured with a million objects of four fields, a structure and a list of two entries, and five steps, one of them computed. Somebody else wrote another type and read this one all the time:

  | | PostgreSQL | MariaDB | SQLite |
  |---|---|---|---|
  | the whole migration, in seconds | 256 | 260 | 211 |
  | of that indexes, checks and the switch | 6 | 13 | 8 |
  | memory of the command, in MB | 48 | 46 | 53 |
  | the longest write of the other type while copying, in ms | 217 | 19 | 105 |
  | the same during the rest | 30 | 15 | 1037, refused |
  | the longest page of this type, in ms | 48 | 38 | 29 |

Left for the block after it:

- Which access profiles a migration breaks is still said by nobody.
- `app:types:check` has to know `owner_v<n>_id`, `data_<type>_rejected`, and the tables of a version that is copied or kept for a week.

### Block 4

- **What a field became has to outlive the job.** `type_versions` keeps, with each version, what the fields of the one before became, and how many changes were made before it. The first follows a field from an old revision to the present one, the second says in which version an entry of the audit was made.
- **Former fields are cut by two rules at once**, that of their time and that of the field they are now, and the stricter of both classifications counts. Where two masks of different kinds meet, nothing is left: a year and the end of a text would say more together than either.
- **A field that is gone is shown only by a profile that shows the whole type.** Its classification is known, but not what it would be today, so no weaker rule is safe. A structure counts as gone when it is no field any more, also when some of its fields moved.
- **`PUT /types/{name}` answers `200` with the profiles it affects**, and `204` when there are none. A `204` cannot carry them, and a second request to ask would come too late.
- **The failed objects of a migration are read with a token now**, because their findings name fields and objects. A profile that does not show the whole type gets the `404` of a migration that is not there.
- **A read that meets a type that has just changed is asked for again**, with `503`. It judges each revision by the versions it knows, and a newer one has rules it does not know.
- **`SaveProfile` can stay as it is.** A type that changes between its check and its write leaves a profile that does not fit, and that is judged with every read. It closes the type instead of opening it, which a test holds.
- **That was not enough: a name says nothing about which field it means.** After a review, a rule holds for the fields it was saved for. A profile keeps the major version it was checked against, and a type since which one each field has been at its place, so both are compared
  where a rule is judged anyway, without a query more. Marking the profiles in the transaction of the switch would have missed one that is saved beside it.
- **`app:types:check` takes the lock on definitions for one type at a time**, so what it compares cannot be half changed. The conformance suite runs it after every test that defines a type, on every database, so it is held to every kind of change there is. A column that takes more than it has to is
  no difference, and an index with a name of somebody else is not looked at.
- **Restoring an older revision over a changed type** needed only a better answer. It was a write like any other already.

### Block 5

- **Erasing reaches the former tables and the objects that did not pass**, in the same transaction. They were left to the seven days at first, and "erased" must not mean "in a week". While a type is migrated none of its objects can be erased, as nothing of it can be written.
- **The example changes the type of its contracts twice**: a date is added in place, and a migration gives a field another name and turns a text into a number. Its pages ask the definition which names there are, so the same program works before, during and after.
  A form that was open comes back in the new fields with what was typed, and nobody loses an entry.
- **A store from before block 3 could not write some objects any more.** A type that depends on two others kept `owner_id` as required in its registry, also after a migration made another reference the owner. `app:types:check` named it on the copy of an old store, which no test had. A schema migration corrects it.
- **The definition a page was asked with can be the former one.** The only refusals in 247 000 reads were 12 of the code `400` for a field with its former name, right after the switch. The client asks for the definition again.

Measured with a copy of a register of 1 499 550 contracts, with six readers of three profiles and two writers of other types, on a machine that others used too:

| | PostgreSQL | MariaDB |
|---|---|---|
| the whole migration, in seconds | 853 | 770 |
| of that indexes, checks and the switch | 21 | 48 |
| 95th percentile of the reads before, while copying, while completing, after, in ms | 71, 66, 64, 52 | 47, 52, 58, 47 |
| the longest read before, while copying, while completing, after, in ms | 298, 186, 130, 108 | 281, 242, 163, 99 |
| the longest write of another type before, while copying, from completing on, in ms | 105, 588, 1392 | 358, 85, 857 |
| memory of the command, in MB | 51 | 50 |
| the database before, at its largest, after the former tables were dropped, in GB | 6.2, 7.7, 6.2 | 10.1, 11.9, 9.9 |
| contracts that differ from what was expected, of all of them | 0 | 0 |
| differences `app:types:check` found before, during and after | 0 | 0 |

- **It was killed in every phase, and always went on where it was.** With PostgreSQL the command, its container and the database server were killed one after another while the tables were made, objects were copied, indexes and foreign keys were built, the type was switched and the former tables were dropped, 18 times in one migration.
  With MariaDB it was 7 times, while objects were copied and while indexes and one foreign key were built, not at the switch. Nobody could read or write only while the server was down, and each contract was as expected afterwards.
- **Every contract was compared**, with its registry, its revisions and its changes, by a program that reads the tables itself and shares nothing with the service, and a thousand once more through the service.
- The change in place took 15 seconds with its dry run, and the longest read meanwhile 1.3 seconds.

### The reviews of the whole stage

Three reviewers read all of it. No run had lost or changed a live object. What they found, and what became of it:

- **Erasing an object left the content of what had been deleted with it**, when a migration had since made the type depend on something else or on nothing. The registry has a column for the owner only while the type has a field for it. Each migrated type now keeps the former owners of its deleted objects in `data_…_owners`, until they are erased or brought back. At first only types with revisions did, and an erasure stopped at one without them, although what depended on its objects had revisions.
- **A mask can show more without being changed.** It leaves the year of a date and the end of a text, so a date that becomes a text shows something new under the same `mask`. What the masks leave is compared now, and the answer says it in words.
- **A dry run of the example made the change that needs no migration.** It would even have defined a type that was not there.
- **An option that the comparison of two definitions does not know** was accepted as no difference, and the stored definition replaced under the same version. That is an error of the program now, and so is a kind of field that the formulas do not know.
- **A blocked migration was seen only by who asked for it**, while nobody could write to the type. `app:types:check` names it and ends with `1`.
- **A structure could not become required with a value for those without it**: `cast` was demanded and `set` refused. A `set` into one of its fields is a step for it now.
- **A file of an older revision was `404`** when a newer one had the same id in another field. Every revision with the id is looked at.
- **Who restored a deleted object was told to write it**, which is answered `410`.
- **Five guards had no test**: the last look for deleted targets, the cursor of a list in the order of a field, another type that was changed meanwhile, an upload that began before the migration, and the tables that the next migration already fills. Each test was seen failing without its guard.

Left as it is, and said in the documentation: what a profile begins to show is said only once, an old copy of a definition undoes newer changes, and an object deleted before a field gets another name cannot be brought back. Two ways out are candidates in the [roadmap](00-roadmap.md#wished-for-by-the-owner).
