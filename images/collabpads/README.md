# CollabPads Backend

Real-time collaboration server for CollabPads. It is a PHP port of VisualEditor's
["rebaser"](https://github.com/wikimedia/VisualEditor/tree/master/rebaser) (see also
https://www.mediawiki.org/wiki/VisualEditor/Real-time_collaboration), plus a permission check
against the wiki when a client connects, which the original does not have.

Design decisions are recorded in [../docs/adr](../docs/adr).

## How it works
- Clients speak Socket.IO 2 (engine.io 3) over WebSocket. On connect, the backend asks the wiki
  (`/rest.php/collabpads/acl/{page}/{token}`) whether the one-time token allows editing the page.
- A session with connected users is held in memory by one backend node, which owns it through a
  lease in the database. Changes are rebased in memory (`src/Rebaser.php`, no I/O), broadcast,
  and written to an append-only change log every 100 ms in one transaction (write-behind).
  Writes are fenced by the lease. If a session's changes can not be written for good, the session
  is unloaded and its clients reconnect and resynchronise.
- Data lives in the wiki's database (MySQL/MariaDB or PostgreSQL), in the tables
  `<prefix>collabpadsbackend_session`, `_author`, `_change` and `_schema` (PostgreSQL: in the
  configured schema). The backend creates
  and migrates them itself on start (`sql/`).
- `GET /health` and `GET /metrics` (Prometheus) on a separate port.

## Container image

```bash
docker build -t collabpads-backend .
```

The image runs PHP 8.5 with the `ev` event loop extension. Raise the open files limit
(`ulimits: nofile`) for more than ~1,000 connections per container; see
[docker-compose.yml](./docker-compose.yml) for an example. On `SIGTERM` the backend stops
accepting connections, closes the open ones, writes all pending changes and releases its
sessions (allow ~15 s, `stop_grace_period`).

### ENV vars
All settings come from [ENV variables](./config.docker.php) (example: [sample.env](./sample.env)):

| ENV Variable                              | Default                        | Description |
|-------------------------------------------|--------------------------------|-------------|
| `COLLABPADS_BACKEND_PORT`                 | `80`                           | WebSocket port. |
| `COLLABPADS_BACKEND_HEALTH_PORT`          | `8090`                         | Port of `/health` and `/metrics`. Do not expose it publicly. |
| `COLLABPADS_BACKEND_WIKI_BASEURL`         |                                | Base URL of the wiki, as reachable from the backend, e.g. `http://wiki-web:9090`. |
| `COLLABPADS_BACKEND_HTTP_CLIENT_OPTIONS`  | `{}`                           | JSON: `verify` (TLS verification, default `true`), `timeout`, `connect_timeout` (seconds) of the ACL requests. |
| `COLLABPADS_BACKEND_DB_TYPE`              | `mysql`                        | `mysql` (also MariaDB) or `postgres`. |
| `COLLABPADS_BACKEND_DB_HOST`              | `database`                     | Database server, usually the wiki's. |
| `COLLABPADS_BACKEND_DB_PORT`              | default port                   | |
| `COLLABPADS_BACKEND_DB_NAME`              | `collabpads`                   | Database, usually the wiki's. |
| `COLLABPADS_BACKEND_DB_USER`              |                                | Needs `CREATE`/`ALTER` for migrations, unless `MIGRATE_ON_START=0`. |
| `COLLABPADS_BACKEND_DB_PASSWORD`          |                                | |
| `COLLABPADS_BACKEND_DB_PREFIX`            |                                | Table prefix, usually the wiki's `$wgDBprefix`. |
| `COLLABPADS_BACKEND_DB_SCHEMA`            |                                | PostgreSQL only, **required**: schema of the tables, usually the wiki's `$wgDBmwschema` (e.g. `mediawiki`). Must exist (it is not created); case-sensitive. The DB user needs `CREATE` on it for migrations. |
| `COLLABPADS_BACKEND_MIGRATE_ON_START`     | `1`                            | Create/migrate the tables on start. |
| `COLLABPADS_BACKEND_NODE_ID`              | host name                      | Unique name of this node; owner of its session leases. Set a stable value (e.g. `collabpads-1`): a recreated container gets a new host name and, after a crash, can not take over the sessions leased under the old name until the leases expire. |
| `COLLABPADS_BACKEND_SERVER_ID`            | `mediawiki-collabpads-backend` | Sent to clients on connect. |
| `COLLABPADS_BACKEND_FLUSH_INTERVAL_MS`    | `100`                          | Write-behind interval of the change log. |
| `COLLABPADS_BACKEND_LEASE_SECONDS`        | `30`                           | Session lease; another node can take a session over after a crash once it expired. |
| `COLLABPADS_BACKEND_HISTORY_MEMORY_LIMIT` | `5000`                         | Transactions per session kept in memory; older ones are read from the database on demand. |
| `COLLABPADS_BACKEND_IDLE_SECONDS`         | `60`                           | Unload sessions without connections after this time. |
| `COLLABPADS_BACKEND_PURGE_AFTER_DAYS`     | `0`                            | Delete sessions untouched for this many days (0: never). |
| `COLLABPADS_BACKEND_PING_INTERVAL`        | `25000`                        | engine.io ping interval (ms). |
| `COLLABPADS_BACKEND_PING_TIMEOUT`         | `5000`                         | engine.io ping timeout (ms). |
| `COLLABPADS_BACKEND_MEMORY_LIMIT`         | `1G`                           | PHP `memory_limit`. |
| `COLLABPADS_BACKEND_LOG_LEVEL`            | `info`                         | PSR-3 level. |

### Scaling
One node uses one CPU core. It handled ~1,000 users typing continuously (~2,000 changes/s)
in the load tests; see the Phase 1 report of ERM52134. Running more nodes requires
**session-affine routing**: all clients of a page must reach the node that holds the session's
lease (e.g. route by the `docName` query parameter). A node refuses sessions that another node
holds.

## Migrating from MongoDB
Versions before this one stored their sessions in MongoDB. A session holds the unsaved edits
of a page until it is saved or ended, so open sessions must be migrated when upgrading. The
image contains an importer for the output of `mongoexport`, which the MongoDB image ships;
the backend needs no MongoDB driver for it.

1. Stop the old backend, so that nothing writes to MongoDB anymore. Keep MongoDB running.
2. Validate the data (writes nothing; container names as in the BlueSpice stack):
   ```bash
   docker exec collabpads-database mongoexport --quiet --db collabpads --collection sessions \
     | docker exec -i collabpads php maintenance/importFromMongo.php --dry-run
   ```
3. Import: the same command without `--dry-run`.
4. When users can open their sessions again, remove the MongoDB service and its volume.

- Use the old `COLLABPADS_BACKEND_MONGO_DB_NAME` as `--db` (default `collabpads`). If MongoDB
  needs authentication, add `--uri 'mongodb://<user>:<password>@localhost/?authSource=admin'`
  (or `--username`, `--password`, `--authenticationDatabase`) to `mongoexport`.
- The importer migrates the history and the authors of each session; selections and
  connections are transient. Author IDs are kept.
- It never overwrites: a page that already has a session in SQL is skipped. Running it again
  is safe, and a session whose import failed is removed again, so it can be retried.
- The new backend may already be running: the importer holds each session's lease while it
  writes it, so a backend does not load a half-imported session.
- It validates each history (every change must fit the document that the previous changes
  produce) and fails the session otherwise.
- It repairs characters outside the BMP (e.g. emoji) that the old backend stored as one item
  plus a padding item, which showed other users an extra space or wrong character.
- Sessions of very old versions have no wiki script path; pass the script path of their wiki
  with `--default-script-path=/w`. Sessions without changes are skipped.
- Each session is reported on stdout; the exit code is 1 if a session failed.
- To keep a copy, save the export to a file and import it with
  `docker exec -i collabpads php maintenance/importFromMongo.php < sessions.ndjson`.
  It contains unsaved page content: treat it as confidential and delete it afterwards.

## Tests

```bash
composer install
vendor/bin/phpunit --testsuite unit         # unit tests, includes the rebaser parity tests
tests/run-integration.sh                    # SQL store against MariaDB 11.8 and PostgreSQL 17 (Docker)
tests/run-bench.sh                          # database benchmark (Docker)
```

- `tests/parity/`: generates rebase scenarios with VisualEditor's own JavaScript and checks that
  the PHP rebaser gives the same results. See [tests/parity/README.md](tests/parity/README.md).
- `tests/load/`: WebSocket load generator (Node.js >= 22.4, no npm dependencies) that simulates
  users editing with VisualEditor's model code and checks that all clients end with the same
  document. Example: 10 processes with 20 sessions of 5 users each:

  ```bash
  tests/load/run-parallel.sh 10 ../../VisualEditor/lib/ve ws://127.0.0.1:8081/socket.io/ \
    http://127.0.0.1:8090/health /tmp/lt --sessions 20 --users 5 --duration 60 --rate 1
  ```

  The backend must use `COLLABPADS_BACKEND_WIKI_BASEURL=http://127.0.0.1:18099`, where the
  load generator serves a fake ACL endpoint.
