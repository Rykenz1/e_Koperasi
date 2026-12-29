-- 006_outlet_fulfillment.sql
-- Adds per-outlet Pickup/Delivery availability. Existing outlets start with
-- both enabled, and at least one method must stay enabled. Apply once:
--   /opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db < db/migrations/006_outlet_fulfillment.sql

ALTER TABLE `outlet`
  ADD COLUMN `pickup_enabled` TINYINT(1) NOT NULL DEFAULT 1 AFTER `operating_hours`,
  ADD COLUMN `delivery_enabled` TINYINT(1) NOT NULL DEFAULT 1 AFTER `pickup_enabled`,
  ADD CONSTRAINT `chk_outlet_fulfillment` CHECK (`pickup_enabled` = 1 OR `delivery_enabled` = 1);
