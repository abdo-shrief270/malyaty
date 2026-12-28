#!/bin/sh
# First start of the production database: the application role and its database. The role is not a superuser, so
# row-level security applies to it (docs/01-architecture.md §2); `postgres` is only for administration and restores.
set -eu
psql -v ON_ERROR_STOP=1 --username postgres <<SQL
CREATE ROLE malyaty LOGIN PASSWORD '${POSTGRES_APP_PASSWORD}';
CREATE DATABASE malyaty OWNER malyaty;
SQL
