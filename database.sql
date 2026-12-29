CREATE DATABASE IF NOT EXISTS face_attendance CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE face_attendance;

CREATE TABLE IF NOT EXISTS employees (
  id VARCHAR(30) PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  position VARCHAR(100) NOT NULL DEFAULT '',
  dept VARCHAR(100) NOT NULL DEFAULT '',
  phone VARCHAR(30) NOT NULL DEFAULT '',
  password_hash VARCHAR(255) NOT NULL,
  is_manager TINYINT NOT NULL DEFAULT 0,
  must_change TINYINT NOT NULL DEFAULT 0,
  approver_role VARCHAR(20) NOT NULL DEFAULT '',
  nickname VARCHAR(60) NOT NULL DEFAULT '',
  email VARCHAR(120) NOT NULL DEFAULT '',
  address VARCHAR(500) NOT NULL DEFAULT '',
  birth_date DATE NULL,
  start_date DATE NULL,
  emp_type VARCHAR(40) NOT NULL DEFAULT '',
  emer_name VARCHAR(120) NOT NULL DEFAULT '',
  emer_phone VARCHAR(30) NOT NULL DEFAULT '',
  photo MEDIUMTEXT NULL,
  id_card_enc TEXT NULL,
  bank_name VARCHAR(60) NOT NULL DEFAULT '',
  bank_acc_enc TEXT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS faces (
  id INT AUTO_INCREMENT PRIMARY KEY,
  emp_id VARCHAR(30) NOT NULL,
  descriptor TEXT NOT NULL,
  photo MEDIUMTEXT,
  FOREIGN KEY (emp_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS attendance (
  id INT AUTO_INCREMENT PRIMARY KEY,
  emp_id VARCHAR(30) NOT NULL,
  work_date DATE NOT NULL,
  in_time TIME, in_status VARCHAR(30), in_lat DOUBLE, in_lng DOUBLE, in_address VARCHAR(500),
  in_distance INT, in_area TINYINT, in_photo MEDIUMTEXT, in_confidence DECIMAL(4,2),
  out_time TIME, out_status VARCHAR(30), out_lat DOUBLE, out_lng DOUBLE, out_address VARCHAR(500),
  out_distance INT, out_area TINYINT, out_photo MEDIUMTEXT, out_confidence DECIMAL(4,2),
  hours DECIMAL(5,2),
  note VARCHAR(255) NULL,
  KEY idx_emp_date (emp_id, work_date)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS requests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  type VARCHAR(20) NOT NULL,
  emp_id VARCHAR(30) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  admin_only TINYINT NOT NULL DEFAULT 0,
  payload MEDIUMTEXT NOT NULL,
  reason VARCHAR(500) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  decided_by VARCHAR(160) NULL,
  decided_at DATETIME NULL,
  decision_note VARCHAR(500) NULL,
  checked_by VARCHAR(160) NULL,
  checked_id VARCHAR(30) NULL,
  checked_at DATETIME NULL,
  check_note VARCHAR(500) NULL,
  KEY idx_status (status, type),
  KEY idx_emp (emp_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS settings (
  name VARCHAR(50) PRIMARY KEY,
  value MEDIUMTEXT NOT NULL
) ENGINE=InnoDB;

INSERT IGNORE INTO settings (name, value) VALUES
  ('workStart','08:30'), ('workEnd','17:30'), ('officeLat','13.7563'), ('officeLng','100.5018'),
  ('radius','0'), ('threshold','0.5'), ('strict','0'), ('schemaVersion','5'), ('approvalFlow','single'), ('checkRoles','manager,vice'), ('approveRoles','manager,vice,president');
