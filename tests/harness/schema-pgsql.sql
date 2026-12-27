-- Idempotent seed for the PostgreSQL engine-matrix connection (configured
-- in tests/harness/engines.php or via LT_TEST_PGSQL_DSN). Point the DSN at
-- an empty, dedicated test database. The account table mirrors the shipped
-- db-init-postgresql.sql shape exactly (notably: `active` is nullable and
-- username carries no UNIQUE constraint there); if the database already
-- contains it — e.g. created with the shipped init script — its shape takes
-- precedence and the seed only re-seeds the data.

CREATE TABLE IF NOT EXISTS account (
  id SERIAL PRIMARY KEY,
  username TEXT NOT NULL,
  password TEXT NOT NULL,
  realname TEXT,
  lastlogin TIMESTAMP NULL DEFAULT NULL,
  userlevel INTEGER NOT NULL DEFAULT 0,
  active BOOLEAN DEFAULT TRUE
);

CREATE TABLE IF NOT EXISTS item (
  id SERIAL PRIMARY KEY,
  name TEXT NOT NULL,
  price DOUBLE PRECISION
);

TRUNCATE account, item RESTART IDENTITY;

INSERT INTO account (username, password, userlevel)
  VALUES ('admin', '$2y$10$ubs3dDCmOyBV1MF.ZHDahO7bCHpgkqMdlHPIa6xhS.qM1QTSlC9Dy', 10);

INSERT INTO item (name, price) VALUES ('widget', 1.5);
