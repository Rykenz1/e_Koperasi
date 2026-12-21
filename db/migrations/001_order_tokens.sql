-- 001_order_tokens.sql
-- Adds per-outlet, per-day pickup tokens to orders.
-- Tokens display as 001-999 and reset each calendar day per outlet; order_id
-- remains the internal primary key. Apply once to an existing database:
--   /opt/lampp/bin/mysql -uroot --default-character-set=utf8mb4 e_koperasi_db < db/migrations/001_order_tokens.sql

ALTER TABLE `orders`
  ADD COLUMN `order_token` SMALLINT UNSIGNED NULL AFTER `outlet_id`;

-- Backfill existing orders per outlet and order date, oldest order first.
CREATE TEMPORARY TABLE `order_token_backfill` (
  `order_id` INT NOT NULL PRIMARY KEY,
  `token_no` SMALLINT UNSIGNED NOT NULL
) ENGINE=InnoDB;

INSERT INTO `order_token_backfill` (`order_id`, `token_no`)
SELECT `order_id`,
       ROW_NUMBER() OVER (
         PARTITION BY `outlet_id`, DATE(`order_date`)
         ORDER BY `order_date` ASC, `order_id` ASC
       ) AS `token_no`
FROM `orders`;

UPDATE `orders` o
JOIN `order_token_backfill` b ON b.`order_id` = o.`order_id`
SET o.`order_token` = b.`token_no`;

DROP TEMPORARY TABLE `order_token_backfill`;

ALTER TABLE `orders`
  MODIFY `order_token` SMALLINT UNSIGNED NOT NULL,
  ADD CONSTRAINT `chk_orders_token` CHECK (`order_token` BETWEEN 1 AND 999);

CREATE TABLE `order_token_counter` (
  `outlet_id` INT NOT NULL,
  `token_date` DATE NOT NULL,
  `last_token` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`outlet_id`, `token_date`),
  CONSTRAINT `fk_order_token_counter_outlet`
    FOREIGN KEY (`outlet_id`) REFERENCES `outlet` (`outlet_id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Seed counters from the backfilled orders so the next token continues the day.
INSERT INTO `order_token_counter` (`outlet_id`, `token_date`, `last_token`)
SELECT `outlet_id`, DATE(`order_date`), MAX(`order_token`)
FROM `orders`
GROUP BY `outlet_id`, DATE(`order_date`);
