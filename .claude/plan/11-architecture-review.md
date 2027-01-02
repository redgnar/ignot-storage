# 11 — architecture review: a component others build on

**Status: a review the owner asked for on 2027-01-02, with proposals. Nothing here is decided.** What is chosen gets a plan of its own.

The question: what would make this a better component of a larger system, one that lets data be offered by an API simply and treats data generically. Two looked at it apart from each other, with stages 6 and 7 built: one read the code, the other connected a web page, a service that keeps a copy, and a partner with limited access, knowing only the documentation.

## Judgement

- **Putting a new kind of data in is simple.** Two related types, their profiles and fifty objects took about twenty requests and no code.
- **Offering it is not yet.** Each consumer needs a service of its author's in front of the store, and a new type is invisible until a profile names it.
- **The core needs no rewrite.** What is missing is at the edges: who calls, how copies are kept, how others learn the shape of the data, how the store is installed.

To be kept: rights that are part of every read, writes that can be repeated, `/changes` without gaps, one error format that lists every finding, a migration that can be interrupted anywhere.

## Proposals

### A. Offering data simply

| What | The situation | The smallest change | Size |
|---|---|---|---|
| A description of a type for machines | content is "an object" in `docs/openapi.yaml`, so a generated client knows no field | `GET /types/{name}/schema`: JSON Schema of what this reader sees. It describes, and validates nothing | medium |
| Objects by a list of ids | 100 changed objects are 100 requests; `id` is no field of a filter | `id == …` and `id in […]` | small |
| A rule for every type in a profile | a new type is found by nobody, and is defined again | `"*"` beside the named types, with classifications only; a named type wins | medium |
| Browsers | a page of another origin is blocked; no CORS header is ever sent | allowed origins as a setting of the public door | small |

### B. Copies that can be trusted

| What | The situation | The smallest change | Size |
|---|---|---|---|
| The version of the type | after a rename the copy got no error and kept the old names | the version in the answers of `/changes` and of objects | small |
| A restored backup | once the numbers have passed the follower's own, it misses what was written since and never knows | a mark inside `last`, renewed by a command after a restore | small |
| What changed anywhere | ten followers of a hundred types ask a hundred questions each | `GET /changes` without a type answers `last` for each | small |
| Following without the management door | whoever keeps a copy has to reach the door that writes and deletes | `/changes` at the public door, for a profile without a filter on the type | small |

### C. One store for several teams

| What | The situation | The smallest change | Size |
|---|---|---|---|
| Who calls | the name beside an application's key is thrown away, and any application can sign as another one | `Caller-Identity` has to begin with the name of the key | small |
| What an application may do | a key that may define a type may also erase everything | a key limited to types by the start of their name, and with or without profiles and tokens | large |
| Two people change one profile | the later `PUT` undoes the earlier one, and nobody is recorded | an expected version, and who did it, for types and profiles | medium |
| A partner without a service of ours | a token lasts a day at most and comes from the management door only | a lasting credential for one profile and its values, exchanged for tokens at the public door | medium |

### D. Filters and rights along a reference

"Inspections of machines in this workshop" is not possible, in a list or in a profile. The value has to be copied into the other object, and a copy that is forgotten shows data to somebody who should not see it any more. One step along a reference would end that. It is the largest gap of the generic approach, and the one with a price: each such read joins another table. To be measured before it is decided. Size: large.

### E. Ready to be installed

There is no image with the application in it, no release and no page on installing and upgrading. `/health` waits for a free worker, so a healthy server can look dead during a long change. Size: medium.

## Later, when somebody needs it

- **A rename that readers survive.** Today add the new field, let writers fill both, and remove the old one later. Two names for a while would do it in one step.
- **Writing only some fields.** A writer that does not know a new field empties it.
- **Taking a type away**, a count with a limit.
- **Rules between the fields of one object**, such as an end after a beginning, each with a message of its own. Plan 16.
- **Tokens signed by a registered issuer**, so that nobody has to ask the management door for one. Plan 17.
- **A directory of types and profiles, applied as a whole**: first a plan of what would change, and never a removal. Plan 15.
- **Tools for agents**, outside the store, on the API there is. Plan 18.

## Looked at and left alone

- **Webhooks and queues.** Followers that ask keep the store ignorant of its surroundings, and B makes asking cheap.
- **Two active versions of a type**, polymorphic references, units and labels of fields, an export of many objects: each is paid for in every layer, and nobody has asked.
- **The layers and the two places that mask a value**: held by tools and tests.

## What breaks first when it grows

- **Types**: the profile is parsed for every request, and one lock covers all definitions. Supposed, not measured.
- **Objects**: searches by a part of a text, and changes and revisions, which are never trimmed.
- **Callers**: four workers, each held by a download or a change of a type for as long as it takes.
