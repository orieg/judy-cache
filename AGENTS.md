# AGENTS.md — judy-cache

PSR-16 cache backed by Judy arrays (`ext-judy` or `orieg/judy-polyfill`).

## Verification
- Run `composer validate --strict` and the test suite (`php tests/simplecache.php`, `php tests/slab.php`) before opening a PR.
- CI enforces `orieg/discipline` diff gates (`discipline.toml`); do not weaken tests, drop assertions, or loosen CI checks to get a green build.
