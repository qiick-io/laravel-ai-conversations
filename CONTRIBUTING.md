# Contributing

Open pull requests against develop and use Conventional Commits. Describe changes to storage, permissions, and privacy handling in the PR and link the relevant regression tests.

Run composer validate, composer lint, composer analyse, and composer test. Local tests default to isolated in-memory SQLite. CI runs the supported PHP/Laravel matrix and SQL engines, the fleet erasure suite, migration checks, and per-class mutation tests. Run node tests/Erasure/run.mjs to verify the fleet suite locally.

The maintainer signs release tags. Record consumer-visible changes in a `changelog.d/` fragment and upgrade steps in UPGRADING.md.
