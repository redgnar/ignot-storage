# 00 — roadmap: the PRD in stages, stage 1 in blocks

**Status: approved on 2026-12-28.** Requirements: [`docs/prd.md`](../../docs/prd.md).

Only stage 1 is planned in detail. The PRD connects the store to one real system after it, and
the later stages should be planned from what that use shows.

## Stage 1 in blocks

One block, one merge request. How a block is executed (review rounds, gates, who merges) is in
`CLAUDE.md`, "Executing a plan".

| # | Block | Done when |
|---|---|---|
| 1 | **Foundation** | `make ci` is green locally and in the pipeline, on an application that only answers a health check |
| 2 | **Type definition** | a definition is accepted, or refused with every finding at its own pointer; no database involved |
| 3 | **Tables from a definition** | the same definition becomes a working table on all three databases |
| 4 | **Types over HTTP** | a type can be defined, read and searched for |
| 5 | **Writing an object** | repeating a write changes nothing; every real change gets a change number |
| 6 | **Reading and listing** | one object, and a sorted list paged by cursor |
| 7 | **Filters** | a filter expression is refused at the door or compiled to SQL |
| 8 | **Running it** | served by RoadRunner, documented, measured at a million rows |

After block 6 the store is usable for a first try. Blocks 7 and 8 complete the stage.

### 1. Foundation

- Pinned image on PHP 8.5; compose with PostgreSQL and MariaDB; SQLite needs no service.
- Symfony 8.2, the four layers, `GET /health`.
- `Makefile`: `install`, `up`, `down`, `cs`, `cs-fix`, `stan`, `deptrac`, `test`, `test-unit`,
  `test-integration`, `test-conformance DB=…`, `test-filter`, `test-file`, `mutation`, `openapi`,
  `validate`, `audit`, `ci`.
- PHPStan `max` with strict rules and no baseline; php-cs-fixer; deptrac, vendor layers included;
  Infection over `src/Domain`, minimum MSI 90 and covered MSI 100; `composer.lock` committed.
- Pipeline, for every merge request and for `main`: `make install`, then `make ci` on PHP 8.5 and
  `make check` on 8.6.
- **Proof that the gates bite**: before the block is ready, each gate is seen failing once on a
  deliberate violation.

**What the building corrected:**

- **The coding standard and the mutation tests do not run on PHP 8.6.** php-cs-fixer 3.95 refuses
  to, and pcov 1.0.12 does not compile. `make check` is `make ci` without those two, and
  everything else runs on both versions.
- **A database URL names its charset.** Without it DoctrineBundle picks the platform before asking
  the server, and fails on PostgreSQL. The conformance suite found it on its first run.
- **`Name` arrived one block early.** The unit suite, the layer rules and the mutation tests need
  some domain code to act on, and the naming rule was already decided.

### 2. Type definition

- Kinds in this stage: text, integer, decimal, date, date and time, boolean, choice, external
  address. Lists, structures, references and files are refused as unknown until stage 3.
- A field: name, kind, required, classification, description, filterable. Description and
  classification are mandatory.
- Mapped and validated by `ingot`; findings carry a JSON Pointer and a code.
- Names match `[a-z][a-z0-9_]*`, at most 24 characters, and the store's own column names are
  reserved. PostgreSQL cuts an identifier at 63 bytes, and the later child tables
  (`data_<type>_v<major>_<field>`) have to fit.
- `audited`, `versioned` and archiving are refused until the stage that builds them: an option
  that is accepted and ignored would be a false promise.

**What the building corrected:**

- **Findings come in two rounds, not one.** The shape of the whole document is reported at once,
  and the rules between members (a name used twice, a scale over the precision) only when the shape
  is right: they are questions about a definition, and until then there is none.
- **Each field is judged by the schema of its own kind**, generated from the class of that kind.
  One schema for the document hid the missing options of a field behind its other errors.
