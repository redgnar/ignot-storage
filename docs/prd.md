# ingot-storage: PRD

> Copied on 2026-12-28 from the owner's document. The four diagrams are kept as the text of their labels.
> What is being built, and in what order, is in `.claude/plan/`.

28 gru 2026 · @Piotr

## Summary

ingot-storage is a standalone service where data types are defined at runtime and objects of those types are written, versioned and read through a generic API. A new data type needs no deployment and no hand-written endpoints.

The service sits on an ordinary relational database. File content is kept in S3-compatible storage, and the database holds only its metadata. Type metadata is the source of truth, and physical tables with native columns and indexes are generated from it. The data stays readable in the database even without the service.

It solves three problems:

- **Repetitive work.** Paginated lists, filters, single-object reads and views for a frontend are built once, for every type.
- **Process data without deployments.** Services and AI agents can model a structure and write to it straight away.
- **Control over data.** Audit, object history, and profile-based filters and masks are features of the store, not of each application.

The store holds no business logic and knows nothing about data sources. What goes into the store, and when, is decided by an orchestrator, which is a separate project.

This is a personal component built by one person. It is written in PHP on Symfony, the same stack family as ingot-forms; the full stack has its own section.

## Goals and scope

### Goals

1. An object type is defined through the API and is ready for writes without a deployment.
2. Every type immediately has a single-object read and a list with filters, sorting and pagination.
3. Audit and object revisions are switched on per type.
4. A type can change, and existing objects are migrated to the new version by a background job.
5. Reads respect the user’s profile: a row filter plus hidden and masked fields.
6. The service installs on more than one database. The first three are PostgreSQL, MariaDB and SQLite.

### In scope

- A registry of types and type versions kept in metadata tables.
- Generation of data tables from a type definition.
- Idempotent writes, with the identifier supplied by the caller.
- Object revisions that can be restored, an audit log, a change number per type, and optional archiving into mirror tables.
- References between objects, sub-objects and dependent objects.
- A migration job for breaking changes, and in-place changes for compatible ones.
- Access profiles with filters and masks.
- A read and write API.

### Out of scope

| Item | Reason |
| --- | --- |
| Business logic and domain rules | they stay in the services that write to the store |
| Integrations with data sources, receiving webhooks | the orchestrator’s job |
| User authentication | identity is passed in by a gateway or the calling service |
| A custom storage engine and a custom query language | the store uses the database engine |
| Several active versions of one type at once | one version is active; a migration copies the data right away |
| Public links that redirect to file storage | a possible extension, not in the first stages |
| A graphical interface | the store is a component of a larger system, as an object storage is. A panel for managing it may come later as an application of its own that uses the same API, and not now |
| Multi-tenancy and switching between databases | one installation has one database connection; another tenant is another installation |

## Users and use cases

The store has four kinds of client. None of them is a person working in the store directly.

| Client | What it does | What it needs |
| --- | --- | --- |
| Writing service | stores data from a process after applying its own business rules | idempotent writes, validation against the type, a way to pass the user’s identity for audit |
| AI agent | models a data structure for a new process and writes to it | search over existing types, type definition, safe type changes |
| Frontend or reading application | shows lists and details | filters, sorting, pagination, field selection, data limited by profile |
| Orchestrator | triggers writes and migrations and tracks their state | long operations exposed as jobs with a state it can poll |

### Use cases

1. **A new data type.** A client checks whether a similar type exists, defines a new one and writes the first objects right away.
2. **Keeping data for longer.** A service writes an object under an identifier it generated itself. Repeating the write with the same content changes nothing.
3. **A list for a screen.** A frontend fetches a page of objects of a type with a filter and a sort order, with no dedicated endpoint.
4. **Who changed it and when.** For a type with audit and revisions on, the object’s history can be read, and every state it ever had can be read and restored.
5. **A structure change.** Adding an optional field takes effect immediately. A breaking change starts a migration job, after which the new type version is active.
6. **A restricted view.** Two users with different profiles query the same type and get different rows and differently masked fields.

## Architecture

Every read request, whatever the protocol, is turned into one internal query tree. Profile rules are applied to that tree in a single place, and a database adapter compiles it to SQL in its own dialect.

*Diagram: Every protocol goes through one query tree and one write pipeline (architecture · four clients, three layers, two backends)*

