SET NAMES utf8mb4;
CREATE DATABASE IF NOT EXISTS lablink
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE lablink;

CREATE TABLE users (
    user_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
    account        VARCHAR(40) NOT NULL UNIQUE,
    password_hash  VARCHAR(255) NOT NULL,
    role           VARCHAR(12) NOT NULL DEFAULT 'STUDENT',
    account_status VARCHAR(12) NOT NULL DEFAULT 'ACTIVE',
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    CONSTRAINT ck_users_account CHECK (CHAR_LENGTH(TRIM(account)) > 0),
    CONSTRAINT ck_users_role CHECK (role IN ('STUDENT', 'STAFF')),
    CONSTRAINT ck_users_status CHECK (account_status IN ('ACTIVE', 'DISABLED'))
) ENGINE=InnoDB;

CREATE TABLE categories (
    category_id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
    category_name VARCHAR(80) NOT NULL UNIQUE,
    description   TEXT,
    PRIMARY KEY (category_id)
) ENGINE=InnoDB;

CREATE TABLE equipment_models (
    model_id    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    category_id INT UNSIGNED NOT NULL,
    brand       VARCHAR(80) NOT NULL,
    model_name  VARCHAR(120) NOT NULL,
    description TEXT,
    PRIMARY KEY (model_id),
    UNIQUE (brand, model_name),
    CONSTRAINT fk_models_category FOREIGN KEY (category_id) REFERENCES categories (category_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE locations (
    location_id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
    location_name VARCHAR(120) NOT NULL UNIQUE,
    PRIMARY KEY (location_id)
) ENGINE=InnoDB;

CREATE TABLE assets (
    asset_id     INT UNSIGNED NOT NULL AUTO_INCREMENT,
    asset_tag    VARCHAR(60) NOT NULL UNIQUE,
    model_id     INT UNSIGNED NOT NULL,
    location_id  INT UNSIGNED NOT NULL,
    asset_status ENUM('Idle', 'Borrowed', 'Maintenance', 'Broken') NOT NULL DEFAULT 'Idle',
    retired_at   DATETIME NULL,
    purchased_on DATE NULL,
    PRIMARY KEY (asset_id),
    CONSTRAINT fk_assets_model FOREIGN KEY (model_id) REFERENCES equipment_models (model_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_assets_location FOREIGN KEY (location_id) REFERENCES locations (location_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE reservations (
    reservation_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    reservation_no VARCHAR(40) NOT NULL UNIQUE,
    user_id        INT UNSIGNED NOT NULL,
    starts_at      DATETIME NOT NULL,
    ends_at        DATETIME NOT NULL,
    status         VARCHAR(12) NOT NULL DEFAULT 'CONFIRMED',
    request_key    VARCHAR(80) NOT NULL,
    purpose        VARCHAR(255) NOT NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (reservation_id),
    UNIQUE (user_id, request_key),
    KEY ix_reservations_user_time (user_id, starts_at, reservation_id),
    KEY ix_reservations_status_end (status, ends_at, reservation_id),
    KEY ix_reservations_time (starts_at, reservation_id),
    CONSTRAINT ck_reservations_no CHECK (CHAR_LENGTH(TRIM(reservation_no)) > 0),
    CONSTRAINT ck_reservations_key CHECK (CHAR_LENGTH(TRIM(request_key)) > 0),
    CONSTRAINT ck_reservations_interval CHECK (
        ends_at > starts_at AND TIMESTAMPDIFF(SECOND, starts_at, ends_at) <= 259200
    ),
    CONSTRAINT ck_reservations_status CHECK (status IN ('CONFIRMED', 'IN_USE', 'COMPLETED', 'CANCELLED')),
    CONSTRAINT fk_reservations_user FOREIGN KEY (user_id) REFERENCES users (user_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE reservation_items (
    item_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
    reservation_id INT UNSIGNED NOT NULL,
    asset_id       INT UNSIGNED NOT NULL,
    PRIMARY KEY (item_id),
    UNIQUE (reservation_id, asset_id),
    KEY ix_items_asset_reservation (asset_id, reservation_id),
    CONSTRAINT fk_items_reservation FOREIGN KEY (reservation_id) REFERENCES reservations (reservation_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_items_asset FOREIGN KEY (asset_id) REFERENCES assets (asset_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE maintenance_tickets (
    ticket_id     INT UNSIGNED NOT NULL AUTO_INCREMENT,
    asset_id      INT UNSIGNED NOT NULL,
    opened_by     INT UNSIGNED NOT NULL,
    closed_by     INT UNSIGNED NULL,
    opened_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_at     DATETIME NULL,
    reason        TEXT NOT NULL,
    resolution    TEXT NULL,
    close_outcome VARCHAR(12) NULL,
    open_asset_id INT UNSIGNED AS (CASE WHEN closed_at IS NULL THEN asset_id END) VIRTUAL UNIQUE,
    PRIMARY KEY (ticket_id),
    KEY ix_tickets_asset_time (asset_id, opened_at),
    KEY ix_tickets_closed_opened (closed_at, opened_at, ticket_id),
    CONSTRAINT ck_tickets_reason CHECK (CHAR_LENGTH(TRIM(reason)) > 0),
    CONSTRAINT ck_tickets_closure CHECK (
        (closed_at IS NULL AND closed_by IS NULL AND resolution IS NULL AND close_outcome IS NULL)
        OR
        (closed_at IS NOT NULL AND closed_at >= opened_at AND closed_by IS NOT NULL
         AND resolution IS NOT NULL AND CHAR_LENGTH(TRIM(resolution)) > 0
         AND close_outcome IS NOT NULL AND close_outcome IN ('RESTORED', 'RETIRED'))
    ),
    CONSTRAINT fk_tickets_asset FOREIGN KEY (asset_id) REFERENCES assets (asset_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_tickets_opener FOREIGN KEY (opened_by) REFERENCES users (user_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_tickets_closer FOREIGN KEY (closed_by) REFERENCES users (user_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE loans (
    loan_id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    reservation_item_id INT UNSIGNED NOT NULL UNIQUE,
    checked_out_at      DATETIME NOT NULL,
    returned_at         DATETIME NULL,
    checkout_by         INT UNSIGNED NOT NULL,
    return_by           INT UNSIGNED NULL,
    return_condition    VARCHAR(12) NULL,
    damage_ticket_id    INT UNSIGNED NULL UNIQUE,
    PRIMARY KEY (loan_id),
    KEY ix_loans_outstanding (returned_at, reservation_item_id),
    KEY ix_loans_checked_out (checked_out_at),
    CONSTRAINT ck_loans_return CHECK (
        (returned_at IS NULL AND return_by IS NULL AND return_condition IS NULL AND damage_ticket_id IS NULL)
        OR
        (returned_at IS NOT NULL AND returned_at >= checked_out_at AND return_by IS NOT NULL
         AND return_condition IS NOT NULL AND
         ((return_condition = 'OK' AND damage_ticket_id IS NULL)
          OR (return_condition = 'DAMAGED' AND damage_ticket_id IS NOT NULL)))
    ),
    CONSTRAINT fk_loans_item FOREIGN KEY (reservation_item_id) REFERENCES reservation_items (item_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_loans_checkout_staff FOREIGN KEY (checkout_by) REFERENCES users (user_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_loans_return_staff FOREIGN KEY (return_by) REFERENCES users (user_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_loans_damage_ticket FOREIGN KEY (damage_ticket_id) REFERENCES maintenance_tickets (ticket_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE favorites (
    user_id    INT UNSIGNED NOT NULL,
    model_id   INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, model_id),
    CONSTRAINT fk_favorites_user FOREIGN KEY (user_id) REFERENCES users (user_id)
        ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT fk_favorites_model FOREIGN KEY (model_id) REFERENCES equipment_models (model_id)
        ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE reservation_events (
    event_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
    reservation_id INT UNSIGNED NOT NULL,
    actor_id       INT UNSIGNED NOT NULL,
    event_type     VARCHAR(32) NOT NULL,
    occurred_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    note           TEXT NOT NULL,
    PRIMARY KEY (event_id),
    KEY ix_events_reservation_time (reservation_id, occurred_at, event_id),
    CONSTRAINT ck_events_type CHECK (CHAR_LENGTH(TRIM(event_type)) > 0),
    CONSTRAINT fk_events_reservation FOREIGN KEY (reservation_id) REFERENCES reservations (reservation_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_events_actor FOREIGN KEY (actor_id) REFERENCES users (user_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB;

DELIMITER $$

CREATE TRIGGER loans_before_insert BEFORE INSERT ON loans FOR EACH ROW
BEGIN
    DECLARE item_asset INT UNSIGNED;
    SELECT asset_id INTO item_asset FROM reservation_items WHERE item_id = NEW.reservation_item_id;
    IF NEW.returned_at IS NULL THEN
        UPDATE assets SET asset_status = 'Borrowed'
        WHERE asset_id = item_asset AND asset_status = 'Idle' AND retired_at IS NULL
          AND NOT EXISTS (SELECT 1 FROM maintenance_tickets WHERE open_asset_id = item_asset);
        IF ROW_COUNT() = 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Asset is unavailable for checkout';
        END IF;
    ELSEIF NEW.damage_ticket_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM maintenance_tickets WHERE ticket_id = NEW.damage_ticket_id AND asset_id = item_asset
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Damage ticket belongs to a different asset';
    END IF;
END$$

CREATE TRIGGER loans_before_update BEFORE UPDATE ON loans FOR EACH ROW
BEGIN
    DECLARE item_asset INT UNSIGNED;
    IF NEW.reservation_item_id <> OLD.reservation_item_id OR NEW.checked_out_at <> OLD.checked_out_at
       OR NEW.checkout_by <> OLD.checkout_by THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recorded checkout details are immutable';
    END IF;
    IF OLD.returned_at IS NOT NULL AND
       (NOT (NEW.returned_at <=> OLD.returned_at) OR NOT (NEW.return_by <=> OLD.return_by)
        OR NOT (NEW.return_condition <=> OLD.return_condition) OR NOT (NEW.damage_ticket_id <=> OLD.damage_ticket_id)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recorded return details are immutable';
    END IF;
    IF OLD.returned_at IS NULL AND NEW.returned_at IS NOT NULL THEN
        SELECT asset_id INTO item_asset FROM reservation_items WHERE item_id = NEW.reservation_item_id;
        IF NEW.return_condition = 'DAMAGED' AND NOT EXISTS (
            SELECT 1 FROM maintenance_tickets WHERE ticket_id = NEW.damage_ticket_id AND open_asset_id = item_asset
        ) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Damaged return needs an open ticket for this asset';
        END IF;
        UPDATE assets
        SET asset_status = CASE
            WHEN NEW.return_condition = 'DAMAGED' THEN 'Broken'
            WHEN EXISTS (SELECT 1 FROM maintenance_tickets WHERE open_asset_id = item_asset) THEN 'Maintenance'
            ELSE 'Idle' END
        WHERE asset_id = item_asset;
    END IF;
END$$

CREATE TRIGGER loans_before_delete BEFORE DELETE ON loans FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Loan records are kept as circulation history'$$

CREATE TRIGGER items_before_update BEFORE UPDATE ON reservation_items FOR EACH ROW
BEGIN
    IF NEW.reservation_id <> OLD.reservation_id OR NEW.asset_id <> OLD.asset_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A reservation item cannot be reassigned';
    END IF;
END$$

CREATE TRIGGER assets_before_update BEFORE UPDATE ON assets FOR EACH ROW
BEGIN
    IF BINARY NEW.asset_tag <> BINARY OLD.asset_tag THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Asset tags are permanent';
    END IF;
    IF OLD.retired_at IS NOT NULL AND NEW.retired_at IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Asset is already retired';
    END IF;
    IF OLD.retired_at IS NULL AND NEW.retired_at IS NOT NULL AND (
        EXISTS (SELECT 1 FROM maintenance_tickets WHERE open_asset_id = OLD.asset_id)
        OR EXISTS (
            SELECT 1 FROM reservation_items i
            JOIN reservations r ON r.reservation_id = i.reservation_id
            LEFT JOIN loans l ON l.reservation_item_id = i.item_id
            WHERE i.asset_id = OLD.asset_id AND (
                (l.loan_id IS NOT NULL AND l.returned_at IS NULL)
                OR (r.status IN ('CONFIRMED', 'IN_USE') AND r.ends_at > CURRENT_TIMESTAMP)
            )
        )
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Asset has an open ticket, loan or booking';
    END IF;
END$$

CREATE TRIGGER tickets_after_insert AFTER INSERT ON maintenance_tickets FOR EACH ROW
BEGIN
    IF NEW.closed_at IS NULL THEN
        IF EXISTS (SELECT 1 FROM assets WHERE asset_id = NEW.asset_id AND retired_at IS NOT NULL) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Asset is already retired';
        END IF;
        UPDATE assets SET asset_status = 'Maintenance'
        WHERE asset_id = NEW.asset_id AND asset_status IN ('Idle', 'Broken');
    END IF;
END$$

CREATE TRIGGER tickets_before_update BEFORE UPDATE ON maintenance_tickets FOR EACH ROW
BEGIN
    IF NEW.asset_id <> OLD.asset_id OR NEW.opened_by <> OLD.opened_by OR NEW.opened_at <> OLD.opened_at THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ticket asset and opening details are immutable';
    END IF;
    IF OLD.closed_at IS NOT NULL AND
       (NOT (NEW.closed_at <=> OLD.closed_at) OR NOT (NEW.closed_by <=> OLD.closed_by)
        OR NOT (NEW.close_outcome <=> OLD.close_outcome) OR NOT (NEW.resolution <=> OLD.resolution)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recorded ticket closure is immutable';
    END IF;
END$$

CREATE TRIGGER tickets_after_update AFTER UPDATE ON maintenance_tickets FOR EACH ROW
BEGIN
    IF OLD.closed_at IS NULL AND NEW.closed_at IS NOT NULL THEN
        IF NEW.close_outcome = 'RETIRED' THEN
            UPDATE assets SET retired_at = NEW.closed_at WHERE asset_id = NEW.asset_id;
        ELSE
            UPDATE assets SET asset_status = 'Idle'
            WHERE asset_id = NEW.asset_id AND asset_status IN ('Broken', 'Maintenance');
        END IF;
    END IF;
END$$

CREATE TRIGGER tickets_before_delete BEFORE DELETE ON maintenance_tickets FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Maintenance tickets are kept as repair history'$$

DELIMITER ;
