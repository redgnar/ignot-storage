# Types and profiles as files

What a store has defined can be kept in a directory, in the repository of whoever changes it: read by others in a merge request, and carried from one store to the next.

```
types/contract.json          what PUT /types/contract takes
profiles/unit_staff.json     what PUT /profiles/unit_staff takes
```

Each file is the body of a request, so [Defining a type](type-definition.md) and [Who sees what](access.md#profiles) say what can be in it. The name of the file is the name of the type or profile.

## Out of a running store

```sh
bin/console app:definitions:export /definitions --store=https://store.internal
```

- **It speaks HTTP to the [management door](architecture.md#two-doors)** and needs no database. Where that door asks for a key, set `APPLICATION_KEY`.
- **A file that means the same stays as it is**, also when its members are in another order or it is formatted otherwise. Everything else is written over.
- **No file is ever removed.** Those of types and profiles the store does not have are named.
- **Lookups are left out and named**, because they belong to the objects of one store. `--with-lookups` writes them. A file that has `lookups` keeps its own, also when there are none in the list, and is named when the store has others.
- **Nothing is written when a file that would have to be compared cannot be read**, or the store stops answering half way.
- No object, file, token or key is in it.

It asks for `GET /definitions`, which shows every type and profile whole, in pages by name: first the types, then the profiles. It needs no token, because whoever reaches the management door can save a profile that shows everything.

## What would change

`POST /definitions/plan` takes all files in one document and changes nothing:

```json
{
  "types": {"unit": {"name": "unit", "description": "…", "fields": []}},
  "profiles": {"unit_staff": {"description": "…", "types": {}}}
}
```

The key is the name of the file without `.json`, and the value what is in it. The document has at most 2 MiB. The answer is `200` with a plan, also when something is in the way:

```json
{
  "steps": [
    {"do": "define", "type": "supplier"},
    {"do": "change", "type": "unit", "version": "1.3", "differences": ["the field \"phone\" is new"], "profiles": ["auditor"]},
    {"do": "save", "profile": "unit_staff", "revision": 4}
  ],
  "lookups": {"kept": ["unit"], "lost": []},
  "only_in_the_store": {"types": ["payroll"], "profiles": []},
  "findings": []
}
```

- **Each step is a request**, and in this order each is accepted: `POST /types`, `PUT /types/{name}`, `PUT /profiles/{name}`. Its body is the file, unless the step has a `definition`: then send that. `version` and `revision` are what the store has now, 0 for a new profile: sent as [`Expected-Version`](type-definition.md#changing-a-type) and [`Expected-Revision`](access.md#profiles), they refuse the step when somebody else was faster.
- **The directory wins.** What somebody changed in the store by hand is a difference like any other, and the plan shows it before it is undone.
- **Nothing is removed because its file is missing.** `only_in_the_store` names it.
- **A type without `lookups` in its file keeps those of the store**, and `kept` names it. `"lookups": []` is how a file says that there are none. `lost` names types of which a lookup cannot be kept, because one of its fields is not `filterable` any more.
- **`profiles` of a change** are those the store has now that [open nothing of the type afterwards, or show more of it](access.md#when-a-type-changes).
- **Types that point at each other** are defined without the fields that close the circle, and get them in a change. That takes one that is not `required`. When there is none, the finding `definition.circle` is at each of them.
- **With `findings` there are no steps.** Each has the `file`, a `pointer` into it, a `code` and a `message`, and everything wrong is named at once, of one file the first 100. Profiles are checked against the types as they **will** be.
- **A difference that [needs a migration](type-definition.md#changing-a-type) is a finding**, and so is a type that is being migrated.
- **It is an answer about this moment.** Values that objects share are found when a field becomes [`unique`](type-definition.md#unique-values), not before.
- **A change that broke off** because the store stopped is there again with the difference `its tables are not what the definition says`, also when the definition was saved already. Sent again, it is finished.

## Doing it

```sh
bin/console app:definitions:apply /definitions --store=https://store.internal
```

It asks the store for the plan of the directory, shows it, and after a yes sends the request of each step. Like the export it needs no database, and reads the key from `APPLICATION_KEY`.

| Option | |
|---|---|
| `--check` | changes nothing |
| `--yes` | does not ask first. Without it, and with nobody to ask, nothing is done |

| It ends with | |
|---|---|
| `0` | everything is as the directory says |
| `1` | there is something to do, and it was not done |
| `2` | something is in the way: a finding, a refused step, a store that does not answer, or a directory with nothing in it |

- **Stopped half way, start it again.** What is done is done, and the new plan has the rest.
- **Each step is made only over what the plan has shown.** When somebody else has changed that type or profile since, the command ends and does not try again by itself, because nobody has read the new plan.
- **A step can take long**: a change that builds indexes is answered when they are built.
