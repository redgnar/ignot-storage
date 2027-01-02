# 15 — definitions from a directory

**Status: approved on 2027-01-02.** Chosen by the owner out of "Later" of the [review](11-architecture-review.md). Plans 12 and 13 are not approved yet, and plan 14 is being built. It needs the expected versions of plan 13 (block 2) and the image of plan 14. How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when a team changes a type in a file, reads in its merge request what that does to the running store, and has it done by one command that can be stopped and started again; when what was tried on a staging store comes to production the same way; and when the example has no commands of its own for that.

Today each team writes such a program itself. The example has three commands for it, and the order of its types is in the names of the files.

## 1. The directory

```
types/contract.json              what PUT /types/contract takes
profiles/unit_staff.json         what PUT /profiles/unit_staff takes
migrations/contract/01-signed-on.json    what POST /types/contract/migrations takes: definition and steps
migrations/contract/02-wider.json        what PUT /types/contract takes: a change in place that the next migration starts from
```

- **Nothing in it is a new format.** Each file is the body of a request that exists, so the documentation of types and profiles is also that of the files.
- **Nothing is ever removed because a file is missing.** What the store has and the directory does not is named, and that is all. Deleting a profile stays a request somebody makes on purpose.
- **A type without `lookups` in its file keeps those of the store**, and the answer names them. They are added by whoever runs the store, after `app:diagnose` said so, and must not vanish with the next release. A file in `types/` that has `lookups` decides them.
- **A migration keeps them too.** Today one whose definition has no `lookups` removes them all. So the command sends those of the store along, with the new names of renamed fields. One whose field goes or can no longer be filtered by cannot be kept, and the plan names it.

## 2. What would change

`POST /definitions/plan` takes all files in one document and changes nothing:

```json
{
  "steps": [
    {"do": "define", "type": "supplier"},
    {"do": "change", "type": "unit", "version": "1.3", "differences": ["field phone is new", "the lookup of name goes"]},
    {"do": "migrate", "type": "contract", "version": "1.4", "with": "01-signed-on", "profiles": ["auditor"]},
    {"do": "save", "profile": "unit_staff", "revision": 7}
  ],
  "only_in_the_store": {"types": ["payroll"], "profiles": []},
  "findings": []
}
```

- **The store compares, and not the command.** Whoever reads a type gets what their profile shows of it, so a program outside cannot tell what is really different. And what goes in place is known by the code that does it.
- **Everything wrong is named at once**, with the file and a pointer: a reference to a type that is in neither place, a profile that does not fit the types as they **will** be, a difference that needs steps nobody has written.
- **It is an answer about this moment.** What only the objects can tell, such as values that are shared, comes when it is done, or from the dry run of a migration.

**The order** is that of the references: new types first, a type after those it points at, migrations after the types they need, profiles last.

- **Types that point at each other** are defined without the fields that close the circle, and then get them in place. That works when one of these fields is not `required`, because a required one cannot be added in place. Otherwise it is a finding at that field.

**A migration needs its steps, and a person writes them.** A field that is gone and one that is new can be a rename or not, and a wrong guess loses the values.

- **Which file is next is found in the versions of the type**, whose definitions the store keeps all. Each file leads to one definition. The last file whose definition the type has had, lookups aside, is done with all before it, and the next ones follow in their order.
- **When the type has had none of them, the files are tried**: the next is the one that fits the type as it is, in place or with its steps. When several fit, it is a finding that names them, and a person brings the type to one of them. To take the last would be wrong: a step that only fills a new, optional field is
  not missed by any check, and its values would be.
- A new store starts from `types/` and needs no file.
- **A difference that needs a migration and no step needs no file**, such as `audited` switched on.
- **Another script of [plan 16](16-validation-scripts.md) needs no file either.** It is a change in place for which every object is looked at, so the plan says it like a migration, and the command tries it with the objects there and waits for the job. Its examples come along and run again.
- When no file fits, the finding lists the differences. A file with `remove` is the one way this takes data away: somebody wrote that line.

## 3. Doing it

