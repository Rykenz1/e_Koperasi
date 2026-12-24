-- Email verification for self-registered accounts.
-- Existing accounts are backfilled as verified so the login gate does not lock
-- out customers or admin-created Staff/Delivery/Admin accounts.

ALTER TABLE `user`
  ADD COLUMN `email_verified_at` DATETIME NULL DEFAULT NULL AFTER `role`;

UPDATE `user`
SET `email_verified_at` = NOW()
WHERE `email_verified_at` IS NULL;

CREATE TABLE IF NOT EXISTS `email_otp` (
  `otp_id` INT(11) NOT NULL AUTO_INCREMENT,
  `user_id` INT(11) NOT NULL,
  `purpose` VARCHAR(30) NOT NULL DEFAULT 'email_verify',
  `email` VARCHAR(150) NOT NULL,
  `otp_hash` VARCHAR(255) NOT NULL,
  `attempts` TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
  `expires_at` DATETIME NOT NULL,
  `consumed_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`otp_id`),
  KEY `idx_email_otp_user_purpose` (`user_id`, `purpose`, `created_at`),
  CONSTRAINT `fk_email_otp_user` FOREIGN KEY (`user_id`) REFERENCES `user` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
