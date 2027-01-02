# 12 — offering data: for a page, for a partner, for a copy

**Status: approved on 2027-01-02, with every recommendation in it, and built.** Packages A and B of the [review](11-architecture-review.md), chosen by the owner. How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when a page of another origin shows a list of a type that was defined a minute ago and builds its columns from the schema, and when a service keeps a copy through the public door and begins again by itself after a migration and after a restored backup.

Everything here reads, and every answer still goes through `VisibleTypes`. No follower has to do anything on the day of the upgrade.

## 1. Objects by their ids

```
id == '0195…a1'        id in ['0195…a1', '0195…a2']        id == given.unit
```

- **`id` can be compared with `==`, `!=`, `in` and `not in`**, and with nothing else. No type can have a field called `id`, so the name is free.
- **It works in the filter of a profile too.** Today a profile cannot say "only this one unit", because a unit has no field that holds its own id.
- A filter has at most 4000 characters. A hundred ids written without spaces fit, and a page has at most 100 objects.
- It is for forms and pages that hold some ids, and for profiles. A follower gets the objects with the changes, see 3.

## 2. A rule for every type

```json
{
  "description": "Everything that is public, whatever is defined later.",
  "types": {
    "*": {"classifications": {"public": "show"}},
    "contract": {"filter": "unit == given.unit", "classifications": {"public": "show", "internal": "show"}},
    "payroll": {}
  },
  "parameters": ["unit"]
}
```

- **`*` has `classifications` only.** A filter and `fields` name fields, and no field is in every type.
- **A named type has its own rule alone**, and nothing of `*` is added to it. So `"payroll": {}` shows none of its fields: reading it is `403`, as it is today for such a rule.
- **Whoever reads with `*` learns the name and the description of every type**, in `GET /types`. That is its meaning, and the page on access says so in the first sentence about it.
- **The danger is a classification chosen without care**, because a new type is readable at once. So the answer to `POST /types` names the profiles that see something of it, as the answer to a change of a type does now.
- **Saving such a profile answers with the types it opens now**, those of which at least one field is seen: `{"name": "everybody", "opens": ["contract", "unit"]}`, with `200` instead of `204` when the profile existed. So "everything" is a list somebody has looked at once. A profile without `*` is answered as today.
- Nothing can be written by `*`, see the rights to write, a proposal of their own.

## 3. Changes: with their objects, of every type, at both doors

```http
GET /changes/contract?after=v2.220&select=*

{"changes": [
  {"operation": "update", "id": "0195…a1", "revision": 7, "at": "…", "object": {"id": "0195…a1", "revision": 8, …, "content": {…}}},
  {"operation": "delete", "id": "0195…a2", "revision": 3, "at": "…", "object": null}
], "last": "v2.222", "more": false}
```

- **`select` brings each object along as a list would show it now**, and `null` stands for one that is gone. Without `select` the answer stays as it is.
- **It is for followers what ids in a filter cannot be**: one request instead of two, and nobody has to take an id that is missing from an answer, or a refusal, for a deletion. It is the list by ids inside, so it comes after that.
- **The state is the present one**, and can be newer than the change. That change then comes again. An object that changed three times on the page is there once, at its last change; the others have no `object`.
- **A page has up to 100 changes, as now**, and the limits of a list hold for what is opened. A follower of very large objects asks with a smaller `limit`, as it does in a list.
- **`GET /changes` names every type this profile may follow**, each with its `last`, in pages by name: `{"types": [{"type": "contract", "last": "v2.222"}], "next": null}`. The follower asks further only where `last` is another one than its own. Types with a filter in
  the profile are left out, and so are those of which it shows nothing.
- **Both answer at the public door too.** What made `/changes` management only is that it names every object of a type. But it already refuses a profile that does not reach every object, so a door adds nothing to that. What a partner learns beside the objects: which ids were
  deleted and when, and how often something is written.

## 4. A copy that cannot go wrong unnoticed

