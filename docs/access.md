# Who sees what

An access profile says which objects can be reached and what is seen of them. An access token stands for a profile and for the person who
reads, and an application gets one before that person does.

**Reading is not judged by tokens yet.** Profiles can be set up and tokens issued, but nothing asks for a token: whoever reaches the store
reads everything, at both [doors](architecture.md#two-doors). Until that changes, do not show the public door to anybody who may not see everything.

Everything here is answered at the management door only.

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

- **Whoever holds the token has what it stands for**, and can change none of it. Send it as `Authorization: Bearer …`, and never write it to a log.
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

### Ending one early

`DELETE /access-tokens` with the token in `Authorization: Bearer …` ends it. The answer is `204` also when it had ended or never existed, so the request can be repeated.
Never put a token into an address: those end up in logs.