```sh
docker run -v ./definitions:/definitions -e APPLICATION_KEY=… ignot-storage:0.4.0 bin/console app:definitions:apply /definitions --store=https://store.internal
```

- **The command speaks HTTP, always**: to the management door, with a key where one is asked for. So it runs from the image of plan 14 on any machine that reaches the door, needs no database, and is the same for who runs the store and for who only uses it. Whoever has no such image reads the plan from
  the request and sends the requests of its steps themselves.
- **It asks for the plan, shows it, and does it step by step** with the requests there are today: `POST /types`, `PUT /types/{name}`, the migration, `PUT /profiles/{name}`. No request does all of it: one that builds indexes and waits for migrations would run for an hour.
- **Without `--yes` it asks first. Without `--with-migrations` it stops before the first one** and says so: a migration keeps everybody from writing the type until it is over.
- **With it, each migration is tried with `dry_run` first**, and is not started when an object does not pass, a field would be emptied or a profile would be closed by it that the directory does not correct. Then the command waits until it is switched. `app:migrations:run` of the store does the work, as always.
- **With `--check` it changes nothing**: it shows the plan, makes the dry run of each migration that fits the type as it is now, and ends with `0` when there is nothing to do, `1` when there is something, and `2` when something stands in the way.

**Broken off half way**, whatever is done is done, and starting it again makes a new plan of what is left. Every step but a migration can be repeated today. A migration that runs already is waited for, and one that is `blocked` stops the command with its obstacle.

**Two people at once**: each step is sent with the version the plan was made for, `Expected-Version` for a type and `Expected-Revision` for a profile. Who comes second gets `412`, and the command ends and says that the store has changed. It does not try again by itself, because nobody has read the new plan.

## 4. The way out

`app:definitions:export /definitions --store=…` writes the directory from a running store. Exported and planned again there is nothing to do; a test holds that. **No objects, files, tokens or keys are ever in it.**

- **Migrations that were switched are written too**, in their order. The store keeps the request of each. Abandoned ones are left out, and one that is not over is named.
- **Before a migration comes the definition it started from**, as a file of its own, when the file before does not lead to it. Otherwise a field that was added in place and then renamed would be unknown to a store that is further behind.
- **A file that means the same stays as it is**, with its name and number. New ones get the next numbers of their type: `03-in-place.json`, `04-migration.json`. They can be renamed as long as the order stays. A file this store has not made stays too, and is named.
- **Lookups are left out and named**, because they belong to the objects of one store. `--with-lookups` writes them into `types/`. A file that has some keeps its own.
- It needs `GET /definitions`, which answers with the whole types, their switched migrations and the profiles in pages by name, **at the management door and without a token**. That is an exception to "everything that shows a type needs a token", made for it and for the plan above. A profile cannot do it: one that shows every field would have to
  name every classification, and a new one would be missing without a word. Whoever reaches that door can write such a profile anyway.

## 5. From staging to production

Somebody changes a type on a staging store by requests, until it is right. Then:

```sh
app:definitions:export /definitions --store=https://staging.internal
git diff                                                                # read it, and open a merge request
app:definitions:apply /definitions --store=https://store.internal --check             # in its pipeline
app:definitions:apply /definitions --store=https://store.internal --with-migrations   # after the merge
```

- **Production can be several versions behind.** Each type gets the migrations it had on staging, in the same order, and not one large one.
- **What differs there is its objects, so the dry run on production is what counts**, and not that it went well on staging. `--check` makes it, and `2` stops the merge request. `1` is what a change looks like.
- **The dry run does not see everything**: not more than 10 000 objects, not values that two objects share, and a migration only when everything before it in its type is done. `--check` names those it could not try; the command tries each when its turn comes. What was missed blocks the migration. Then the type is as it was, and can be written again once the migration is abandoned.
- **Lookups do not come along.** Those of production stay, and `app:diagnose` there says what its lists need.
- **Every attempt comes along**: a field that was renamed twice is two migrations. Make staging anew from the directory and do it once, before exporting. Files joined by hand would be written again by the next export.

## Blocks

