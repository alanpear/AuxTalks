CREATE TABLE `users` (
    `first_name` VARCHAR(100) NOT NULL,
    `last_name` VARCHAR(100) NOT NULL,
    `email` VARCHAR(255) NOT NULL UNIQUE,
    `user` VARCHAR(100) NOT NULL PRIMARY KEY,
    `password` VARCHAR(255) NOT NULL,
    `dateCreated` DATETIME NOT NULL
);

CREATE TABLE `cached_releases` (
    `discogs_release_id` INT NOT NULL PRIMARY KEY,
    `title` VARCHAR(255) NOT NULL,
    `artist` VARCHAR(255) NOT NULL,
    `release_year` INT NULL,
    `format_summary` VARCHAR(100) NULL,
    `genres` JSON NULL,
    `styles` JSON NULL,
    `labels` JSON NULL,
    `tracklist` JSON NULL,
    `discogs_rating` DECIMAL(3,2) NULL DEFAULT 0.00,
    `discogs_rating_count` INT NULL DEFAULT 0,
    `lowest_price` DECIMAL(10,2) NULL,
    `num_for_sale` INT NULL DEFAULT 0,
    `marketplace_url` VARCHAR(500) NULL,
    `last_updated` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_cached_releases_artist` (`artist`),
    INDEX `idx_cached_releases_release_year` (`release_year`)
);

CREATE TABLE `forum_categories` (
    `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL UNIQUE,
    `slug` VARCHAR(100) NOT NULL UNIQUE,
    `description` VARCHAR(255) NULL
);

CREATE TABLE `forum_threads` (
    `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `category_id` INT NOT NULL,
    `user` VARCHAR(100) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `discogs_release_id` INT NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_forum_threads_category` FOREIGN KEY (`category_id`) REFERENCES `forum_categories` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_forum_threads_user` FOREIGN KEY (`user`) REFERENCES `users` (`user`) ON DELETE CASCADE,
    CONSTRAINT `fk_forum_threads_release` FOREIGN KEY (`discogs_release_id`) REFERENCES `cached_releases` (`discogs_release_id`) ON DELETE SET NULL
);

CREATE TABLE `forum_posts` (
    `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `thread_id` INT NOT NULL,
    `user` VARCHAR(100) NOT NULL,
    `parent_post_id` INT NULL,
    `body` TEXT NOT NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_forum_posts_thread` FOREIGN KEY (`thread_id`) REFERENCES `forum_threads` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_forum_posts_user` FOREIGN KEY (`user`) REFERENCES `users` (`user`) ON DELETE CASCADE,
    CONSTRAINT `fk_forum_posts_parent` FOREIGN KEY (`parent_post_id`) REFERENCES `forum_posts` (`id`) ON DELETE CASCADE
);

CREATE TABLE `reviews` (
    `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `user` VARCHAR(100) NOT NULL,
    `discogs_release_id` INT NOT NULL,
    `item_type` ENUM('album','track') NULL DEFAULT 'album',
    `track_title` VARCHAR(255) NULL,
    `rating` DECIMAL(2,1) NOT NULL,
    `review_text` TEXT NULL,
    `physical_format` VARCHAR(20) NOT NULL DEFAULT 'Vinyl',
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_reviews_user` FOREIGN KEY (`user`) REFERENCES `users` (`user`) ON DELETE CASCADE,
    CONSTRAINT `fk_reviews_release` FOREIGN KEY (`discogs_release_id`) REFERENCES `cached_releases` (`discogs_release_id`) ON DELETE CASCADE
);

CREATE TABLE `user_collection` (
    `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `user` VARCHAR(100) NOT NULL,
    `discogs_release_id` INT NOT NULL,
    `condition_grade` ENUM('M','NM','VG+','VG','G+','G','F','P') NOT NULL DEFAULT 'VG+',
    `sleeve_condition` ENUM('M','NM','VG+','VG','G+','G','F','P') NOT NULL DEFAULT 'VG+',
    `notes` VARCHAR(255) NULL,
    `added_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_user_collection_user` FOREIGN KEY (`user`) REFERENCES `users` (`user`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_collection_release` FOREIGN KEY (`discogs_release_id`) REFERENCES `cached_releases` (`discogs_release_id`) ON DELETE CASCADE
);

CREATE TABLE `sessions` (
    `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `user` VARCHAR(50) NOT NULL,
    `session_key` VARCHAR(64) NOT NULL UNIQUE,
    `expires_at` DATETIME NOT NULL
);