Writing service\
AI agent\
Frontend\
Orchestrator\
ingot-storage\
Protocol frontends: parse a request into the tree, nothing else\
REST / JSON · reads and writes\
GraphQL · reads of runtime types\
gRPC / protobuf · writes and commands\
Core: one query tree for every read, one pipeline for every write\
Query tree · filters, sort, paging · profile rules applied\
Write pipeline · validate against type · revision, audit, seq\
Type registry · types and versions · source of truth\
Migration jobs · batch copy, cutover · one job per type\
Adapters: one SQL dialect per database with a shared conformance suite, plus file storage\
PostgreSQL\
MariaDB\
SQLite\
S3 API\
Relational database\
System tables · types, profiles, jobs\
Tables per type · objects, changes, revisions, · links, files\
Generated data tables · one table per major type · version, native columns\
S3-compatible storage · file bytes only · metadata and the storage key · stay in the database

Read it top down: a client reaches the store through any protocol, the core does the work, and an adapter turns it into SQL for one database or a call to file storage.

This decision has three consequences:

- **Access rules exist once.** A profile filter becomes a query condition and a mask becomes an expression in the field list. Choosing another protocol cannot bypass them.
- **A new protocol is a thin module.** REST, GraphQL and gRPC only parse a request into the tree.
- **A new database is one adapter.** An adapter must pass a shared conformance test suite.

### Principles

- **The store is the only path to the data.** Masks and audit run in the application, so direct database access bypasses them.
- **Metadata is the source of truth.** Data tables are created only from type definitions. A separate command detects drift between metadata and the database.
- **A small core.** The core is the type registry, the query tree, policies, audit with revisions, and the adapter interface. Protocols and agent tools are modules.
- **One transaction per write.** The data row, the registry entry, the revision and the audit entry are created together or not at all.
- **No knowledge of the surroundings.** The store does not know its data sources or its own address. The base address and the user’s identity come from a gateway or the caller.
- **Portable column types only.** DDL for each database is produced by a schema library, not hand-written SQL.

## Data model

The database holds two kinds of table: fixed system tables, which grow with the number of types, and tables generated for each type. **No table grows with the objects of more than one type**: a table shared by all types would take part in every write and hold the sum of all objects. Each type has a registry of its objects, `data_<type>_objects`, which is the target of every reference to them.

*Diagram: the tables of the type `order` next to the fixed ones (arrows point at the referenced table)*

Type metadata\
Generated per type\
Generated per major type version\
pin: id + rev\
types · id, name, options · active version pointer, last change number\
data\_order\_objects · id (UUIDv7) · current rev, deleted marker\
data\_order\_v3 · id = data\_order\_objects.id · one native column per field · customer, \_customer\_rev\
type\_versions · type\_id, major, minor · fields (JSON), state\
data\_order\_revisions · object\_id, rev · document (JSON), type version\
data\_order\_v3\_items · parent\_id, position · one row per list entry\
Written in the same transaction as every object change\
data\_order\_changes · seq, increasing in the type · object\_id, rev, operation · who and fields, when audited\

An arrow points from a table to the one it references. The example type is an order with a list of items and a reference to a customer; the dashed arrow is a pinned reference, which also names a revision.

### Fixed tables

| Table | Contents | Key |
| --- | --- | --- |
| `types` | type name, description, options (`audited`, `versioned`, `erasable`, archiving with its rules), pointer to the active version, last change number | `id` |
| `type_versions` | type, version number major.minor, field definition as JSON, state | `(type_id, major, minor)` |
| `type_references` | the reference fields of every type: the type that points, the field and the type it points at | `(type_id, field)` |
| `profiles` | an access profile: its description, and the document with its parameters and its rules for each type | `name` |
| `access_tokens` | the SHA-256 of a token, the profile it stands for, the values given to it, who reads, the one file it may be for, when it ends | `hash` |
| `migration_jobs` | a migration of a type: what was asked for, its state, how many objects are copied, do not pass or lost a value, the last object it looked at, why it is blocked | `id` |
| `list_shapes` | what the lists of a type compare and sort by, without the values: how often, and how long it took | `(type_id, major, hash)` |
| `list_counts` | since when the lists of a type are counted and timed, and when a rare shape was last left out | `(type_id, major)` |
| `command_runs` | when each command that has to run regularly ran last, and whether it failed | `command` |

### Tables of a type

One set per type, kept when the version of the type changes:

| Table | Contents | Key |
| --- | --- | --- |
| `data_<type>_objects` | object id, current revision number, archived marker, deletion marker, who created it and who changed it last, and when | `id` (UUIDv7) |
| `data_<type>_changes` | the change number, increasing within the type, with the operation, the object and the revision it got; for an `audited` type also who made it and which fields it changed | `seq` |
| `data_<type>_revisions` | the full object document as JSON, type version, who and when | `(object_id, rev)` |
| `data_<type>_rejected` | objects rejected by the transformation of the last migration, with what is wrong with them | `object_id` |
| `data_<type>_deletions` | what a deletion did to the object: which deletion it was, the revision it made, and the object it went with | `(object_id, rev, deletion_id)` |
| `data_<type>_migrated` | what a migration made of the content of a revision, when the object was changed afterwards; only for a `versioned` type that was migrated | `(object_id, rev)` |
| `data_<type>_owners` | what a deleted object depended on, when the active version has no field for it; only for a type that was migrated | `object_id` |