| | Block | Size |
|---|---|---|
| 1 | `GET /definitions` and the export | small |
| 2 | `POST /definitions/plan`, without migrations | medium |
| 3 | `app:definitions:apply`: define, change, save | medium |
| 4 | Migrations in the plan and in the command, which keep the lookups | medium |
| 5 | Migrations in the export. A test takes a store that is two migrations behind to the same definition and the same objects as another | medium |
| 6 | The example: its directory in this form, its three commands gone | small |

- **Order**: as in the table. 1 and 2 can be built side by side.
- `tests/EveryRoute.php` gets both addresses, as ones that need no token and are not at the public door.

## Decided by the owner

**The directory wins when somebody has changed a type or a profile in the running store by hand.** The command undoes it, as the last `PUT` does today, because that is what the directory is for, and the plan shows each such difference before. The other way was to refuse whatever was not changed by the
command last; the store then has to keep who owns a definition, and every urgent change needs a second one to be released. Lookups are left alone either way.

## What it gives up

- **Between a migration and the saving of its profiles a few seconds pass** in which a profile that names a changed field opens nothing of the type. It cannot be saved earlier, because the field is not there yet.
- **It is not one transaction.** A plan of five steps can end after three. Each state in between is one that requests could have made as well.
- A plan that was read yesterday and one that is done today can differ. The command shows the one it does.

## Left out on purpose

- **Removing** a type or a profile, and a list of what may be removed.
- **Guessing steps**, also as a draft to be corrected: a wrong one looks as good as a right one.
- Issuers of [plan 17](17-tokens-from-an-issuer.md): they differ from one installation to the next, and a directory is shared by them.
- A variable inside a file, so that two stores can differ: that is two directories.

## What the building corrected

### Block 1

- **"Means the same" is asked of the model and not of the text**: a type is compared as a definition, so the order of its fields counts, and a profile without the order of its members, because nothing depends on that.
- **A page ends after 1 MiB of definitions too.** Names alone would let a page of 100 types at their limit of 512 KiB be 50 MiB.
- **A file the export would have to write over is never written when it cannot be read**, and then nothing is. The former text could be the work of somebody.
- **Lookups of a file whose fields the store does not have any more are dropped and named.** Kept, they would make the file one that no store accepts.
- **A store newer than the command is a refusal that says so.** The command reads each type by its own model, and would leave out what it does not know.
- The documentation is a file of its own, `docs/definitions.md`: it is neither about describing a type nor about running the store.

### Block 2

- **The order is found by trying.** Each step is judged by the code that judges the request itself, against the types as they are after the steps before, so a plan cannot promise what a request refuses.
- **Of a circle only the smallest part waits**: the field, or the structure or list around it when that can be left out and the field cannot. What `unique` says of it waits too.
- **A step carries the definition when the file is not what has to be sent**: for lookups that stay, and for a field that waits. Otherwise somebody without the command could not do the plan by requests.
- **`lookups` of a plan says which types keep those of the store, and which lose one.**
- **A change that broke off after its definition was saved looked like nothing to do**, while an index or a foreign key was missing. So the tables of each type that is the same are looked at, as `app:types:check` does, and the change is sent again. Found by asking what a server leaves that stops at each step.
- **A profile with the same document is saved again when it opens nothing any more**, because a migration has put another field under a name it uses.
- **A document has 2 MiB at most.** One of 3.6 MiB with 52 000 fields took a worker to 260 MB, which is what it may have. Of one file the first 100 findings are kept, and a file is no larger than the request it stands for.
- **What a broken file is about is not reported a second time** by those that point at it.
- **A definition that needs a migration, and a type that is being migrated, are findings until block 4.**
- **The tables of all types are read at once**, which a review asked for: one type after the other took 140 s for 200 small types on MariaDB, and now 3 s. Most of it was Doctrine looking for JSON columns in the checks of every table. What looks wrong then is looked at again alone, so that a change somebody makes meanwhile is not reported. `app:types:check` does the same. On SQLite, whose tables Doctrine cannot read at once, 200 types take 8 to 10 s. Above 3000 tables they are read one by one: 700 types with 20 fields brought a worker to 180 MB.
- **600 new types that point at each other in a row take 4 s** instead of 66.
- **A number no float can have is a finding at its file**, and the other files are still checked.

