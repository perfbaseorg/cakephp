# Changelog

## Unreleased

### Added

- Buffered sending. Set `sending.mode` (or `PERFBASE_SENDING`) to `database` or `file`, and run `bin/cake perfbase sync` from cron to send traces in bulk. `sync`, the default, works as before.
- `bin/cake perfbase sync [--dry-run]` and `bin/cake perfbase clear [--force]`.
- `bin/cake perfbase show [--run="..."]` prints what a trace holds without sending it.
- A migration for the `perfbase_traces` table (`database` mode; needs `cakephp/migrations`).
