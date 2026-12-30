-- 007_customer_account_status.sql
-- Adds admin-managed account status for Customer accounts. Suspended and
-- Banned customers are blocked from logging in and see the stored reason.
-- Apply once:
--   /opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db < db/migrations/007_customer_account_status.sql

ALTER TABLE `user`
  ADD COLUMN `account_status` ENUM('Active','Suspended','Banned') NOT NULL DEFAULT 'Active' AFTER `role`,
  ADD COLUMN `status_reason` VARCHAR(255) NULL DEFAULT NULL AFTER `account_status`,
  ADD COLUMN `status_updated_at` DATETIME NULL DEFAULT NULL AFTER `status_reason`;