### Expected versions, brought forward from plan 13 (block 2)

Block 3 needs them, and plan 13 was not approved yet. Built here: `Expected-Version` of a type, and the `revision` of a profile with `Object-Revision` and `Expected-Revision`. Nothing else of that block.

- **The same definition, lookups or profile is a success whatever was expected**, as with an object, so a request whose answer got lost can be sent again. A migration has no such case: its request always starts one.
- **The version is compared again under the lock.** Otherwise the second of two people who wait for each other would pass with the version both have read.
- **The same profile is a new revision when a type was migrated in between**, because the version of the type it was checked against is part of what it opens.
- `revision` in a step is 0 for a new profile, which is what `Expected-Revision` takes for it. It replaces the `new` of block 2.

### Block 3

- **A finding, a refusal and a store that does not answer are all `2`**, also without `--check`. A pipeline takes `1` for a change that can be made.
- **An empty directory is refused.** A mistyped path would otherwise end with "nothing to do".
- **A file that is no JSON goes to the store as `null`**, so that everything else is judged in the same answer, and the command names it itself.
- **The command keeps nothing between two starts.** A test stops it after each step of a plan with two types that point at each other, and the next one ends with the same definitions.
- Shown from the development image. **Left to prove: the same from the image of plan 14**, that the command is in it, starts without a database address, and can read a directory that was mounted.

### Block 4

- **The newest version that is one of the files says where a type is**, not the last file it ever was. A type that was migrated and taken back by hand would otherwise count as done, and one whose field is renamed there and back could not go on.
- **A used file that was changed, and one put between two that are done, are findings**, which a review asked for. The first was done again on top of what it had done, so that a price was raised twice, and the second was passed over without a word. The steps are compared with those of the migrations the store has switched. When a definition comes twice, what the type went through before says which file it is.
- **A profile that opened nothing of the type before stops no migration**, and is not named as one the change does something to.
- **The command plans again after its last step**, and is no success when something is left.
- **Two files with the same number, a file with `dry_run` and a migration without a file in `types/` are findings.**
- **The steps and the definition of a file are checked against what the type will be by then**, so a chain of files is judged as a whole before the first is done.
- **A migration keeps lookups in the request that is sent**, as the plan says, and a lookup whose field moves into a structure cannot be kept.
- **The plan names renamed fields**, which the comparison of two definitions does not count as a difference.
- **What the type is in the end decides about profiles**, so those of the directory are saved once, after all migrations.
- **Between a migration of one type and the next nothing of another type has to wait**: changes in place come first, and migrations last.
- 2 MiB of migrations, 300 files with 100 fields each, take 115 MB and 5 s.
- Shown by stopping a store that is two migrations behind at each of six points, on all three databases.

### Block 5

- **The first definition is written too**, `01-in-place.json`, as what the first migration starts from. That is how a store that is still at the beginning is recognised.
- **Files that were taken away stay away** as long as a later one is there that the store has done. Otherwise every export would bring back what is long over.
- **Which file is which is found by the definitions**, and the longest row that goes together counts: a type can be renamed there and back, and then the same definition is there twice.
- **A file that leads to the same with other steps gets the steps of the store.** A field that is renamed keeps its values, and one that is removed and added does not, though the definition is the same in the end. Its lookups stay.
- **Each type in `GET /definitions` has the definition each migration started from**, because the request alone does not say it, and `is_migrating`.
- Shown on all three databases: a store two migrations behind ends with the same definitions, versions and objects as the one that was exported, and that one has nothing to do.

### Block 6

- **The example has two directories**: `definitions/` is the register, and `change/` what a merge request would add to it. With the change in one directory a new store would start from the end, and there would be nothing to show while the pages are used.
- **`make example` keeps a change that was made**, because it takes the directory with its files again. Without them the store would be behind its own past, which is a finding.
- The example speaks to the store only about objects now, and asks whether a type is being migrated.
