-- 004_pickup_schedule.sql
-- Adds an optional scheduled pickup time for Pickup orders. Delivery orders
-- leave it NULL. Apply once to an existing database:
--   /opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db < db/migrations/004_pickup_schedule.sql

ALTER TABLE `orders`
  ADD COLUMN `pickup_datetime` DATETIME NULL DEFAULT NULL AFTER `delivery_fee`;
