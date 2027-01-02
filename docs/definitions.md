# Types and profiles as files

What a store has defined can be kept in a directory, in the repository of whoever changes it: read by others in a merge request, and carried from one store to the next.

```
types/contract.json                      what PUT /types/contract takes
profiles/unit_staff.json                 what PUT /profiles/unit_staff takes
migrations/contract/01-signed-on.json    what POST /types/contract/migrations takes
migrations/contract/02-wider.json        what PUT /types/contract takes, before the next migration
```

Each file is the body of a request, so [Defining a type](type-definition.md) and [Who sees what](access.md#profiles) say what can be in it. The name of the file is the name of the type or profile, and that of a migration begins with its number.

## Out of a running store

```sh
bin/console app:definitions:export /definitions --store=https://store.internal
```

- **It speaks HTTP to the [management door](architecture.md#two-doors)** and needs no database. Where that door asks for a key, set `APPLICATION_KEY`.
- **A file that means the same stays as it is**, also when its members are in another order or it is formatted otherwise. Everything else is written over.
- **No file is ever removed.** Those of what the store does not have, or has not done, are named.
- **Lookups are left out and named**, because they belong to the objects of one store. `--with-lookups` writes them. A file that has `lookups` keeps its own, also when there are none in the list, and is named when the store has others.
- **Migrations that were switched are written**, without lookups and in their order, and before one the definition it started from, unless the file before leads to it: `03-in-place.json`, `04-migration.json`. They can be renamed as long as the order stays. One that was abandoned is left out, and one that is not over is named.
- **A migration a file already has keeps its name and number.** When the store did it with other steps, the file gets those. Files that were taken away before the last one the store has done are not written again, so keep that one.
- **Nothing is written when a file that would have to be compared cannot be read**, or the store stops answering half way.
- No object, file, token or key is in it.

It asks for `GET /definitions`, which shows every type with its switched migrations and every profile whole, in pages by name: first the types, then the profiles. It needs no token, because whoever reaches the management door can save a profile that shows everything.

## What would change

`POST /definitions/plan` takes all files in one document and changes nothing:

```json
{
  "types": {"unit": {"name": "unit", "description": "…", "fields": []}},
  "profiles": {"unit_staff": {"description": "…", "types": {}}},
  "migrations": {"contract": {"01-signed-on": {"definition": {}, "steps": []}}}
}
```

The key is the name of the file without `.json`, and the value what is in it. The document has at most 2 MiB. The answer is `200` with a plan, also when something is in the way:

```json
{
  "steps": [
    {"do": "define", "type": "supplier"},
    {"do": "change", "type": "unit", "version": "1.3", "differences": ["the field \"phone\" is new"], "profiles": ["auditor"]},
    {"do": "migrate", "type": "contract", "version": "1.4", "with": "01-signed-on", "differences": ["the field \"signed\" becomes \"signed_on\""], "profiles": [], "can_be_tried": true},
    {"do": "save", "profile": "unit_staff", "revision": 4}
  ],
  "lookups": {"kept": ["unit"], "lost": []},
  "only_in_the_store": {"types": ["payroll"], "profiles": []},
  "findings": []
}
```

- **Each step is a request**, and in this order each is accepted: `POST /types`, `PUT /types/{name}`, `POST /types/{name}/migrations`, `PUT /profiles/{name}`. Its body is the file, that of `migrations` which `with` names or else that of the type, unless the step has a `definition` or a `migration`: then send that. After a migration the next step has to wait until it is switched. `wait` is for one that runs already. `version` and `revision` are what the store has now, 0 for a new profile: sent as [`Expected-Version`](type-definition.md#changing-a-type) and [`Expected-Revision`](access.md#profiles), they refuse the step when somebody else was faster.
- **The directory wins.** What somebody changed in the store by hand is a difference like any other, and the plan shows it before it is undone.
- **Nothing is removed because its file is missing.** `only_in_the_store` names it.
- **A type without `lookups` in its file keeps those of the store**, and `kept` names it. `"lookups": []` is how a file says that there are none. `lost` names types of which a lookup cannot be kept, because one of its fields is not `filterable` any more.
- **`profiles` of a change** are those the store has now that [open nothing of the type afterwards, or show more of it](access.md#when-a-type-changes).
- **Types that point at each other** are defined without the fields that close the circle, and get them in a change. That takes one that is not `required`. When there is none, the finding `definition.circle` is at each of them.
- **With `findings` there are no steps.** Each has the `file`, a `pointer` into it, a `code` and a `message`, and everything wrong is named at once, of one file the first 100. Profiles are checked against the types as they **will** be.
- **It is an answer about this moment.** Values that objects share are found when a field becomes [`unique`](type-definition.md#unique-values), not before.
- **A change that broke off** because the store stopped is there again with the difference `its tables are not what the definition says`, also when the definition was saved already. Sent again, it is finished.

### Migrations

A difference that [needs a migration](type-definition.md#changing-a-type) needs a file with its steps, because nobody can tell a renamed field from one that goes and another that is new. A migration that has no step, such as `audited` switched on, needs none.

- **The store knows which files are done.** Each leads to one definition. The newest version of the type that is one of these definitions, lookups aside, says where it is, and the files after that one follow in their order. So a store that is several migrations behind gets each of them.
- **The order is that of the numbers**, and two files of a type cannot have the same.
- **A file that was used is not changed any more.** Its definition and its steps are how it is known again. `definition.migration_changed` is at one whose steps are done already and led to something else than it says now: put it back, and write a new file for the difference. When both were changed, nobody can tell, and it is done as a new one.
- **A new file gets a number after the last one.** `definition.migration_skipped` is at one that was put between two that are done, and would never be done itself.
- **The same steps can be done twice, by two files**, such as a second raise by the same factor. The file of the first time has to stay for that.
- **A file with a definition alone is for what the next migration starts from**: a field that came in place and is then renamed. It is skipped when nothing that is still to be done needs it.
- **A type that never was what one of its files leads to** gets the one migration that fits it, and those after it. When several fit, the finding `definition.several_fit` is at each: bring the type to what one of the files says first.
- **Every attempt on a store that is exported comes along**: a field that was renamed twice is two migrations.
- **A new store starts from `types/`** and does none of them. So a file can go when every store is past it.
- **Lookups are kept here too**, with the new names of their fields, unless the definition of the migration has `lookups`.
- `can_be_tried` says whether a dry run is possible now. It is not when something before it in its type has to be done first, or it points at a type that is still to come.
- **A migration that is `blocked` is the finding `definition.migration_blocked`**: it has to be abandoned first.

## Doing it

```sh
bin/console app:definitions:apply /definitions --store=https://store.internal
```

It asks the store for the plan of the directory, shows it, and after a yes sends the request of each step. Like the export it needs no database, and reads the key from `APPLICATION_KEY`.

| Option | |
|---|---|
| `--check` | changes nothing, and makes a dry run of each migration that can be tried |
| `--with-migrations` | does migrations too. Without it, the command stops before the first one, because from then on nobody can write the type until it is over |
| `--yes` | does not ask first. Without it, and with nobody to ask, nothing is done |

| It ends with | |
|---|---|
| `0` | everything is as the directory says |
| `1` | there is something to do, and it was not done |
| `2` | something is in the way: a finding, a refused step, a migration that does not pass or is blocked, a store that does not answer, a directory with nothing in it, or something that is still there after the last step |

- **Stopped half way, start it again.** What is done is done, and the new plan has the rest.
- **Each step is made only over what the plan has shown.** When somebody else has changed that type or profile since, the command ends and does not try again by itself, because nobody has read the new plan. Lookups do not change the version of a type, so those somebody changes by hand in these moments are written over.
- **Each migration is tried first**, and not started when an object does not pass, a field would lose its value, or a profile without a file would open nothing of the type any more that opened something before. A dry run does not look at every object, so one can still be blocked later. Then the command ends and says why, and the migration can be abandoned.
- **The command waits for a migration, and does not do it**: `app:migrations:run` has to run where the store is. A migration that was started before is waited for, also without `--with-migrations`.
- **After the last step it asks for a plan again.** When something is still there, it says so and ends with `2`. That is so for tables that were changed by hand in a way no change of a type repairs, and `app:types:check` names it.
- **While a new version of the store is rolled out, save no profiles**: servers of a release without `Expected-Revision` for profiles do not count their revision on, and a change made through them is not noticed.
- **A step can take long**: a change that builds indexes is answered when they are built.
