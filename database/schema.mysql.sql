-- Production MySQL schema for the Smart Parking Demo
-- (The runnable demo uses SQLite with the same structure, so it runs anywhere.)

CREATE TABLE locations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    capacity INT NOT NULL,
    hourly_rate DECIMAL(8,2) NOT NULL,
    grace_minutes INT NOT NULL DEFAULT 15,
    daily_cap DECIMAL(8,2) NOT NULL DEFAULT 50.00
);

CREATE TABLE trips (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    plate VARCHAR(32) NOT NULL,
    location_id BIGINT UNSIGNED NOT NULL,
    entry_at DATETIME NOT NULL,
    exit_at DATETIME NULL,
    duration_minutes INT NOT NULL DEFAULT 0, -- simulated clock for demo
    status ENUM('active','review','paid','exited') NOT NULL DEFAULT 'active',
    anpr_confidence DECIMAL(5,2) NOT NULL DEFAULT 99.00,
    fee DECIMAL(8,2) NOT NULL DEFAULT 0,
    -- One active trip per plate is enforced in the service layer inside a
    -- transaction, plus this index makes the lookup fast at scale:
    INDEX idx_trips_plate_status (plate, status),
    INDEX idx_trips_location_status (location_id, status),
    INDEX idx_trips_entry_at (entry_at),
    CONSTRAINT fk_trips_location FOREIGN KEY (location_id) REFERENCES locations(id)
);

CREATE TABLE payments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    trip_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(8,2) NOT NULL,
    method ENUM('card','wallet','cash') NOT NULL,
    reference VARCHAR(64) NOT NULL,
    idempotency_key VARCHAR(64) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- Retried payment requests with the same key can never double-charge:
    UNIQUE KEY uq_payments_idempotency (idempotency_key),
    INDEX idx_payments_trip (trip_id),
    CONSTRAINT fk_payments_trip FOREIGN KEY (trip_id) REFERENCES trips(id)
);

CREATE TABLE sync_queue (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_type VARCHAR(64) NOT NULL,
    payload JSON NOT NULL,
    status ENUM('pending','synced') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_sync_status_created (status, created_at)
);

CREATE TABLE events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_events_created (created_at)
);
