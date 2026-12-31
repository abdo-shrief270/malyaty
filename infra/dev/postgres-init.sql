-- Dev stack only (compose.yaml): the database the tests use. Each git worktree may use its own test database,
-- named in its apps/api/.env.testing (docs/05-work-packages.md §5); `make test-db name=…` creates one.
CREATE DATABASE malyaty_test OWNER malyaty;
