# ignot-storage

[![CI](https://github.com/redgnar/ignot-storage/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/redgnar/ignot-storage/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/php-%E2%89%A5%208.5-777BB4?logo=php&logoColor=white)](composer.json)
[![Databases](https://img.shields.io/badge/databases-PostgreSQL%20%7C%20MariaDB%20%7C%20SQLite-336791)](docs/installing.md#what-you-need)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max%20%2B%20strict-brightgreen)](phpstan.neon.dist)
[![Layers](https://img.shields.io/badge/layers-checked%20by%20Deptrac-brightgreen)](deptrac.yaml)
[![Mutation testing](https://img.shields.io/badge/Infection-domain%2C%20covered%20MSI%20100%25-blue)](infection.json5)
[![Code style](https://img.shields.io/badge/code%20style-PER--CS-blue)](.php-cs-fixer.dist.php)
[![License](https://img.shields.io/badge/license-MIT-lightgrey)](LICENSE)

A standalone service where data types are defined at runtime, and objects of those types are
written, versioned and read through a generic API. Requirements: [`docs/prd.md`](docs/prd.md).

**Status:** in progress. Types can be defined, read and searched for, and objects can be written, read, listed
and filtered, also by a part of a text. Every change of a versioned object is kept as a revision, and can be read and restored. An audit says who
changed what, and other systems can ask what changed since they last did. Several objects can be written together, all of them or none, and the values of a field can be unique. Objects hold structures and lists and point at each other: one
request can read an object with those it points at, and a deletion follows the rule of each reference. Files are uploaded, named by an object and downloaded, and removed when nothing can need them any more. Reading needs an access token, and its
profile says which types, objects and fields are there, and masks what some of them hold. A type can change: in place when no object has to be written again, and otherwise by a migration, while its objects are read as before. Metrics say how the store is doing, and `app:diagnose` what does not run and which lists are slow. What comes next is in [`.claude/plan/00-roadmap.md`](.claude/plan/00-roadmap.md).

## From an empty checkout to a listed object

You need Docker with Compose, and `make`. Every tool runs in the image.

```sh
make install   # build the image, install the locked dependencies
make up        # serve on http://localhost:8000
make migrate   # create the tables of the store; starts MariaDB too, which only the tests use
```

Define a type:

```sh
curl -i http://localhost:8000/types -H 'Content-Type: application/json' -d '{
  "name": "book",
  "description": "A book on our shelves.",
  "fields": [
    {"name": "title", "kind": "text", "max_length": 200, "classification": "public",
     "description": "As printed on the cover.", "required": true, "filterable": true},
    {"name": "pages", "kind": "integer", "classification": "public",
     "description": "How many pages it has.", "filterable": true}
  ]
}'
```

Write an object of it, under an id of your own:

```sh
curl -i -X PUT http://localhost:8000/objects/book/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11 \
  -H 'Content-Type: application/json' -H 'Caller-Identity: me' \
  -d '{"title": "Solaris", "pages": 204}'
```

Say who sees what, here somebody who sees every book, and get a token for them:

```sh
curl -i -X PUT http://localhost:8000/profiles/reader -H 'Content-Type: application/json' \
  -d '{"description": "Sees every book.", "types": {"book": {"classifications": {"public": "show"}}}}'
curl http://localhost:8000/access-tokens -H 'Content-Type: application/json' -d '{"profile": "reader", "actor": "me"}'
```

And list the objects that meet a condition, with that token:

```sh
curl -G http://localhost:8000/objects/book -H "Authorization: Bearer $TOKEN" --data-urlencode 'filter=pages > 100' -d sort=title
```

## Where to read on

- **How to connect an application**, by tasks: [`docs/connecting.md`](docs/connecting.md).
- How a type is described: [`docs/type-definition.md`](docs/type-definition.md).
- How an object is written: [`docs/writing-objects.md`](docs/writing-objects.md).
- How objects are read and listed: [`docs/reading-objects.md`](docs/reading-objects.md).
- Who sees what, profiles and access tokens: [`docs/access.md`](docs/access.md).
- Tokens signed by your own login service or a partner: [`docs/issuers.md`](docs/issuers.md).
- The endpoint reference, written by `make docs`: [`docs/openapi.yaml`](docs/openapi.yaml).
- **How it is installed, upgraded and brought back from a copy**: [`docs/installing.md`](docs/installing.md).
- What each version asks for and brings: [`CHANGELOG.md`](CHANGELOG.md).
- How it is built and checked: [`docs/architecture.md`](docs/architecture.md).
- An example of a client, a register of contracts: [`examples/contract-register`](examples/contract-register/README.md).
- The rules the code keeps: [`CLAUDE.md`](CLAUDE.md).

`make ci` runs every gate, and `make` lists every target.
