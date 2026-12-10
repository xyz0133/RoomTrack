CREATE DATABASE IF NOT EXISTS roomtrack CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE roomtrack;

CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  role VARCHAR(50) NOT NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'Active',
  email VARCHAR(254) NULL UNIQUE,
  password_hash VARCHAR(255) NULL,
  section VARCHAR(80) NOT NULL DEFAULT '',
  profile_photo MEDIUMTEXT NOT NULL,
  INDEX users_role_section (role, section)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS admins (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(254) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NULL,
  profile_photo MEDIUMTEXT NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS rooms (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL UNIQUE,
  type VARCHAR(50) NOT NULL,
  capacity INT NOT NULL,
  status VARCHAR(50) NOT NULL,
  floor VARCHAR(80) NOT NULL,
  facilities TEXT NOT NULL,
  equipment TEXT NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS reservations (
  id VARCHAR(80) NOT NULL PRIMARY KEY,
  payload LONGTEXT NOT NULL,
  created_order BIGINT UNSIGNED NOT NULL AUTO_INCREMENT UNIQUE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS module_records (
  resource VARCHAR(40) NOT NULL,
  id VARCHAR(80) NOT NULL,
  payload LONGTEXT NOT NULL,
  created_order BIGINT UNSIGNED NOT NULL AUTO_INCREMENT UNIQUE,
  PRIMARY KEY (resource, id),
  INDEX module_resource_order (resource, created_order)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS class_sessions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  schedule_id VARCHAR(80) NOT NULL,
  session_date DATE NOT NULL,
  ended_time VARCHAR(5) NOT NULL,
  ended_at VARCHAR(40) NOT NULL,
  ended_by VARCHAR(160) NOT NULL,
  UNIQUE KEY class_session_once (schedule_id, session_date)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS class_cancellations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  schedule_id VARCHAR(80) NOT NULL,
  session_date DATE NOT NULL,
  reason VARCHAR(300) NOT NULL DEFAULT '',
  cancelled_at VARCHAR(40) NOT NULL,
  cancelled_by VARCHAR(160) NOT NULL,
  UNIQUE KEY class_cancellation_once (schedule_id, session_date)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS schedule_versions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  schedule_id VARCHAR(80) NOT NULL,
  payload LONGTEXT NOT NULL,
  changed_by VARCHAR(160) NOT NULL,
  changed_at VARCHAR(40) NOT NULL,
  action VARCHAR(40) NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS reservation_messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  reservation_id VARCHAR(80) NOT NULL,
  sender_kind VARCHAR(20) NOT NULL,
  sender_id VARCHAR(80) NOT NULL,
  sender_name VARCHAR(160) NOT NULL,
  message VARCHAR(1000) NOT NULL,
  created_at VARCHAR(40) NOT NULL,
  INDEX messages_reservation (reservation_id, id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS notifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  recipient_kind VARCHAR(20) NOT NULL,
  recipient_id VARCHAR(80) NOT NULL,
  reservation_id VARCHAR(80) NULL,
  title VARCHAR(120) NOT NULL,
  message VARCHAR(500) NOT NULL,
  created_at VARCHAR(40) NOT NULL,
  read_at VARCHAR(40) NULL,
  INDEX notifications_recipient (recipient_kind, recipient_id, id),
  INDEX notifications_unread (recipient_kind, recipient_id, read_at)
) ENGINE=InnoDB;