### Tables of a version

Each major version of a type has its own table, for example `data_customer_v3`:

- an `id` column with a foreign key to `data_<type>_objects`,
- simple fields as native columns,
- lists and nested structures as child tables described below,
- reference fields as `<field>`, each with an index, and optionally `_<field>_rev`,
- indexes only on fields marked as filterable in the definition.

### Sub-object tables

Every nested structure and every list is a sub-object: a table of its own whose rows refer to the main object, the way `customer_address` refers to `customer`. Nothing structured is stored as JSON.

| Field in the type | Table | Rows per object |
| --- | --- | --- |
| single structure, such as an address | `data_customer_v2_address` with one column per field of the structure, all of them empty when the object has none | one |
| list of structures, such as order items | `data_order_v3_items` with one column per field of the structure | one per entry |
| list of simple values, such as tags | `data_order_v3_tags` with a single `value` column | one per entry |

- The key of a list is `(parent_id, _position)`, and no field can have the second name. The key of a single structure is `parent_id`. `parent_id` is always the id of the main object and has a foreign key to its row.
- A sub-object has no id of its own, no revisions of its own, no address of its own and no entry in the registry of objects.
- A sub-object cannot be queried directly by default. A reporting feature that reads sub-object tables on their own is a possible later extension. Until then it is read and written only as part of its main object, and its fields can be used in filters on the main type. Otherwise its fields behave like fields of the main object: they can be filterable, classified and masked, they can be references or files, and they follow the same casts in a migration.
- A list is written by replacing all of its rows in the transaction of the object write.
- Sub-objects are read in batches, one query per list for a whole page of results. Single structures come with the main table. An object and its sub-objects are always of one state.
- Nesting goes one level deep: neither a structure nor a list holds another one. Anything deeper is a separate object.
- A list has at most 1000 entries, and a type at most 10 structures and lists. A list that outgrows the limit is modelled as dependent objects.

### Rules

- The registry of objects does not store a type version per object. One version is active, so it follows from the type, and a version switch changes a single pointer.
- For a type with revisions, the newest row in `data_<type>_revisions` is always the current state, and the data table holds the same content in columns.
- A forced deletion leaves a tombstone in the registry: the id with a deletion marker and no data.

### Files

File bytes live in S3-compatible storage, never in the database. A file field holds the id of a row in a `data_<type>_files` table, which records the owning object and field, media type, size and checksum. The storage key follows from the type and the id.

- **Upload, then write.** A client uploads the bytes, which go to their final place at once, then names the file in an object write. The write claims it. Uploads that no write claimed are purged. Choosing and replacing files before a form is submitted belongs to the form.
- **Files are immutable.** A new upload is a new file id. Revisions refer to file ids, so in a versioned type a file lives as long as its object. In a type without revisions a replaced file is removed, because nothing can bring it back.
- **Downloads go through the store.** It checks the profile, then streams the bytes or redirects to a short-lived signed address.
- **Deletion follows the object.** A file is removed or archived together with its object, except for one that was replaced in a type without revisions.
- **Storage is an adapter.** The S3 API is the first one; a local filesystem adapter serves development and tests.

## Types and migrations

Exactly one version of a type is active at a time. A compatible change alters the table in place, and a breaking change creates a new table and copies the data into it in a background job.

### Type definition

A type describes its fields: name, kind (text, number, date, boolean, choice, list, structure, reference, file, external address), whether it is required, a classification (for example `pii`), a description, and whether the field is filterable. It can limit the values: the length of a text, and the lowest and the highest number, date or moment. Description and classification are mandatory: the description serves later clients searching for a type, and the classification feeds the masks.

### Kinds of change

| Change | Mechanism | Version | Time |
| --- | --- | --- | --- |
| lists that have to stay fast (lookups) | an index is built or dropped beside the writes | none: no object is read or written differently | seconds for a million objects |
| new optional field, structure or list, wider limits, `filterable`, `required` taken away, description, classification, order | the table is altered in place beside the writes | minor | immediate; with the number of objects when an index is built or a structure is added |
| field type change, splitting or merging fields, removing a field, a field that becomes required, narrower limits, another `on_delete`, the options of the type | new table and a migration job | major | depends on the number of objects |

The store classifies a change itself, from the difference between the two definitions.

### Migration notation

