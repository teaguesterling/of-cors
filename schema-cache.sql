-- Portable SQL (MariaDB and SQLite). Rate-limit hits and the abuse log. Neither holds a page body.
CREATE TABLE IF NOT EXISTS of_cors_hits (
    kind    VARCHAR(8) NOT NULL,
    subject CHAR(64) NOT NULL,
    at      INT NOT NULL
);
CREATE INDEX IF NOT EXISTS of_cors_hits_idx ON of_cors_hits (kind, subject, at);
CREATE TABLE IF NOT EXISTS of_cors_abuse (
    event   VARCHAR(12) NOT NULL,
    page_id VARCHAR(26) NOT NULL,
    account VARCHAR(128) NOT NULL,
    at      INT NOT NULL,
    size    INT NOT NULL,
    reason  VARCHAR(200) NOT NULL
);
