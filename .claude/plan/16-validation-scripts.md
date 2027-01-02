# 16 — scripts that check an object

**Status: approved on 2027-01-02.** Chosen by the owner instead of fixed rules between fields, which a first version of this plan had. Plans 12 and 13 are not approved yet, and plan 14 is being built. It needs a released version of the script package of the ingot family, which has a plan of its own and no name yet. How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when a script in the definition of a type refuses a contract that ends before it begins, whoever writes it; when nobody can upload a script whose examples fail; and when most of those examples were proposed by the store and confirmed by a person.

## 1. The script

```json
"validation": {
  "language": 1,
  "script": ["if ($o['ends_on'] !== null && $o['ends_on'] < $o['starts_on']) {", "  fail('/ends_on', 'ends_early');", "}"],
  "messages": {"ends_early": "It would end before it starts."},
  "examples": [
    {"name": "ends on the day it starts", "content": {"starts_on": "2026-06-15", "ends_on": "2026-06-15"}, "expect": []},
    {"name": "ends a day early", "content": {"starts_on": "2026-06-15", "ends_on": "2026-06-14"}, "expect": [{"pointer": "/ends_on", "rule": "ends_early"}]}
  ]
}
```

- **It looks like PHP and is not run by PHP**: the package reads it and does it step by step, and knows nothing but what is on its list. `language` is the version of that language, so a stored script means the same after an update.
- **It belongs to the definition**: with its versions, its migrations and the files of [plan 15](15-definitions-from-a-directory.md). One line is one entry, so a merge request shows what changed.
- **It gets the content of one object as it will be stored, and nothing else**: not its id, its former state, other objects, `given`, who writes, the time, chance, network, files or the database. So the same content gets the same answer today and in a year. It changes nothing.
- **Every field of the type is there, also an empty one.** One the type does not have is an error, or a misspelled name would be a check that never fails. An empty list is an empty list. References and files are ids.
- **A field with `on_delete: clear` is not given to it**: a deletion clears it without anybody looking at the object.
- **Messages stand beside the script, and `fail` names one.** So nothing the script computes can get into a message, and no hidden value either. A client can show its own text by the name.
- **A finding is like any other**: `422`, `object.rule_broken`, the pointer, the message and `"rule": "ends_early"`. It comes together with references that lead nowhere, once every value is right by itself. A pointer has to lead to a place of the type.
- **It runs for every `PUT`, `/writes` and restore that changes something**, in the dry run of a migration and while it copies. Without a token it runs before anything is locked.

**Limits**: 64 KB of script, 2 million steps and 16 MB by the count of the package for an object, 20 million steps for a request, 50 findings, 50 messages of 200 characters.

## 2. Testing it

**Examples are kept with the script**, 50 at most, as a part of the 512 KB of a definition. They run at each upload, before any object is looked at, and **a script whose examples fail is refused**. A content has to fit the type, without its references being looked for. They hold made-up data only: they are exported, and seen by all who see the script.

**`POST /types/{name}/validation/tries` changes nothing.** It takes a `validation` that is not saved, or none for that of the type, and says what it does:

| Sent | Answered |
|---|---|
| `"content": {…}` | the findings, or the line where it stopped and why; the steps; the lines it reached |
| `"objects": true` | the same as a dry run of a migration: up to 10 000 objects or 10 seconds, how many pass, the first 20 that do not |
| `"generate": true` | contents the store made, with what the script says to each **today** |

**What is generated**: the limits of every field, which are lowest, highest, longest, empty and each option; the values around every constant in the script, also as a length; and the same again for each content that reached something new. Then a small set of them is kept that reaches the same places. It ends after 10 seconds. Reached means each outcome of each condition, also of the parts of an `&&`. The package finds the constants and the places, and the store knows the fields. The answer also names:

- places no content reached, errors, and findings at fields that do not exist,
- steps and memory for the largest object the type allows, and a warning above a quarter of the limits.

**A generator knows what a script does, and not what was meant.** A `<` that should be `<=` is generated as happily as the right one. So each content comes without `expect`, which the store demands in an example: a person looks at what the script says, and writes down what is right.

Tried with three scripts: contracts, an order with a sum, a number with a check digit.

| | Limits of the fields | and constants | and from what reached something | Kept |
|---|---|---|---|---|
| contract | 31 of 36 outcomes | 32 | 35, after 6631 runs in 0.3 s | 8 |
| order | 19 of 20 | 19 | 20, after 707 | 4 |
| check digit | 1 of 12 | 10 | 12, after 90 | 5 |

The one left open was a `foreach` over an empty list, which the trial did not try as a limit of a field.

**What it does not find**: a number whose remainder by 97 has to be right. In such a script 3 of 10 outcomes stayed unreached, and the answer names their lines. Somebody who knows a right number adds it.

