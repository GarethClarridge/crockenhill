-- Invented rows for scripts/check-image-backup.sh, which backs them up with the release image
-- and restores them. Every table with a generated column needs a row here, because a dump that
-- MySQL refuses looks sound until it holds one. BackupFixtureTest checks that.
SET NAMES utf8mb4;

INSERT INTO `users` (`id`, `name`, `email`, `password`, `created_at`) VALUES
  (1, 'Invented Person', 'invented@example.com', 'not-a-real-hash', '2026-01-04 10:30:00');

INSERT INTO `songs` (`id`, `title`, `slug`, `canonical_key`, `lyrics_plain`, `updated_at`) VALUES
  (1, 'Made-up Song', 'made-up-song', 'made-up song', 'First line\nSecond ''quoted'' line\\', NULL);

INSERT INTO `church_services` (`id`, `date`, `service`, `source`, `summary`, `notices`) VALUES
  (1, '2026-01-04', 'morning', 'email', 'Naïve café – “quotes” 🎵 שלום', '{"text": "Tea\\nafterwards 🫖", "count": 2, "ratio": 0.1, "none": null}');

-- Live and soft-deleted items: `active_position` is generated from `deleted_at`.
INSERT INTO `church_service_items` (`id`, `church_service_id`, `position`, `type`, `title`, `song_id`, `metadata`, `deleted_at`) VALUES
  (1, 1, 1, 'song', 'Made-up Song', 1, '{"verses": [1, 2]}', NULL),
  (2, 1, 2, 'other', 'Replaced item', NULL, NULL, '2026-01-05 09:00:00'),
  (3, 1, 2, 'other', 'Live item 🎶', NULL, '{}', NULL);

INSERT INTO `sermons` (`id`, `date`, `title`, `slug`, `segment_start_time`, `duration`, `recording_metadata`) VALUES
  (1, '2026-01-04', 'Made-up Sermon', 'made-up-sermon', 12.345, 1800.123456789, '{"kept": true}');

INSERT INTO `sermon_audio_fingerprints` (`id`, `sermon_id`, `version`, `audio_sha256`, `seconds`, `envelope`) VALUES
  (1, 1, 1, REPEAT('a', 64), 1800, UNHEX('00010A0D1A22275C7F80C3A9FEFF00'));