A migration is the new definition and a declarative list of steps: `rename`, `move`, `set`, `cast`, `remove`. Every difference between the two definitions that touches stored values needs its step, and a step without a difference is refused. Computed values are written in Symfony ExpressionLanguage, with a fixed list of allowed functions and no side effects. The notation is validated against both definitions before it runs.

```json
{
  "definition": {"name": "customer", "…": "the new one, as a whole"},
  "steps": [
    {"rename": {"from": "phone", "to": "phone_number"}},
    {"set": {"field": "full_name", "value": "old.first_name ~ ' ' ~ old.last_name"}},
    {"cast": {"field": "age", "on_error": "null"}},
    {"remove": {"field": "legacy_code"}}
  ],
  "dry_run": true
}
```

### Field type changes

A field has exactly one kind, and a reference field has exactly one target type. The target of a reference never changes: pointing at another type is another field. The kind of a field changes only in a migration, through a `cast` step, and only when a cast between the two kinds is on the supported list. There are no custom conversions.

| From | To | Behaviour |
| --- | --- | --- |
| text | number, date, date and time, boolean | parsed; a value that does not parse follows `on_error` |
| number, date, date and time, boolean, choice | text | always succeeds |
| integer | decimal | always succeeds |
| decimal | integer | only when no fractional part is lost, otherwise `on_error` |
| date | date and time | midnight UTC |
| date and time | date | time part dropped |
| text | choice | the value must be one of the options, otherwise `on_error` |
| single value | list | wrapped as a one-element list |

`on_error` is either `reject`, which sends the object to `data_<type>_rejected`, or `null`, allowed only when the target field is optional. A cast outside this list is refused when the migration is validated, before any data is touched. The list above is the initial set.

### Migration job

*Diagram: A breaking change copies data to a new table, then switches one pointer (migration job · six steps, cutover is the only blocking one)*

1\. Dry run · transformation on a sample · report of rejected objects\
2\. Create table · new major version table · type read-only until cutover\
3\. Copy in batches · by id, resumable cursor · rate limited, idempotent\
4\. Complete · indexes and foreign keys · both versions counted\
5\. Cut over · short lock · switch the active pointer\
6\. Retain, then drop · old table kept for 7 days · then dropped for good\
a failing dry run starts nothing\
rejected objects go to data\_order\_rejected\
rollback now needs a reverse step\
blocked when data\_order\_rejected is not empty

The steps run 1 to 3 along the top row and 4 to 6 back along the bottom row. Everything before step 5 can be abandoned with no effect on the active version.

1. **Dry run.** The transformation runs on a sample and returns a report: how many objects pass validation against the new type, which do not, and why.
2. **Create the table** for the new version, with its child tables.
3. **Copy in batches** by id. UUIDv7 gives a stable cursor, so an interrupted job resumes from the last processed id.
4. **Complete** the new tables with their indexes and foreign keys, and compare the number of objects. There is nothing to catch up on, because nobody writes meanwhile.
5. **Cut over.** A short lock on the type, and a change of the active-version pointer.
6. **Retain the old table** for 7 days, then drop it.

### Job rules

- At most one active job per type. For a type with archiving on, the same job migrates the mirror tables, an archived object that fails the transformation blocks the cutover too, and the cutover switches live and archive together.
- A job is resumable, idempotent and rate limited.
- An object that fails the transformation goes to `data_<type>_rejected` and blocks the cutover. Nothing is skipped silently.
- A rollback without data loss is possible until the cutover. After it, a rollback needs a reverse transformation.
- Historical revisions are not rewritten. They stay in the type version they were created in. What a migration made of the newest one is kept beside it before the object is changed again, so that it can be read and restored too.
- In the first version a type is read-only for the duration of its migration. Writes during a migration are a later extension, with a step that catches up on them by the change number of the type.

## Objects, revisions and audit

An object has one identifier for its whole life: a version 7 UUID supplied by the caller. The same id appears in the registry, in the table of every type version, and in the revisions.

### Identifier

- A repeated write with the same id and the same content does not change the object.
- The store checks the UUID version and variant. An object is identified by its type and its id together, so the store does not look for the id under other types.
- The time embedded in the UUID comes from the caller’s clock. The store records its own creation timestamp and does not use the UUID date for audit.
- Cursor pagination runs on the id. The order is close to creation order, but not strict.

### Write

1. Validate the document against the active type version.
2. Check references: the target exists, has the right type, and a pinned revision exists.
3. Lock the registry row and allocate the revision number. It grows with every change.
4. In one transaction: the data row, the registry, the change number, and, as the type says, a revision and an audit entry.

A client may send the revision number it expects. A mismatch means someone wrote earlier, and the write is rejected, unless the object already has the content that was sent.

