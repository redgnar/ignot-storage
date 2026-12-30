# Defining a type

`POST /types` with one JSON document. Sent again unchanged, it gets the same answer, so a request
that failed on the way can simply be repeated. A type cannot be changed yet: a different definition
under the name of an existing type is refused with `409`.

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

`versioned` and `audited` cannot be switched on later, because a type cannot be changed yet.

## Every field

| Member | | Meaning |
|---|---|---|
| `name` | mandatory | a lowercase letter, then lowercase letters, digits and underscores; unique in the type |
| `kind` | mandatory | see below |
| `classification` | mandatory | a word of your own, written like a name; access rules refer to it |
| `description` | mandatory | what somebody searching for a type needs to know |
| `required` | default `false` | every object has to carry a value |
| `filterable` | default `false` | the field is indexed, and lists can be filtered and sorted by it; a `structure` has its filterable fields inside |

A definition has at most 512 KiB; a larger one is refused with `413`. At most 100 fields, 32 of them filterable. Filterable texts, counted by `max_length`, and filterable
choices, counted as 64, can have 1500 characters together.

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
| `structure` | `fields`, written like those of the type | the fields inside it |

`min` and `max` are optional, written like a value of the field, and belong to the range: positive integers
have `"min": 1`. A required text can still be empty, unless it has `"min_length": 1`.

## Structures

A structure is for **the one thing an object has**, such as the address of an invoice. It has a table of its own, one row for
each object.

- It holds every kind of field but another structure. A type has at most 10 structures.
- The limits on fields and on filterable ones hold for each structure by itself, and so do the names.
- **A required structure needs a value in at least one of its fields.** A required field inside an optional structure is
  needed only when the structure has some value.
- What an object has many of, each with a life of its own, is a type of its own.

## Refusals

A refused definition comes back with a list of findings. Each has a JSON Pointer to what is wrong,
a code and a message.

The shape of the whole document is judged first, and everything wrong with it is reported at once.
Rules between members, such as a name used twice, are judged once the shape is right.
