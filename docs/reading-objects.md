# Reading objects

How they are written: [`writing-objects.md`](writing-objects.md).

## One object

`GET /objects/{type}/{id}` answers with every field of the type:

```json
{
  "id": "0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11",
  "revision": 2,
  "created": {"at": "2026-12-29T09:00:00Z", "by": "billing/anna"},
  "changed": {"at": "2026-12-30T14:20:05Z", "by": "billing/jan"},
  "content": {
    "email": "anna@example.com",
    "credit_limit": 1500.5,
    "status": "active"
  }
}
```

- A field without a value is `null`.
- Every moment is in UTC, whatever offset it was written with.
- `content` can be sent back with `PUT` as it is.

## A list

`GET /objects/{type}` answers with one page: `{"objects": […], "next": "…"}`. Every object looks like the one
above.

| Parameter | Meaning |
|---|---|
| `fields` | the fields to show, separated by commas, at most 100; without it, all of them |
| `filter` | a condition the objects meet, see below; without it, every object |
| `sort` | `id` or the name of a `filterable` field, ascending; `-` in front reverses it. By default `id` |
| `limit` | how many objects a page has, from 1 to 100; by default 50 |
| `cursor` | the `next` of the page before |

- **`next` is `null` on the last page.** Take it as it is: what is inside may change.
- **A cursor belongs to its order.** Repeat `sort` with it; `fields` and `limit` may change, and `filter` should not.
- Objects with the same value follow by their id, in the same direction.
- **Objects without a value come last**, in both directions.
- Texts are compared by their characters' codes, so `Z` comes before `a`, and `ą` after `z`.
- An object whose sorted value changes while the list is read may appear twice, or not at all.
- **Leave large texts out with `fields`**, or ask for fewer objects. A page is held in memory as a whole, and one of
  more than about 50 MB fails with `500`.

## Filters

```
status == 'open' and (total > 100 or due_on < '2026-12-31') and not (country in ['PL', 'DE'])
```

The expression is a value in a URL, so it has to be percent-encoded.

- **Compare** a `filterable` field, on the left, with a value: `==`, `!=`, `<`, `<=`, `>`, `>=`, `in [1, 2]`,
  `not in [1, 2]`. A `boolean` field also stands on its own: `paid and total > 100`.
- **Join** with `and`, `or` and `not`. `and` binds stronger than `or`, and what follows `not` needs parentheses.
- **`== null` and `!= null`** ask whether there is a value.
- **Without a value, only `==` with something, `<`, `<=`, `>`, `>=` and `in` fail; `!=` and `not in` hold.** So
  `status != 'open'` also finds objects without a status, and `not (…)` always finds exactly the others.
- **Values are written as in a document**: texts, dates and moments in quotes, a moment with its offset. In a
  text, `\` comes before a quote or another `\`, or in `\b`, `\f`, `\n`, `\r`, `\t`. Every other character is written
  as it is, so `\u017c` is refused.
- **A value the field cannot have is refused**, such as one that is not among its `options` or beyond its `max`.
- A filter has at most 4000 characters and 100 comparisons. Every value of a list is one.
- **A filter that few objects meet can take long** when nothing but reading them all finds them. A list that takes
  over five seconds is refused with `503`.

## Revisions

For a `versioned` type, the content after each write is [kept](writing-objects.md#revisions).

`GET /objects/{type}/{id}/revisions` lists the kept revisions of an object, newest first and without their contents:
`{"revisions": [{"revision": 3, "changed": {…}, "restored_from": null}, …], "next": "…"}`. It takes `limit` and `cursor` like a list of objects.

`GET /objects/{type}/{id}/revisions/{revision}` answers with one of them: `id`, `revision`, `changed` and `content`, which
look the same as in an object. How to restore one: [`writing-objects.md`](writing-objects.md#restoring).

- The numbers can have gaps.
- `restored_from` is the revision whose content was restored, and `null` for any other change.
- An object whose revisions were never kept has an empty list.

## Audit

For an `audited` type, `GET /objects/{type}/{id}/audit` says who changed an object, newest first:

`{"entries": [{"change": 12, "operation": "update", "revision": 3, "changed": {…}, "fields": ["status"]}, …], "next": "…"}`

- `operation` is `create`, `update` or `restore`.
- **`fields` are those that got another value, or lost it.** The values are not here, but in the
  [revisions](#revisions), if the type is `versioned` and they were kept.
- `change` is the number of the change among those of the whole type.
- Every change has an entry, also one that kept no revision. A write that changed nothing, a refused one and a read have none.
- It takes `limit` and `cursor` like a list of objects.

## What changed since

`GET /changes/{type}?after=120` answers with the changes of a type after the one numbered 120, oldest first, for any type:

`{"changes": [{"change": 121, "operation": "update", "id": "…", "at": "…"}, …], "last": 220}`

- **Send `last` as the next `after`**, and keep it between runs. Without `after` it starts from the first change ever. An
  answer without changes means that there is nothing new for now.
- **No change is missed**: a number is never seen before all the lower ones.
- It says that an object changed, not what it holds. An object changed three times is there three times; read its current state.
- `operation` is `create` or `update`. A restore is an `update`.
- `limit` is from 1 to 100, by default 100.
- **A number the type has not reached is refused** with `409`. It comes from another store, or this one was brought back from
  a copy: read everything again.
- Numbers of different types cannot be compared.

## Refusals

| Status | When |
|---|---|
| `400` | a parameter or the id is wrong; wrong fields, a wrong filter and a wrong order are named at once, a cursor is judged once its order is right |
| `404` | there is no such type or object, or the revision was not kept |
| `409` | revisions are asked of a type that is not `versioned`, or the audit of one that is not `audited`; or the changes after one that has not happened |
| `503` | the list took too long. SQLite has no such limit |
