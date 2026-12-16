# Rebaser parity tests

`src/Rebaser.php` is a port of VisualEditor's `ve.dm.RebaseServer` (with `ve.dm.Change`). These
tools make sure the port gives exactly the same results as the JavaScript.

- `simulate.js` runs randomised editing sessions (several clients typing, deleting, annotating,
  with network delays) against VisualEditor's own `ve.dm.RebaseServer` and `ve.dm.RebaseClient`,
  loaded with `loadVe.js` from a VisualEditor checkout. It records every
  `RebaseServer#applyChange` call with its result and checks that all clients converge.
- `RebaserParityTest` (PHPUnit, unit suite) replays the recordings in
  `tests/phpunit/fixtures/rebase/` through the PHP port and expects identical results.
- `simLib.js` holds the simulated client and document; the load generator (`tests/load`) uses it
  as well.

## Regenerating the fixtures
After updating VisualEditor (`lib/ve`), regenerate the fixtures with the client code the
extension ships, then run the PHPUnit tests:

```bash
cd backend/tests/parity
REBASE_CLIENT_FILE=../../../resources/ve/dm/ve.dm.RebaseClient.js \
EXTRA_FILES=../../../resources/ve/dm/ve.dm.Change.fixes.js \
  node simulate.js ../../../../VisualEditor/lib/ve ../phpunit/fixtures/rebase 60 1
```

Without `REBASE_CLIENT_FILE`/`EXTRA_FILES`, VisualEditor's unpatched client is used. It diverges
in many seeds because of two bugs in VisualEditor (see `ve.dm.RebaseClient.js` and
`ve.dm.Change.fixes.js` in `resources/ve/dm/`): in a run of 400 seeds, 138 diverged; with only
the `sentLength` fix 14, with only the `getTransactionInfo` fix 130; with both, none.
