# Writing an object

`PUT /objects/{type}/{id}` with one JSON document creates the object, or replaces its content. How the
type is defined: [`type-definition.md`](type-definition.md). How it is read: [`reading-objects.md`](reading-objects.md).

```http
PUT /objects/customer/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11
Content-Type: application/json
Caller-Identity: billing/anna
```

```json
{
  "email": "anna@example.com",
  "credit_limit": 1500.50,
  "status": "active"
}
```

- **The id is a UUID of version 7**, chosen by the caller.
- **`Caller-Identity` is mandatory**: 1 to 200 printable ASCII characters that say who writes. The store
  keeps who created an object and who changed it last, and does not check it.
- `201` with a `Location` answers a new object, `204` one that existed. `Object-Revision` says which revision it is at.
- **Sending the same content again changes nothing**, so a request that failed on the way can simply be
  repeated. Neither does the same content written differently: another order of members, `1.50` for
  `1.5`, or another offset of the same moment.
- **The document is the whole content.** A field that is left out, or `null`, has no value afterwards.
- A document has at most 4 MiB. No field holds an object or a list.

## Not writing over somebody else's change

Without a word the last write wins. `Expected-Revision: 4` makes the write succeed only when the object is still at
revision 4, and `Expected-Revision: 0` only when there is no such object yet. Otherwise the answer is `412`: read the object
again and decide.

Content that is already there is a success, whatever was expected, so that this write can be repeated too.

## Revisions

The revision number of an object grows with every change. When its type is `versioned`, the content after each write is
also kept as a revision of that number, and [can be read](reading-objects.md#revisions).

- **`Keep-Revision: false` keeps none**, such as for a draft saved every few seconds. The kept numbers then have gaps, and
  the next change replaces that content for good.
- **Sending the same content again without that header keeps it**, if it was not kept yet. The object does not
  change, and the revision carries who made it and when.
- `Keep-Revision: true` is what a versioned type does anyway. For another type it is refused.

### Restoring

`POST /objects/{type}/{id}/revisions/{revision}/restore` gives an object the content of a kept revision. It needs a
`Caller-Identity`, takes an `Expected-Revision`, and has no body.

- **It is a change like any other**, with a new revision number. No later revision is removed.
- **It can always be undone**: the state it replaces is kept as a revision, even if it was not before, and so is the new one.
- Restoring what the object already holds does not change it. It only keeps the current state, if that was not kept yet.

## Values

What the table says, within the limits the definition sets for the field.

| Kind | In JSON | Accepted |
|---|---|---|
| `text` | string | without the NUL character |
| `integer` | number | 64 bits, written without a point |
| `decimal` | number | what fits its `precision` and `scale`. Read as a double: every number that fits is exact, but in one of more than 15 digits the rest may go unnoticed instead of being refused |
| `date` | string | `2026-12-31` |
| `datetime` | string | `2026-12-31T23:59:59+01:00`; the offset is mandatory, a fraction of a second is refused. Kept in UTC |
| `boolean` | boolean | |
| `choice` | string | one of its `options` |
| `external_address` | string | `http` or `https`, up to 2048 characters. Nothing checks where it leads |

## Refusals

| Status | When |
|---|---|
| `400` | the body is not JSON; the id or a header is missing or malformed |
| `404` | there is no such type; for a restore, no such object or kept revision |
| `409` | a revision is to be kept or restored, and the type is not versioned |
| `412` | the object is not at the expected revision |
| `413` | the document is too large |
| `415` | the document is not sent as `application/json` |
| `422` | the document does not fit the type; every finding has a JSON Pointer, a code and a message |
| `503` | another write is in the way; try again after `Retry-After` seconds |