A migration changes objects and is not among the changes. After a restored backup the numbers begin again below those a follower has, and once they have passed it, it misses what was written in between. Today the follower has to think of both.

**`last` says what it was given for**, `v2.222` or `k7q2.v2.222`: the mark of the store, the version of the type before the point, the number. An `after` that does not fit is `409`, which already means "begin again", with a code that says why:

| Code | The reason |
|---|---|
| `changes.other_version` | the type was migrated, so the copy has the fields of before |
| `changes.other_store` | the database was brought back from a copy |
| `changes.not_reached` | the number has not been given out yet, as today |

- **`bin/console app:changes:restart` gives the store a new random mark.** It is run after the database was brought back and before the doors are opened, and nowhere else. It can be repeated: followers then begin again once more.
- **A store that never ran it has no mark, and a bare number goes on being taken**, as that of the version there is now. So a follower sends what it has kept, and gets a `last` of the new form. After the first restart a bare number is `409` too. `0` and `latest` always work.
- **The version in `last` is read before the objects, never after them.** If a migration ends in between, the next request is refused, and nothing stays mixed.
- One mark for the whole store, in a table of one row: a backup brings all types back together.
- **No `type_version` in the answers**, which the review had proposed: nobody has to compare it any more. `GET /types/{name}` says it, as now.

## 5. A description for machines