- **Limits that later blocks need are set here**, because tightening one after types exist would
  refuse them: 100 fields, 32 of them filterable, a filterable text of 255 characters, 200 options
  of 64, and 1500 characters in all filterable texts and choices together. Beyond the last one
  MariaDB creates the table and may refuse to update a row; block 3 corrected it from 3000.
- **A repeated option is looked for by the rules, not by the schema**, which compares every pair and
  took seconds on a few thousand options.
- **Names the databases keep for themselves are reserved** (`xmin`, `db_row_id` and the like).
- **`ingot` is required as `dev-main`, pinned by the lock.** No release carries what this block
  relies on yet.

### 3. Tables from a definition

- Text columns use a binary collation **without padding**: MariaDB's `utf8mb4_bin` ignores trailing
  spaces when it compares.
- Filterable texts and choices become `varchar` of at least 64 characters, whatever their limit, and
  every other text a text column. MariaDB cannot move a shorter column off the page, and refuses a
  table with too many of them.
- System tables `types` and `type_versions`, as migrations built through the schema API.
- The tables of a type: its registry of objects, its changes, and the data of its first version.
- A port for creating a type's table and one DBAL adapter per database behind it.
- **The conformance suite**: one set of tests, run against each database by its own target, so the
  three can run side by side. Every later adapter behaviour is added here first.
- The suite drops what it creates. It cannot rely on rollback, see "Traps".

**What the building corrected:**

- **One adapter, not three.** The schema library covers the differences between the databases,
  except how text is compared, and that is one condition in the adapter.
- **1500 filterable characters, not 3000.** MariaDB logs an update on one page: what the old row
  kept in place, and every indexed value in full. Texts of middling length stay in place, which the
  first measurement had not tried. The conformance suite now updates such rows.
- **SQLite checks foreign keys only when asked**, by each connection.
- **No table is shared by the objects of different types.** The PRD had one registry, one change log
  and one change counter for the whole store, so every write to any type would have waited for the
  same row. The owner reversed it on 2026-12-29. A reference has exactly one target type, and an
  object is addressed by its type, so nothing needed the shared tables. Given up: comparing change
  numbers of different types, and refusing an id because another type has it.
- **The names of a type's tables end with what they hold**, so that no type can be named into the
  table or the index of another.
- **The registry has no archive or deletion marker yet.** They come with the stages that set them, as
  does the identity of the caller, in block 5.
- **A type name cannot contain a version**: type `a` with a field `b_v1_c`, and type `a_v1_b` with a
  field `c`, would share the name of an index.
- **The conformance suite has databases of its own**, because it starts by dropping
  every table.

### 4. Types over HTTP

- `POST /types`, `GET /types` (search over name and description), `GET /types/{name}`.
- One error format, OpenAPI generated from the code, contract tests over real traffic.
- **Defining a type survives a crash in the middle**: the version is stored as `creating`, the
  table is created, the version becomes `active`. Repeating the same definition finishes the job.
- A type cannot be changed yet; a different definition under a taken name is a `409`.

**What the building corrected:**

- **A type that never became active can be replaced.** It is not readable, so a `409` for a definition
  nobody can see would have blocked the name for good.
- **Types are defined one at a time**, under a lock of the database. Without it, `creating` could mean
  "abandoned" or "somebody is on it", and finishing the job drops what is there. Only MariaDB ever
  leaves `creating` behind: the other two undo the whole definition.
- **The first answer and a repeated one are the same `201`**, because a client repeats a request when
  it did not get the first answer.
- **Text to search in is folded to one case by the store.** SQLite folds only ASCII.
- **No events yet.** Nothing would read them; they come with the history in stage 2.
- **`ingot` calls methods deprecated in PHP 8.5** when it writes a document. To be fixed there, before its
  release.

### Between 4 and 5: value objects in the domain

