CREATE TABLE IF NOT EXISTS users (
 id INT AUTO_INCREMENT PRIMARY KEY,
 full_name VARCHAR(150) NOT NULL,
 username VARCHAR(80) NOT NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL,
 role ENUM('superadmin','user','manager','admin','guard') NOT NULL DEFAULT 'user',
 department VARCHAR(150) NULL,
 manager_id INT NULL,
 is_active TINYINT(1) NOT NULL DEFAULT 1,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_users_manager FOREIGN KEY (manager_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS departments (
 id INT AUTO_INCREMENT PRIMARY KEY,
 department_name VARCHAR(150) NOT NULL UNIQUE,
 manager_id INT NULL,
 is_active TINYINT(1) NOT NULL DEFAULT 1,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_department_manager FOREIGN KEY (manager_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO departments(department_name)
 SELECT DISTINCT TRIM(department) FROM users WHERE department IS NOT NULL AND TRIM(department)<>'';

CREATE TABLE IF NOT EXISTS vehicles (
 id INT AUTO_INCREMENT PRIMARY KEY,
 car_name VARCHAR(150) NOT NULL,
 brand VARCHAR(100) NULL,
 model_year VARCHAR(10) NULL,
 plate_no VARCHAR(30) NOT NULL UNIQUE,
 vehicle_type VARCHAR(60) NULL,
 fuel_type VARCHAR(30) NULL,
 status ENUM('available','maintenance','inactive') NOT NULL DEFAULT 'available',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS drivers (
 id INT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NULL,
 driver_name VARCHAR(150) NOT NULL,
 employee_id VARCHAR(60) NULL UNIQUE,
 contact_no VARCHAR(50) NULL,
 license_no VARCHAR(80) NULL,
 license_expiry DATE NULL,
 active TINYINT(1) NOT NULL DEFAULT 1,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_drivers_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS driver_attendance (
 id INT AUTO_INCREMENT PRIMARY KEY,
 driver_id INT NOT NULL,
 attendance_date DATE NOT NULL,
 status ENUM('present','absent','on_trip','off_duty','leave') NOT NULL DEFAULT 'present',
 remarks VARCHAR(255) NULL,
 updated_by INT NULL,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_driver_day (driver_id, attendance_date),
 CONSTRAINT fk_att_driver FOREIGN KEY (driver_id) REFERENCES drivers(id) ON DELETE CASCADE,
 CONSTRAINT fk_att_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS applications (
 id INT AUTO_INCREMENT PRIMARY KEY,
 reference_no VARCHAR(30) NOT NULL UNIQUE,
 requester_id INT NOT NULL,
 department VARCHAR(150) NOT NULL,
 application_date DATE NOT NULL,
 from_location VARCHAR(255) NOT NULL,
 destination VARCHAR(255) NOT NULL,
 purpose TEXT NOT NULL,
 departure_time TIME NOT NULL,
 gasoline TINYINT(1) NOT NULL DEFAULT 0,
 oil TINYINT(1) NOT NULL DEFAULT 0,
 others TINYINT(1) NOT NULL DEFAULT 0,
 others_detail VARCHAR(255) NULL,
 status ENUM('pending_manager','rejected','pending_admin','assigned','outside','completed','cancelled') NOT NULL DEFAULT 'pending_manager',
 manager_id INT NULL,
 manager_remarks TEXT NULL,
 manager_decision_at DATETIME NULL,
 assigned_driver_id INT NULL,
 assigned_vehicle_id INT NULL,
 assigned_by INT NULL,
 assigned_at DATETIME NULL,
 gate_out_time DATETIME NULL,
 gate_out_km DECIMAL(12,1) NULL,
 gate_out_by INT NULL,
 gate_in_time DATETIME NULL,
 gate_in_km DECIMAL(12,1) NULL,
 gate_in_by INT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_app_requester FOREIGN KEY (requester_id) REFERENCES users(id),
 CONSTRAINT fk_app_manager FOREIGN KEY (manager_id) REFERENCES users(id) ON DELETE SET NULL,
 CONSTRAINT fk_app_driver FOREIGN KEY (assigned_driver_id) REFERENCES drivers(id) ON DELETE SET NULL,
 CONSTRAINT fk_app_vehicle FOREIGN KEY (assigned_vehicle_id) REFERENCES vehicles(id) ON DELETE SET NULL,
 CONSTRAINT fk_app_assigned_by FOREIGN KEY (assigned_by) REFERENCES users(id) ON DELETE SET NULL,
 CONSTRAINT fk_app_gateout FOREIGN KEY (gate_out_by) REFERENCES users(id) ON DELETE SET NULL,
 CONSTRAINT fk_app_gatein FOREIGN KEY (gate_in_by) REFERENCES users(id) ON DELETE SET NULL,
 INDEX idx_app_status (status),
 INDEX idx_app_date (application_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS notifications (
 id INT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL,
 message VARCHAR(255) NOT NULL,
 application_id INT NULL,
 is_read TINYINT(1) NOT NULL DEFAULT 0,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
 CONSTRAINT fk_notif_app FOREIGN KEY (application_id) REFERENCES applications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