`GET /types/contract/schema`, at both doors, answers with the JSON Schema of the `content` **as this reader gets it**, here with three of its fields:

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "title": "contract", "description": "A contract of a unit with a counterparty.", "type": "object",
  "properties": {
    "status": {"type": "string", "enum": ["draft", "active", "terminated", "ended"], "description": "Where the contract is in its life."},
    "starts_on": {"type": "string", "format": "date", "description": "The first day of the contract."},
    "subject": {"type": ["string", "null"], "maxLength": 500, "description": "What was agreed, in a few words."}
  },
  "required": ["status", "starts_on", "subject"]
}
```

- **`required` says that the member is there**, as every field of an object is, and `null` that it can be empty.
- **It describes an answer, and validates nothing.** The stage 1 decision that no schema decides about a write stays: the definition does, in one place.
- **Made from the fields a `VisibleType` has**, so a hidden field is missing, and a masked one has the type of what its mask leaves, such as the year of a date as a text.
- It is the `content` of an object and of a list without a `select`. A `select` leaves members out and opens references, and no schema is made for that.
- It says nothing about `filterable` and where a reference points. `GET /types/{name}` does.
- **A field can say `"deprecated": "Use outcome."`.** `GET /types/{name}` shows it, and the schema has its keyword `deprecated` with the text behind the description. It is changed in place, and changes nothing else: the field is read and written as before. Who still uses it, the store does not count.
- **A new kind of field gets one more place to be written.** A test that walks the kinds fails until it is there, and another holds answers with every kind, hidden and masked, to their schema.
- `docs/openapi.yaml` names the address. Clients are generated from the schema, and the types are not put into the OpenAPI document: they are defined at runtime and differ by profile.

## 6. Browsers

```
ALLOWED_ORIGINS=https://register.example.org,https://partner.example.net
```

- **The public door answers pages of these origins**: an `OPTIONS` with the methods and headers they may use, and `Access-Control-Allow-Origin` with that one origin in every other answer, refusals included. Without the setting everything stays as it is.
- **The origins are written out, and `*` is refused at the start**, like any setting that cannot be used. No cookies are allowed: a token is sent by the page itself.
- **The management door never answers a page of another origin**, whatever the setting says.
- **In the application, and not in RoadRunner**, whose configuration both doors share. So an answer RoadRunner gives alone, such as to a body that is too large, has no such header, and a page sees only that the request failed.
- It protects nobody from a stolen token: whoever is no browser ignores origins.

## Blocks

| | Block | Size |
|---|---|---|
| 1 | `id` in filters, of lists and of profiles | small |
| 2 | `last` with the version and the mark, and the command | medium |
| 3 | `GET /changes`, `select` for changes, both at the public door | medium |
| 4 | `GET /types/{name}/schema` | medium |
| 5 | `deprecated` at a field | small |
| 6 | `*` in a profile, and what it opens | medium |
| 7 | Allowed origins | small |

- **Order**: 1 and 2, then 3, which uses both. 5 after 4. 6 and 7 need none of the others.
- **Side by side**: 1, 2, 4 and 7. 6 changes what "every type of this reader" means, and 3 asks exactly that, so one of the two waits for the other.
- **Each block brings its part of the guide** `docs/connecting.md`, whose requests a test sends. 3 rewrites "A service that keeps a copy" and takes out what nobody has to do by hand any more.
- **Each new address is added to `tests/EveryRoute.php`**, so two stores that differ only in what is hidden are compared for it.

## What it gives up

- **A profile with `*` can show a type nobody thought of when it was written.** That is what it is for, and why it takes a word of its own.
- **The mark helps only when the command is run.** Nothing in a database says that it was brought back from a copy. The page on [installing](14-installing.md) has it as a step.
- After the mark every follower copies everything again, also those that had missed nothing.
- `last` is no number any more. The documentation has always said to take it as it is.
- **Who only wants to know that something changed begins again after a migration too**, though it has no copy. One rule for all is easier to keep than a switch.

## Left out on purpose

- **Changes of the objects a filter reaches.** An object that leaves the filter would have to be told as gone, which needs its former state.
- **Migrations and profiles among the changes.** The `409` tells of the first. A follower whose profile changed has to be told by whoever changed it.
- A count of a list, sending changes out, a schema for writing.

## What the building corrected

**Both conditions of "done" were seen.** A page on another port, in Chrome, built its table from the schema of a type that had just been defined and read its one object; the same page from a port nobody named got nothing. `FollowingTest` keeps a copy while many write at once, over a migration and over a store brought back, on all three databases.

**Places in the changes**

- **Three codes instead of one `409`**: the type was migrated, the store is another one, or the place was never reached. Whoever follows begins again at each of them, and whoever looks into it learns why.
- With several servers, one that is not upgraded yet answers a new `last` with `400`. Nothing is lost, and the changelog says so. What followers have from before goes on being taken.
- `app:changes:restart` is the one command that is never scheduled.

**Changes at the public door**

- **An object that changed three times on a page is there once**, at its last change. Three copies of the same state would say nothing more.
- A type that the profile closes, filters or shows nothing of is missing from `GET /changes`, and `next` is always a type that is shown: a page that ends early would otherwise say that one was left out.
- **A follower learns that an object was written also when only hidden fields were.** The number and the revision have grown. The audit has always said as much, and the page on access names it.
- `GET /changes` asks the database for each type by itself. With 100 types it took 0.2 s, on a machine that was busy.

**The schema**

- **An entry of a list leaves out what is empty**, so there `required` names what always has a value, and not every member.
- A masked list is `[]` when it is empty and `null` when it is not, and the schema says both.
- What a mask leaves of a text that always has eight characters is never `null`.
- The limits of dates are not in it, because JSON Schema has no word for them.

**A rule for every type**

- **The name and the description of `payroll` are seen also with `{}`**, as the plan says of every type. Only its objects are not.
- The profiles are read after the type is there, and the types after the profile is saved. So of two that happen at once, at least one answer names the other.
- `POST /types` sent again names every profile that sees something of the type, also one that names it.

**Origins**

- **The origins are compared as a browser writes them**, so `https://register.example.org/`, a capital letter and the usual port are refused at the start. Each of them would never match, and nobody would learn why.
- The management door does not read the setting, so a wrong one does not stop it.
- The answer to `OPTIONS` is the same for every address. Otherwise it would tell what the management door has.
- A page may also read the name of a file, its tag and when to try again, which a browser hides unless it is told.
- **An enum that Symfony configures by itself counts as excluded, and its setting is then read as empty.** That closed the management door when two services came to share the setting `DOOR`, and a test of the doors saw it.