Decided by the owner on 2026-12-29; the rule is in `CLAUDE.md`. Blocks 2 to 4 were written with plain
strings and arrays, and block 5 adds more concepts, so the rebuild comes first, as a merge request of
its own.

- `TypeName`, `FieldName`, `Classification`, `Description`, `TypeId`, `Option`; the collections
  `Fields`, `Options`, `SearchWords`, `TypeSummaries`.
- `ingot` 0.2 maps them: a `#[Transparent]` class is written in JSON as the one value or the list it
  is built from. The alternative, document classes translated into the domain, would have written each
  of the eight kinds of field twice.
- The answers of the API do not change, and neither do the stored definitions.

**What the building corrected**

- `DefinitionRules` judged the finished objects. Those now refuse to be built on the first thing
  wrong, so it judges the document instead, and still finds everything at once. The document has
  classes of its own (`DefinitionDocument`, `FieldDocument`), read once its shape is known to be
  right; only `DefinitionShape` handles JSON nothing is known about.
- What fits only a whole definition is kept by `Fields` and `Options`: names used once and the limits
  on filterable fields. What one field allows, such as its scale, is still checked only in
  the document.
- One answer changed: a `cursor` no type can have as its name, such as `order_v1`, is refused with
  `400`. It used to be taken for a place in the list.
- Numbers with a limit became types as well, on the owner's word: `MajorVersion`, `MinorVersion`,
  `DecimalPrecision`, `DecimalScale`, `TextMaxLength`, `PageSize`.
- A name has to be clear without its namespace, so `Option` and `Options` are `ChoiceOption` and
  `ChoiceOptions`, and `Version` is `TypeVersion`.
- The parser takes and gives JSON as a `string`: that is where a text becomes the domain.

### 5. Writing an object

- `PUT /objects/{type}/{id}`, with a version 7 UUID from the caller. `201` when created, `204`
  when changed and when there was nothing to change.
- The document is validated against a schema derived from the definition; unknown members are
  refused.
- "The same content" is compared after normalising, so `1.50` and `1.5` are one decimal and two
  offsets of one moment are one moment.
- A moment is stored in UTC and to the second, so a fraction of a second is refused, not cut.
- Registry row, data row and change number in one transaction.
- `rev` grows with every change, of any type: revisions kept in stage 2 are numbered by it.
- A limit on the size of a document, below what MariaDB takes in one packet: a larger one breaks the
  connection.
- The caller's identity arrives in a header and is stored with the object.

**What the building corrected:**

- **No schema is generated.** Each kind of field reads its own value, and the value refuses what the field
  does not allow. A schema would have repeated those rules, and could not say half of them: a day that
  is not in the calendar, digits beyond the scale.
- **A stored row is read as a document**, by the same parser, so "the same content" is decided in one place.
- **A write runs at `READ COMMITTED` on MariaDB.** By default it refuses to change a row that changed after
  the transaction first read anything (error 1020), which the row with the change number always is under
  load. Its default also blocks the creation of other objects while one is looked for. Measured with eight
  writers at once.
- **Two writes that create one object both find nothing**, and the second is run again.
- **A write waits five seconds for another one**, then answers `503`. Left to itself PostgreSQL waits for
  ever, and the other two about a minute.
- **The caller is mandatory**, in the header `Caller-Identity`. It can be made optional later, not the other
  way round. The registry keeps who created an object and who changed it last.
- **A fraction of zero is accepted**: `.000` loses nothing, and many clients always write it.
- **An external address is `http` or `https`**, so that nobody can plant a `javascript:` link.
- **The limit is 4 MiB**: one text of the highest length fits, and MariaDB takes it with every character
  escaped.

### Between 5 and 6: limits on values

Asked for by the owner on 2026-12-29, and built before block 6: a type cannot be changed until stage 5, so
types defined without limits would wait for them until then.

