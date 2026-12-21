-- 003_username_case_sensitive.sql
-- Makes usernames case-sensitive so login/reset/profile lookups distinguish
-- e.g. "superadmin" from "superadmiN". Emails stay case-insensitive.
-- Apply once to an existing database:
--   /opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db < db/migrations/003_username_case_sensitive.sql

ALTER TABLE `user`
  MODIFY `username` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;
