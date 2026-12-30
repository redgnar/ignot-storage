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
```

- **The id is a UUID of version 7**, chosen by the caller.
- **`Caller-Identity` is mandatory**: 1 to 200 printable ASCII characters that say who writes. The store
  keeps who created an object and who changed it last, and does not check it.
- `201` with a `Location` answers a new object, `204` one that existed. `Object-Revision` says which revision it is at.
- **Sending the same content again changes nothing**, so a request that failed on the way can simply be
  repeated. Neither does the same content written differently: another order of members, `1.50` for
  `1.5`, or another offset of the same moment.
- **The document is the whole content.** A field that is left out, or `null`, has no value afterwards.
- A document has at most 4 MiB and 50 000 values. A structure, a list and each of its entries count as values too.
- A refusal names everything that is wrong, up to 1000 findings.

## Not writing over somebody else's change

Without a word the last write wins. `Expected-Revision: 4` makes the write succeed only when the object is still at
revision 4, and `Expected-Revision: 0` only when there is no such object yet. Otherwise the answer is `412`: read the object
again and decide.

Content that is already there is a success, whatever was expected, so that this write can be repeated too.

## Revisions

The revision number of an object grows with every change. When its type is `versioned`, **every change is also kept as a
revision** of that number: the whole content, who made it and when. No write can leave it out, so save drafts elsewhere.
How they are read: [`reading-objects.md`](reading-objects.md#revisions).

### Restoring

`POST /objects/{type}/{id}/revisions/{revision}/restore` gives an object the content of one of its revisions. It needs a
`Caller-Identity`, takes an `Expected-Revision`, and has no body.

- **It is a change like any other**, with a new revision number. No later revision is removed.
- **It can always be undone**: the state it replaces is a revision too.
- Restoring what the object already holds changes nothing.

## Deleting

`DELETE /objects/{type}/{id}` needs a `Caller-Identity` and takes an `Expected-Revision`. It answers `204`, also when it is repeated.

- **Each field that points at the object says what happens**, with its [`on_delete`](type-definition.md#what-a-deletion-does): the deletion is refused, the reference
  is cleared, or the object that points is deleted too, and the same goes for what points at that one.
- **A refused deletion is `409`**, and each of its `errors` names a `type`, a `field` and up to 10 `ids` of the objects that point with it, at this object or at one that would be deleted with it. An object
  that points only at itself can be deleted.
- **Everything happens, or nothing.** Each object that is deleted or loses a reference has a change of its own, made by whoever deletes. A deletion is refused with `409` when
  it would change more than 1000 objects, or when those it changes besides the deleted one have more than 100 000 values together. An erasure counts what was deleted with the object before, so an owner of more than 1000 has to wait until
  enough of them are erased one by one. The [changes](reading-objects.md#what-changed-since) of their type name them.
- **A structure or an entry of a list that is left without any value goes with the reference**, so the entries after it move up.
- `GET /objects/{type}/{id}/referrers` names what points at an object, field by field, with the `on_delete` of each and the first 10 `ids`.
- **A deletion is a change like any other**, with a revision number, and in a versioned type a revision, one without content.
- **The id is never used again.** From then on a read and a write of the object answer `410`.
- **Restoring a revision brings the object back**, but not what was deleted with it or the references that were cleared. Only a versioned type has any, so in another type a deletion is final.

**`DELETE …?erase=true` erases**: the content of every revision goes too, also of what is deleted with the object, and nothing brings them back. It also works on an object that was deleted
before. The type has to be `erasable`, otherwise the answer is `409`. What stays is when the object changed and who changed it, and in
an audited type the names of the fields.

## References

- **What an object points at has to be there.** Each reference to an object that is not is a finding `object.no_such_target` at its place, such as
  `/items/3/product`. They are looked up once everything else in the document is right.
- An object may point at itself.
- **A change of the target is not a change of what points at it**: neither gets a new revision for the other.
- Restoring a revision checks its references again. When a target is no longer there, the answer is `409`, and each finding points into the content of
  the revision.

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
| `reference` | string | the id of an object of the type in `to`, or its address: `/objects/customer/{id}`. Kept and read as the id |
| `structure` | object | its fields by their names. `{}`, or one with nothing but `null`, is the same as `null` |
| `list` | array | its entries, none of them `null` or without a value. `[]` is the same as `null` |

## Refusals

| Status | When |
|---|---|
| `400` | the body is not JSON; the id or a header is missing or malformed |
| `404` | there is no such type; for a restore or a deletion, no such object or revision |
| `409` | a revision is to be restored, and the type is not versioned, or it points at an object that is not there, or has no content; an object to be deleted is pointed at, would take too many others with it, or is to be erased and its type is not `erasable` |
| `410` | the object was deleted |
| `412` | the object is not at the expected revision |
| `413` | the document is too large |
| `415` | the document is not sent as `application/json` |
| `422` | the document does not fit the type; every finding has a JSON Pointer, a code and a message |
| `503` | another write is in the way; try again after `Retry-After` seconds |
