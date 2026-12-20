-- Public, read-only share links for conversations.
-- Additive: existing code ignores this table. To undo: DROP TABLE conversation_shares;
-- A share shows the conversation as it was when shared (up to last_message_id).
CREATE TABLE IF NOT EXISTS `conversation_shares` (
  `token` char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `conversation_id` char(36) NOT NULL,
  `last_message_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`token`),
  UNIQUE KEY `uniq_share_conversation` (`conversation_id`),
  CONSTRAINT `fk_share_conversation` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
