-- ============================================================
-- VTU & Data Reselling Website - Database Schema
-- Engine: InnoDB | Charset: utf8mb4
-- ============================================================

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET FOREIGN_KEY_CHECKS = 0;

-- ============================================================
-- Table: users
-- ============================================================
CREATE TABLE IF NOT EXISTS `users` (
    `id`             INT(11)        UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`           VARCHAR(100)   NOT NULL,
    `email`          VARCHAR(150)   NOT NULL,
    `phone`          VARCHAR(20)    NOT NULL,
    `password`       VARCHAR(255)   NOT NULL,                  -- bcrypt hash
    `wallet_balance` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    `role`           ENUM('user','reseller','admin') NOT NULL DEFAULT 'user',
    `status`         ENUM('active','suspended','pending') NOT NULL DEFAULT 'active',
    `referral_code`  VARCHAR(20)    DEFAULT NULL,
    `referred_by`    INT(11) UNSIGNED DEFAULT NULL,
    `api_token`      VARCHAR(64)    DEFAULT NULL,              -- for reseller API access
    `created_at`     DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_email`        (`email`),
    UNIQUE KEY `uq_phone`        (`phone`),
    UNIQUE KEY `uq_referral_code`(`referral_code`),
    KEY `idx_role`   (`role`),
    KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: transactions
-- ============================================================
CREATE TABLE IF NOT EXISTS `transactions` (
    `id`          INT(11)        UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`     INT(11)        UNSIGNED NOT NULL,
    `type`        ENUM('credit','debit') NOT NULL,
    `category`    ENUM('wallet_funding','airtime','data','electricity','cable_tv','commission','refund','transfer') NOT NULL,
    `amount`      DECIMAL(12, 2) NOT NULL,
    `balance_before` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    `balance_after`  DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    `description` VARCHAR(255)   NOT NULL,
    `reference`   VARCHAR(100)   NOT NULL,                     -- unique tx reference
    `status`      ENUM('pending','successful','failed') NOT NULL DEFAULT 'pending',
    `provider_ref`VARCHAR(100)   DEFAULT NULL,                 -- external API reference
    `metadata`    JSON           DEFAULT NULL,                 -- extra payload (phone, plan, etc.)
    `created_at`  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_reference` (`reference`),
    KEY `idx_user_id`  (`user_id`),
    KEY `idx_status`   (`status`),
    KEY `idx_category` (`category`),
    KEY `idx_created`  (`created_at`),
    CONSTRAINT `fk_tx_user` FOREIGN KEY (`user_id`)
        REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: data_plans
-- ============================================================
CREATE TABLE IF NOT EXISTS `data_plans` (
    `id`          INT(11)   UNSIGNED NOT NULL AUTO_INCREMENT,
    `network`     ENUM('MTN','Airtel','Glo','9mobile') NOT NULL,
    `plan_name`   VARCHAR(80)  NOT NULL,                       -- e.g. "1GB – 30 Days"
    `plan_id`     VARCHAR(40)  NOT NULL,                       -- provider's plan code
    `data_type`   ENUM('SME','GIFTING','CORPORATE','DIRECT') NOT NULL DEFAULT 'SME',
    `cost_price`  DECIMAL(10, 2) NOT NULL,                     -- price we pay the API
    `sell_price`  DECIMAL(10, 2) NOT NULL,                     -- price charged to user
    `validity`    VARCHAR(30)  NOT NULL,                       -- e.g. "30 days"
    `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
    `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_plan` (`network`, `plan_id`, `data_type`),
    KEY `idx_network`   (`network`),
    KEY `idx_is_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: airtime_rates
-- ============================================================
CREATE TABLE IF NOT EXISTS `airtime_rates` (
    `id`          INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `network`     ENUM('MTN','Airtel','Glo','9mobile') NOT NULL,
    `role`        ENUM('user','reseller') NOT NULL DEFAULT 'user',
    `discount_pct`DECIMAL(5, 2)  NOT NULL DEFAULT 2.00,        -- % discount on face value
    `is_active`   TINYINT(1)     NOT NULL DEFAULT 1,
    `updated_at`  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_network_role` (`network`, `role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: electricity_providers
-- ============================================================
CREATE TABLE IF NOT EXISTS `electricity_providers` (
    `id`           INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `provider_code`VARCHAR(30)  NOT NULL,                      -- e.g. "EKEDC", "IKEDC"
    `provider_name`VARCHAR(100) NOT NULL,
    `meter_types`  JSON         NOT NULL,                      -- ["prepaid","postpaid"]
    `cost_markup`  DECIMAL(5, 2) NOT NULL DEFAULT 0.00,        -- flat markup per bill
    `is_active`    TINYINT(1)   NOT NULL DEFAULT 1,
    `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_provider_code` (`provider_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: cable_plans
-- ============================================================
CREATE TABLE IF NOT EXISTS `cable_plans` (
    `id`          INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `provider`    ENUM('DSTV','GOTV','Startimes') NOT NULL,
    `plan_name`   VARCHAR(100) NOT NULL,
    `plan_code`   VARCHAR(40)  NOT NULL,
    `cost_price`  DECIMAL(10, 2) NOT NULL,
    `sell_price`  DECIMAL(10, 2) NOT NULL,
    `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
    `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cable_plan` (`provider`, `plan_code`),
    KEY `idx_provider` (`provider`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: wallet_funding_requests
-- ============================================================
CREATE TABLE IF NOT EXISTS `wallet_funding_requests` (
    `id`           INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`      INT(11) UNSIGNED NOT NULL,
    `amount`       DECIMAL(12, 2) NOT NULL,
    `gateway`      ENUM('paystack','flutterwave','manual') NOT NULL DEFAULT 'paystack',
    `gateway_ref`  VARCHAR(120)  DEFAULT NULL,                 -- payment gateway reference
    `status`       ENUM('pending','paid','failed') NOT NULL DEFAULT 'pending',
    `proof_image`  VARCHAR(255)  DEFAULT NULL,                 -- for manual bank transfer
    `verified_by`  INT(11) UNSIGNED DEFAULT NULL,              -- admin user id
    `created_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_user_id` (`user_id`),
    KEY `idx_status`  (`status`),
    CONSTRAINT `fk_funding_user` FOREIGN KEY (`user_id`)
        REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: api_settings  (admin-configurable VTU provider keys)
-- ============================================================
CREATE TABLE IF NOT EXISTS `api_settings` (
    `id`          INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `provider`    VARCHAR(60)  NOT NULL,                       -- e.g. "vtpass", "clubkonnect"
    `api_key`     VARCHAR(255) DEFAULT NULL,
    `api_secret`  VARCHAR(255) DEFAULT NULL,
    `base_url`    VARCHAR(255) DEFAULT NULL,
    `is_active`   TINYINT(1)   NOT NULL DEFAULT 0,
    `environment` ENUM('sandbox','live') NOT NULL DEFAULT 'sandbox',
    `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_provider` (`provider`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: site_settings
-- ============================================================
CREATE TABLE IF NOT EXISTS `site_settings` (
    `id`          INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `setting_key` VARCHAR(80)  NOT NULL,
    `setting_val` TEXT         DEFAULT NULL,
    `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_setting_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: notifications
-- ============================================================
CREATE TABLE IF NOT EXISTS `notifications` (
    `id`          INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`     INT(11) UNSIGNED NOT NULL,
    `title`       VARCHAR(120) NOT NULL,
    `message`     TEXT         NOT NULL,
    `is_read`     TINYINT(1)   NOT NULL DEFAULT 0,
    `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_user_id` (`user_id`),
    KEY `idx_is_read` (`is_read`),
    CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`)
        REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Seed: default admin account  (change password immediately!)
-- Password hash below = bcrypt("Admin@12345", cost=12)
-- ============================================================
INSERT INTO `users`
    (`name`, `email`, `phone`, `password`, `role`, `status`)
VALUES
    ('Admin', 'admin@vtusite.com', '08000000000',
     '$2y$12$PLACEHOLDER_CHANGE_THIS_HASH_NOW_xxxxxxxxxxxxxxxxxxxxxxxxxxx',
     'admin', 'active');

-- ============================================================
-- Seed: default site settings
-- ============================================================
INSERT INTO `site_settings` (`setting_key`, `setting_val`) VALUES
    ('site_name',        'VTU Site'),
    ('site_email',       'support@vtusite.com'),
    ('site_phone',       '08000000000'),
    ('currency_symbol',  '₦'),
    ('min_fund_amount',  '100'),
    ('max_fund_amount',  '500000'),
    ('maintenance_mode', '0');

-- ============================================================
-- Seed: airtime rates (2% discount for users, 3% for resellers)
-- ============================================================
INSERT INTO `airtime_rates` (`network`, `role`, `discount_pct`) VALUES
    ('MTN',     'user',     2.00), ('MTN',     'reseller', 3.00),
    ('Airtel',  'user',     2.00), ('Airtel',  'reseller', 3.00),
    ('Glo',     'user',     2.00), ('Glo',     'reseller', 3.00),
    ('9mobile', 'user',     2.00), ('9mobile', 'reseller', 3.00);

-- ============================================================
-- Seed: electricity providers
-- ============================================================
INSERT INTO `electricity_providers` (`provider_code`, `provider_name`, `meter_types`) VALUES
    ('EKEDC',   'Eko Electric',          '["prepaid","postpaid"]'),
    ('IKEDC',   'Ikeja Electric',        '["prepaid","postpaid"]'),
    ('AEDC',    'Abuja Electric',        '["prepaid","postpaid"]'),
    ('PHEDC',   'Port Harcourt Electric','["prepaid","postpaid"]'),
    ('EEDC',    'Enugu Electric',        '["prepaid","postpaid"]'),
    ('KEDCO',   'Kano Electric',         '["prepaid","postpaid"]'),
    ('IBEDC',   'Ibadan Electric',       '["prepaid","postpaid"]'),
    ('BEDC',    'Benin Electric',        '["prepaid","postpaid"]');

SET FOREIGN_KEY_CHECKS = 1;
