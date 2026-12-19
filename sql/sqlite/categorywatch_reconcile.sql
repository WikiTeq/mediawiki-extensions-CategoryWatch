CREATE TABLE /*_*/categorywatch_reconcile (
  cmr_user INTEGER UNSIGNED NOT NULL,
  cmr_category BLOB NOT NULL,
  cmr_generation INTEGER UNSIGNED NOT NULL,
  cmr_type BLOB DEFAULT '' NOT NULL,
  cmr_sortkey BLOB DEFAULT '' NOT NULL,
  cmr_from INTEGER UNSIGNED DEFAULT 0 NOT NULL,
  PRIMARY KEY (cmr_user, cmr_category)
);
