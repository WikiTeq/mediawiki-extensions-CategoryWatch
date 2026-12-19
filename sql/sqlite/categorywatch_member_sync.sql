CREATE TABLE /*_*/categorywatch_member_sync (
  cms_namespace INTEGER NOT NULL,
  cms_title BLOB NOT NULL,
  cms_category BLOB NOT NULL,
  cms_generation INTEGER UNSIGNED NOT NULL,
  cms_after_user INTEGER UNSIGNED DEFAULT 0 NOT NULL,
  PRIMARY KEY (
    cms_namespace, cms_title, cms_category
  )
);