### Revisions

- Switched on with the type option `versioned`. A type without it has no table of revisions.
- Every change to an object of a versioned type is a revision, without exceptions and without gaps in the numbers. Drafts belong where they are edited, such as in a form.
- The key is `(object_id, rev)`, where `rev` is an integer allocated by the store.
- A revision is complete: the full document as JSON, with every sub-object and reference, and the number of the type version it was created in.
- Restoring an old revision is a new write with the old content, passing the same checks. It removes no later revision.
- The state a restore replaces is a revision like any other, so a restore can always be undone.
- Revisions are never trimmed. They stay also when the object is deleted, and only erasing the object removes their content.

### Change number

Every write gets a number allocated by the store, increasing within the type. It serves two purposes: answering “what changed in this type since number N”, and the catch-up step of a migration. Numbers of different types cannot be compared, so writes to one type never wait for writes to another. The number is recorded from the first version, because adding it later would mean backfilling history.

### Audit

- Switched on with the type option `audited`.
- An entry holds the identity passed in the call (the user and the calling system), the store’s time, the operation, the object and which of its fields changed. The values are kept by revisions only.
- The store authenticates no one. How far the audit can be trusted depends on the gateway or service that passes the identity.

### Deletion and retention

- Deleting an object that others point to follows the rule declared on the reference field.
- A deletion removes the data and keeps the revisions, so an object of a versioned type can be brought back by restoring one. Its id is never used again.
- Archiving applies to the whole object and has its own section below. History alone is never archived or cut.
- Erasing, for example at the request of the person the data is about, removes the data and the content of the revisions for good and leaves a tombstone in the registry. Only a type with the option `erasable` allows it.

## Archiving

Archiving is a type option, like revisions: when it is on, the store generates mirror tables for the type and moves whole objects into them according to the type’s rules. The mirror tables exist for retention and reporting, and for restoring an object to the live tables when needed.

### Archive structures

| Live structure | Archive mirror | Difference |
| --- | --- | --- |
| `data_order_v3` and its child tables | `archive_order_v3` and matching child tables | same columns, plus when and by which rule the object was archived |
| `data_order_revisions` rows of the object | `archive_order_revisions` | same columns |
| `data_order_files` rows of the object | `archive_order_files` | same columns; the bytes stay in file storage |
| `data_order_objects` registry row | stays where it is | marked as archived, so the id is never reused |

- A type without archiving has no mirror tables.
- Mirror tables are maintained exactly like the live tables: the same columns, the same indexes and the same type version.
- Nothing in the live tables has a foreign key into the mirror tables.

### Archiving rules

A type declares when its objects are archived: a condition on the object and a period since its last change. Conditions use the same expression language as row filters.

```yaml
type: order
archive:
  - when: "status == 'closed'"
    after: 365d
```

- A background job applies the rules in batches. It is resumable, idempotent and rate limited, like a migration job.
- An object moves whole and in one transaction: current state, sub-objects, every revision, file rows and its dependent objects.
- An object that a live object still references is skipped and reported, not archived.
- A single object can also be archived on request through the API.

### Reading and restoring

- Archive tables are read-only. No write and no new reference can target an archived object.
- An ordinary read never returns archived objects. A report asks for the archive scope explicitly and uses the same query model, with the same profile filters and masks.
- A read by id of an archived object answers that it is archived.
- Restore moves the object, with its history, back to the live tables in one transaction. It creates no revision and writes an audit entry.
- The mirror tables always have the same structure and type version as the live tables. A compatible type change alters both in one step. A breaking migration copies both, and the cutover switches them together, so restore never needs a conversion.
- A forced deletion removes an object from the archive as well.

## References and sub-objects

An element related to an object is one of three things: a sub-object stored inside it, a reference to an independent object, or a dependent object that has its own identity but belongs to an owner. Each is stored differently.

*Diagram: A sub-object lives inside, a reference points out, a dependent points back (relations · an order with sub-objects, two references and a dependent object)*

Shipment · dependent object · owner\_id points at the order · deleted with its owner\
Order · holds its sub-objects · versioned as one document · no id or history of their own\
items\[0\], position 0\
items\[1\], position 1\
Customer · floating reference · id only, current state · on delete: refuse or clear\
Price list · pinned reference · id + revision number · every revision is kept\
rev 3 · rev 4 · rev 5

The order’s items are part of its document. The order points at a customer in whatever state it is now, and at one fixed revision of a price list. A shipment is a separate object that points back at the order it belongs to.

