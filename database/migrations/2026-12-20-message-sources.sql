-- Web pages a reply was based on, in citation order ([1], [2], ...).
-- Additive: existing code ignores this table. To undo: DROP TABLE message_sources;
CREATE TABLE IF NOT EXISTS `message_sources` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `message_id` bigint(20) unsigned NOT NULL,
  `position` tinyint(3) unsigned NOT NULL,
  `title` varchar(300) NOT NULL,
  `url` varchar(2000) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sources_message` (`message_id`, `position`),
  CONSTRAINT `fk_sources_message` FOREIGN KEY (`message_id`) REFERENCES `messages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
