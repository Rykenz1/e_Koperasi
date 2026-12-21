-- 002_delivery_system.sql
-- Adds the Delivery role, delivery fee, and allows one delivery staff member
-- to handle many deliveries. Apply once to an existing database:
--   /opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db < db/migrations/002_delivery_system.sql

ALTER TABLE `user`
  MODIFY `role` ENUM('Customer','Staff','Delivery','Admin') NOT NULL;

ALTER TABLE `orders`
  ADD COLUMN `delivery_fee` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `total_amount`;

-- Unassigned deliveries need a NULL courier. Add a replacement index before
-- dropping the old UNIQUE key because the foreign key relies on an index.
ALTER TABLE `delivery`
  ADD KEY `idx_delivery_staff_status` (`staff_delivery_id`, `delivery_status`);

ALTER TABLE `delivery`
  DROP INDEX `staff_delivery_id`,
  MODIFY `staff_delivery_id` INT(11) NULL;