| Kind | Own id and history | Stored as | Versioned | On delete of the parent or target |
| --- | --- | --- | --- | --- |
| Sub-object | no | child table keyed by `(parent_id, position)` | with the parent, as part of its document | removed with the parent |
| Reference | yes | `<field>`, optionally `_<field>_rev` | independently | refuse or clear, declared on the field |
| Dependent object | yes | a required reference to the owner, repeated as `owner_id` in the registry, where it outlives a deletion | independently | cascade |

### Choosing between a sub-object and a separate object

An element is a separate object if at least one of these holds:

- other objects need to refer to it,
- it is edited independently of its parent,
- it needs its own address,
- it needs different access rules from its parent,
- there are so many that rewriting the whole list on every parent write would be expensive.

Otherwise it is a sub-object: one write, one revision, one transaction.

### Reference kinds

A reference field declares exactly one target type and one of three pinning modes.

| Mode | Columns | Meaning |
| --- | --- | --- |
| floating only | `target_id` | the object in whatever state it is in now |
| pinning optional | `target_id`, `target_rev` (nullable) | either of the two, chosen per write |
| pinning required | `target_id`, `target_rev` (not null) | the object in one specific revision |

A third variant, a copy of selected target fields, is available for objects that must stay readable after the target is deleted.

### Storage

```sql
customer      UUID    NOT NULL,
_customer_rev INTEGER NULL,
FOREIGN KEY (customer, _customer_rev)
  REFERENCES data_customer_revisions(object_id, rev)
```

The existence of the object itself is guarded by the write, not by a key: the registry row of a deleted object stays, and a key would accept it. The write locks what it points at until it ends. A revision is identified by the object id and an integer, not by a second UUID.

### Rules

- A change to object B never creates a revision of object A that points to it.
- A pinned reference does not follow its target. Pointing at a newer state is a new write of A and a new revision of A.
- A dependent object’s reference to its owner is always floating.
- Pinning requires the target type to have revisions on, and the pinned number to be one of the object’s revisions.
- The foreign key to the revisions of the target type guarantees that a pinned revision exists. An object that others pin cannot be archived or deleted while the pin stands.
- A reference field always has an index, and no table repeats who points at what. Who points at an object is one indexed query for each field that refers to its type, and the definitions say which those are.
- Reading an old revision with a floating reference returns the target’s current state by default. A point-in-time read goes by the time the store recorded.

### Wire format

In the API a reference can be written as an address, compatible with JSON-LD: `/objects/customer/{uuid}` for the current state and `/objects/customer/{uuid}/revisions/4` for a pinned revision. The database stores the id and revision number, never the address, so moving the installation does not break references. On write the store accepts the address without a host or a bare UUID and normalises it. On read an unexpanded reference is the bare id, with the revision number when it is pinned; the address form is returned on request. A separate field kind, external address, holds links outside the store with no integrity checks.

## Reads, profiles and masks

A client can ask for anything its profile allows, through one query model: type, fields, filters, sort order, pagination and expansion of references.

### API surface

| Operation | Purpose |
| --- | --- |
| find types, read a type | discovery before defining a new type |
| define a type, change a type | runtime modelling |
| write an object | create or update, idempotent, optional expected revision |
| get an object, list objects | reads with filters, sorting, cursor pagination, field selection, expansion |
| delete an object, erase an object | with everything that depends on it; erasing only for types that allow it |
| who points at an object | what a deletion would refuse, clear or take with it |
| object history, read a revision, restore a revision | for types with revisions on |
| changes of a type since N | feed driven by the change number of the type |
| start a migration, read job state | long operations as jobs |
| saved views | a named query a frontend calls by name |

Protocols are frontends over the same query tree. The first one is REST with JSON. GraphQL suits reads of runtime-defined types because its schema can be introspected. gRPC with protobuf suits writes and commands, where the contract is stable; dynamic types travel as a generic structure.

### Selection and expansion

By default a read returns an object’s own fields, with every referenced object as a bare id. It does not show dependent objects. A client gets more in the same request by naming it in a selection, written in a GraphQL-style notation.

```graphql
order(id: "0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11") {
  number
  customer { name }
  items {
    quantity
    product { name }
  }
  shipment { status }
}
```

The same selection works in every protocol. In GraphQL it is the query itself; in REST it travels as a `select` parameter, for example `select=number,customer{name},items{quantity,product{name}}`.

Rules of the notation:

- **Nothing expands unless it is named.** A reference that the selection does not open stays a bare id, and dependent objects that it does not name are not shown.
- **A wildcard covers own fields only.** It never opens a reference.
- **A reverse relation is selectable.** Dependent objects, such as the shipments of an order, are selected from their owner by the name of their type and always paginated: the first 20, and a cursor with which their own list goes on.
- **No recursive selections.** A selection is a finite tree written out in full; fragments cannot refer to themselves.

