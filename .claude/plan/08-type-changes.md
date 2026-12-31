# 08 — changing a type that has objects

**Status: draft of 2026-12-31, sent to the owner.** Requirements: [`docs/prd.md`](../../docs/prd.md), "Types and migrations". How a block is executed is in `CLAUDE.md`, "Executing a plan".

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
