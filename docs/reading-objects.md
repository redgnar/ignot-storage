# Reading objects

How they are written: [`writing-objects.md`](writing-objects.md).

**Every request here needs an access token**, as `Authorization: Bearer …`, and shows only what its profile reaches: [`access.md`](access.md).

## One object

`GET /objects/{type}/{id}` answers with every field of the type, or with what [`select`](#what-to-show) names:

```json
{
  "id": "0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11",
  "revision": 2,
  "created": {"at": "2026-12-29T09:00:00Z", "by": "billing/anna"},
  "changed": {"at": "2026-12-30T14:20:05Z", "by": "billing/jan"},
  "content": {
    "email": "anna@example.com",
    "credit_limit": 1500.5,
    "status": "active",
    "address": {
      "city": "Lublin",
      "street": "Lipowa 1"
    },
    "phones": [
      {"number": "+48 81 000 00 00", "note": "Until 4 pm."},
      {"number": "+48 600 000 000"}
    ],
    "tags": ["wholesale"]
  }
}
```

- A field without a value is `null`, and a list without entries is `[]`. An entry of a list shows only the fields that have a value.
- **An object is shown as it was at one moment**, with its structures and lists, whatever is written meanwhile.
- Every moment is in UTC, whatever offset it was written with.
- **Send a `content` back only when it was read with a profile that shows everything of the type.** Otherwise what is [hidden](access.md#hidden-fields) gets lost, and a [mask](access.md#masked-fields) becomes the value.
- Such a `content` can be sent back with `PUT` as it is, unless its `null`s take a very large one over the limits of a document.

## A list

`GET /objects/{type}` answers with one page: `{"objects": […], "next": "…"}`. Every object looks like the one
above.

| Parameter | Meaning |
|---|---|
| `select` | [what to show](#what-to-show); without it, every field |
| `filter` | a condition the objects meet, see below; without it, every object |
| `sort` | `id`, or the name of a `filterable` field, such as `total` or `address.city`, ascending; `-` in front reverses it. By default `id` |
| `limit` | how many objects a page has, from 1 to 100; by default 50 |
| `cursor` | the `next` of the page before |

- **`next` is `null` on the last page.** Take it as it is: what is inside may change.
- **A cursor belongs to its order.** Repeat `sort` with it; `select` and `limit` may change, and `filter` should not. One in the order of a field ends with a [migration of the type](type-definition.md#the-job), and is refused with `400` then.
- Objects with the same value follow by their id, in the same direction.
- **Objects without a value come last**, in both directions.
- Texts are compared by their characters' codes, so `Z` comes before `a`, and `ą` after `z`.
- An object whose sorted value changes while the list is read may appear twice, or not at all.
- **A page whose lists are too long together is refused** with `400`: the entries of each list times the fields of an entry, 100 000 in
  all. Ask for fewer objects, or leave a list out with `select`. One object is always shown whole.
- **Leave large texts out with `select`**, or ask for fewer objects. A page is held in memory as a whole, and one of
  more than about 50 MB fails with `500`.

## What to show

```
select=number,customer{name},items{quantity,product{name}}
```

`select` names what to show, separated by commas and without spaces, for one object and for a list. Percent-encode it.

| Written | Shows |
|---|---|
| `number` | the field, a reference as its id |
| `*` | every field of the type. What is named beside it replaces that one: `*,customer{name}` |
| `address{city}`, `items{quantity}` | only these fields of a structure, or of each entry of a list |
| `customer{name}` | **the object a reference points at**: `"customer": {"id": "…", "name": "Anna"}`. Also in a structure and in a list |
| `scan{name,size}` | **what is known about a file**: `"scan": {"id": "…", "name": "contract.pdf", "size": 48211}`. There are `name`, `media_type`, `size` in bytes and `sha256`, and `*` for all of them |
| `customer_address{city}` | **the objects that depend on this one**, by the name of their type: those with an [`on_delete` of `cascade`](type-definition.md#what-a-deletion-does) |

- **Dependent objects come 20 at a time**: `"customer_address": {"objects": [{"id": "…", "city": "Lublin"}, …], "next": "…"}`, in the order of their ids. When `next` is
  not `null`, it is the `cursor` of their own list: `GET /objects/customer_address?filter=customer == '0195…'&cursor=…`.
- What only points at an object, without depending on it, is found with a filter.
- **A reference to an object that cannot be seen stays its id**, and dependent objects that cannot be seen are missing.
- **Everything in an answer is of one moment.**
- **An object that is already on the way there is shown as its id**: the `customer` of a `customer_address` that was reached from that customer.
- **A selection goes through at most 4 levels** of objects, the first ones included, and has at most 4000 characters.
- **An answer that would be too large is refused** with `400`, never cut short: with more than 10 000 opened objects and files, or 100 000 values or 10 MB of them, each
  counted as often as it is shown and with its empty fields. The same goes for more than 100 000 values to be read in the lists and in the opened objects together, and for
  opened objects with texts of more than 10 000 000 characters. A structure and a list are read whole, also when a part of them is shown.
- A [revision](#revisions) takes `select` for its own fields. It opens nothing, and says nothing about a file but its id.

## Filters

```
status == 'open' and (total > 100 or due_on < '2026-12-31') and not (country in ['PL', 'DE'])
```

The expression is a value in a URL, so it has to be percent-encoded.

- **Compare** a `filterable` field, on the left, with a value: `==`, `!=`, `<`, `<=`, `>`, `>=`, `in [1, 2]`,
  `not in [1, 2]`. A `boolean` field also stands on its own: `paid and total > 100`.
- **Join** with `and`, `or` and `not`. `and` binds stronger than `or`, and what follows `not` needs parentheses.
- **A field of a structure** is written `address.city`. It has no value when the object has no such structure.
- **A condition on a list holds when some entry meets it**: `items.quantity > 5`, or `tags == 'urgent'` for a list of simple values.
  See [below](#conditions-on-lists). Objects cannot be sorted by a list.
- **A filter does not go along a reference.** A reference is compared with an id: `customer == '0195…'`. `customer.city` is refused, so [what has to be compared is copied](connecting.md#a-partner-with-limited-access) into the object.
- **The `id` of an object** takes `==`, `!=`, `in` and `not in`, and nothing else: `id in ['0195…', '0195…']`. An id that is not there, or not for this profile, is missing from the answer. For a hundred of them, which is the most, leave the spaces out.
- **`contains`** finds [a part of a text](#a-part-of-a-text).
- **`== null` and `!= null`** ask whether there is a value.
- **Without a value, only `==` with something, `<`, `<=`, `>`, `>=`, `in` and `contains` fail; `!=` and `not in` hold.** So
  `status != 'open'` also finds objects without a status, and `not (…)` always finds exactly the others.
- **Values are written as in a document**: texts, dates and moments in quotes, a moment with its offset. In a
  text, `\` comes before a quote or another `\`, or in `\b`, `\f`, `\n`, `\r`, `\t`. Every other character is written
  as it is, so `\u017c` is refused.
- **A value the field cannot have is refused**, such as one that is not among its `options` or beyond its `max`.
- A filter has at most 4000 characters and 100 comparisons. Every value of a list is one.
- **A filter that few objects meet can take long** when nothing but reading them all finds them. So can `or` between fields of
  different structures or lists, or of one of them and the object, and a filter on one of them in the order of another. A list that takes
  over five seconds is refused with `503`.

### Conditions on lists

| Condition | Finds the objects |
|---|---|
| `tags == 'urgent'` | with that tag |
| `tags != 'urgent'` | without that tag, also those without any tag |
| `items.quantity < 5` | with some item of fewer than 5 |
| `not (items.quantity < 5)` | without any such item, also those without items |
| `items.quantity >= 5` | with some item of 5 or more, whatever the others are |
| `items.quantity == null` | where no item has a quantity, also those without items |

- **`not (…)` still finds exactly the others.** That is why `not (items.quantity < 5)` and `items.quantity >= 5` differ here, and are the
  same for a field that is not in a list and has a value.
- **Two conditions joined with `and` can be met by two different entries**: `items.product == 'chair' and items.quantity > 5` also finds
  an order of one chair and ten tables.
- **Ask for several values with `in`**, not with `or`: `tags in ['urgent', 'late']` finds the objects from the index.

### A part of a text

```
title contains 'lodz' and not (tags contains 'draft')
```

- **The field has to be [`searchable`](type-definition.md#searchable-texts)**, and need not be `filterable`. After `contains` comes one text in quotes, up to 255 characters.
- **Neither case nor accents matter**, on either side: `lodz` finds `Łódź`, `żółw` finds `Zolw`, and `strasse` finds `Straße`. Letters without a plain form are taken as they are usually written: `ł` as `l`, `ø` as `o`, `đ` and `ð` as `d`, `ß` as `ss`, `æ` as `ae`, `œ` as `oe`, `þ` as `th`.
  Every `i` is the same, with or without its dot. Greek and Cyrillic lose their accents too, so `й` is `и`.
- **Every other character stands for itself**, also `%`, `_`, `*`, and each space.
- An empty text, and one of nothing but accents, is refused.
- **There is no index for it.** A search reads the texts one after another, so what few objects have takes longest. The order by `id` is the fastest, and another condition on a `filterable` field that few objects meet helps. On MariaDB two searches in the order of a field can take over five seconds with a million objects, which is `503`: for a text that many entries of a list have, and for a rare one in either of two fields.
- The filter of an [access profile](access.md) can use it, with a text of its own: `given.…` cannot stand after `contains`.

## Revisions

For a `versioned` type, the content after each change is a [revision](writing-objects.md#revisions).

`GET /objects/{type}/{id}/revisions` lists the revisions of an object, newest first and without their contents:
`{"revisions": [{"revision": 3, "changed": {…}, "restored_from": null, "has_content": true}, …], "next": 3}`. It takes `limit` and `cursor` like a list of objects.

`GET /objects/{type}/{id}/revisions/{revision}` answers with one of them: `id`, `revision`, `changed`,
`restored_from`, `has_migrated` and `content`. How to restore one: [`writing-objects.md`](writing-objects.md#restoring).

- The numbers have no gaps, and the newest revision is the current state, as it was written: a migration changes the object and none of its revisions.
- **It has the fields the type had when it was written**, by their names of then, also after a [migration](type-definition.md#migrating-a-type), and `select` takes those names. A field that was added in place later is `null`.
- `restored_from` is the revision whose content was restored, and `null` for any other change, also for one that brought the object back with [another content](writing-objects.md#writing-a-deleted-object-again).
- **A revision can be without content**, `"content": null`: it is a deletion, or the object was erased. In the list `has_content` says so.
- **`has_migrated` says that the revision has a second content**: what a [migration](type-definition.md#migrating-a-type) of the type made of the first, kept since somebody changed the object afterwards. `?content=migrated` gives it, and `404` when there is none.
- The revisions of a deleted object can still be read, unless the profile has a filter on the type.

## The schema of a type

`GET /types/{name}/schema` answers with a [JSON Schema](https://json-schema.org/draft/2020-12) of the `content` of an object **as this reader gets it** without a `select`, for whoever generates code or builds columns from it:

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "title": "contract",
  "description": "A contract of a unit with a counterparty.",
  "type": "object",
  "properties": {
    "number": {"type": "string", "maxLength": 20, "description": "The number of the contract."},
    "starts_on": {"type": ["string", "null"], "format": "date", "description": "The first day."}
  },
  "required": ["number", "starts_on"]
}
```

- **`required` says that the member is there**, and `null` among the types that it can be empty. An entry of a list leaves out what is empty, so there `required` names what always has a value.
- A [hidden](access.md#hidden-fields) field is missing. A [masked](access.md#masked-fields) one has the schema of what the mask leaves.
- A field that is [going away](type-definition.md#every-field) is `deprecated`, and what to use instead is behind its description.
- The schema can change with the type and with the profile.
- **It describes answers only.** What a write needs, what can be filtered by, where a reference points and the limits of dates are in `GET /types/{name}`.

## Files

`GET /files/{type}/{id}` gives back the bytes of a file, as a whole, with its media type and its name. [`select`](#what-to-show) says what is known about it without them.

- **It serves every file an object has**: in a `versioned` type also one that only an earlier revision names, and those of an object that was deleted. There a field that has another name, or is gone, changes nothing about that. A file no object has named yet is `404`.
- **A file that was [removed](writing-objects.md#files) is `410`, and later `404`.**
- `ETag` is the SHA-256 of the bytes in quotes. Sent back in `If-None-Match`, it gets `304` and no bytes.
- **Nothing says what is in a file, so a browser is told to save it and never to show it.** The media type is what the uploader said, without a character set.

## Audit

For an `audited` type, `GET /objects/{type}/{id}/audit` says who changed an object, newest first:

`{"entries": [{"change": 12, "operation": "update", "revision": 3, "changed": {…}, "fields": ["status"]}, …], "next": 12}`

- `operation` is `create`, `update`, `restore`, `delete` or `erase`.
- **`fields` are those that got another value, or lost it**, without the [hidden](access.md#hidden-fields) ones. The values are not here, but in the
  [revisions](#revisions), if the type is `versioned`.
- A field has the name it had at the time of the change, also when it is gone.
- `change` is the number of the change among those of the whole type.
- Every change has an entry. A write that changed nothing, a refused one and a read have none.
- It takes `limit` and `cursor` like a list of objects.

## What changed since

`GET /changes/{type}?after=v2.120` answers with the next changes of a type, oldest first, for any type and for a profile without a filter on it.
Step by step: [a service that keeps a copy](connecting.md#a-service-that-keeps-a-copy).

`{"changes": [{"operation": "update", "id": "…", "revision": 7, "at": "…"}, …], "last": "v2.220", "more": true}`

- **The changes are numbered across the whole type**, while each object counts its own revisions. So one `last` says how far a reader
  got with all the objects, new ones included.
- **Send `last` as the next `after`**, and keep it between runs. Take it as it is: what it looks like can change.
- **`more` says whether to ask again at once** or to wait a while.
- **No change is missed**, however many write at the same time.
- **Without `after` it starts from the first change ever.** `after=latest` answers without changes, only with `last`. To copy a whole
  type, ask for `latest` first, then list the objects, and then follow the changes from that `last`.
- `operation` is `create`, `update`, `restore`, `delete` or `erase`. Treat one you do not know as an `update`: there may be others.
- **After `delete` and `erase` the object is gone**, and after `restore` it may be back. Whoever keeps copies of the revisions has to remove them after `erase`.
- `limit` is from 1 to 100, by default 100.

**With [`select`](#what-to-show) each object comes along**, as a list would show it now: `GET /changes/{type}?after=v2.120&select=*`

`{"changes": [{"operation": "update", "id": "…", "revision": 7, "at": "…", "object": {"id": "…", "revision": 8, …, "content": {…}}}, {"operation": "delete", …, "object": null}], …}`

- **`null` is an object that is gone**, also when a later change deleted it.
- **An object that changed three times on the page is there once, at its last change.** The others have no `object`.
- It can be newer than its change. The change that made it so then follows, with the object once more.
- **What a `select` opens is of now, and its own changes are not here**: those of a customer are in `/changes/customer`.
- The limits of a list hold. A page that is refused as too large, or fails, is asked for with a smaller `limit`.
- Without `select` it says that an object changed, and not what it holds. An empty one is none.

**`GET /changes` names every type whose changes this profile can read**, in the order of their names: `{"types": [{"type": "contract", "last": "v2.222"}, …], "next": null}`

- **A type has something new when its `last` is another one than yours.** A type without any change has `0`.
- A type with a filter in the profile is missing, and so is one of which the profile shows nothing now. Ask for the changes of the type itself to learn why.
- `limit` is from 1 to 100, by default 100, and the `next` of a page is the `cursor` of the one after it.

**What does not fit any more is refused.**

- **`409` means: begin again**, with `after=latest` and the whole list. An `after` belongs to one version of the type and to one state of the store, and its code says which of them is another one:

| Code | Why |
|---|---|
| `changes.other_version` | the type was [migrated](type-definition.md#migrating-a-type), which changes objects and is not among the changes |
| `changes.other_store` | the database was [brought back from a copy](installing.md#bringing-a-copy-back) |
| `changes.not_reached` | the type has not reached this change: the `after` comes from another store, or from a later state of this one |

- **A number alone is still taken**, as one of the version there is now, until the database is brought back for the first time. `0` and `latest` always are.

## Refusals

| Status | When |
|---|---|
| `400` | a parameter or the id is wrong; a wrong selection, a wrong filter and a wrong order are named at once, a cursor is judged once its order is right |
| `401`, `403` | the token opens nothing, or [not this](access.md#when-it-is-refused) |
| `404` | there is no such type, object, revision or file, or none that this profile reaches |
| `410` | the object was deleted, or the file removed |
| `409` | revisions are asked of a type that is not `versioned`, or the audit of one that is not `audited`; or [the changes have to be read from the beginning](#what-changed-since) |
| `503` | the list, or what was opened, took too long. SQLite has no such limit |
