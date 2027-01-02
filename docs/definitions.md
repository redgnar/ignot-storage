# Types and profiles as files

What a store has defined can be kept in a directory, in the repository of whoever changes it: read by others in a merge request, and carried from one store to the next.

```
types/contract.json          what PUT /types/contract takes
profiles/unit_staff.json     what PUT /profiles/unit_staff takes
```

Each file is the body of a request, so [Defining a type](type-definition.md) and [Who sees what](access.md#profiles) say what can be in it. The name of the file is the name of the type or profile.

## Out of a running store

```sh
bin/console app:definitions:export /definitions --store=https://store.internal
```

- **It speaks HTTP to the [management door](architecture.md#two-doors)** and needs no database. Where that door asks for a key, set `APPLICATION_KEY`.
- **A file that means the same stays as it is**, also when its members are in another order or it is formatted otherwise. Everything else is written over.
- **No file is ever removed.** Those of types and profiles the store does not have are named.
- **Lookups are left out and named**, because they belong to the objects of one store. `--with-lookups` writes them. A file that has `lookups` keeps its own, also when there are none in the list, and is named when the store has others.
- **Nothing is written when a file that would have to be compared cannot be read**, or the store stops answering half way.
- No object, file, token or key is in it.

It asks for `GET /definitions`, which shows every type and profile whole, in pages by name: first the types, then the profiles. It needs no token, because whoever reaches the management door can save a profile that shows everything.
