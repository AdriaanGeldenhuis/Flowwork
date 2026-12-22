-- Quotes & Invoices: delivery notes for issued invoices.
--
--   * delivery_notes / delivery_note_lines: what was delivered against an
--     invoice, where, when, and who signed for it. Lines are copies of the
--     invoice's lines (no prices), so several part deliveries can be made and
--     a note keeps its wording when the invoice is edited later.
--   * qi_settings.delivery_prefix: numbers look like DN2026-0001.
--   * 'delivery_note' is added to the end of the ENUMs that name a document
--     type (numbering, email log, email links). No stored value changes.
--
-- The app does the same by itself on the first visit to Quotes & Invoices
-- (qi/lib/QiSchema.php), so running this by hand is optional.
-- Safe to run more than once. Nothing here touches invoices or the ledger.

CREATE TABLE IF NOT EXISTS `delivery_notes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `invoice_id` int(10) unsigned NOT NULL,
  `customer_id` bigint(20) unsigned NOT NULL,
  `delivery_number` varchar(50) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'open',
  `delivery_date` date NOT NULL,
  `deliver_to` text DEFAULT NULL,
  `contact_name` varchar(120) DEFAULT NULL,
  `contact_phone` varchar(64) DEFAULT NULL,
  `reference` varchar(120) DEFAULT NULL,
  `driver` varchar(120) DEFAULT NULL,
  `vehicle` varchar(60) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `received_by` varchar(120) DEFAULT NULL,
  `received_on` date DEFAULT NULL,
  `received_notes` varchar(500) DEFAULT NULL,
  `signature_png` mediumblob DEFAULT NULL,
  `sent_at` datetime DEFAULT NULL,
  `pdf_path` varchar(500) DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_delivery_number` (`company_id`, `delivery_number`),
  KEY `idx_delivery_invoice` (`company_id`, `invoice_id`),
  KEY `idx_delivery_list` (`company_id`, `status`, `delivery_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `delivery_note_lines` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `delivery_note_id` int(10) unsigned NOT NULL,
  `invoice_line_id` int(10) unsigned DEFAULT NULL,
  `heading` varchar(255) DEFAULT NULL,
  `item_description` text NOT NULL,
  `unit` varchar(50) DEFAULT NULL,
  `qty_ordered` decimal(15,3) NOT NULL DEFAULT 0.000,
  `qty_before` decimal(15,3) NOT NULL DEFAULT 0.000,
  `quantity` decimal(15,3) NOT NULL DEFAULT 0.000,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_delivery_lines` (`delivery_note_id`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `qi_settings`
  ADD COLUMN IF NOT EXISTS `delivery_prefix` varchar(20) NOT NULL DEFAULT 'DN';

-- Document numbering
SET @t := (SELECT COLUMN_TYPE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'qi_sequences' AND COLUMN_NAME = 'type');
SET @sql := IF(@t LIKE 'enum(%' AND @t NOT LIKE '%''delivery_note''%',
  CONCAT('ALTER TABLE `qi_sequences` MODIFY `type` ', LEFT(@t, CHAR_LENGTH(@t) - 1), ',''delivery_note'') NOT NULL'),
  'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- Email log
SET @t := (SELECT COLUMN_TYPE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'qi_email_log' AND COLUMN_NAME = 'entity_type');
SET @sql := IF(@t LIKE 'enum(%' AND @t NOT LIKE '%''delivery_note''%',
  CONCAT('ALTER TABLE `qi_email_log` MODIFY `entity_type` ', LEFT(@t, CHAR_LENGTH(@t) - 1), ',''delivery_note'') NOT NULL'),
  'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- Links between emails and documents
SET @t := (SELECT COLUMN_TYPE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_links' AND COLUMN_NAME = 'linked_type');
SET @sql := IF(@t LIKE 'enum(%' AND @t NOT LIKE '%''delivery_note''%',
  CONCAT('ALTER TABLE `email_links` MODIFY `linked_type` ', LEFT(@t, CHAR_LENGTH(@t) - 1), ',''delivery_note'') NOT NULL'),
  'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
