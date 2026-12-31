# 04 — files, the last part of stage 3

**Status: approved on 2026-12-30.** Requirements: [`docs/prd.md`](../../docs/prd.md), "Files", "Deletion and retention",
"Technology". How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when a contract with a scan can be written, its file downloaded, an earlier revision restored together with the scan it had, and when after an erasure
neither the database nor the storage holds anything of it.

`02-references.md` announced this plan as `03-files.md`. The example client took the number.

## Decided by the owner

All three on 2026-12-30, as proposed.

1. **What happens to a file that is replaced in a type without revisions?** The PRD says that a file lives as long as its object.
   - **It is removed (proposed).** Nothing can bring it back: such a type keeps no earlier content, and nobody could find the file again.
   - It stays until the object goes, as the PRD says. Simpler by one query, and the storage fills with files that nothing names.
   - In a versioned type a file stays with the revisions that name it in either case.
2. **How is a file downloaded where the storage is S3?**
   - **Always through the store (proposed for the start).** One way for every installation, and every download is checked. A slow client keeps a worker busy, see
     the measurement, so an installation with many downloads needs more workers.
   - A redirect to a signed address that works for 60 seconds. The workers are free at once, and parts of a file can be asked for. The clients have to reach the storage
     themselves, and whoever has the address can use it for that minute. It can be added later without changing what clients send.
3. **How large can a file be?**
   - **64 MB (proposed).** It fits the way the service is run now.
   - More needs uploads that go straight to the storage, past the store. That is another protocol for the client, and the store can check the content only afterwards.

## What was measured

On 2026-12-30, in containers of their own: RoadRunner 3.5.1 with two workers of 256 MB and a copy of the service, Flysystem 3.36 and a MinIO server.

| | |
|---|---|
| a file of 200 MB as `multipart/form-data` | RoadRunner writes it to a temporary file. The worker used 55 MB; the hash took 1.0 s, the copy to S3 1.7 s |
| the same bytes as the plain body of a request | they pass through the memory of the worker: 20 MB went through, 200 MB ended in `500` |
| a JSON document over the limit of 4 MiB, with a RoadRunner limit of 101 MB | up to 80 MB it was refused with `413`; one of 100 MB ran the worker out of memory, `500` |
| three slow uploads at once | hold no worker: it gets the request when the whole file is there |
| two slow downloads at once | held both workers: another request waited 4 s |
| a download of 200 MB from S3 through a worker | 24 MB of memory, 1.7 s; it survived a client that went away |
| a signed address | works, with a name and a media type chosen by the store |
| the client's name `../../e"vil….png` | arrived as `n.png`: the path was cut off, the rest was not what was sent either |
| what PHP says about the content | an SVG called `.png` is `image/svg+xml`; CSV and Markdown are both `text/plain`; a bare DOCX is `application/zip` |
| the S3 adapter on `async-aws` / on the SDK of AWS | 2.3 MB / 82 MB of code |

Not measured: `Content-Length` on a streamed answer, which came without it and has to be settled in block 2; S3 of a real provider, downloads and purges in large numbers, the performance of the tables with millions of files.

## Decisions

### The kind

```json
{"name": "scan", "kind": "file", "media_types": ["application/pdf", "image/png"], "max_size": 10000000,
 "classification": "pii", "description": "The signed contract."}
```

- `media_types` has 1 to 20 full names, without `image/*`. Left out, every type is allowed. `max_size` is in bytes, by default the highest one, 64 MB.
- **It is a simple kind**, so it can be `required`, stand in a structure, and be the whole entry of a list: `"of": {"kind": "file"}`. A list of files is a list like any other.
- In a document it is the id of the file, like a reference. A read answers with the id, so `content` can still be sent back as it is.
- **It cannot be filterable.** What a file is called or how large it is belongs in a field, if somebody searches for it.

### The table

`data_<type>_files`, only for a type with a file field, kept when the version of the type changes:

| Column | |
|---|---|
| `id` | UUID of version 7, chosen by the client |
| `field` | the path of the field it was uploaded for, `scan` or `items.photo` |
| `object_id` | the object that has it, empty until a write names it. With an index and a foreign key to the registry |
| `name`, `media_type`, `size`, `sha256` | what a download needs |
| `state` | `uploading`, `stored` or `removing` |
| `created_at`, `created_by` | when and by whom it was uploaded |

- **The place in the storage is `{type}/{id}`, and is not kept.** The PRD has a column for it; it would repeat what the row says.
- No other table can have the name: whatever a type is called, its tables end with what they hold.
- Types without a file field do not change. No migration is needed.

