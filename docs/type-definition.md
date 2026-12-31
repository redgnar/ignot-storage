# Defining a type

`POST /types` with one JSON document. Sent again unchanged, it gets the same answer, so a request
that failed on the way can simply be repeated. A different definition under the name of an existing type is refused with `409`:
that is a [change](#changing-a-type), sent to `PUT /types/{name}`.

Before defining a type, look for one that exists: `GET /types?search=invoice customer` finds those
whose name or description contains every word.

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

What can be changed later is said [below](#changing-a-type).

## Every field

| Member | | Meaning |
|---|---|---|
| `name` | mandatory | a lowercase letter, then lowercase letters, digits and underscores; unique in the type |
| `kind` | mandatory | see below |
| `classification` | mandatory | a word of your own, written like a name; access rules refer to it |
| `description` | mandatory | what somebody searching for a type needs to know |
| `required` | default `false` | every object has to carry a value |
| `filterable` | default `false` | the field is indexed, and objects can be filtered and sorted by it, in a `list` only filtered; a `structure` and a `list` have theirs inside |

A definition has at most 512 KiB; a larger one is refused with `413`. At most 100 fields, 32 of them filterable. Filterable texts, counted by `max_length`, and filterable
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
- The limits on fields and on filterable ones hold for each structure by itself, and so do the names.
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
- The version of the type stays, because no object is read or written differently. Defining the type again with the lookups it had before is `409`.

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
| another description | in place |
| another classification | in place |
| another order of fields, options or media types | in place |
| other [lookups](#lookups) | in place |
| a new field that is required | needs a migration |
| a field that goes, or gets another name | needs a migration |
| another `kind` | needs a migration |
| `required` added | needs a migration |
| narrower limits, an option that goes included | needs a migration |
| another `precision` or `scale` | needs a migration |
| another `to` of a reference | needs a migration |
| another `on_delete` | needs a migration |
| `versioned`, `audited` or `erasable` switched | needs a migration |

- **One difference that needs a migration refuses all of them.** Nothing is changed, and the answer is `409` with a finding at each, of the code `definition.needs_migration`. There are no migrations yet.
- **What was written before has no value in a new field**, and shows `null`, or `[]` for a list. So do its revisions.
- **A text without a `max_length`, or with one too long to be filtered by, needs a shorter one first**, so it cannot become `filterable` in place.
- Each change is a minor version, such as `1.1` after `1.0`. Other lookups alone are none. A revision is always read by the definition it was written with.
- **It takes longer the more objects there are** when a field becomes `filterable`, a structure is added, or a text gets longer that is `filterable`. Objects are read and written meanwhile, by the former definition until the end.
- **Sending the same again is always safe**, and finishes what was interrupted. `503` says that somebody is changing a type at the moment, or that something long is running on its objects. Send it again later.

## Refusals

A refused definition comes back with a list of findings. Each has a JSON Pointer to what is wrong,
a code and a message.

The shape of the whole document is judged first, and everything wrong with it is reported at once.
Rules between members, such as a name used twice, are judged once the shape is right.
