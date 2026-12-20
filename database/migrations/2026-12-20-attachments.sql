-- Files attached to messages: images and documents (PDF, text, code).
-- Additive: existing code ignores this table. To undo: DROP TABLE attachments;
-- Files are stored outside the web root in /var/lib/synapse-ai/uploads.
-- A row with no conversation_id is an upload that has not been sent yet.
CREATE TABLE IF NOT EXISTS `attachments` (
  `id` char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `device_token_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `conversation_id` char(36) DEFAULT NULL,
  `message_id` bigint(20) unsigned DEFAULT NULL,
  `kind` enum('image','document') NOT NULL,
  `mime` varchar(100) NOT NULL,
  `name` varchar(255) NOT NULL,
  `size` int(10) unsigned NOT NULL,
  `storage_name` varchar(80) NOT NULL,
  `text_content` longtext DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_attachments_message` (`message_id`),
  KEY `idx_attachments_conversation` (`conversation_id`),
  KEY `idx_attachments_owner_pending` (`user_id`, `device_token_hash`, `conversation_id`),
  CONSTRAINT `fk_attachments_conversation` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_attachments_message` FOREIGN KEY (`message_id`) REFERENCES `messages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
