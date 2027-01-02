# Who sees what

An access profile says which objects can be reached and what is seen of them. An access token stands for a profile and for the person who
reads, and an application gets one before that person does.

**Everything that shows a type, an object or a file needs a token**, at both [doors](architecture.md#two-doors). The exception is `GET /definitions`, which shows [every type and profile](definitions.md) at the management door. Writing needs none: only applications write, at the management door,
and decide themselves what each of their users may change. Before writing an object back, read it with a profile that shows everything of its type.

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
- **`filter`** is a [filter as in a list](reading-objects.md#filters), over the fields of this type alone and not of one it points at. Without one, the rule is about every object of the type.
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
| `write` | the value, and it [can be changed](#what-can-be-written) |
| `show` | the value |
| `mask` | that there is one, and [a part of it](#masked-fields) at most |
| `hide` | nothing, not even that there is such a field |

A structure or a list of which every field is hidden is hidden too.

`201` with a `Location` answers a new profile, and `204` one that existed. A refusal is `422` and has a finding at the pointer of each wrong entry. A document has at most 256 KiB.

- **The last `PUT` wins**, also over a restriction somebody else has just added. To prevent that, send `Expected-Revision: 4` with the `Object-Revision` that `GET` and `PUT` answer, and 0 when the profile is to be new. The answer is `412` when it is at another one.
- **`GET /profiles` says who changed each one last, and when**: `changed_by` is the [`Caller-Identity`](architecture.md#who-changed-a-definition) of that request.
- **The same profile sent again changes nothing** and is a success, whatever was expected. Only when a type was [migrated](#when-a-type-changes) in between is it a new revision, because it is then meant for the new version.
- A profile that was deleted and is created again starts at revision 1.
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
- **A profile that no longer fits one of its types gets no tokens**, whatever the token is for: the finding is at `/profile`.
- **`actor`** says who reads: 1 to 200 printable ASCII characters. Where applications have keys, it is the name of the key, or begins with it and a `/`, as `Caller-Identity` does.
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
- The type has to be one of the profile, and the profile has to show the field: one that it hides or masks is refused like one that is not there. Whether the object exists is not checked.
- A file in a list cannot be named, because its field holds several.
- **It opens the file that is in that field now, and nothing else**: any other file is `404`, and every other request `403`.
- **Only such a token is also taken from an address**: `/files/contract/0195…?access_token=…`. Any other one there is refused, and so is a token in both places.

### Ending one early

`DELETE /access-tokens` with the token in `Authorization: Bearer …` ends it. The answer is `204` also when it had ended or never existed, so the request can be repeated.

## What can be written

**Nothing, unless a rule says so.** Two things say it: the word `write` for a field, and `may` for what can be done with the objects.

```json
{
  "description": "Changes the drafts of one unit.",
  "parameters": ["unit"],
  "types": {
    "contract": {
      "filter": "unit == given.unit",
      "classifications": {"internal": "write"},
      "fields": {"number": "show"},
      "may": {
        "change": {"filter": "status == 'draft'"},
        "delete": {"filter": "status == 'draft'"}
      }
    }
  }
}
```

- **`may`** has `create`, `change` and `delete`. One that is missing is not allowed. `{}` allows it for every object the `filter` of the type lets through, and a `filter` of its own for fewer of them.
- **`write` also shows the field**, so nobody changes what they do not see. Of a field in a structure or a list, the stricter of the two holds here too.
- **What cannot be done is refused when the profile is saved**:
  - `write` without `create` or `change`;
  - `create` without `write` for every field that has to have a value;
  - `write` for a part of a structure without `write` for every part that has to have a value;
  - `write` for a list of structures without `write` for everything in it. Its entries are written together, and have no name by which the store could keep a part of one.
- **A change of the type can bring that about later.** Then reading goes on, and what cannot be done is not allowed any more. The [answer to the change](#when-a-type-changes) names the profile in `no_longer_writes`.
- **`GET /types/{name}` says what the token may do**: `"may": ["change", "delete"]` beside the definition, and `"writable": true` at a field. What the filters are is not said.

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
- `GET /types` also names a type with a rule that shows none of its fields, which every other way refuses with `403`.
- **The management door names what a profile hides.** There is no profile behind a deletion, a write, a restoring or a change of a type. So what they refuse, and what a restoring names as not restored, can say that a hidden object exists and give its id. Whoever guesses the value of a hidden field learns from a `unique` one whether it is taken. Only trusted applications use this door, and what they pass on to their users is up to them.

### Hidden fields

**For this profile the type has no such field.** Whoever names it in a `select`, a filter or an order gets the same refusal as for a name nobody has used.

- It is missing from every object, from revisions, and from the definition, with every lookup and every entry of `unique` it is in.
- **A hidden reference says nothing about the other side either**: the objects that have it are missing from the [referrers](reading-objects.md) of the object it points at, and from the dependent ones a `select` can add.
- The file of a hidden field is `404`.
- **The audit leaves its name out.** An entry stays when only hidden fields were changed, with an empty `fields`: the number of the revision has grown, and says as much. A structure or a list is named when anything in it was
  changed, also a field of it that is hidden.
- What is written in a description can be read, whatever it says about hidden fields.
- The filter of the profile may use hidden and masked fields. No answer and no refusal mentions that.

### Masked fields

The object says beside its content which values are not the real ones, with a JSON Pointer to each:

```
{"id": "0195…", "content": {"name": "Hill Bakery", "email": "….org", "born_on": "1980", "tax_number": null, "phones": [{"number": "…4567"}]},
 "masked": ["/email", "/born_on", "/tax_number", "/phones/0/number"]}
```

| Kind | What is left |
|---|---|
| a text of 8 characters or more | `…` and the last four |
| a date | the year, as a text |
| everything else, and a shorter text | `null` |

- **A field without a value is `null` too, and not in `masked`.** A mask says that there is a value. Hide the field where that is a secret already.
- **A mask on a structure or a list covers all of it**, also how many entries there are.
- **Four characters can say a lot**: of a text such as `Bay 1234` they are the half that matters. Hide what must not be guessed from its end.
- Characters are Unicode code points, so an accent that is written as a character of its own counts as one.
- `masked` also points into what a `select` opens, such as `/unit/name`. It is missing when nothing is masked.
- **A masked field can be named in a `select`, and nowhere else.** For a filter and an order it does not exist. What stands in braces after it is passed over, and its file is `404`. References that are masked are in no referrers.
- In the definition it has `"masked": true`, and is neither `filterable` nor `searchable`.
- **Never write back what was read with a mask**: it would be stored as the value. Read with a profile that shows everything first.

### When a type changes

- **A profile that does not fit the type any more closes it**: whoever reads with it gets `403` from every way to the type, until somebody corrects the profile. Its tokens stay, and work again then.
- **A rule holds for the fields it was saved for.** When a migration removes a field that `fields` or the `filter` names, or puts another one under its name, the type is closed until the profile is saved again, also when nothing in it has to be changed. A field that is
  added later under the old name does not open it either.
- **A reference through a closed type is missing** where the objects that point at another one are listed. A refusal there would tell that such a reference exists.
- **A new field, and one with another classification, is judged by its classification** like any other. So a profile can begin to show what nobody chose it for.
- **The answer to a change names the profiles it affects**, and refuses nothing for them. One that opened nothing of the type before is not named. So do a dry run and a migration:

```
{"profiles": [
  {"name": "reader", "findings": [{"pointer": "/types/contract/fields/note", "code": "profile.unknown_field", "message": "…"}], "shows_more": [], "no_longer_writes": []},
  {"name": "clerk", "findings": [{"pointer": "/types/contract/filter", "code": "profile.other_field", "message": "…"}], "shows_more": [], "no_longer_writes": []},
  {"name": "unit_worker", "findings": [], "shows_more": [{"field": "phone", "from": "mask", "to": "show", "message": "It was masked except for the end of its text, and is shown now."}], "no_longer_writes": []}
]}
```

- `findings` are the places in the profile that do not fit, and `shows_more` the fields it would show, or show more of, than before. One that becomes `write` is named there too. `no_longer_writes` says which part of `may` does not fit any more, while reading goes on.
  A mask leaves another part of a field of another kind: a date that becomes a text goes from `mask` to `mask`, and the `message` says that the end of the text is seen instead of the year.
- **What was written before a change is shown by the stricter rule of then and now.** A field of an older revision, its name in the audit and its file are shown only as far as its classification then and that of the field it has become allow, through every
  migration. A rule for a field counts for its former names too.
- **A field that is gone is shown only by a profile that hides and masks nothing of the type.** Nobody can say any more what it would be judged by.
- **A value computed from a hidden field into one that is shown, is shown.** `set` copies it, and the rules know the field it is in, not the ones it was made from. The profiles that show a new field are named, those that showed the field before are not.
- **A mask of another kind leaves `null`**: the year of a date that has become a text, together with the end of that text, would say too much.
- The filter of the profile is about the object as it is now, whatever its revisions have.

### When it is refused

| Status | What helps |
|---|---|
| 401 | **another token.** There was none, or it is unknown, malformed, has ended or was withdrawn. Or its profile was changed since, and asks for a value the token has not, or for one that no longer fits. The answer never says which, but [the log of the store](architecture.md#who-reads) does |
| 403 | **another profile, or a change of it.** The profile shows no field of the type, or its filter or a rule in `fields` does not fit the type any more; the changes are asked for with a filter; or the token is for one file |
| 404 | nothing: for this profile it is not there |

A stored profile or token that cannot be understood opens nothing either: it is `500`, with a line in the log.

**No answer may be kept by anything that several people share**, and each says so with `Cache-Control: private`. The `ETag` of a file is compared only after the token was accepted.
