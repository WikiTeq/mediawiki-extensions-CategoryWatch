CREATE TABLE categorywatch_expiry (
  cwe_user INT NOT NULL,
  cwe_category TEXT NOT NULL,
  cwe_expiry TIMESTAMPTZ NOT NULL,
  PRIMARY KEY (cwe_user, cwe_category)
);

CREATE INDEX cwe_expiry ON categorywatch_expiry (cwe_expiry, cwe_user, cwe_category);
