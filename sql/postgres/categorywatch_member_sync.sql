CREATE TABLE categorywatch_member_sync (
  cms_namespace INT NOT NULL,
  cms_title TEXT NOT NULL,
  cms_category TEXT NOT NULL,
  cms_generation INT NOT NULL,
  cms_after_user INT DEFAULT 0 NOT NULL,
  PRIMARY KEY (
  cms_namespace, cms_title, cms_category
  )
);
