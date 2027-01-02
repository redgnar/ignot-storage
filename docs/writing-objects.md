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
  keeps who created an object and who changed it last. With [`TRUSTED_CALLERS=network`](architecture.md#two-doors) it does not check it. With `key` it is the name of the key, or begins with it and a `/`, as `billing/anna` does; anything else is `400`.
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
`Caller-Identity`, takes an `Expected-Revision`, and has no body. It answers `200` and names [what its deletion did to others](#restoring-what-was-deleted-together).

- **It is a change like any other**, with a new revision number. No later revision is removed.
- **It can always be undone**: the state it replaces is a revision too.
- Restoring what the object already holds changes nothing.
- **A revision from before a [migration](type-definition.md#migrating-a-type)** is restored as the migration made it, when it was the newest one then and no other migration has followed. Any other is restored as it was written, if that fits the type as it is now. When it does not, and a former migration made something of it that fits, that is taken.
- **No value comes back under the name of another field.** When migrations have swapped two names, or removed a field and used its name again, each such value is a finding `object.other_field`, and nothing is restored. A field that was renamed and renamed back is the same one.

### Restoring what was deleted together

A [deletion](#deleting) can take other objects along and clear references. A restore brings back the one object, and names every other one that is not as it was before the last deletion:

```json
{
  "not_restored": [
    {
      "type": "contract",
      "ids": ["0195c1a2-7b3e-7f10-9c44-000000000001"],
      "code": "restore.not_asked",
      "message": "They were deleted with it, and \"with=deleted\" brings them back."
    }
  ]
}
```

**`POST …/restore?with=deleted` undoes the last deletion of the object**: what was deleted because of it comes back, and the references it cleared are set again. It works also when the object itself is back already, and repeating it changes nothing.

| Code | The objects |
|---|---|
| `restore.not_asked` | were deleted with it; `with=deleted` brings them back |
| `restore.reference_not_asked` | lost a reference; `with=deleted` sets it again |
| `restore.erased` | were erased |
| `restore.changed_since` | were changed, migrated or deleted again after the deletion, and are left as they are |
| `restore.nothing_kept` | are of a type that is not `versioned`: they are deleted, or it is not known which references they lost |
| `restore.without_owner` | depend on one that did not come back |
| `restore.target_not_back` | lost a reference to one that did not come back |
| `restore.not_known` | there is neither a `type` nor `ids`: the object was deleted by a version of the store that did not keep this |

- **All of it comes back, or nothing.** What is in the table above is left out and named. Anything else in the way is `409`, and each of its `errors` names the `type` and the `id` of the object and points into its former content: it does not fit the type any more, points at an object that is not there, or has a unique value that the object in `ids` has now.
- **Only what depends on the object comes back**, not what it depends on itself: restore that first.
- **Each object that a request names for deletion is a deletion of its own**, with what it takes along, also in [`POST /writes`](#several-objects-at-once).
- **An object that lost references in two deletions** gets back what it lost in the last one. For the other one it has been changed since.
- **Each object has a change of its own**, `restore` for one that comes back and `update` for one that gets a reference again.
- It is refused with `409` when it would change more than 1000 objects, when the others have more than 100 000 values together or 16 MiB of content, or when it is not known what the deletion did. Then restore them one by one.

### Writing a deleted object again

`PUT /objects/{type}/{id}?restore=true` brings a deleted object back with the content that is sent, for instance when its last revision does not fit the type any more. An `Expected-Revision` is compared with the revision of the deletion, and the operation in the audit is `restore`.

- An object that is not deleted is written as without the parameter, and one that is not there is created. So the request can be sent again.
- **An erased object and one of a type that is not `versioned` stay `410`.**
- What was deleted with it can follow: `restore?with=deleted` of the revision the object is at.

## Deleting

`DELETE /objects/{type}/{id}` needs a `Caller-Identity` and takes an `Expected-Revision`. It answers `204`, also when it is repeated.

- **Each field that points at the object says what happens**, with its [`on_delete`](type-definition.md#what-a-deletion-does): the deletion is refused, the reference
  is cleared, or the object that points is deleted too, and the same goes for what points at that one.
- **A refused deletion is `409`**, and each of its `errors` names a `type`, a `field` and up to 10 `ids` of the objects that point with it, at this object or at one that would be deleted with it. An object
  that points only at itself can be deleted.
- **Everything happens, or nothing.** Each object that is deleted or loses a reference has a change of its own, made by whoever deletes. A deletion is refused with `409` when
  it would change more than 1000 objects, or when those it changes besides the deleted one have more than 100 000 values together. An erasure counts what was deleted with the object before, so an owner of more than 1000 has to wait until
  enough of them are erased one by one. It finds them also when a [migration](type-definition.md#migrating-a-type) has since changed what their type depends on. The [changes](reading-objects.md#what-changed-since) of their type name them.
- **A structure or an entry of a list that is left without any value goes with the reference**, so the entries after it move up.
- `GET /objects/{type}/{id}/referrers` names what points at an object, field by field, with the `on_delete` of each and the first 10 `ids`.
- **A deletion is a change like any other**, with a revision number, and in a versioned type a revision, one without content.
- **The id is never used again.** From then on a read and a write of the object answer `410`.
- **Restoring a revision brings the object back**, and [what was deleted with it](#restoring-what-was-deleted-together) when that is asked for. Only a versioned type has any, so in another type a deletion is final.

**`DELETE …?erase=true` erases**: the content of every revision goes too, and what a [migration](type-definition.md#migrating-a-type) keeps of it for a while, also of what is deleted with the object. Nothing brings them back. It also works on an object that was deleted
before. The type has to be `erasable`, otherwise the answer is `409`. What stays is when the object changed and who changed it, and in
an audited type the names of the fields.

## References

- **What an object points at has to be there.** Each reference to an object that is not is a finding `object.no_such_target` at its place, such as
  `/items/3/product`. They are looked up once everything else in the document is right.
- An object may point at itself.
- **A change of the target is not a change of what points at it**: neither gets a new revision for the other.
- Restoring a revision checks its references again. When a target is no longer there, the answer is `409`, and each finding points into the content of
  the revision.

## Unique values

A type can say that [no two of its objects share a value](type-definition.md#unique-values). A write that would take the value of another object is `409`:

```json
{
  "status": 409,
  "title": "Conflict",
  "detail": "The object \"0195c1a2-7b3e-7f10-9c44-000000000002\" cannot have this content: other objects have values of it that are unique.",
  "errors": [
    {
      "pointer": "/number",
      "ids": ["0195c1a2-7b3e-7f10-9c44-000000000001"],
      "code": "object.value_taken",
      "message": "The object \"0195c1a2-7b3e-7f10-9c44-000000000001\" has the same value in \"number\"."
    }
  ]
}
```

- **Every value that is taken is named**, once everything else in the document is right. `ids` has the object that has it. Of fields that are unique together, the pointer names the first.
- **Of two writes at the same moment one wins**, and the other gets this answer.
- **A deleted object gives its values back.** Restoring it, or an older revision, is `409` in the same way when another object has taken them.
- To hand a value over, write the object that gives it up first, alone or [in the same request](#several-objects-at-once).

## Several objects at once

`POST /writes` puts and deletes objects of any types together, and **all of it is kept, or nothing**. It needs a `Caller-Identity`.

```json
{
  "writes": [
    {"put": {
      "type": "customer",
      "id": "0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11",
      "content": {"email": "anna@example.com", "status": "active"},
      "expected_revision": 4
    }},
    {"delete": {"type": "customer", "id": "0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b12"}}
  ]
}
```

- **Every write obeys the rules it has alone**: the whole content, `expected_revision`, `on_delete`. Each object is named once.
- **References are checked against the state after all the writes.** An object can point at one that is made beside it, and one can be deleted when everything that pointed at it is led elsewhere in the same request.
- **An object that is put has the content that was sent**, whatever is deleted beside it: the deletion neither takes it along nor clears its references. When that content points at something the request deletes, that is a finding `object.no_such_target`.
- **The answer is `200`** with the `type`, the `id` and the `revision` of each object in `writes`, in the order sent. What a deletion took along or cleared is in the [changes](reading-objects.md#what-changed-since).
- **Sending it again changes nothing**, like every write.
- **They are saved in the order sent.** What the deletions take along or clear comes right after the first of them.
- **A [unique value](#unique-values) is free for the writes after the one that gives it up**, and not for those before it. So two objects cannot swap theirs in one request. That is one finding, at the first of them: for the second the value is free. What a deletion takes along gives its values back with the first deletion.
- **At most 1000 objects are named or changed**, those a deletion takes along or clears included. The request has at most 4 MiB and 100 000 values, and so many can the contents have that it replaces, deletes or clears.
- **A file still belongs to the first object that names it.** It cannot be handed to another one here either.
- Erasing, restoring and uploading are not among the writes.

A refusal names everything that is wrong, each finding with its place in the request, such as `/writes/3/put/content/number`. It is `409` when only what is stored is in the way, and `422` as soon as one finding is about the request:

| Status | Finding | At, inside the `put` or `delete` |
|---|---|---|
| `409` | `object.deleted`: it was deleted before | `/id` |
| `409` | `object.unexpected_revision` | `/expected_revision` |
| `409` | `object.referenced`, with the `type`, the `field` and up to 10 `ids` of what points at it, or at what would be deleted with it | `/id` |
| `409` | `object.type_is_migrating` | `/type` |
| `409` | `object.value_taken`, with the object that has the value in `ids` | its place in `/content` |
| `422` | `object.no_such_type` | `/type` |
| `422` | `object.not_found`: there is nothing to delete | `/id` |
| `422` | `writes.repeated_object`, `writes.not_one_write`, `writes.no_content` | `/id`, the write itself, `/content` |
| `422` | `object.value_taken`: two of the writes want the same value, and `ids` has the other object | its place in `/content` |
| `422` | everything a content is refused for alone | its place in `/content` |

References and files are looked up once everything else is right, and unique values after them. A `409` without findings says that too many objects or values would change, or that a deletion would reach a type that is being migrated.

**Others wait for a large request** when they write the same objects, and for its end also when they write others of the same types. [How long](architecture.md#many-writes-at-once).

## Files

`PUT /files/{type}/{id}?field=scan` uploads a file for a [file field](type-definition.md#files). Its id is then the value of the field.

```sh
curl -X PUT 'http://localhost:8000/files/contract/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b22?field=scan' \
  -H 'Caller-Identity: me' -F 'file=@contract.pdf;type=application/pdf'
```

- **The id is a UUID of version 7**, chosen by the caller. `field` is the path of the field, such as `items.photo` inside a structure or a list.
- The form has one part, `file`, with the name of the file and its media type. The name has 1 to 255 characters and no control characters; a path in front of it is cut off.
- `201` answers a new file. **Sending the same file again does not change the file** and gets `204`, so an upload that broke off can simply be repeated. Anything else under
  that id is `409`: other bytes, another name or media type, or another field.
- **Bytes never change under an id.** A new version of a document is a new file.
- A file that is larger than the field allows is refused with `413`, and with `422` one of a media type it does not take, or one that is clearly something else than it says:
  a PNG, JPEG, GIF or WebP under another media type, or an HTML page or an SVG sent as a PDF, an image, a sound, a video or a font.
- **This endpoint is for systems that are trusted**, not for browsers. Choosing and replacing files before a form is sent is up to whoever shows the form.
- **A file belongs to the first object that names it, and to the field it was uploaded for.** Within that field it can be named again, or moved to another entry of the list.
  Whoever needs the same file in two objects uploads it twice, or makes it an object of its own and points at that.
- A write that names a file it cannot have is refused with `422`, at the place of the id: `object.no_such_file`, also when the upload was not finished, `object.file_of_another_object` or
  `object.file_of_another_field`.
- **Name it within 24 hours of the upload**, or it is removed. Sending it again starts the time anew.
- **A file goes with its object, or before it when nothing can bring it back**: in a type that is not `versioned` when a write no longer names it, and with a deletion. A `versioned` type keeps
  it for its revisions. An erasure removes the files of every revision.
- A file that was removed cannot be downloaded or named from that moment on. **Its bytes are removed a little later**, by a [task of the operator](architecture.md#files-that-go-away). Uploaded again
  before that, it is `410`.
- [Reading objects](reading-objects.md#files) says how the bytes come back.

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
| `file` | string | the id of a file that was uploaded for this field, and belongs to no other object. Kept and read as the id |
| `structure` | object | its fields by their names. `{}`, or one with nothing but `null`, is the same as `null` |
| `list` | array | its entries, none of them `null` or without a value. `[]` is the same as `null` |

## Refusals

| Status | When |
|---|---|
| `400` | the body is not JSON; the id or a header is missing or malformed |
| `404` | there is no such type; for a restore or a deletion, no such object or revision |
| `409` | the type is being [migrated](type-definition.md#the-job), or one whose objects the deletion would change; the id of a file belongs to another one; a revision is to be restored, and the type is not versioned, or its content points at an object that is not there, does not fit the type any more, or is gone; what was deleted with an object is to be restored, and something is in the way, it is too much or not known; an object to be deleted is pointed at, would take too many others with it, or is to be erased and its type is not `erasable` |
| `410` | the object was deleted, or the file removed |
| `412` | the object is not at the expected revision |
| `413` | the document or the file is too large |
| `415` | the document is not sent as `application/json`, or the file not as `multipart/form-data` |
| `422` | the document does not fit the type; every finding has a JSON Pointer, a code and a message. Or the field does not take the file |
| `503` | another write is in the way; try again after `Retry-After` seconds |
