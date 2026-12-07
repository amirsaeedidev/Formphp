-- MySQL 8.0.16+ / MariaDB 10.6+; fresh EMPTY schema only.
-- Strings for time/JSON preserve the existing application contract.

CREATE TABLE IF NOT EXISTS schema_migrations (
    `version` BIGINT PRIMARY KEY,
    `applied_at` VARCHAR(32) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admins (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `name` VARCHAR(255) NOT NULL,
    `username` VARCHAR(255) NOT NULL UNIQUE,
    `password_hash` VARCHAR(255) NOT NULL,
    `role` VARCHAR(255) NOT NULL DEFAULT 'owner' CHECK (role IN ('owner','manager','operator')),
    `active` TINYINT(1) NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
    `must_change_password` TINYINT(1) NOT NULL DEFAULT 1 CHECK (must_change_password IN (0,1)),
    `last_login_at` VARCHAR(32),
    `created_at` VARCHAR(32) NOT NULL,
    `updated_at` VARCHAR(32) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customers (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `name` VARCHAR(255) NOT NULL,
    `phone` VARCHAR(255) COLLATE utf8mb4_bin NOT NULL UNIQUE,
    `email` VARCHAR(255),
    `notes` LONGTEXT,
    `tags` LONGTEXT,
    `is_vip` TINYINT(1) NOT NULL DEFAULT 0 CHECK (is_vip IN (0,1)),
    `created_at` VARCHAR(32) NOT NULL,
    `updated_at` VARCHAR(32) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_customers_created_at ON customers(created_at);

CREATE INDEX idx_customers_name ON customers(name);

CREATE INDEX idx_customers_phone ON customers(phone);

CREATE TABLE IF NOT EXISTS services (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `name` VARCHAR(255) NOT NULL,
    `price_toman` BIGINT NOT NULL CHECK (price_toman >= 0),
    `pricing_mode` VARCHAR(255) NOT NULL DEFAULT 'fixed' CHECK (pricing_mode IN ('fixed','call')),
    `deposit_percent` BIGINT CHECK (deposit_percent BETWEEN 0 AND 100),
    `duration_minutes` BIGINT NOT NULL CHECK (duration_minutes BETWEEN 5 AND 720),
    `buffer_minutes` BIGINT NOT NULL DEFAULT 0 CHECK (buffer_minutes BETWEEN 0 AND 180),
    `description` LONGTEXT,
    `image_path` VARCHAR(255),
    `active` TINYINT(1) NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
    `deleted_at` VARCHAR(32),
    `created_at` VARCHAR(32) NOT NULL,
    `updated_at` VARCHAR(32) NOT NULL,
    -- NULL/empty = no restriction: the service uses every published working hour.
    -- JSON list of daily windows, e.g. [{"start":"10:00","end":"14:00"},{"start":"16:00","end":"18:00"}]
    `allowed_time_ranges` LONGTEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_services_active ON services(active, deleted_at);

CREATE TABLE IF NOT EXISTS business_hours (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `day_of_week` BIGINT NOT NULL CHECK (day_of_week BETWEEN 0 AND 6),
    `shift_start` VARCHAR(8) NOT NULL,
    `shift_end` VARCHAR(8) NOT NULL,
    `slot_interval_minutes` BIGINT NOT NULL DEFAULT 60 CHECK (slot_interval_minutes BETWEEN 5 AND 720),
    `active` TINYINT(1) NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
    `created_at` VARCHAR(32) NOT NULL,
    `updated_at` VARCHAR(32) NOT NULL,
    CHECK (shift_start < shift_end),
    UNIQUE (day_of_week, shift_start, shift_end)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_business_hours_lookup ON business_hours(day_of_week, active, shift_start);

CREATE TABLE IF NOT EXISTS blocked_times (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `starts_at` VARCHAR(32) NOT NULL,
    `ends_at` VARCHAR(32) NOT NULL,
    `reason` LONGTEXT,
    `block_type` VARCHAR(255) NOT NULL DEFAULT 'legacy' CHECK (block_type IN ('legacy','slot')),
    `created_by` BIGINT UNSIGNED,
    `created_at` VARCHAR(32) NOT NULL,
    `updated_at` VARCHAR(32),
    CHECK (starts_at < ends_at),
    FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL,
    `_mysql_active_slot` TINYINT GENERATED ALWAYS AS (CASE WHEN block_type = 'slot' THEN 1 ELSE NULL END) STORED
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_blocked_times_range ON blocked_times(starts_at, ends_at);

CREATE INDEX idx_blocked_times_type_range ON blocked_times(block_type, starts_at, ends_at);

CREATE UNIQUE INDEX uq_blocked_times_slot ON blocked_times(starts_at, ends_at, block_type, _mysql_active_slot);

CREATE TABLE IF NOT EXISTS schedule_overrides (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `override_date` VARCHAR(10) NOT NULL UNIQUE,
    `is_closed` TINYINT(1) NOT NULL DEFAULT 0 CHECK (is_closed IN (0,1)),
    `shift_start` VARCHAR(8),
    `shift_end` VARCHAR(8),
    `slot_interval_minutes` BIGINT,
    `note` LONGTEXT,
    `created_by` BIGINT UNSIGNED,
    `created_at` VARCHAR(32) NOT NULL,
    `updated_at` VARCHAR(32) NOT NULL,
    CHECK (
        is_closed = 1 OR (
            shift_start IS NOT NULL AND
            shift_end IS NOT NULL AND
            shift_end > shift_start AND
            slot_interval_minutes BETWEEN 5 AND 720
        )
    ),
    FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_schedule_overrides_date_closed ON schedule_overrides(override_date, is_closed);

CREATE TABLE IF NOT EXISTS appointments (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `tracking_code` VARCHAR(255) COLLATE utf8mb4_bin NOT NULL UNIQUE,
    `customer_id` BIGINT UNSIGNED NOT NULL,
    `service_id` BIGINT UNSIGNED NOT NULL,
    `appointment_date` VARCHAR(10) NOT NULL,
    `start_time` VARCHAR(8) NOT NULL,
    `end_time` VARCHAR(8) NOT NULL,
    `timezone` VARCHAR(255) NOT NULL DEFAULT 'Asia/Tehran',
    `status` VARCHAR(255) NOT NULL DEFAULT 'pending_review' CHECK (status IN ('pending_review','confirmed','rejected','cancelled','completed','no_show','expired')),
    `status_reason` LONGTEXT,
    `status_updated_at` VARCHAR(32),
    `status_updated_by` BIGINT UNSIGNED,
    `auto_confirmed` TINYINT(1) NOT NULL DEFAULT 0 CHECK (auto_confirmed IN (0,1)),
    `payment_method` VARCHAR(255) NOT NULL DEFAULT 'none' CHECK (payment_method IN ('none','card_transfer','bale_pay')),
    `service_name_snapshot` VARCHAR(255) NOT NULL,
    `price_toman_snapshot` BIGINT NOT NULL CHECK (price_toman_snapshot >= 0),
    `deposit_toman_snapshot` BIGINT NOT NULL DEFAULT 0 CHECK (deposit_toman_snapshot >= 0),
    `notes` LONGTEXT,
    `created_at` VARCHAR(32) NOT NULL,
    `updated_at` VARCHAR(32) NOT NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE RESTRICT,
    FOREIGN KEY (status_updated_by) REFERENCES admins(id) ON DELETE SET NULL,
    CHECK (start_time < end_time),
    `_mysql_active_slot` TINYINT GENERATED ALWAYS AS (CASE WHEN status NOT IN ('rejected','cancelled','expired') THEN 1 ELSE NULL END) STORED
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE UNIQUE INDEX uq_appointments_exact_slot
    ON appointments(appointment_date, start_time, _mysql_active_slot);

CREATE INDEX idx_appointments_date_time_status ON appointments(appointment_date, start_time, status);

CREATE INDEX idx_appointments_status_created ON appointments(status, created_at DESC);

CREATE INDEX idx_appointments_customer ON appointments(customer_id, appointment_date DESC, start_time);

CREATE INDEX idx_appointments_service_date ON appointments(service_id, appointment_date, start_time);

CREATE INDEX idx_appointments_created_at ON appointments(created_at);

CREATE INDEX idx_appointments_reminder_queue ON appointments(status, appointment_date, start_time);

CREATE TABLE IF NOT EXISTS booking_guards (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `phone_hash` VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
    `hour_bucket` VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
    `appointment_id` BIGINT UNSIGNED UNIQUE,
    `created_at` VARCHAR(32) NOT NULL,
    UNIQUE (phone_hash, hour_bucket),
    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_booking_guards_created ON booking_guards(created_at);

CREATE TABLE IF NOT EXISTS bale_payment_intents (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `public_id` VARCHAR(255) COLLATE utf8mb4_bin NOT NULL UNIQUE,
    `status_token_hash` VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
    `link_code` VARCHAR(255) COLLATE utf8mb4_bin NOT NULL UNIQUE,
    `name` VARCHAR(255) NOT NULL,
    `phone` VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
    `service_id` BIGINT UNSIGNED NOT NULL,
    `appointment_date` VARCHAR(10) NOT NULL,
    `start_time` VARCHAR(8) NOT NULL,
    `end_time` VARCHAR(8) NOT NULL,
    `service_name_snapshot` VARCHAR(255) NOT NULL,
    `price_toman_snapshot` BIGINT NOT NULL CHECK (price_toman_snapshot >= 0),
    `deposit_toman_snapshot` BIGINT NOT NULL CHECK (deposit_toman_snapshot > 0),
    `amount_rial` BIGINT NOT NULL CHECK (amount_rial > 0),
    `status` VARCHAR(255) NOT NULL DEFAULT 'created' CHECK (status IN ('created','sending','sent','paid','finalized','expired','failed','needs_review')),
    `chat_id` VARCHAR(255),
    `bale_user_id` VARCHAR(255),
    `charge_id` VARCHAR(255) COLLATE utf8mb4_bin,
    `appointment_id` BIGINT UNSIGNED UNIQUE,
    `guard_id` BIGINT UNSIGNED UNIQUE,
    `failure_reason` LONGTEXT,
    `expires_at` VARCHAR(32) NOT NULL,
    `linked_at` VARCHAR(32),
    `paid_at` VARCHAR(32),
    `finalized_at` VARCHAR(32),
    `created_at` VARCHAR(32) NOT NULL,
    `updated_at` VARCHAR(32) NOT NULL,
    FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE RESTRICT,
    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE SET NULL,
    FOREIGN KEY (guard_id) REFERENCES booking_guards(id) ON DELETE SET NULL,
    CHECK (start_time < end_time),
    `_mysql_active_slot` TINYINT GENERATED ALWAYS AS (CASE WHEN status IN ('created','sending','sent') THEN 1 ELSE NULL END) STORED
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE UNIQUE INDEX uq_bale_intents_charge ON bale_payment_intents(charge_id);

CREATE UNIQUE INDEX uq_bale_intents_active_slot
    ON bale_payment_intents(appointment_date, start_time, _mysql_active_slot);

CREATE INDEX idx_bale_intents_public_status ON bale_payment_intents(public_id, status);

CREATE INDEX idx_bale_intents_expiry ON bale_payment_intents(status, expires_at);

CREATE INDEX idx_bale_intents_slot ON bale_payment_intents(appointment_date, start_time, end_time, status, expires_at);

CREATE TABLE IF NOT EXISTS payments (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `appointment_id` BIGINT UNSIGNED NOT NULL,
    `customer_id` BIGINT UNSIGNED NOT NULL,
    `amount_toman` BIGINT NOT NULL CHECK (amount_toman >= 0),
    `type` VARCHAR(255) NOT NULL DEFAULT 'deposit' CHECK (type IN ('deposit','full','refund','adjustment')),
    `method` VARCHAR(255) NOT NULL DEFAULT 'card_transfer' CHECK (method IN ('card_transfer','bale_pay','cash','gateway','other')),
    `status` VARCHAR(255) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','refunded')),
    `reference_code` VARCHAR(255),
    `approved_by` BIGINT UNSIGNED,
    `approved_at` VARCHAR(32),
    `created_at` VARCHAR(32) NOT NULL,
    `updated_at` VARCHAR(32) NOT NULL,
    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    FOREIGN KEY (approved_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_payments_status_created ON payments(status, created_at DESC);

CREATE INDEX idx_payments_appointment ON payments(appointment_id);

CREATE INDEX idx_payments_customer ON payments(customer_id, created_at DESC);

CREATE INDEX idx_payments_method_status ON payments(method, status);

CREATE TABLE IF NOT EXISTS payment_receipts (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `payment_id` BIGINT UNSIGNED NOT NULL,
    `appointment_id` BIGINT UNSIGNED NOT NULL,
    `customer_id` BIGINT UNSIGNED NOT NULL,
    `storage_path` VARCHAR(255) COLLATE utf8mb4_bin NOT NULL UNIQUE,
    `original_name` VARCHAR(255) NOT NULL,
    `mime_type` VARCHAR(255) NOT NULL CHECK (mime_type IN ('image/jpeg','image/png')),
    `size_bytes` BIGINT NOT NULL CHECK (size_bytes > 0 AND size_bytes <= 5242880),
    `status` VARCHAR(255) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected')),
    `is_suspicious` TINYINT(1) NOT NULL DEFAULT 0 CHECK (is_suspicious IN (0,1)),
    `review_note` LONGTEXT,
    `reviewed_by` BIGINT UNSIGNED,
    `reviewed_at` VARCHAR(32),
    `file_deleted_at` VARCHAR(32),
    `file_delete_reason` LONGTEXT,
    `created_at` VARCHAR(32) NOT NULL,
    `updated_at` VARCHAR(32) NOT NULL,
    FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE CASCADE,
    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    FOREIGN KEY (reviewed_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_receipts_status_created ON payment_receipts(status, created_at);

CREATE INDEX idx_receipts_appointment ON payment_receipts(appointment_id);

CREATE INDEX idx_receipts_retention ON payment_receipts(file_deleted_at, status, reviewed_at, created_at);

CREATE TABLE IF NOT EXISTS notifications (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `admin_id` BIGINT UNSIGNED,
    `type` VARCHAR(255) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `body` LONGTEXT NOT NULL,
    `entity_type` VARCHAR(255),
    `entity_id` BIGINT UNSIGNED,
    `read_at` VARCHAR(32),
    `created_at` VARCHAR(32) NOT NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_notifications_unread ON notifications(admin_id, read_at, created_at DESC);

CREATE TABLE IF NOT EXISTS sms_logs (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `appointment_id` BIGINT UNSIGNED,
    `customer_id` BIGINT UNSIGNED,
    `purpose` VARCHAR(255) NOT NULL CHECK (purpose IN ('admin_new_booking','customer_confirmation','customer_cancelled','customer_rescheduled','admin_reminder','manual')),
    `idempotency_key` VARCHAR(255) COLLATE utf8mb4_bin NOT NULL UNIQUE,
    `provider` VARCHAR(255),
    `recipient` VARCHAR(255) NOT NULL,
    `message` LONGTEXT NOT NULL,
    `provider_message_id` VARCHAR(255),
    `status` VARCHAR(255) NOT NULL DEFAULT 'queued' CHECK (status IN ('disabled','queued','sending','sent','failed')),
    `attempt_count` BIGINT NOT NULL DEFAULT 0 CHECK (attempt_count >= 0),
    `max_attempts` BIGINT NOT NULL DEFAULT 3 CHECK (max_attempts BETWEEN 1 AND 10),
    `next_retry_at` VARCHAR(32),
    `last_attempt_at` VARCHAR(32),
    `error_code` VARCHAR(255),
    `error_message` LONGTEXT,
    `created_at` VARCHAR(32) NOT NULL,
    `updated_at` VARCHAR(32) NOT NULL,
    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE SET NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_sms_logs_status_retry ON sms_logs(status, next_retry_at, created_at);

CREATE INDEX idx_sms_logs_appointment_purpose ON sms_logs(appointment_id, purpose);

CREATE INDEX idx_sms_logs_recipient_created ON sms_logs(recipient, created_at DESC);

CREATE TABLE IF NOT EXISTS waiting_list (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `customer_id` BIGINT UNSIGNED NOT NULL,
    `service_id` BIGINT UNSIGNED NOT NULL,
    `preferred_date_from` VARCHAR(10) NOT NULL,
    `preferred_date_to` VARCHAR(10) NOT NULL,
    `preferred_time_from` VARCHAR(8),
    `preferred_time_to` VARCHAR(8),
    `status` VARCHAR(255) NOT NULL DEFAULT 'waiting' CHECK (status IN ('waiting','notified','booked','expired','cancelled')),
    `created_at` VARCHAR(32) NOT NULL,
    `updated_at` VARCHAR(32) NOT NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE CASCADE,
    CHECK (preferred_date_from <= preferred_date_to),
    CHECK (preferred_time_from IS NULL OR preferred_time_to IS NULL OR preferred_time_from < preferred_time_to)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_waiting_list_search ON waiting_list(status, service_id, preferred_date_from, preferred_date_to);

CREATE TABLE IF NOT EXISTS settings (
    `setting_key` VARCHAR(255) COLLATE utf8mb4_bin PRIMARY KEY,
    `setting_value` LONGTEXT,
    `value_type` VARCHAR(255) NOT NULL DEFAULT 'string' CHECK (value_type IN ('string','integer','boolean','json','secret')),
    `updated_by` BIGINT UNSIGNED,
    `updated_at` VARCHAR(32) NOT NULL,
    FOREIGN KEY (updated_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS activity_logs (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `admin_id` BIGINT UNSIGNED,
    `actor_type` VARCHAR(255) NOT NULL DEFAULT 'admin' CHECK (actor_type IN ('admin','customer','system')),
    `action` VARCHAR(128) NOT NULL,
    `entity_type` VARCHAR(255) NOT NULL,
    `entity_id` BIGINT UNSIGNED,
    `old_values` LONGTEXT,
    `new_values` LONGTEXT,
    `ip_address` VARCHAR(255),
    `user_agent` LONGTEXT,
    `created_at` VARCHAR(32) NOT NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_activity_logs_entity ON activity_logs(entity_type, entity_id, created_at DESC);

CREATE INDEX idx_activity_logs_admin ON activity_logs(admin_id, created_at DESC);

CREATE TABLE IF NOT EXISTS rate_limits (
    `action` VARCHAR(128) NOT NULL,
    `subject_hash` VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
    `window_started_at` VARCHAR(32) NOT NULL,
    `request_count` BIGINT NOT NULL DEFAULT 0 CHECK (request_count >= 0),
    `blocked_until` VARCHAR(32),
    `updated_at` VARCHAR(32) NOT NULL,
    PRIMARY KEY (action, subject_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_rate_limits_cleanup ON rate_limits(updated_at);

CREATE TABLE IF NOT EXISTS security_events (
    `id` BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `event_type` VARCHAR(255) NOT NULL,
    `subject_hash` VARCHAR(64) COLLATE utf8mb4_bin,
    `severity` VARCHAR(255) NOT NULL DEFAULT 'info' CHECK (severity IN ('info','warning','critical')),
    `details` LONGTEXT,
    `ip_address` VARCHAR(255),
    `created_at` VARCHAR(32) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_security_events_type_created ON security_events(event_type, created_at DESC);