### Uploading

`PUT /files/{type}/{id}?field=scan`, a `multipart/form-data` request with one part `file`, and `Caller-Identity`. Then the id is written in the document of the object.

- **There is no staging area and no temporary file to manage** (the owner, 2026-12-30, instead of the PRD's two phases). The bytes go to their final place at once. Choosing, replacing and dropping
  files before somebody submits belongs to the form in front of the store.
- **The endpoint is for trusted systems, not for browsers.** All of it is under `/files/`, so that whatever guards the store can close it with one rule.

- **The client chooses the id**, as for an object, so an upload can be repeated: `201` for a new file, `204` for the same bytes again, `409` for other bytes under a known id.
- **Multipart, not the bytes as the body**, because of the memory of a worker.
- `max_request_size` of RoadRunner goes from 5 to 65 MB, for every endpoint. The refusal of a too large document stays a `413`, as measured up to 80 MB.
- **What the field does not allow is refused here**, not only when the object is written: `413` for the size, `422` for the media type.
- The order: a row `uploading` with the hash, committed; the bytes, to their final place; the row becomes `stored`. **There is never a file in the storage without a row that
  knows of it.** Nothing is moved later, because S3 has no move, only a copy.
- An upload that broke off in the middle is repeated with the same id and the same bytes. The rest is for the purge.

### The media type

- The client declares it in the part. The store looks at the content too, and **refuses a file that is clearly something else**: one that looks like HTML, SVG or another image than the declared one.
- Where the content only says `text/plain`, `application/zip` or `application/octet-stream`, the declared type is believed: PHP cannot tell CSV from text. **So `media_types` is a
  help against mistakes, not a protection.** The protection is how a file is served.

### Naming it in an object

- The write claims the file: in its transaction, after the references, it locks the rows in the order of the ids and sets `object_id`.
- Findings, each at its pointer: `object.no_such_file` for one that is not there, not stored yet or being removed; `object.file_of_another_field`; `object.file_of_another_object`.
- **A file belongs to one object and one field.** Two objects cannot share one. Otherwise an erasure of one would take it from the other, and stage 4 could not say whose
  rules hold. Who wants the same file in two places uploads it twice, or makes it a type of its own and points at it.
- Within its field a file can move: to another entry of the list, or be named twice.
- **A new content is a new file.** Bytes never change under an id, so a revision always means what it meant.

### What happens to it later

| | Versioned type | Type without revisions |
|---|---|---|
| a `PUT` without the file | stays, an earlier revision names it | removed, see question 1 |
| a restored revision | names a file the object still has, so it always works | — |
| a deletion | stays, because the object can be brought back | removed: the deletion is final |
| an erasure | removed, all files of all revisions | removed |

- What is deleted or erased with its owner follows the same table.
- **"Removed" in a transaction means the state `removing`.** From the commit on nobody can download or name the file. The bytes go afterwards: a storage takes no part in a
  transaction, and bytes deleted before a rollback would be lost.

### The purge

`bin/console app:files:purge`, run from cron every few minutes.

- It takes rows in `removing`, and rows no object has claimed 24 hours after the upload, which it first turns into `removing`. The second is only a net for
  a caller that broke off between its two requests: nobody could find such a file, and it may hold personal data. Then it deletes the bytes, then the row.
- **It can break off anywhere and be run again**: the row goes last, and deleting bytes that are not there is a success. A write that claims a file at that moment waits for the row, and finds
  that it is gone.
- **One way for all bytes to go**, also after an erasure. So `204` for an erasure means that nobody can read the file; the bytes go with the next run. The documentation says so.
- It ends with an error when something could not be deleted, so that cron reports it.
- Bytes in backups, and in a bucket that keeps old versions, are out of its reach. The documentation tells the operator.

### Looking for files that belong to nothing

`bin/console app:files:check` only reports, and changes nothing. Asked for by the owner on 2026-12-30.

| It finds | Which means |
|---|---|
| a file no object has claimed, with its type, field, size, and who uploaded it and when | a caller uploaded and never wrote the object. Many from one caller are a mistake in that system |
| a row in `removing` for more than a day | the purge does not run, or the storage refuses to delete |
| a row whose bytes are missing | the storage lost something |
| bytes without a row | they came from outside, or the database was brought back from an older copy |

- It ends with an error when it finds one of the last three, so that cron reports it. Files without an object are only counted: they are expected now and then.
- **The purge writes a line in the log for each unclaimed file it removes**, with the same facts, because afterwards nobody could tell whose it was.
- The last two need a list of everything in the storage, so it is run once a day or by hand, not with every purge. Bytes without a row are never deleted by themselves.
- A file that only an earlier revision names is not one of these: it belongs to its object.

### Downloading

`GET /files/{type}/{id}` streams the bytes, `GET` only, as a whole.

- It serves what an object has: also a file only an earlier revision names, and also of a deleted object, whose revisions can be read too. A file no object has claimed is `404`, one that is being removed `410`.
- **A file can be hostile, so a browser never opens it from here**: always `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff` and
  `Content-Security-Policy: default-src 'none'; sandbox`. The name goes through Symfony, which writes it safely.
- `Content-Length` and an `ETag` with the hash. A repeated download with `If-None-Match` gets `304`.
- **The name is kept as text only.** It has 1 to 255 characters, without control characters and slashes, and is never a part of a path.
- A row whose bytes are missing is `500` and a line in the log: it means that the storage lost something.

`select=number,scan{name,media_type,size,sha256}` shows what is known about a file beside its id, `"scan": {"id": "…", "name": "…"}`, like an opened reference: one query for a type and a
level. What it shows counts in the limits of a selection.

### The storage

- **A port in the application, `FileStorage`**: put, read, remove. Flysystem implements it, so its classes stay in `Infrastructure`.
- Two adapters, chosen by the environment: a directory, for development and one machine, and S3 through `async-aws`.
- **Tests run against both**: one set for the port, like the conformance suite of the databases. The S3 server is a pinned MinIO image in Compose, from a registry of the `ingot` family; it
  can be pulled without signing in. It is only for tests and never a requirement of the service.
- `make up` uses the directory `var/files`.

## Blocks

| # | Block | Done when |
|---|---|---|
| 1 | **Storage and upload** | a type with a file field can be defined, a file is uploaded twice with one result, and both storages pass the same tests |
| 2 | **Files of objects** | a write claims a file, a download gives back its bytes and hash, a list of files works, and an old revision still gives its file |
| 3 | **Going away** | replacing, deleting, erasing, the purge and the check; the check finds each of its four cases, and the purge is stopped after each of its steps and finishes the next time |
| 4 | **What is known about a file** | `select=scan{name,size}` on a page of objects is one more query, and the document for readers is complete |

- **Until block 3 nothing is ever removed**, so the first two are not run with real data.
- Block 3 is tested with a write and a purge of the same file at once, on the three databases.
- It also walks every row and every stored file at the end of its tests: none without the other.
- `docs/architecture.md` tells the operator about cron, the storage, `max_request_size`, the space for temporary files, and that slow downloads need workers.

## Left out

- **Parts of a file** (`Range`) and uploads that go on after a break. A signed address would bring the first.
- **Previews, conversion, text inside files, a scan for viruses.** The store does not look into files. A client that scans uploads before it names them.
- **One file for many objects** and finding equal ones by their hash.
- **A limit on the space of a type or of a caller.** Nothing in the store has one yet.
- **Uploads straight to S3**, see question 3.

## What the later stages have to mind

- **Stage 4**: a download has to ask the same questions as a read: is the object in the row filter, and may the profile see the field. That is why the row has the object and the field. A masked file field cannot
  be downloaded, and the name of a file is as sensitive as the file. Whoever may see only the current state must not get a file of an earlier revision.
- **Stage 5**: `field` is a path, so a migration that renames a field has to change the rows too. A wider `media_types` or `max_size` is compatible, a narrower one is not.
  **A type that gives up its last file field still has files**: a deletion, a download, the purge and the check ask the active definition today, and then have to ask whether any version had one.
  Otherwise an erasure would leave them.
- **Archiving**: the rows of an object move with it, the bytes stay where they are.

## What the building corrected

### Block 1

- **Every file field allows all media types until it names some**, so the default is an empty list and not a missing one. A list that can be missing is reported as a whole when one of its
  entries is wrong, and not at that entry.
- **"The same file" is more than the same bytes**: the name, the media type and the field count too. Otherwise a second upload with another name would get `204`, and the name would be lost without a word.
- **HTML and SVG are refused only where no text is expected**, such as under `application/pdf`. A CSV or a Markdown with one tag in it looks like HTML, and the first version refused it.
- **Of the images, four are recognised against the word of the caller**: PNG, JPEG, GIF and WebP. Others are known under several names, and some camera formats look like TIFF, so "another image"
  would have refused files that are right.
- **In a directory a file is written under another name first, and then renamed.** Flysystem empties the target before it writes, so of two uploads of one file at once the one that broke off
  could leave a cut file that the other had already marked as `stored`. What is left behind ends with `.part`, and `app:files:check` has to know it.
- **The rights of an object on S3 are not left to Flysystem.** It sends `private`, which a bucket without access lists refuses.
- **The storage is one address in the environment**, `FILE_STORAGE_URL`, like the database.
- The port has only what a caller needs so far: `put`. Reading and removing come with the blocks that use them, and so does the state `removing`.
- Until block 2 an object can name a file that is not there.
- Measured in a worker of 256 MB: a file of 64 MiB is taken, one byte more is `413`, and so is a JSON document of 64 MiB.

### Block 2

- **The object is written first, and then gets its files**, because the row of a file points at the object. The check and the lock come before.
- **The end of an upload reads the row again.** Of two uploads of one file at once, the slower one could have taken the file from the object that had named it in between.
- **A download has the length in `Content-Length`**, and 64 MiB came through a worker of 256 MB with their hash. The first measurement had not sent the header itself.
- **Symfony writes `charset=utf-8` behind every text**, also behind a CSV in another encoding. A download says only what was uploaded.
- The answer is a plain `StreamedResponse`: RoadRunner's bundle does not stream a class that extends it.

### Block 3

- **What breaks off in a directory lies in `.unfinished`**, not next to the file. A purge of a file also takes what its broken uploads left, and it does not have to list a directory with all the files of a
  type for that. What a purge does not reach, the check reports after a day.
- **There is a column `removed_at`**: without it nobody could say that a purge is late.
- **The row is locked while the bytes go**, so nobody can upload under the id in between. An upload that ends when its row is gone removes its own bytes, and answers `410`.
- **Uploading a file again gives it new time.** Otherwise a caller that repeats an upload after a day would get `204` for a file the purge is about to take.
- **A file somebody is writing about is left for the next purge**, instead of ending the whole run.
- The line about a file nobody named goes to the output of the command, not to the log of the service. It has no name of the file, which can be personal.
- **A file nobody named is known by its row, not by the purge that found it.** Of two purges at once, one could mark the file and the other remove it, and neither wrote the line.
- The check does not report what is younger than a day: it can be the work of somebody right now.

### Block 4

- **Files count among the 10 000 objects a request can open**, each as often as it is shown, and what is shown of them among the values and the bytes.
- **A revision shows a file as its id**, like a reference: it opens nothing.
- What is shown is read in the moment of the objects, so a file is never gone from an object that still names it.

### The review of all four blocks

- **A directory that is not the storage is not an empty storage.** Flysystem takes a file it cannot see for one that is gone. A purge run by another user, or without the volume, forgot the rows and
  left the bytes. Now it needs the directory every write makes.
- **A silent S3 server held every worker for minutes**, because the client waits 60 seconds and tries three more times. Now it is given up when nothing moves for 20.
  A plain limit of silence would have cut off every upload that takes longer than it, because the server only speaks at the end.
- **A purge waits until no upload of the file can be on its way**, 2 hours from the last one. The same file sent twice, one of them slow, could be named, erased and purged before the slow one ended. Its bytes then
  stayed for good, or stood under an id that had been used again. An upload is cut off after an hour.
- **A path in the address of a bucket is refused.** It was ignored, so two installations with a path each shared one place, and the purge of one could remove the files of the other.
- **A purge ends early when failures have taken a minute.** A silent storage would have cost 20 seconds for each file, and cron would have started the next purges beside it.
- **Uploading a file again brings back bytes the storage lost.** It answered `204` and changed nothing, so a file lost with a restored storage could not be repaired by its caller.
- **`FILE_STORAGE_URL` has no default outside Docker Compose.** Symfony reads `.env.dist` where there is no `.env`, so a production without the variable kept files inside its container.
- **Bytes come back only to the file they belong to.** Between the look into the storage and the lock, the id could have been erased, purged and used again for another file.
- **The purge also stops while copies are made**, or a file the copied database names can be in neither copy.
- After a power failure the new name of a file can be lost although its bytes are on the disk. The check reports it, and sending the file again repairs it, so the directory is not synchronised too.
- Reviewed and left: `201` of an upload has no `Location`, because there is nothing to read until an object names the file. A form with a part named `file[name]` ends in `500` inside the
  RoadRunner bundle, before any code of the service.
