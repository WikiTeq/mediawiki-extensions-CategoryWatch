CREATE TABLE categorywatch_reconcile (
  cmr_user INT NOT NULL,
  cmr_category TEXT NOT NULL,
  cmr_generation INT NOT NULL,
  cmr_type TEXT DEFAULT '' NOT NULL,
  cmr_sortkey TEXT DEFAULT '' NOT NULL,
  cmr_from INT DEFAULT 0 NOT NULL,
  PRIMARY KEY (cmr_user, cmr_category)
);
