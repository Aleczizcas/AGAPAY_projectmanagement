-- =====================================================================
-- AGAPAY — Carabiner-Attached IoT Emergency Incident Reporting Device
-- Biñan City Disaster Risk Reduction and Management Office (CDRRMO)
-- Database schema (MySQL / MariaDB, InnoDB, utf8mb4)
-- Imported by database/install.php
-- =====================================================================

CREATE TABLE IF NOT EXISTS authorized_users (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(60) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  full_name VARCHAR(120) NOT NULL,
  role ENUM('admin','command_center') NOT NULL DEFAULT 'command_center',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS authorized_devices (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  device_code VARCHAR(40) NOT NULL,
  device_label VARCHAR(120) NOT NULL,
  api_token_hash CHAR(64) NOT NULL,
  demo_plain_token VARCHAR(120) NULL,
  firmware_version VARCHAR(40) NOT NULL DEFAULT 'v1.0',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  sim_status ENUM('ACTIVE','NO_SIM','SIM_ERROR') NOT NULL DEFAULT 'ACTIVE',
  sim_number VARCHAR(30) NULL,
  sim_carrier VARCHAR(50) NOT NULL DEFAULT 'Smart LTE',
  network_type VARCHAR(30) NOT NULL DEFAULT '4G LTE',
  network_status ENUM('CONNECTED','WEAK','OFFLINE') NOT NULL DEFAULT 'CONNECTED',
  signal_strength_dbm INT NOT NULL DEFAULT -72,
  data_usage_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
  data_allowance_mb INT UNSIGNED NOT NULL DEFAULT 500,
  last_seen_at DATETIME NULL,
  last_report_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_devices_code (device_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS incident_reports (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  report_code VARCHAR(32) NOT NULL,
  device_id INT UNSIGNED NOT NULL,
  device_code VARCHAR(40) NOT NULL,
  category ENUM('Police Assistance','Medical Assistance','Fire Assistance') NOT NULL,
  reporting_method ENUM('CAMERA','ONE_TOUCH_SOS') NOT NULL,
  gps_available TINYINT(1) NOT NULL DEFAULT 0,
  latitude DECIMAL(10,7) NULL,
  longitude DECIMAL(10,7) NULL,
  gps_accuracy_m DECIMAL(6,2) NULL,
  gps_satellites TINYINT UNSIGNED NULL,
  location_label VARCHAR(160) NULL,
  location_address VARCHAR(255) NULL,
  time_source ENUM('GNSS','RTC') NOT NULL DEFAULT 'GNSS',
  device_created_at DATETIME NOT NULL,
  server_received_at DATETIME NOT NULL,
  payload_bytes INT UNSIGNED NOT NULL DEFAULT 0,
  processing_ms INT UNSIGNED NOT NULL DEFAULT 0,
  battery_percent TINYINT UNSIGNED NULL,
  signal_strength_dbm SMALLINT NULL,
  cellular_network VARCHAR(40) NULL,
  sim_carrier VARCHAR(50) NULL,
  network_type VARCHAR(30) NULL,
  photo_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('CONFIRMED_RECEIVED','REVIEWED') NOT NULL DEFAULT 'CONFIRMED_RECEIVED',
  review_note TEXT NULL,
  reviewed_by INT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_reports_code (report_code),
  KEY idx_reports_device (device_id),
  KEY idx_reports_category (category),
  KEY idx_reports_received (server_received_at),
  KEY idx_reports_status (status),
  CONSTRAINT fk_reports_device FOREIGN KEY (device_id) REFERENCES authorized_devices (id) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_reports_reviewer FOREIGN KEY (reviewed_by) REFERENCES authorized_users (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS incident_photos (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  report_id BIGINT UNSIGNED NOT NULL,
  file_name VARCHAR(160) NOT NULL,
  mime_type VARCHAR(60) NOT NULL,
  byte_size INT UNSIGNED NOT NULL DEFAULT 0,
  sha256 CHAR(64) NOT NULL,
  sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_photos_report (report_id),
  CONSTRAINT fk_photos_report FOREIGN KEY (report_id) REFERENCES incident_reports (id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_audit_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  event_type VARCHAR(40) NOT NULL,
  username VARCHAR(60) NULL,
  user_id INT UNSIGNED NULL,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  details VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_event (event_type),
  KEY idx_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
