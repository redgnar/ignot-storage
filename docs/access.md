# Who sees what

An access profile says which objects can be reached and what is seen of them. An access token stands for a profile and for the person who
reads, and an application gets one before that person does.

**Everything that shows a type, an object or a file needs a token**, at both [doors](architecture.md#two-doors). Writing needs none: only applications write, at the management door,
and decide themselves what each of their users may change. Read an object with a profile without a filter before writing it back.

**Masking does not work yet, so a profile opens only the types of which it shows every field.** A type with a field that is `mask` or `hide`, or whose classification has no rule, is refused
with `403` on every way of reading. Such a profile can be saved, but not used for that type.

Profiles and tokens are set up at the management door only.

## Profiles

`PUT /profiles/{name}` creates a profile, or replaces it as a whole. The name is written like that of a type.

```json
{
  "description": "Looks after the contracts of one unit.",
  "parameters": ["unit"],
  "types": {
    "contract": {
      "filter": "unit == given.unit and status != 'draft'",
      "classifications": {"internal": "show"}
    },
    "counterparty": {
      "classifications": {"internal": "show", "pii": "mask"},
      "fields": {"name": "show", "born_on": "hide", "phones.note": "hide"}
    }
  }
}
```

- **What is not named is not there.** A type without a rule does not exist for the profile, and a field whose classification has no rule is hidden.
- **`types`** has at least one type, and every one of them has to be defined already.
- **`filter`** is a [filter as in a list](reading-objects.md#filters). Without one, the rule is about every object of the type.
- **`parameters`** are the values a profile leaves open. A filter writes them as `given.unit`, only in the place of a value: compared with a field, or in the list after
  `in`. The list of objects does not know `given`. Every parameter has to be used by a filter.
- **`classifications`** says what is seen of the fields that have them. One that no field has yet is accepted.
- **`fields`** says it for one field where that differs from its classification. A field of a structure or of a list of structures is written
  `phones.note`, and a list of simple values by its name.
- **A structure or a list of structures has a classification of its own, and the stricter of the two holds**: of `phones.note` nobody sees more than of `phones`. To show a part of it,
  name the whole in `fields` first. A rule that shows more of a field than of the whole it is in has no effect, so it is refused.
- **A key that is there twice is refused**, because only the last one would count.

| Word | What is seen of a field |
|---|---|
| `show` | the value |
| `mask` | that there is one, and a part of it at most |
| `hide` | nothing, not even that there is such a field |

`201` with a `Location` answers a new profile, and `204` one that existed. A refusal is `422` and has a finding at the pointer of each wrong entry. A document has at most 256 KiB.

- `GET /profiles/{name}` answers with the document as it can be sent back. What says nothing, such as an empty list of parameters, is left out.
- `GET /profiles` lists names and descriptions, with `limit` and `cursor` as in every list.
- **`DELETE /profiles/{name}` ends every token of the profile.**

## Access tokens

`POST /access-tokens` issues a token:

```json
{
  "profile": "unit_worker",
  "values": {"unit": "0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11"},
  "actor": "u-17",
  "valid_for": 900
}
```

The answer is `201`, and the only place where the token can be read:

```
{"token": "3q2-7wAB…", "ends_at": "2026-12-31T12:15:00Z"}
```

- **Whoever holds the token has what it stands for**, and can change none of it. Send it as `Authorization: Bearer …`, and never write it to a log or into an address.
- **`values`** gives every parameter of the profile a value that the fields it is compared with can have. One that is missing, unknown or does not fit is a finding.
- **`actor`** says who reads: 1 to 200 printable ASCII characters. The store does not check it.
- **`valid_for`** is a number of seconds: 900 unless it is given, and 86400 at most.
- The store keeps only a hash of the token.

### For one file

`only` narrows a token down to one file: the type and the id of an object, and the field that names the file. Here, `scan` is such a field:

```json
{
  "profile": "unit_worker",
  "values": {"unit": "0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11"},
  "actor": "u-17",
  "only": {"type": "contract", "id": "0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b12", "file": "scan"}
}
```

- It is valid for 60 seconds unless `valid_for` says otherwise, and for 300 at most.
- The type has to be one of the profile. Whether the object exists is not checked.
- A file in a list cannot be named, because its field holds several.
- **It opens the file that is in that field now, and nothing else**: any other file is `404`, and every other request `403`.
- **Only such a token is also taken from an address**: `/files/contract/0195…?access_token=…`. Any other one there is refused, and so is a token in both places.

### Ending one early

`DELETE /access-tokens` with the token in `Authorization: Bearer …` ends it. The answer is `204` also when it had ended or never existed, so the request can be repeated.

## What a token opens

- **What the profile does not reach was never there.** An object outside the filter gets the same `404` as an id nobody has used, a type without a rule the same as a name nobody has defined.
- **The filter is a part of every query**, beside the one a request may bring. So pages, cursors and limits count only what can be seen, and no filter or cursor of a request reaches further.
- **A profile is read with every request**: a change of it counts at once, for tokens issued before too.

| Way | With a filter on the type |
|---|---|
| an object, a list | only objects that meet it |
| an opened reference | one that does not meet it stays its id |
| dependent objects, referrers | only those that meet it, and only of types with a rule |
| revisions, audit, files | those of objects that meet it as they are now, whatever they held before. Nothing of a deleted object |
| `/changes` | `403`: it names every object of a type |

- **Without a filter**, a deleted object is `410`, and its revisions, its audit and its files can still be read.
- **A type without a rule is missing from `GET /types`.** A reference to it is its id and cannot be opened: the braces of a `select` are then passed over, whatever is in them. In a definition such a field has no `to`.
- `GET /types` also names a type that the profile shows only in part, which `GET /types/{name}` refuses.
- **A refused deletion names everything that is in the way.** Only trusted applications delete, at the management door and without a profile. What they pass on to their users is up to them.

### When it is refused

| Status | What helps |
|---|---|
| 401 | **another token.** There was none, or it is unknown, malformed, has ended or was withdrawn. Or its profile was changed since, and asks for a value the token has not, or for one that no longer fits. The answer never says which |
| 403 | **another profile, or a change of it.** The type is not shown whole, or the filter does not fit the type any more; the changes are asked for with a filter; or the token is for one file |
| 404 | nothing: for this profile it is not there |

A stored profile or token that cannot be understood opens nothing either: it is `500`, with a line in the log.

**No answer may be kept by anything that several people share**, and each says so with `Cache-Control: private`. The `ETag` of a file is compared only after the token was accepted.
