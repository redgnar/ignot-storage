# ignot-storage

A standalone service where data types are defined at runtime, and objects of those types are
written, versioned and read through a generic API. Requirements: [`docs/prd.md`](docs/prd.md).

**Status:** in progress. Types can be defined, read and searched for, and objects can be written, read and listed, but not
filtered yet. What comes next is in [`.claude/plan/00-roadmap.md`](.claude/plan/00-roadmap.md).

## Working on it

You need Docker with Compose, and `make`. Every tool runs in the image.

```sh
make install   # build the image, install the locked dependencies
make up        # http://localhost:8000/health
make migrate   # create the tables in the development database
make ci        # every gate
make           # every target
```

How a type is described: [`docs/type-definition.md`](docs/type-definition.md).
How an object is written: [`docs/writing-objects.md`](docs/writing-objects.md).
How objects are read and listed: [`docs/reading-objects.md`](docs/reading-objects.md).

The endpoint reference is [`docs/openapi.yaml`](docs/openapi.yaml), written by `make docs`.
The rules the code keeps are in [`CLAUDE.md`](CLAUDE.md).
