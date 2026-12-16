CREATE TABLE /*_*/categorywatch_reconcile (
  cmr_user INT UNSIGNED NOT NULL,
  cmr_category VARBINARY(255) NOT NULL,
  cmr_generation INT UNSIGNED NOT NULL,
  cmr_type VARBINARY(16) DEFAULT '' NOT NULL,
  cmr_sortkey VARBINARY(230) DEFAULT '' NOT NULL,
  cmr_from INT UNSIGNED DEFAULT 0 NOT NULL,
  PRIMARY KEY (cmr_user, cmr_category)
) /*$wgDBTableOptions*/;