- `min` and `max` for integers, decimals, dates and moments, both ends included; `min_length` for a text.
- A limit is a value of its own field, so it obeys the same rules, and a moment is kept in UTC.
- Tables do not change: the limits are checked by the store, like every other rule of a field.
- **For stage 5:** a narrower limit is a breaking change, a wider one is not.

**What the building corrected:** the document of a field is a class for each kind of limit, because the JSON
type of `min` depends on the kind.

### 6. Reading and listing

- `GET /objects/{type}/{id}` and `GET /objects/{type}?sort=…&limit=…&cursor=…&fields=…`.
- Both build the internal query tree, and one compiler turns it into SQL. Nothing else reads a
  data table.
- SQLite hands a decimal back as a float, and a plain cast to text drops digits beyond the 14th.
- Paging by key: the sort value, then the id. Sorting only by the id and by filterable fields.
  The page limit is enforced, and a request above it is refused.

**What the building corrected:**

- **A page is read in up to three parts**: the rest of the value the last page ended on, the values beyond it,
  and the objects without one. As one condition with `OR` it cannot be a range of the index. Each part was
  measured to use one on every database, with 200 000 rows.
- **The condition on the id is repeated for the registry.** Without it PostgreSQL read the registry from its
  beginning: 12 to 16 ms instead of 1 for a page in the middle.
- **Objects without a value come last in both directions**, so a reversed list is not the exact reverse.
- **A cursor names its order**, and one of another order is refused.
- **A write reads what is stored the same way as everybody else**, so a stored value is read in one place. It no
  longer passes through a document.
- **For block 8:** a page is held in memory as a whole. 25 objects of 1 MB took 79 MB, and 50 do not fit in the
  default 128 MB of PHP.

### 7. Filters

- `filter=status == 'closed' and total > 100`: the ExpressionLanguage subset the PRD fixes for row
  filters. One parser then serves clients now, profiles in stage 4 and archiving in stage 6.
- Only filterable fields; values are always bound parameters; nothing is filtered in PHP.
- A limit on the length and depth of an expression, and a query timeout where the database has one.

**What the building corrected:**

- **A condition has two answers, not the three of SQL.** `status != 'open'` holds for an object without a status, and
  `not` finds exactly the objects its condition does not. Otherwise objects without a value would vanish from a
  condition and from its opposite, and a row filter of stage 4 would hide them without a word.
- **The filter tree has no "not"**: the parser turns every condition into its opposite, so the SQL needs no rule
  about missing values of its own.
- **The limit is on comparisons, 100, instead of depth**: it also bounds the depth, and the library refuses a deeper
  nesting itself.
- **A value the field cannot have is refused**, not taken for a condition nothing meets, because it is most often a typo.
- **The timeout covers lists only.** The read before a write waits for locks under the limit of the write.
- **For stage 5:** a narrower limit on values can make a stored filter invalid.

### 8. Running it

- RoadRunner with a test that two requests handled by one worker share no state.
- `README.md` and `docs/architecture.md`, with a walk from an empty checkout to a listed object.
- One million generated rows per database: the query plan of a filtered, sorted page uses the
  index. A `make` target, run by hand and not in `make ci`, because it takes minutes.

**What the building corrected:**

- **The test that a worker keeps no state compares it with fresh workers**: the same requests, refusals and a failure
  among them, answered forwards and backwards by one process. A list of what could leak would have missed something.
- **A worker has to outlive its connection.** Without a check before each request, a restarted database costs
  every worker a request answered with `500`. The bundle checks, and a test on PostgreSQL and MariaDB holds it to that.
- **A page is still held in memory as a whole.** With 256 MB for a worker, 50 objects of 1 MB fit and 60 do not; the
  request then fails with `500` and the worker is replaced. Reading a page in pieces waits for somebody who needs it.
- **A definition has at most 512 KiB.** One of 5 MB, made of nothing but mistakes, held a worker for a minute.
- **Every page of a million objects uses an index, which does not make every page fast.** A filter on one field in the
  order of another reads until it has met enough objects.
