-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Erstellungszeit: 25. Dez 2026 um 07:45
-- Server-Version: 10.4.32-MariaDB
-- PHP-Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Datenbank: `musikverwaltung`
--

-- --------------------------------------------------------

--
-- Tabellenstruktur für Tabelle `licenses`
--

CREATE TABLE `licenses` (
  `id` int(10) UNSIGNED NOT NULL,
  `licensor_id` int(10) UNSIGNED NOT NULL,
  `label` varchar(190) NOT NULL,
  `kind` varchar(32) NOT NULL DEFAULT 'purchase',
  `reference` varchar(190) DEFAULT NULL,
  `tier` varchar(100) DEFAULT NULL,
  `purchased_on` date DEFAULT NULL,
  `valid_from` date DEFAULT NULL,
  `valid_until` date DEFAULT NULL,
  `spdx_id` varchar(100) DEFAULT NULL,
  `attribution_text` varchar(500) DEFAULT NULL,
  `restrictions` text DEFAULT NULL,
  `legal_approved_on` date DEFAULT NULL,
  `legal_approved_by` varchar(190) DEFAULT NULL,
  `validity_status` varchar(32) NOT NULL DEFAULT 'unknown',
  `validity_note` varchar(500) DEFAULT NULL,
  `note` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Tabellenstruktur für Tabelle `license_links`
--

CREATE TABLE `license_links` (
  `id` int(10) UNSIGNED NOT NULL,
  `license_id` int(10) UNSIGNED NOT NULL,
  `url` varchar(2048) NOT NULL,
  `label` varchar(190) NOT NULL,
  `doc_type` varchar(32) NOT NULL DEFAULT 'other',
  `note` varchar(255) DEFAULT NULL,
  `last_checked_on` date DEFAULT NULL,
  `added_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Tabellenstruktur für Tabelle `licensors`
--

CREATE TABLE `licensors` (
  `id` int(10) UNSIGNED NOT NULL,
  `name` varchar(190) NOT NULL,
  `website` varchar(255) DEFAULT NULL,
  `account_url` varchar(2048) DEFAULT NULL,
  `contact` varchar(255) DEFAULT NULL,
  `note` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Tabellenstruktur für Tabelle `productions`
--

CREATE TABLE `productions` (
  `id` int(10) UNSIGNED NOT NULL,
  `title` varchar(255) NOT NULL,
  `customer` varchar(255) DEFAULT NULL,
  `production_date` date DEFAULT NULL,
  `release_date` date DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Tabellenstruktur für Tabelle `production_usages`
--

CREATE TABLE `production_usages` (
  `id` int(10) UNSIGNED NOT NULL,
  `production_id` int(10) UNSIGNED NOT NULL,
  `track_id` int(10) UNSIGNED DEFAULT NULL,
  `license_id` int(10) UNSIGNED DEFAULT NULL,
  `title` varchar(255) NOT NULL,
  `time_in` int(10) UNSIGNED DEFAULT NULL,
  `time_out` int(10) UNSIGNED DEFAULT NULL,
  `note` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Tabellenstruktur für Tabelle `tags`
--

CREATE TABLE `tags` (
  `id` int(11) NOT NULL,
  `category` enum('mood','stil','instrument','szene','setting') NOT NULL,
  `name` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Tabellenstruktur für Tabelle `tracks`
--

CREATE TABLE `tracks` (
  `id` int(11) NOT NULL,
  `path_hash` char(40) NOT NULL,
  `rel_path` varchar(700) NOT NULL,
  `folder` varchar(700) NOT NULL,
  `filename` varchar(255) NOT NULL,
  `ext` enum('wav','mp3') NOT NULL,
  `size_bytes` bigint(20) UNSIGNED DEFAULT NULL,
  `mtime` int(10) UNSIGNED DEFAULT NULL,
  `file_hash` char(40) DEFAULT NULL,
  `content_hash` varchar(80) DEFAULT NULL,
  `missing` tinyint(1) NOT NULL DEFAULT 0,
  `last_seen` datetime DEFAULT NULL,
  `duration_sec` decimal(8,2) DEFAULT NULL,
  `samplerate` int(10) UNSIGNED DEFAULT NULL,
  `bitdepth` tinyint(3) UNSIGNED DEFAULT NULL,
  `channels` tinyint(3) UNSIGNED DEFAULT NULL,
  `title` varchar(255) DEFAULT NULL,
  `composer` varchar(255) DEFAULT NULL,
  `bpm` smallint(5) UNSIGNED DEFAULT NULL,
  `musical_key` varchar(10) DEFAULT NULL,
  `intensity` tinyint(3) UNSIGNED DEFAULT NULL,
  `rating` tinyint(3) UNSIGNED DEFAULT NULL,
  `favorite` tinyint(1) NOT NULL DEFAULT 0,
  `status` enum('neu','getestet','favorit','aussortiert') NOT NULL DEFAULT 'neu',
  `vocals` enum('instrumental','chor','gesang') NOT NULL DEFAULT 'instrumental',
  `is_loopable` tinyint(1) DEFAULT NULL,
  `progression` enum('konstant','aufbau','hoehepunkt','ausklang','wechselnd') DEFAULT NULL,
  `license_status` enum('frei','lizenziert','unklar','privat') NOT NULL DEFAULT 'unklar',
  `license_source` varchar(500) DEFAULT NULL,
  `attribution_required` tinyint(1) NOT NULL DEFAULT 0,
  `attribution_text` text DEFAULT NULL,
  `content_id_risk` enum('niedrig','mittel','hoch') DEFAULT NULL,
  `note` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `parentId` int(11) DEFAULT NULL,
  `typ` enum('music','sfx','unknown') NOT NULL DEFAULT 'unknown',
  `year` smallint(5) UNSIGNED DEFAULT NULL,
  `album` varchar(255) DEFAULT NULL,
  `publisher` varchar(255) DEFAULT NULL,
  `encoded_by` varchar(255) DEFAULT NULL,
  `track_number` smallint(5) UNSIGNED DEFAULT NULL,
  `album_artist` varchar(255) DEFAULT NULL,
  `subtitle` varchar(255) DEFAULT NULL,
  `license_id` int(10) UNSIGNED DEFAULT NULL,
  `blocked` tinyint(1) NOT NULL DEFAULT 0,
  `block_note` varchar(500) DEFAULT NULL,
  `ai` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Tabellenstruktur für Tabelle `track_tags`
--

CREATE TABLE `track_tags` (
  `track_id` int(11) NOT NULL,
  `tag_id` int(11) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Tabellenstruktur für Tabelle `users`
--

CREATE TABLE `users` (
  `id` int(10) UNSIGNED NOT NULL,
  `username` varchar(64) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('user','editor','admin') NOT NULL DEFAULT 'user',
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `failed_logins` smallint(5) UNSIGNED NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `last_login` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Indizes der exportierten Tabellen
--

--
-- Indizes für die Tabelle `licenses`
--
ALTER TABLE `licenses`
  ADD PRIMARY KEY (`id`),
  ADD KEY `ix_licenses_until` (`valid_until`),
  ADD KEY `ix_licenses_validity` (`validity_status`),
  ADD KEY `fk_licenses_licensor` (`licensor_id`);

--
-- Indizes für die Tabelle `license_links`
--
ALTER TABLE `license_links`
  ADD PRIMARY KEY (`id`),
  ADD KEY `ix_license_links_license` (`license_id`);

--
-- Indizes für die Tabelle `licensors`
--
ALTER TABLE `licensors`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_licensors_name` (`name`);

--
-- Indizes für die Tabelle `productions`
--
ALTER TABLE `productions`
  ADD PRIMARY KEY (`id`);

--
-- Indizes für die Tabelle `production_usages`
--
ALTER TABLE `production_usages`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_prod` (`production_id`),
  ADD KEY `idx_track` (`track_id`);

--
-- Indizes für die Tabelle `tags`
--
ALTER TABLE `tags`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_tag` (`category`,`name`);

--
-- Indizes für die Tabelle `tracks`
--
ALTER TABLE `tracks`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_path` (`path_hash`),
  ADD KEY `idx_bpm` (`bpm`),
  ADD KEY `idx_rating` (`rating`),
  ADD KEY `idx_intensity` (`intensity`),
  ADD KEY `idx_license` (`license_status`),
  ADD KEY `idx_file_hash` (`file_hash`),
  ADD KEY `idx_content_hash` (`content_hash`),
  ADD KEY `idx_tracks_parent` (`parentId`),
  ADD KEY `idx_tracks_typ` (`typ`),
  ADD KEY `idx_tracks_year` (`year`),
  ADD KEY `idx_tracks_album` (`album`),
  ADD KEY `ix_tracks_license` (`license_id`);
ALTER TABLE `tracks` ADD FULLTEXT KEY `ft_search` (`title`,`filename`,`folder`,`composer`,`note`);

--
-- Indizes für die Tabelle `track_tags`
--
ALTER TABLE `track_tags`
  ADD PRIMARY KEY (`track_id`,`tag_id`),
  ADD KEY `idx_tag` (`tag_id`);

--
-- Indizes für die Tabelle `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_users_username` (`username`),
  ADD UNIQUE KEY `uq_users_email` (`email`);

--
-- AUTO_INCREMENT für exportierte Tabellen
--

--
-- AUTO_INCREMENT für Tabelle `licenses`
--
ALTER TABLE `licenses`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT für Tabelle `license_links`
--
ALTER TABLE `license_links`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT für Tabelle `licensors`
--
ALTER TABLE `licensors`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT für Tabelle `productions`
--
ALTER TABLE `productions`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT für Tabelle `production_usages`
--
ALTER TABLE `production_usages`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT für Tabelle `tags`
--
ALTER TABLE `tags`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT für Tabelle `tracks`
--
ALTER TABLE `tracks`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT für Tabelle `users`
--
ALTER TABLE `users`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- Constraints der exportierten Tabellen
--

--
-- Constraints der Tabelle `licenses`
--
ALTER TABLE `licenses`
  ADD CONSTRAINT `fk_licenses_licensor` FOREIGN KEY (`licensor_id`) REFERENCES `licensors` (`id`);

--
-- Constraints der Tabelle `license_links`
--
ALTER TABLE `license_links`
  ADD CONSTRAINT `fk_license_links_license` FOREIGN KEY (`license_id`) REFERENCES `licenses` (`id`) ON DELETE CASCADE;

--
-- Constraints der Tabelle `production_usages`
--
ALTER TABLE `production_usages`
  ADD CONSTRAINT `fk_usage_prod` FOREIGN KEY (`production_id`) REFERENCES `productions` (`id`) ON DELETE CASCADE;

--
-- Constraints der Tabelle `tracks`
--
ALTER TABLE `tracks`
  ADD CONSTRAINT `fk_tracks_license` FOREIGN KEY (`license_id`) REFERENCES `licenses` (`id`),
  ADD CONSTRAINT `fk_tracks_parent` FOREIGN KEY (`parentId`) REFERENCES `tracks` (`id`) ON DELETE SET NULL ON UPDATE CASCADE;

--
-- Constraints der Tabelle `track_tags`
--
ALTER TABLE `track_tags`
  ADD CONSTRAINT `fk_tt_tag` FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_tt_track` FOREIGN KEY (`track_id`) REFERENCES `tracks` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
