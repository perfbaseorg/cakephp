# Changelog

## 1.4.0 (2026-12-29)

### Changed

- Requires `perfbase/php-sdk` `^1.11`. Its default flags no longer record the list of running programs (`TrackProcessList`); the description of the server is now a flag of its own, `TrackHost`, which is on by default.

### Added

- Buffered sending. Set `sending.mode` (or `PERFBASE_SENDING`) to `database` or `file`, and run `bin/cake perfbase sync` from cron to send traces in bulk. `sync`, the default, works as before.
- `bin/cake perfbase sync [--dry-run]` and `bin/cake perfbase clear [--force]`.
- `bin/cake perfbase show [--run="..."]` prints what a trace holds without sending it.
- A migration for the `perfbase_traces` table (`database` mode; needs `cakephp/migrations`).
