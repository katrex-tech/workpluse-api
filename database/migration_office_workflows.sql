ALTER TABLE users ADD COLUMN IF NOT EXISTS session_version INT UNSIGNED NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS attendance_breaks (
  id INT AUTO_INCREMENT PRIMARY KEY,
  attendance_id INT NOT NULL,
  kind ENUM('lunch','tea') NOT NULL,
  started_at DATETIME NOT NULL,
  ended_at DATETIME NULL,
  duration_seconds INT UNSIGNED NULL,
  UNIQUE KEY attendance_break_kind (attendance_id, kind),
  FOREIGN KEY (attendance_id) REFERENCES attendance(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_action_requests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  action ENUM('punch_in','punch_out','lunch_in','lunch_out') NOT NULL,
  reason VARCHAR(1000) NOT NULL,
  latitude DECIMAL(10,7) NOT NULL,
  longitude DECIMAL(10,7) NOT NULL,
  requested_at DATETIME NOT NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  reviewed_at DATETIME NULL,
  reviewed_by INT NULL,
  remarks VARCHAR(1000) NULL,
  INDEX employee_requests (user_id, status, requested_at),
  INDEX review_queue (status, requested_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_location_events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  attendance_id INT NOT NULL,
  user_id INT NOT NULL,
  employee_name VARCHAR(255) NOT NULL,
  event ENUM('outside','returned','location_unavailable') NOT NULL,
  latitude DECIMAL(10,7) NULL,
  longitude DECIMAL(10,7) NULL,
  created_at DATETIME NOT NULL,
  INDEX attendance_events (attendance_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS employee_deactivation_audit (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  reviewed_by INT NOT NULL,
  reason VARCHAR(1000) NOT NULL,
  created_at DATETIME NOT NULL,
  INDEX employee_deactivations (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_notification_outbox (
  notification_id INT PRIMARY KEY,
  event_key VARCHAR(175) NOT NULL,
  kind VARCHAR(55) NOT NULL,
  attendance_id INT NULL,
  sent_at DATETIME NULL,
  next_attempt DATETIME NOT NULL,
  INDEX event_deduplication (event_key),
  INDEX ready_notifications (sent_at, next_attempt)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE attendance DROP FOREIGN KEY attendance_ibfk_1,
  ADD CONSTRAINT attendance_user_history_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT;
