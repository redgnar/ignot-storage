# Changelog

For each version first what whoever upgrades has to do, in this order, and then what is new. How an upgrade goes is in [`docs/installing.md`](docs/installing.md#upgrading).

## Next

The first release.

**To do**, for those who ran the store from a checkout before:

1. Two doors on one machine without containers: give one of them a `HEALTH_ADDRESS` of its own, as with `METRICS_ADDRESS`. [Nothing refuses](docs/installing.md#starting) the same one twice, and then either of them answers.
2. Move probes from `GET /health`, which waits for a free worker, to the [new addresses](docs/architecture.md#alive-and-ready).

**New**

- An image with the application in it, which runs as a user without rights.
- RoadRunner says at a port of its own whether a server is alive and ready, also while every worker is busy.
- A page on [installing, upgrading and bringing a copy back](docs/installing.md).
- [Access tokens signed by somebody you registered](docs/issuers.md): a login service, or a partner. Nothing changes for whoever registers nobody.
