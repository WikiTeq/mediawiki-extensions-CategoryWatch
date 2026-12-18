CREATE TABLE /*_*/categorywatch_expiry (
  cwe_user INTEGER UNSIGNED NOT NULL,
  cwe_category BLOB NOT NULL,
  cwe_expiry BLOB NOT NULL,
  PRIMARY KEY (cwe_user, cwe_category)
);

CREATE INDEX cwe_expiry ON /*_*/categorywatch_expiry (cwe_expiry, cwe_user, cwe_category);
