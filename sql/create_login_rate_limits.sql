CREATE TABLE IF NOT EXISTS `login_rate_limits` (
    `username` VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
    `ip` VARBINARY(16) NOT NULL,
    `failures` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `expires_at` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`username`, `ip`),
    KEY `idx_login_rate_expiry` (`expires_at`)
) ENGINE=InnoDB;