**When the type changes**, the definition is sent as a whole, so its examples have to fit it. One that does not is a finding at its place, and nothing is changed. The dry run of a migration also answers with what the steps make of the former examples, to be looked at and copied. They are not taken over by themselves: what is right may have changed with the type.

## 3. Changing it

| Change | How |
|---|---|
| the script goes, other messages or examples | in place, at once |
| another script, or the first one | every object is looked at, and nothing is copied |
| together with something that needs a migration | the migration does it |

- **A new script is a narrower limit**, and nobody can tell from its text whether it is not. So every object has to pass.
- **It is a job like a migration, without new tables.** `app:migrations:run` goes through the objects while others write. Then it looks at those that changed meanwhile, until few are left, closes the type for these, and switches. That makes a minor version, and followers go on.
- **When an object does not pass, the job is `blocked`** and names it, and the former script stays. Writing goes on.
- **Estimated for 1.5 million contracts**: 20 seconds for the checks alone, besides reading the objects. With 50 000 values in each object it is half a day.
- **An old revision that does not pass can be read, and not restored.**

## 4. When the script itself fails

An error, too many steps or too much memory **lets no write through**.

- **The writer gets `409`, `type.validation_failed`**, with the type and the version. Not `422`, because their content may be right, and not `503`, because trying again does not help. Nothing of the error is in it.
- **The operator gets it in the log**: type, version, id of the object, line and reason, without a value. `storage_validation_seconds` and `storage_validations_failed_total` have the type, and `app:diagnose` names a type whose script has failed.
- **The quick way out is `DELETE /types/{name}/validation`**: in place, in moments. The type is then checked by its fields alone. Putting a script back looks at every object again, those written meanwhile included.

## 5. Who hears what, and who may upload

- **Who writes with a token** (plan 13) gets every finding at a field they see. One at a field they do not see is `object.rule_broken` at the root without name and message: the content does not go together with something they cannot see. Trying many values can still find a hidden one.
- **The script, its messages and examples are shown only without a token**, because they name fields.
- **Whoever defines types uploads scripts**, at the management door. They can already read and change everything. What a hole in the package would add is the worker itself: the password of the database and the network it reaches.
- **One type can slow the others**: a worker that checks answers nobody else. The limits above bound that, and the metric says which type it is.

## 6. What runs it

**One narrow port**: take a script and refuse it with findings, or name its constants; run it with a content, and answer with findings or why it stopped, and on request with the places it reached. Everything else here does not know the package.

Three ways were tried: two extensions of PHP that run other languages in a sandbox, and a prototype of this one. The owner chose this one.

- **It needs no extension**, so an update of PHP waits for nobody. One of the two did not build for PHP 8.6.
- **Decimals and whole numbers are exact**: `0.1 + 0.2 === 0.3`. Both others need rounding.
- **Steps are counted and not time**, so a script stops at the same place on every machine.
- **It is the quickest for what is usual and the slowest for what is large**: 0.01 ms for a contract of 20 values, 27 to 33 ms for an object of 50 000, where the quickest of the three took 8 to 11.
- **Its count of memory is an estimate**: 22 MB were used when 16 were counted. So the limit is set to where twice as much does no harm to a worker with 256 MB.
- **No way out was found with about 50 tries**, which become tests of the package. In a RoadRunner worker, 1200 requests, a fifth of them stopped, left the same four workers.

## Blocks

| | Block | Size |
|---|---|---|
| 1 | The port and its adapter on the package: the content as its values, `fail`, the limits | small |
| 2 | `validation` in a definition with messages and examples, for a type without objects; checked at every write; what happens when it fails | large |
| 3 | The job that looks at every object, for a type that has some; migrations and their dry run | large |
| 4 | A try with one content or the objects there are | small |
| 5 | Generated examples and what no example reaches | medium |
| 6 | What a token hears | small |
| 7 | The example: contracts and counterparties by scripts, its own checks gone where they are the same | small |

- **Order**: 1, 2, 3. 4 after 2, 5 after 4. Block 1 needs the first release of the package, and 4 and 5 the one that knows which places were reached. 6 after 2 and block 4 of plan 13. 7 last.
- Block 2 changes a sentence of `docs/prd.md`: business logic stays outside, except for what one object has to fulfil by itself.

## What it gives up

- **A part of the business logic moves into the store**, where the services that write cannot test it with their own tools.
- **Code of other people runs beside the password of the database.** A process of its own would be safer, and is another thing to install.
- **The language is ours to keep**: its documentation, its mistakes, and every stored script. The package carries that, and the store waits for its releases.
- Scripts are harder to read than fixed rules, and a form cannot take them over. It sends a dry run of plan 13 to know. The schema of plan 12 does not show them.
- Messages are fixed texts. "At least 5" cannot name a number the script has computed.

## Left out on purpose

- Scripts that change an object, compute a field, call something, or look at other objects. Scripts that only warn.
- Libraries shared by several types, and more than one language at a time.
- Generated examples that become part of a definition without a person.