### Loop and size protection

- **Cycle cut.** An object that already appears on the path from the root is returned as a bare id, whatever the selection asks for at that point.
- **Depth limit.** A selection deeper than the maximum, 4 levels of objects, is refused.
- **Cost limit.** The store counts the objects and the values as it goes, before each step reads them, and refuses the request as soon as it is over budget.
- **Paginated at every level.** A reverse relation returns one page and a cursor. A list of an object is always whole, and has a limit of its own.
- **Each object is loaded once per level.** Objects are fetched per level and per type in batches, not one query per parent.
- **A request over a limit is refused with an error.** A response is never cut short silently.

### Profiles

A profile is a set of rules per type:

- **Row filter:** a condition added to every query on the type, written in the common expression syntax and compiled to SQL.
- **Hidden fields:** absent from the response and from the schema the profile sees.
- **Masked fields:** present, with a transformed value such as the last four characters. The response names them, and tells a masked value from a missing one.

Rules refer to field classifications rather than field names where possible. A rule such as “mask everything classified `pii`” then covers fields added later.

### Rules

- Filters and masks are injected into the generated SQL, not applied to the result. Pagination and sorting stay correct. A revision is one JSON document, so its fields are hidden and masked where it is read, before anything else gets them.
- A masked or hidden field cannot be used for filtering, sorting or aggregation by that profile. Otherwise values can be recovered by repeated queries.
- When a reference is expanded, the target’s own profile rules apply. A target the profile cannot see is returned as a bare id and nothing else.
- When a type changes, the store names the profiles that no longer fit it or begin to show more of it. One that no longer fits closes the type until it is corrected.
- What was written by a former version of a type is shown by the stricter of the rules of then and now, and a field that is gone only by a profile that shows the whole type.
- A profile with no rule for a type has no access to it: for whoever reads with it, the type does not exist.
- An object outside the row filter does not exist either. Its history goes with it, and so does that of a deleted object when there is a row filter.
- Every read needs a token. A write needs none, because only applications write.
- An application asks for an access token before somebody reads. The token stands for a profile, for the values the profile leaves open and for the person, and it ends. The store does not decide who a user is.

## Non-functional requirements

| Area | Requirement |
| --- | --- |
| Scale | several million objects per type, with list queries on indexed fields staying index-driven |
| Migration | a breaking change on several million objects completes as a background job without blocking reads |
| Portability | PostgreSQL, MariaDB and SQLite from the first stage; every adapter passes the same conformance suite |
| Consistency | a write is atomic across data row, registry, revision, change number and audit |
| Idempotency | repeating any write or any job batch has no additional effect |
| Safety of type changes | a type change is additive unless a migration is declared explicitly |
| Protection | row limit per query, query timeout, mandatory pagination on lists, depth and cost limits on expansion |
| Identifier safety | type and field names are validated before they become SQL identifiers |
| Operability | drift check between metadata and database; job progress and errors readable through the API |
| Maintainability | one person can run and extend it: small core, modules for everything else |

## Technology

ingot-storage is written in PHP 8.5 on Symfony 8.2 and served by RoadRunner, with Doctrine DBAL as the database layer.

| Need | Choice |
| --- | --- |
| Language | PHP 8.5 as the minimum version, with PHP 8.6 in the test matrix |
| Framework | Symfony 8.2, moving to each new minor release as it comes out |
| Schema and DDL for several databases | Doctrine DBAL: the schema API and the schema comparator |
| Queries compiled from the query tree | DBAL query builder; no ORM for generated tables |
| Server | RoadRunner, serving HTTP and gRPC from one process |
| GraphQL | webonyx/graphql-php, with a schema built from the type registry |
| Background jobs | a table with their state, and console commands started by cron or kept running |
| File storage | Flysystem with an S3 adapter, and a local adapter for tests |
| Validation and mapping of types and documents | ingot |
| Databases | PostgreSQL, MariaDB and SQLite |
| Quality gates | static analysis, coding standard, layer rules, unit and conformance tests, mutation tests, as in ingot-forms |
| Expressions | Symfony ExpressionLanguage: evaluated in PHP for migrations, compiled to SQL for filters |

### Notes on the choice

- **Version policy.** A non-LTS Symfony minor is maintained for about eight months, so the project follows each minor release until Symfony 8.4 LTS.
- **PHP 8.6.** It became generally available in November 2026. It joins the minimum once every dependency supports it.
- **The comparator produces correct DDL, not safe operations.** Locks, timeouts, retries and the order of steps belong to the migration job.
- **SQLite has a limited `ALTER`.** DBAL works around it by rebuilding the table, so a compatible change is slower there than on the other two databases.
- **Dependency versions** of DBAL, RoadRunner and the protobuf tooling are confirmed against PHP 8.5 and 8.6 when the project starts.

