-- MariaDB. The only server-side state in the echo path: one row per token, kept briefly.
CREATE TABLE IF NOT EXISTS of_cors_nonce (
    nonce   CHAR(32) NOT NULL PRIMARY KEY,
    expires INT UNSIGNED NOT NULL,
    KEY expires_idx (expires)
) ENGINE=InnoDB;
