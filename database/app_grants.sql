-- Run as the database administrator after creating 'lablink_app'@'127.0.0.1'.
GRANT SELECT ON lablink.* TO 'lablink_app'@'127.0.0.1';
GRANT INSERT (account, password_hash) ON lablink.users TO 'lablink_app'@'127.0.0.1';
GRANT INSERT ON lablink.categories TO 'lablink_app'@'127.0.0.1';
GRANT INSERT ON lablink.equipment_models TO 'lablink_app'@'127.0.0.1';
GRANT INSERT, UPDATE (asset_status, location_id, retired_at) ON lablink.assets TO 'lablink_app'@'127.0.0.1';
GRANT INSERT ON lablink.locations TO 'lablink_app'@'127.0.0.1';
GRANT INSERT, UPDATE (status) ON lablink.reservations TO 'lablink_app'@'127.0.0.1';
GRANT INSERT ON lablink.reservation_items TO 'lablink_app'@'127.0.0.1';
GRANT INSERT, UPDATE (returned_at, return_by, return_condition, damage_ticket_id) ON lablink.loans TO 'lablink_app'@'127.0.0.1';
GRANT INSERT, UPDATE (closed_at, closed_by, resolution, close_outcome) ON lablink.maintenance_tickets TO 'lablink_app'@'127.0.0.1';
GRANT INSERT, DELETE ON lablink.favorites TO 'lablink_app'@'127.0.0.1';
GRANT INSERT ON lablink.reservation_events TO 'lablink_app'@'127.0.0.1';
