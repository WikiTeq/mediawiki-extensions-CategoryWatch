CREATE TABLE /*_*/categorywatch_member_sync (
  cms_namespace INT NOT NULL,
  cms_title VARBINARY(255) NOT NULL,
  cms_category VARBINARY(255) NOT NULL,
  cms_generation INT UNSIGNED NOT NULL,
  cms_after_user INT UNSIGNED DEFAULT 0 NOT NULL,
  PRIMARY KEY (
    cms_namespace, cms_title, cms_category
  )
) /*$wgDBTableOptions*/;
