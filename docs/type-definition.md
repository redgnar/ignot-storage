# Defining a type

`POST /types` with one JSON document. Sent again unchanged, it gets the same answer, so a request
that failed on the way can simply be repeated. A different definition under the name of an existing type is refused with `409`:
that is a [change](#changing-a-type), sent to `PUT /types/{name}`.

Before defining a type, look for one that exists: `GET /types?search=invoice customer` finds those
whose name or description contains every word. It needs an [access token](access.md) and finds only the types its profile names, so a type
no profile names yet is found by nobody.

```json
{
  "name": "customer",
  "description": "A person or a company we sell to.",
  "fields": [
    {
      "name": "email",
      "kind": "text",
      "max_length": 200,
      "classification": "pii",
      "description": "Where to send the invoice.",
      "required": true,
      "filterable": true
    },
    {
      "name": "credit_limit",
      "kind": "decimal",
      "precision": 10,
      "scale": 2,
      "classification": "internal",
      "description": "The highest unpaid total we accept, in euro."
    },
    {
      "name": "status",
      "kind": "choice",
      "options": ["active", "blocked"],
      "classification": "public",
      "description": "Whether new orders are accepted."
    },
    {
      "name": "address",
      "kind": "structure",
      "classification": "pii",
      "description": "Where the customer has their seat.",
      "fields": [
        {
          "name": "city",
          "kind": "text",
          "max_length": 100,
          "classification": "pii",
          "description": "The city.",
          "required": true,
          "filterable": true
        },
        {
          "name": "street",
          "kind": "text",
          "max_length": 200,
          "classification": "pii",
          "description": "The street with the number of the house."
        }
      ]
    },
    {
      "name": "phones",
      "kind": "list",
      "max_items": 5,
      "classification": "pii",
      "description": "Where to call, the best one first.",
      "of": {
        "kind": "structure",
        "fields": [
          {
            "name": "number",
            "kind": "text",
            "max_length": 20,
            "classification": "pii",
            "description": "With the code of the country.",
            "required": true
          },
          {
            "name": "note",
            "kind": "text",
            "max_length": 100,
            "classification": "internal",
            "description": "When to call there, or whom to ask for."
          }
        ]
      }
    },
    {
      "name": "tags",
      "kind": "list",
      "classification": "internal",
      "description": "Our own words for the customer.",
      "of": {"kind": "text", "max_length": 30}
    }
  ]
}
```

## The type

| Member | | Meaning |
|---|---|---|
| `name` | mandatory | written like the name of a field |
| `description` | mandatory | what somebody searching for a type needs to know |
| `fields` | mandatory | 1 to 100 of them, see below |
| `versioned` | default `false` | [revisions](writing-objects.md#revisions) of its objects are kept |
| `audited` | default `false` | it is kept [who changed which fields](reading-objects.md#audit) of its objects |
| `erasable` | default `false` | its objects can be [erased](writing-objects.md#deleting), revisions included |
| `lookups` | default none | up to 8 [lists that stay fast](#lookups) |
| `unique` | default none | up to 8 sets of fields [no two objects share](#unique-values) |

What can be changed later is said [below](#changing-a-type).

## Every field

| Member | | Meaning |
|---|---|---|
| `name` | mandatory | a lowercase letter, then lowercase letters, digits and underscores, 24 characters at most; unique in the type |
| `kind` | mandatory | see below |
| `classification` | mandatory | a word of your own, written like a name; access rules refer to it |
| `description` | mandatory | what somebody searching for a type needs to know |
| `required` | default `false` | every object has to carry a value |
| `filterable` | default `false` | the field is indexed, and objects can be filtered and sorted by it, in a `list` only filtered; a `structure` and a `list` have theirs inside |
| `searchable` | default `false`, only for a `text` of at most 255 characters | objects can be found [by a part of it](#searchable-texts) |

A definition has at most 512 KiB; a larger one is refused with `413`. At most 100 fields, 32 of them filterable and 32 searchable. Filterable texts, counted by `max_length`, and filterable
choices, counted as 64, and references, counted as 36, can have 1500 characters together.

Names of the store's own columns, names the databases keep for themselves and words of the filter
language are reserved. The refusal says so.
The name of the type cannot contain a version, such as `_v1`, because the names of its tables do.

## Kinds

| Kind | Options | Can be filterable |
|---|---|---|
| `text` | `max_length`, in characters; without it, the highest one allowed; `min_length`, default 0 | up to 255 characters |
| `integer` | `min`, `max` | yes |
| `decimal` | `precision`, significant digits in total, at most 15; `scale`, digits after the point; `min`, `max` | yes |
| `date` | `min`, `max` | yes |
| `datetime` | `min`, `max` | yes |
| `boolean` | | yes |
| `choice` | `options`, up to 200 different texts of up to 64 characters | yes |
| `external_address` | | no |
| `reference` | `to`, the name of the type it points at; `on_delete`, see [below](#what-a-deletion-does) | always |
| `file` | `media_types`, 1 to 20 full names in lowercase, such as `image/png`; without it, every type is allowed; `max_size`, in bytes, at most 67108864 (64 MiB), which is also the default; see [below](#files) | no |
| `structure` | `fields`, written like those of the type | the fields inside it |
| `list` | `of`, what an entry is; `max_items`, up to 1000, which is also the default | what an entry holds |

`min` and `max` are optional, written like a value of the field, and belong to the range: positive integers
have `"min": 1`. A required text can still be empty, unless it has `"min_length": 1`.

## Structures

A structure is for **the one thing an object has**, such as the address of an invoice. It has a table of its own, one row for
each object.

- It holds every kind of field but a structure or a list. A type has at most 10 structures and lists together.
- The limits on fields, on filterable and on searchable ones hold for each structure by itself, and so do the names.
- **A required structure needs a value in at least one of its fields.** A required field inside an optional structure is
  needed only when the structure has some value.

## Lists

A list is for **what an object has several of and what is written together with it**, such as the items of an order. It has a table of its
own, one row for each entry.

- `of` is a structure or one of the simple kinds, written without `name`, `classification`, `description` and `required`. It shares the first
  three with the list, and every entry has a value.
- **The order is kept.** An empty list is the same as none, so a required list has an entry.
- **What has a life of its own is a type of its own**, such as the orders of a customer. So is what there are more than 1000 of.

## References

A reference points at one object of another type, such as the customer of an order: `{"name": "customer", "kind": "reference", "to": "customer", …}`.

- **The type in `to` has to exist**, or be the one that is being defined. Two types that point at each other are defined without one of the references, which is added afterwards.
- It can stand in a structure and in a list, and be the whole entry of a list: `"of": {"kind": "reference", "to": "product"}`.
- **It is always filterable**, and counts among the 32 fields that are.
- What points at an object is found with a filter: `GET /objects/order?filter=customer == '0195…'`.
- **When something has several of what has a life of its own, let those point at it.** The addresses of a customer are objects of a type `customer_address`
  with a reference `customer`.

### What a deletion does

`on_delete` says what happens to an object when the one it points at is deleted:

| `on_delete` | Then |
|---|---|
| `refuse`, the default | the other object cannot be deleted |
| `clear` | this one loses the reference. Not for a required field, nor where a required structure or list could be left empty |
| `cascade` | this one is deleted too. It always has an owner, so the field is `required`, it stands in the type itself, and a type has one such field at most |

A type whose objects are deleted with those of an `erasable` type has to be `erasable` too.
Its name must not be `id` or the name of a field of the other type, because that is where [a read](reading-objects.md#what-to-show) shows them.

## Files

A file field holds the id of a file that was [uploaded](writing-objects.md#files) for it:
`{"name": "scan", "kind": "file", "media_types": ["application/pdf"], "max_size": 10000000, …}`.

- It can stand in a structure and in a list, and be the whole entry of a list: `"of": {"kind": "file"}`.
- **`media_types` helps against mistakes, and is no protection.** For many formats the store has to believe what the caller says.
- What somebody searches files by, such as a date or a number, belongs in a field beside the file.

## Lookups

A filter on one field, or the order of one, stays fast however many objects there are. A list that needs **several fields at once** can get slower with every object, unless the type says that it is needed:

```json
"lookups": [
  {"equal": ["unit", "status"], "sort": "ends_on"}
]
```

This keeps the active contracts of a unit in the order of their end fast: `GET /objects/contract?filter=unit == '0195…' and status == 'active'&sort=ends_on`.

- `equal` has 1 to 3 fields that are compared with one value each, `sort` the field of the order. Without `sort` it is the order of the ids, and `equal` needs two fields.
- **The same lookup serves the other direction** (`sort=-ends_on`), **a range of the last field** (`ends_on < '2031-01-01'`), and a list that uses only its first fields.
  So put first what most lists compare.
- **It changes the speed and nothing else.** Every filter and order is allowed without it too, and no request names it.
- The fields are `filterable` ones of the type itself, not of a `structure` or a `list`. Counted as for `filterable`, they can have 650 characters together.
- Each lookup takes space and makes every write a little slower, so name the lists somebody waits for.

They can be changed without sending the rest of the definition:

```http
PUT /types/contract/lookups
Content-Type: application/json

{"lookups": [{"equal": ["unit", "status"], "sort": "ends_on"}]}
```

- **Send all of them.** One that is left out goes, and an empty list removes every one.
- `204` answers when they can be used. That takes longer the more objects there are: seconds for a million. **Sending the same again is always safe**, and finishes what was interrupted.
- `503` says that somebody is changing a type at the moment, maybe still this one. Send it again later.
- [`app:diagnose`](architecture.md#what-to-do-about-it) says which lookups the lists of a store need, and which nobody uses.
- The version of the type stays, because no object is read or written differently. Defining the type again with the lookups it had before is `409`.

## Unique values

```json
"unique": [["number"], ["unit", "file_number"]]
```

No two contracts have the same `number`, and none of a unit has the `file_number` of another one of it. **The database itself watches over it**, so two programs that write at the same moment cannot both have a value.

- Each entry has 1 to 3 `filterable` fields of the type itself, not of a `structure` or a `list`. Counted as for `filterable`, they can have 650 characters together.
- **An object without a value in one of the fields is not compared.** Any number of contracts can have no `number`.
- **Values are compared exactly**, as in a filter: `A-1`, `a-1` and `A-1` with a space after it are three numbers.
- A write that takes a value of another object [is refused](writing-objects.md#unique-values).
- **It can be added to a type that has objects**, [in place](#changing-a-type). When some of them share a value, the answer is `409` and nothing is changed. Each finding `definition.values_shared` is one value, with how many objects have it and the first 10 of them in `ids`. At most 10 values are named.
- **While it is added or taken away, a write can already or still be refused because of it.** The finding says so. When the change broke off, it stays like that until the change, or the former definition, is sent again.

## Searchable texts

```json
{"name": "title", "kind": "text", "max_length": 80, "searchable": true, "classification": "public", "description": "What it is about."}
```

Objects can be found [by a part of the text](reading-objects.md#a-part-of-a-text), whatever its case and its accents: `title contains 'lodz'`.

- It needs a `max_length` of at most 255. It can be a field of a `structure`, one of a `list` of structures, or the text in the `of` of a list.
- **It has nothing to do with `filterable`.** A field can be one, the other or both, and only a `filterable` one is compared with whole values and sorted by.
- **The text is kept a second time**, without its case and accents. There is no index, so a search reads the texts of all objects that the rest of the filter leaves.
- **It can be switched on and off** [in place](#changing-a-type). `204` answers when the texts of all objects can be found.
- **Update all servers of the store before the first type uses it.** An older one does not know the second column and writes none.

## Changing a type

```http
PUT /types/customer
Content-Type: application/json

{"name": "customer", "description": "…", "fields": […]}
```

**Send the whole definition**, as `GET /types/customer` shows it, with what is different. The store finds the differences itself. `204` answers when objects can be written by the new one.

| Change | How |
|---|---|
| a new field, structure or list that is not required, also a new field inside one | in place |
| wider limits: a longer text, a new option, a lower `min`, a higher `max`, more items, larger files, more media types | in place |
| `required` taken away | in place |
| `filterable` switched on or off | in place |
| `searchable` switched on or off | in place |
| another description | in place |
| another classification | in place |
| another order of fields, options or media types | in place |
| other [lookups](#lookups) | in place |
| other [`unique`](#unique-values) fields, when no objects share a value in them | in place |
| a new field that is required | needs a migration |
| a field that goes, or gets another name | needs a migration |
| another `kind` | needs a migration |
| `required` added | needs a migration |
| narrower limits, an option that goes included | needs a migration |
| another `precision` or `scale` | needs a migration |
| another `to` of a reference | needs a migration |
| another `on_delete` | needs a migration |
| `versioned`, `audited` or `erasable` switched | needs a migration |

- **One difference that needs a migration refuses all of them.** Nothing is changed, and the answer is `409` with a finding at each, of the code `definition.needs_migration`. What to send then is in [Migrating a type](#migrating-a-type).
- **What was written before has no value in a new field**, and shows `null`, or `[]` for a list. So do its revisions.
- **A text without a `max_length`, or with one too long to be filtered by, needs a shorter one first**, so it cannot become `filterable` in place.
- **The answer is `204`, or `200` with the [access profiles](access.md#when-a-type-changes) that do not fit the type any more or show more of it.** The change is made in both cases.
  What a profile begins to show is said only by this first answer. Sending the same again does not repeat it, so when the answer got lost, look at the profiles.
- **To see what a change does before it is made**, or to change several types at once, send them to [`/definitions/plan`](definitions.md#what-would-change).
- **A definition replaces the whole one.** Who sends a copy from before somebody else's change undoes that change, or is refused when that needs a migration. Read the type first, and send `Expected-Version: 1.3`, the `version` you have read.
- **`Expected-Version` refuses a change that was made for another version**, with `412`. Read the type again and decide. `PUT /types/{name}/lookups` and `POST /types/{name}/migrations` take it too, the last one also for a dry run. Lookups do not change the version, so two changes of them alone are not told apart. A definition or lookups that are there already are a success, whatever was expected.
- Each change is a minor version, such as `1.1` after `1.0`. Other lookups alone are none. A revision is always read by the definition it was written with.
- **It takes longer the more objects there are** when a field becomes `filterable` or `searchable`, fields become `unique`, a structure is added, or a text gets longer that is `filterable`. Objects are read and written meanwhile, by the former definition until the end.
- **Sending the same again is always safe**, and finishes what was interrupted. `503` says that somebody is changing a type at the moment, or that something long is running on its objects. Send it again later.

## Migrating a type

```http
POST /types/counterparty/migrations
Content-Type: application/json
```

```json
{
  "definition": {
    "name": "counterparty",
    "description": "A counterparty of a contract.",
    "fields": [
      {"name": "phone_number", "kind": "text", "classification": "pii", "description": "The number to call."},
      {"name": "full_name", "kind": "text", "classification": "pii", "description": "The name on the contract."},
      {"name": "size", "kind": "integer", "classification": "public", "description": "How many people work there."}
    ]
  },
  "steps": [
    {"rename": {"from": "phone", "to": "phone_number"}},
    {"set": {"field": "full_name", "value": "old.first_name ~ ' ' ~ old.last_name"}},
    {"remove": {"field": "first_name"}},
    {"remove": {"field": "last_name"}},
    {"cast": {"field": "size", "on_error": "null"}},
    {"remove": {"field": "legacy_code"}}
  ],
  "dry_run": true
}
```

**Send it with `"dry_run": true` first.** That changes nothing and says [what would become of the objects](#what-a-dry-run-says). Without it, or with `false`, a [job](#the-job) is made that changes all of them.

The new definition is sent as a whole. The steps say what becomes of the values that are there. Their order means nothing: every step reads the objects as they were.

| Step | What it does |
|---|---|
| `rename` | A field gets another name, in the same place: in the object, in the same structure or in the same list. |
| `move` | A field changes its place between the object and its structures, or between two structures. Its name can change too. No field comes into a list or leaves one, because every entry has its own values. |
| `cast` | A field keeps its values where they fit the new definition, and gets them as another kind when it has one. `field` is its new name. `on_error` says what happens to a value that does not fit: with `reject`, which is the default, the object does not pass; with `null` the field is left empty. |
| `set` | A field gets a [computed value](#computed-values). |
| `remove` | A field goes, with its values. A structure or a list goes as a whole. |

A field of a structure or a list is written with a dot, such as `address.city`.

### Which difference takes which step

| Difference | Step |
|---|---|
| a field that goes | `remove`, or `rename` or `move` to where its values go. A structure whose fields were moved out needs its own `remove` |
| a new field that is required | `set`, or `rename` or `move` from another one. A new list or file cannot be required, because no step gives it a value |
| a new structure that is required, or that a step gives something to | each required field in it needs a value |
| another kind | `cast`, when the [kind can become the other](#kinds-that-become-others). If not, give the field another name, compute it with `set`, and `remove` the former one |
| `required` added, narrower limits, options or media types that go | `cast` or `set`. For an object without a value, or one with a removed option, only `set` can give another one. An object without a structure that becomes required gets one from a `set` into a field of it |
| another `precision` or `scale` | `cast`, or `set` with `round` |
| another `on_delete` | `cast` or `set` |
| another `to` of a reference | refused. Add a field for the other type |
| `versioned` or `audited` switched off | refused, because the history would be lost |
| `versioned` or `audited` switched on, `erasable` switched | none. The definition says it |
| everything that is possible in place | none. `set` can give a value to a new field that is not required |

- **Every difference needs its step, and a step without a difference is refused.** So no field is lost through a forgotten line. A field that stays the same is copied.
- **`on_error` can be `null` only for a field that is not required**, and never for a file. When one entry of a list of values does not fit, the whole list is left out. A list of structures is left out only when it has too many entries, because the fields in them have steps of their own.
- **A value that means something else afterwards needs a field with a new name.** `price` divided by 100 under the same name is taken for the old one by whoever read it before: the revision has not changed, so nothing refuses the old content when it is sent back. As `price_in_euro` it is unknown to them.
- **What only refers to a field by its name is not changed by a `rename`**: `lookups` and `unique` are part of the new definition and name the new one there.

### Kinds that become others

| From | To | How |
|---|---|---|
| `text` | `integer` | `12` or `-12.00`. Not `+12`, `007`, `1e3` or ` 12` |
| `text` | `decimal` | `12.5`, up to 15 digits and as many decimal places as the field has. Not `12,5` |
| `text` | `date` | `2026-12-31` |
| `text` | `datetime` | `2026-12-31T10:00:00+01:00`, always with its zone, and kept in UTC |
| `text` | `boolean` | `true` or `false` |
| `text` | `choice` | one of the options, letter for letter |
| `integer` | `text`, `decimal` | |
| `decimal` | `text` | with all its decimal places, such as `2.50` |
| `decimal` | `integer` | only without a fraction |
| `date` | `text`, `datetime` | midnight in UTC |
| `datetime` | `text`, `date` | the day in UTC |
| `boolean` | `text` | `true` or `false` |
| `choice` | `text` | |
| one value | a list of the same kind | a list of one entry |

The entries of a list become another kind in the same way.

### Computed values

The `value` of `set` is an expression over the former values of the same object. **Whoever sees the field sees the result**, also when a field it is computed from is hidden from them:

```
old.first_name ~ ' ' ~ (old.last_name ?? '')
old.net * 1.23
old.closed_on != null ? 'closed' : 'open'
```

| Part | |
|---|---|
| `old.title`, `old.address.city` | a field of the former definition, with one value. For a field of a list, a field of the same entry: `old.items.price` |
| `'text'`, `12.5`, `true`, `null` | values |
| `~` | joins texts, and writes anything else as `cast` does |
| `+` `-` `*` `/` | with numbers, kept to 15 digits |
| `==` `!=` | two of one kind, or anything with `null` |
| `<` `<=` `>` `>=` | numbers, dates and moments |
| `and` `or` `not` | conditions |
| `… ? … : …` | one of two values of the same kind |
| `??` | the second one when the first is not there |
| `length(text)` | in characters |
| `lower(text)`, `upper(text)`, `trim(text)` | |
| `number(text)` | read as by `cast` |
| `replace(text, what, by)` | every place, letter for letter |
| `round(number, places)` | halves away from zero |
| `substring(text, start, length)` | counted from 0 |

- **Nothing comes of nothing**: a part without a value makes the whole one empty. Only `??`, `== null` and `!= null` see that it is missing, and `and` and `or` when the other side decides alone.
- **It is checked before any object is read**: an unknown field, a wrong kind or a missing argument is a finding at the step.
- **It has a limited size**: 1000 characters, 100 parts, 20 inside each other. All that is computed for one object can go through 40 MB of text.
- **What cannot be computed**, such as a division by zero, is a finding of that object with the code `migration.not_computed`.
- **An object can get at most as large as one that is written**, 4 MiB. A larger one does not pass, with the code `object.too_large`.
- **It makes no structure** for an object that had none, unless everything in the structure is computed or the structure is required.

### What a dry run says

```json
{
  "looked_at": 10000,
  "more": true,
  "passed": 9998,
  "failed": 2,
  "emptied": [{"field": "size", "objects": 31}],
  "findings": [{"field": "phone_number", "code": "object.value_not_valid", "objects": 2}],
  "failed_objects": [
    {
      "id": "0195c1a2-7b3e-7f10-9c44-000000000001",
      "errors": [{"pointer": "/phone_number", "code": "object.value_not_valid", "message": "The text has more than 20 characters."}]
    }
  ]
}
```

- **It changes nothing.** It makes the steps with the first objects by their ids and holds each to the new definition, as a write would.
- **It looks at 10 000 objects at most, and stops after 10 seconds**, so that nobody else waits for it. `more` says that there are others it did not look at.
- **`emptied` counts the objects that pass with a field left empty although there was a value**: one that did not fit and a step said `"on_error": "null"`, or one it is computed from, such as the last name in `old.first_name ~ old.last_name` when there is no first name. `findings` counts the objects with each finding, the most frequent first.
- **It does not compare the objects with each other.** That several of them would share a [unique](#unique-values) value is found by the migration itself, at the end of the copying.
- **The first 20 objects that do not pass are named**, each with its first 10 findings. Their pointers lead into the new document of the object.
- **A reference that is new has to lead to an object**, and a file has to be within narrower limits. Nothing is locked, so an answer can be old by the time it is read.
- **`profiles` names the [access profiles](access.md#when-a-type-changes)** that would not fit the new definition, or would show more of the type. They stop nothing. `GET …/migrations/{id}` names them too.
- **It reads every object without an access profile**, because it answers only on the management door. No finding repeats a value, but it names objects and says which field is wrong.

### The job

The answer is `202`, with the `id` of the migration and its address in `Location`. The work is done by a command that whoever runs the store [has to start](architecture.md#migrating-a-type).

| Request | What it does |
|---|---|
| `GET /types/counterparty/migrations` | all migrations of the type, the newest first |
| `GET /types/counterparty/migrations/{id}` | how far one is |
| `GET /types/counterparty/migrations/{id}/failed_objects` | the objects that do not pass, by their ids, with `limit` and `cursor`. It takes an [access token](access.md), and is `404` for one whose profile does not show the whole type |
| `DELETE /types/counterparty/migrations/{id}` | abandons it. The type stays as it was |

```json
{
  "id": "0197b3c0-5d1e-7a42-8f0b-3c5d7e9f1a2b",
  "state": "copying",
  "from": "1.4",
  "to": "2.0",
  "created_at": "2026-12-31T10:00:00Z",
  "ended_at": null,
  "objects": 1500000,
  "copied": 420000,
  "failed": 0,
  "emptied": [{"field": "size", "objects": 31}],
  "obstacle": null
}
```

| `state` | What it means |
|---|---|
| `waiting` | nobody has begun |
| `copying` | every object is written again by the new definition |
| `completing` | the indexes are built |
| `blocked` | it cannot go on, and `obstacle` says why. It can only be abandoned |
| `switched` | the type has the new definition |
| `abandoned` | the type has kept the former one |

- **From the `202` until the end nobody writes objects of the type.** A write, a deletion, a restoration, an upload, another change of the type and another migration are refused with `409` and the id of the migration. So is the deletion of an object of another type
  that would delete or change one of these. Reading goes on all the time, by the former definition until the switch.
- **An object that does not pass stops only the switch.** All others are copied, and the migration is `blocked` when that is done. Look at the failed objects, abandon it, correct the objects or the steps, and start again.
- **Objects that would share a [unique](#unique-values) value do not pass either**, none of them, and each finding `object.value_taken` names another one with the same value. They are looked for when all objects are copied, so one that fails for another reason is not compared yet.
- **In any other state `obstacle` says why the last run got no further.** The next one tries it again. When the same is said for long, somebody has to look into it, or abandon the migration.
- **`blocked` has other reasons too**: another type was changed so that the new definition does not fit it any more, or an object was deleted that a computed reference would point at.
- **`emptied` says what is lost**, as in a dry run, and is counted while objects are copied. Look at it before the switch, or in the dry run, because afterwards there is no way back but another migration.
- **It changes the content of an object and nothing else about it.** Its revision, who wrote it and when stay, and nothing new is in `/changes`. Whoever keeps copies has to [compare the `version` of the type](connecting.md#a-service-that-keeps-a-copy).
- **Older revisions stay as they were written**, and are shown by the definition of their time. One that does not fit the new definition cannot be restored: the answer names every finding, and the way out is to read it, to change what is named, and to write it, [with `restore=true`](writing-objects.md#writing-a-deleted-object-again) when the object is deleted.
  A deleted object has no such way out: one that was deleted before a field gets another name cannot be brought back afterwards. Restore first what may still be needed.
- **What the migration made of an object can be restored too.** The first change afterwards keeps it beside the newest revision, under the same number: [`content=migrated`](reading-objects.md#revisions).
- **A list goes on across the switch** in the order of the ids. A `cursor` in the order of a field is refused with `400`, because the field can have other values.
- **`versioned` switched on begins with the present content** of each object as its first revision. `audited` begins with the first change after the switch.
- **A file keeps its id** when its field gets another name or place. The files of a field that goes can be neither named nor downloaded after the switch, and are deleted 7 days later. In a `versioned` type they stay, because older revisions name them.

## Refusals

A refused definition comes back with a list of findings. Each has a JSON Pointer to what is wrong,
a code and a message.

The shape of the whole document is judged first, and everything wrong with it is reported at once.
Rules between members, such as a name used twice, are judged once the shape is right.
