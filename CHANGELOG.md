# Changelog

For each version first what whoever upgrades has to do, in this order, and then what is new. How an upgrade goes is in [`docs/installing.md`](docs/installing.md#upgrading).

## Next

The first release.

**To do**, for those who ran the store from a checkout before:

1. Two doors on one machine without containers: give one of them a `HEALTH_ADDRESS` of its own, as with `METRICS_ADDRESS`. [Nothing refuses](docs/installing.md#starting) the same one twice, and then either of them answers.
2. Move probes from `GET /health`, which waits for a free worker, to the [new addresses](docs/architecture.md#alive-and-ready).
3. With several servers: a follower that has a `last` from a new server gets `400` for it from one of before. Nothing is lost, and it goes on when all of them are replaced.

**New**

- An image with the application in it, which runs as a user without rights.
- RoadRunner says at a port of its own whether a server is alive and ready, also while every worker is busy.
- A filter can name the `id` of objects, [in a list](docs/reading-objects.md#filters) and [in a profile](docs/access.md#profiles).
- `last` of `/changes` says [in which version of the type and in which store](docs/reading-objects.md#what-changed-since) it is true. After a migration, and after `app:changes:restart`, a follower is told to begin again. What followers keep today goes on being taken.
- **[`/changes`](docs/reading-objects.md#what-changed-since) is at the public door too**, brings the objects along with `select`, and names every type with something new.
- `GET /types/{name}/schema`: what an object looks like for who reads, as a [JSON Schema](docs/reading-objects.md#the-schema-of-a-type).
- A field can say that it is [`deprecated`](docs/type-definition.md#every-field), and what to use instead.
- **A profile can have [a rule for every type](docs/access.md#a-rule-for-every-type)**, those that are defined later included. What it opens is in the answer to saving it, and to defining a type.
- **Web pages of other origins can read at the public door**, those that [`ALLOWED_ORIGINS`](docs/architecture.md#two-doors) names.
- A page on [installing, upgrading and bringing a copy back](docs/installing.md).
