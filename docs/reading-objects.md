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
| `fields` | the fields to show, separated by commas; without it, all of them |
| `sort` | `id` or the name of a `filterable` field, ascending; `-` in front reverses it. By default `id` |
| `limit` | how many objects a page has, from 1 to 100; by default 50 |
| `cursor` | the `next` of the page before |

- **`next` is `null` on the last page.** Take it as it is: what is inside may change.
- **A cursor belongs to its order.** Repeat `sort` with it; `fields` and `limit` may change.
- Objects with the same value follow by their id, in the same direction.
- **Objects without a value come last**, in both directions.
- Texts are compared by their characters' codes, so `Z` comes before `a`, and `ą` after `z`.
- An object whose sorted value changes while the list is read may appear twice, or not at all.
- **Leave large texts out with `fields`.** A page is held in memory as a whole.

## Refusals

| Status | When |
|---|---|
| `400` | a parameter or the id is wrong; wrong fields and a wrong order are named at once, a cursor is judged once its order is right |
| `404` | there is no such type, or no such object |