### Expressions

Every expression in the store uses one syntax, Symfony ExpressionLanguage, with two back ends.

| Use | Back end | Allowed |
| --- | --- | --- |
| computed values in migrations | evaluated in PHP, once per object | field access on the old document, operators, and functions from a fixed list |
| row filters in profiles, conditions in archiving rules | parsed to a syntax tree and compiled into the query tree, then to SQL | field names, literals, comparisons, `and`, `or`, `not`, `in`, and null checks |

- An expression is parsed and checked when it is defined. One that uses anything outside its allowed set is refused then, not at run time.
- A filter that cannot be compiled to SQL is refused. Nothing is filtered in PHP after the query.
- Expressions receive plain data only, never objects with methods, so they cannot call into the application.
- The language has no loops and no assignment, so every expression terminates and changes nothing.
- The list of allowed functions is part of the store and is the same on every database.

## Delivery stages

Each stage ends with something usable on its own. After stage 1 the store is connected to one real system, and later stages are driven by that use.

| Stage | Delivers | Done when |
| --- | --- | --- |
| 1. Types and objects | type registry, generated tables, idempotent write, get and list with filters and cursor pagination, one protocol, PostgreSQL, MariaDB and SQLite adapters, change number per type | a type defined through the API can be written to and listed on all three databases |
| 2. History | object revisions, audit log, expected-revision check, changes-since feed | every revision of an object, and who wrote it, can be read and restored |
| 3. References | reference fields, sub-objects as child tables, dependent objects, delete rules, finding who points at an object, expansion on read, file fields backed by S3-compatible storage | an object graph can be written, read with its dependencies, and protected from dangling references |
| 4. Profiles | row filters, hidden and masked fields on the query tree, classification-based rules | two profiles get different rows and fields from the same query, and a masked field cannot be filtered on |
| 5. Type evolution | compatible changes in place, migration notation, dry run, migration job, cutover, drift check | a breaking change on a populated type completes with no data loss |
| 6. Extensions | archiving and restore, reporting over sub-objects, pinned references and point-in-time reads, second protocol, agent tools, saved views, further databases | chosen by what real use has asked for |

## Risks

| Risk | Effect | Mitigation |
| --- | --- | --- |
| Scope grows into a full data platform | the project is never finished | stages with a usable result each; extensions only on demand from real use |
| The store is never used outside development | features are built on guesses | connect one real system after stage 1 |
| A mask leaks through filtering, sorting, aggregation or reference expansion | data disclosure | rules live on the query tree only; masked fields are not filterable; dedicated tests per access path and per database |
| Direct database access bypasses masks and audit | data disclosure, gaps in audit | the store holds the only application credentials; the rule is documented for operators |
| Behaviour differs between databases | a rule holds on one engine and fails on another | portable types only; a conformance suite every adapter must pass |
| Runtime modelling produces many near-duplicate types | data nobody trusts | type search before definition; mandatory descriptions; namespaces and limits per caller |
| A migration fails halfway or rejects objects | a type stuck between versions | dry run first; resumable job; errors block the cutover; the old table is kept |
| Rollback after cutover | writes made in the new version are lost | reverse transformation required for a post-cutover rollback; otherwise roll forward |
| Manual schema edits | metadata and tables diverge | drift check command; DDL only through the store |
| Type and field names used as SQL identifiers | injection | strict validation and a fixed naming scheme for generated tables |

## Open questions and assumptions

### Open questions

No open questions remain at this stage.

### Assumptions

- Objects are identified by UUIDv7 supplied by the caller.
- One type version is active at a time.
- Audit, revisions and archiving are optional per type. Revisions and archiving add their tables only when they are switched on.
- A versioned type never loses a revision. Nothing trims history, and archiving takes the whole object, never its history alone.
- Archived objects live in mirror tables in the same database, read-only, for retention, reporting and restore. They are maintained exactly like the live tables, including type migrations.
- A field has one kind, a reference field has one target type, and a kind changes only through a supported cast in a migration. Nested structures and lists are sub-object tables that refer to the main object; nothing structured is stored as JSON.
- By default a read returns referenced objects as bare ids and no dependent ones; a selection opens them.
- The store is the only application path to the data.
- Who writes is said with each call, and who reads by an access token that stands for a profile; authentication happens elsewhere.
- There is no multi-tenancy. An installation has one database connection, and another tenant means another installation with its own database instance.
- File content lives in S3-compatible storage; the database holds only file metadata.
- A referenced object the profile cannot see is returned as a bare id.
- Integration with other systems is the orchestrator’s responsibility and is not planned here.
