-- Idempotent seed for the MySQL/MariaDB engine-matrix connection (configured
-- in tests/harness/engines.php or via LT_TEST_MYSQL_DSN). Point the DSN at
-- an empty, dedicated test database: this script creates the fixture tables
-- when missing, truncates them and inserts the fixture data on every
-- connection, so repeated runs start from the same state. TRUNCATE also
-- resets the AUTO_INCREMENT counters, so the admin row keeps id 1.

CREATE TABLE IF NOT EXISTS account (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(255) NOT NULL UNIQUE,
  password TEXT NOT NULL,
  realname TEXT,
  lastlogin TIMESTAMP NULL DEFAULT NULL,
  userlevel INT NOT NULL DEFAULT 0,
  active BOOLEAN NOT NULL DEFAULT TRUE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS item (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(255) NOT NULL,
  price DOUBLE
) ENGINE=InnoDB;

TRUNCATE account;
TRUNCATE item;

INSERT INTO account (username, password, userlevel)
  VALUES ('admin', '$2y$10$ubs3dDCmOyBV1MF.ZHDahO7bCHpgkqMdlHPIa6xhS.qM1QTSlC9Dy', 10);

INSERT INTO item (name, price) VALUES ('widget', 1.5);
