-- Schema for the sqlite in-memory test database.
--
-- Mirrors db-init-postgresql.sql / db-init-mysql.sql (the shipped fixture
-- data: one admin account), adapted to the sqlite dialect. The `item` table
-- is test-only and exists to exercise float handling in lt_query().
-- Engine-matrix tests for PostgreSQL/MySQL load the harness schema files
-- instead; see tests/README.md.
--
-- The DROP statements make the schema re-appliable to an existing database
-- file — e.g. one created by a different user on a shared webroot, where
-- deleting the file itself may not be possible.

DROP TABLE IF EXISTS prefs;
DROP TABLE IF EXISTS audit;
DROP TABLE IF EXISTS account_group;
DROP TABLE IF EXISTS item;
DROP TABLE IF EXISTS account;

CREATE TABLE account (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  username TEXT NOT NULL UNIQUE,
  password TEXT NOT NULL,
  realname TEXT,
  lastlogin TIMESTAMP DEFAULT NULL,
  userlevel INTEGER NOT NULL DEFAULT 0,
  active BOOLEAN NOT NULL DEFAULT true
);

INSERT INTO account (username, password, userlevel)
  VALUES ('admin', '$2y$10$ubs3dDCmOyBV1MF.ZHDahO7bCHpgkqMdlHPIa6xhS.qM1QTSlC9Dy', 10);

CREATE TABLE item (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  price REAL
);

INSERT INTO item (name, price) VALUES ('widget', 1.5);

-- Tables used by the API contract tests (see tests/unit/LtApi*Test.php):
-- account_group is a link table for the select/selectany mode, audit backs
-- the audit_log setting (column names follow the documented 'fields' list).
CREATE TABLE account_group (
  account_id INTEGER NOT NULL,
  group_id INTEGER NOT NULL
);

CREATE TABLE audit (
  mode TEXT,
  tbl TEXT,
  row TEXT,
  col TEXT,
  oldval TEXT,
  newval TEXT
);

-- prefs exists for the inlineedit upsert path: it has no NOT NULL columns
-- besides its primary key, so the "insert when the update missed" branch can
-- run against it (account.username is NOT NULL, which would legitimately
-- reject such an insert).
CREATE TABLE prefs (
  id INTEGER PRIMARY KEY,
  value TEXT
);