- **Every filter that can be written is compared with its SQL**, each operator on each kind of field and each way to
  join two or three conditions, and the same filters run on all three databases.

## Traps, and what is decided about them

The first three were measured on 2026-12-28 while writing this plan.

| Trap | Decision |
|---|---|
| **MariaDB commits on DDL.** A row inserted before `CREATE TABLE` survived the rollback | hence `creating` → `active` in block 4, and a conformance suite that cleans up after itself |
| **MariaDB compares text loosely.** By default `Abc`, `abc` and `ąbc` are all equal | a binary collation on every database, so equality and order are the same everywhere |
| **SQLite has no exact decimal.** `1234567890123456.7891` came back as `1234567890123456.8` | a decimal is limited to 15 significant digits in total, checked in the definition, on every database |
| **A sequence is not in commit order.** Number 11 can become visible before number 10, and a reader of "changes since" then skips 10 for ever | the change number comes from the locked row of the type, taken last in the transaction. It serialises the end of every write to one type; that is the price |
| **`NULL` sorts first or last depending on the database** | the compiler always states it, and the cursor knows it |

## Later stages

Outlines, not commitments. Each gets a plan of its own when it starts.

| Stage | Content | To settle in its plan |
|---|---|---|
| 2. History ([plan](01-history.md)) | revisions, **restoring them**, audit, expected revision, changes since N | restoring a revision of an older type version; the header for the expected revision; the shape of an audit diff |
| 3. References ([plan](02-references.md)) | references, sub-objects, dependent objects, deletion, who points at an object, `select`, files | files get a plan of their own |
| 4. Profiles ([plan](06-access-profiles.md)), **built** | row filters, hidden and masked fields, rules by classification, access tokens and two doors | — |
| 5. Type evolution ([plan](08-type-changes.md)), **built** | changes in place, migrations, dry run, cutover, drift check | — |
| 6. Extensions ([plan](09-extensions.md)), **built** | unique values, many writes at once, fuller restoring, search by a part of a text; [others wished for](#wished-for-by-the-owner) | — |
| 7. Diagnostics ([plan](10-diagnostics.md)), **built** | metrics, the shapes of slow lists, a command that says what to improve | — |
| 8. A component others build on ([review](11-architecture-review.md)) | [installing](14-installing.md), **built**. Proposed: offering data, rights to write, rules between fields, definitions from a directory, tools for agents | the questions at the end of each proposal |
| 10. Issuers ([plan](17-tokens-from-an-issuer.md)), **built** | access tokens signed by a registered login service or partner | — |

**Reading needs an access token since stage 4.** Whoever reaches the management door writes everything, so it is not exposed beyond trusted callers.

## Wished for by the owner

- **HTTP caching of objects by their version** (2026-12-31). A file has it already: an `ETag`, and `304` when nothing changed. For an object there are two cases:
  - An address with a revision always answers with the same content, so it can be kept for long. An erased object is the exception.
  - The address of the object itself can answer `304` as long as its version is the one the caller has. An answer with opened references also depends on their versions.
  - An answer also depends on the profile and its values, so it may be shared only among tokens that have both in common.

Candidates that the reviews of stage 5 left:

- **Bringing a deleted object back with corrected content.** Built in stage 6, as `PUT …?restore=true`. When its last revision does not fit the type any more, it could not be restored, and a write was answered `410`.
- **A version condition for types and profiles**, as `Expected-Revision` is one for objects: a `PUT` of an old copy undoes what somebody else changed. Not chosen.

## Deliberately left out of stage 1

- **Deleting an object.** Its rules are about references, so it arrives with them in stage 3.
- **Changing a type.** Stage 5.
- **The changes-since endpoint.** Numbers are recorded from block 5; the endpoint is stage 2.

## Before the first release

- **A release of `ingot`** to require instead of `dev-main`. Done: `^0.2.1` is required.
