CREATE TABLE /*_*/categorywatch_expiry (
  cwe_user INT UNSIGNED NOT NULL,
  cwe_category VARBINARY(255) NOT NULL,
  cwe_expiry BINARY(14) NOT NULL,
  INDEX cwe_expiry (
    cwe_expiry, cwe_user, cwe_category
  ),
  PRIMARY KEY (cwe_user, cwe_category)
) /*$wgDBTableOptions*/;
