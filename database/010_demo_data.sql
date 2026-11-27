-- Populate a fresh LabLink schema. Synthetic history spans September 2023 to July 2026.
-- The export runner replaces @demo_hash with a PHP-generated hash for the three demo users.
USE lablink;
START TRANSACTION;

INSERT INTO users (user_id, account, password_hash, role, created_at) VALUES
    (1, 'demo_student', @demo_hash, 'STUDENT', '2023-08-15'),
    (2, 'demo_staff', @demo_hash, 'STAFF', '2023-08-15'),
    (3, 'demo_peer', @demo_hash, 'STUDENT', '2023-08-15');

INSERT INTO users (user_id, account, password_hash, role, created_at)
SELECT seq, CONCAT(IF(seq <= 18, 'staff_', 'student_'), LPAD(seq, 5, '0')), '!',
       IF(seq <= 18, 'STAFF', 'STUDENT'), DATE_ADD('2023-07-01', INTERVAL MOD(seq * 37, 50) DAY)
FROM seq_4_to_12000;

INSERT INTO categories (category_id, category_name, description) VALUES
    (1,'Photography','Cameras and imaging'), (2,'Audio recording','Field and studio recording'),
    (3,'Lighting','Portable production lights'), (4,'Media support','Stands and camera support'),
    (5,'Computing','Portable computing kits'), (6,'Electronics','Circuit lab instruments'),
    (7,'Measurement','Scientific measuring tools'), (8,'Workshop','Fabrication and hand tools'),
    (9,'Robotics','Controller and actuator kits'), (10,'Fieldwork','Survey and sampling equipment'),
    (11,'Projection','Portable presentation equipment'), (12,'Networking','Network test equipment'),
    (13,'Power','Battery and charging equipment'), (14,'Accessibility','Assistive devices'),
    (15,'Sports training','Training and timing equipment'), (16,'Event equipment','Equipment for campus events');

INSERT INTO equipment_models (model_id, category_id, brand, model_name, description)
SELECT (c.category_id - 1) * 15 + s.seq, c.category_id,
       CASE WHEN s.seq = 1 AND c.category_id IN (1,2,3)
            THEN ELT(c.category_id,'Canon','Zoom','Godox')
            ELSE ELT(1+MOD(s.seq+c.category_id,5),'Aster','Luma','Northfield','Vertex','Campus Works') END,
       CASE WHEN s.seq = 1 AND c.category_id IN (1,2,3)
            THEN ELT(c.category_id,'EOS R50','H5','SL60IIBi')
            ELSE CONCAT(ELT(c.category_id,'Mirrorless Camera','Field Recorder','LED Panel','Tripod Kit',
                'Laptop Kit','Bench Meter','Data Logger','Tool Set','Motion Controller','Survey Kit',
                'Projector','Cable Tester','Power Station','Listening Kit','Timing Kit','PA Speaker'),
                ' ', LPAD(s.seq, 2, '0')) END,
       CONCAT(c.description, ' for practical classes and campus projects.')
FROM categories c CROSS JOIN seq_1_to_15 s;

INSERT INTO locations (location_id, location_name)
SELECT seq, CONCAT(ELT(1+FLOOR((seq-1)/4),'Media Lab','Engineering Workshop','Science Lab',
    'Learning Commons','Sports Centre','Events Office'), ' - Counter ', 1+MOD(seq-1,4))
FROM seq_1_to_24;

INSERT INTO assets (asset_id, asset_tag, model_id, location_id, purchased_on)
SELECT seq, CASE seq WHEN 1 THEN 'CAM-001' WHEN 2 THEN 'AUD-001' WHEN 3 THEN 'LIGHT-001'
                 WHEN 4 THEN 'DEMO-OVERDUE' WHEN 5 THEN 'DEMO-REPAIR' ELSE CONCAT('LL-', LPAD(seq, 5, '0')) END,
       CASE seq WHEN 1 THEN 1 WHEN 2 THEN 16 WHEN 3 THEN 31 WHEN 4 THEN 1 WHEN 5 THEN 16 ELSE 1+MOD((seq-1)*17,240) END,
       CASE WHEN seq <= 5 THEN 1 ELSE 1+MOD((seq-1)*7,24) END,
       DATE_ADD('2023-06-01', INTERVAL MOD(seq*13,65) DAY)
FROM seq_1_to_3000;

CREATE TEMPORARY TABLE seed_bookings (
    id INT UNSIGNED PRIMARY KEY,
    borrower INT UNSIGNED NOT NULL,
    first_asset INT UNSIGNED NOT NULL,
    unit_count TINYINT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL
) ENGINE=InnoDB;

INSERT INTO seed_bookings
SELECT seq, IF(MOD(seq, 97)=0, 1, 19+MOD(seq*37,11982)),
       1+3*MOD(seq-1,1000),
       CASE WHEN seq <= 10000 THEN 3 WHEN seq <= 30000 THEN 2 ELSE 1 END,
       TIMESTAMPADD(HOUR, 9+MOD(seq*7,8),
           TIMESTAMPADD(DAY, 17*FLOOR((seq-1)/1000)+MOD(seq*37,13), '2023-09-04'))
FROM seq_1_to_60000;

INSERT INTO reservations (reservation_id, reservation_no, user_id, starts_at, ends_at, status, request_key, purpose, created_at)
SELECT id, CONCAT('LL-HIST-', LPAD(id, 6, '0')), borrower, starts_at, starts_at+INTERVAL 2 HOUR,
       CASE WHEN id <= 35000 THEN 'COMPLETED' WHEN id <= 45000 THEN 'CANCELLED' ELSE 'CONFIRMED' END,
       CONCAT('history-',id),
       ELT(1+MOD(id,8),'Small-group production','Field measurement','Course demonstration','Student society event',
           'Design prototype','Project documentation','Practical assessment','Peer workshop'),
       TIMESTAMPADD(HOUR, -(3+MOD(id*5,100)), starts_at)
FROM seed_bookings;

INSERT INTO reservation_items (reservation_id, asset_id)
SELECT b.id, b.first_asset + n.seq - 1
FROM seed_bookings b JOIN seq_1_to_3 n ON n.seq <= b.unit_count
ORDER BY b.id, n.seq;

-- Historical damaged returns and their completed repairs.
INSERT INTO maintenance_tickets (ticket_id, asset_id, opened_by, closed_by, opened_at, closed_at, reason, resolution, close_outcome)
SELECT id, first_asset, 4+MOD(id,15), 4+MOD(id,15), starts_at+INTERVAL 65 MINUTE, starts_at+INTERVAL 2 DAY,
       ELT(1+MOD(id,3),'Loose mounting point at return','Intermittent connection at return','Housing damage at return'),
       ELT(1+MOD(id,3),'Tightened fastener and load-tested unit','Replaced connector and confirmed continuity',
           'Replaced housing and checked operation'), 'RESTORED'
FROM seed_bookings WHERE id <= 6000;

INSERT INTO loans (reservation_item_id, checked_out_at, returned_at, checkout_by, return_by, return_condition, damage_ticket_id)
SELECT i.item_id, b.starts_at+INTERVAL 5 MINUTE,
       TIMESTAMPADD(MINUTE, 65+7*(i.asset_id-b.first_asset), b.starts_at),
       4+MOD(b.id,15), 4+MOD(b.id,15),
       IF(b.id <= 6000 AND i.asset_id=b.first_asset,'DAMAGED','OK'),
       IF(b.id <= 6000 AND i.asset_id=b.first_asset,b.id,NULL)
FROM seed_bookings b JOIN reservation_items i ON i.reservation_id=b.id
WHERE b.id <= 35000 ORDER BY i.item_id;

INSERT INTO favorites (user_id, model_id, created_at)
SELECT 19+MOD(seq-1,11982), 1+MOD(seq*11,240), TIMESTAMPADD(DAY, MOD(seq*37,365), '2024-09-01')
FROM seq_1_to_15000;

INSERT INTO reservation_events (reservation_id, actor_id, event_type, occurred_at, note)
SELECT reservation_id, user_id, 'CREATED', created_at, 'Reservation confirmed' FROM reservations;

INSERT INTO reservation_events (reservation_id, actor_id, event_type, occurred_at, note)
SELECT id, borrower, 'CANCELLED', starts_at-INTERVAL 2 HOUR, 'Cancelled before pickup'
FROM seed_bookings WHERE id BETWEEN 35001 AND 45000;

INSERT INTO reservation_events (reservation_id, actor_id, event_type, occurred_at, note)
SELECT id, 4+MOD(id,15), 'CHECKED_OUT', starts_at+INTERVAL 5 MINUTE, 'All units issued'
FROM seed_bookings WHERE id <= 35000;

INSERT INTO reservation_events (reservation_id, actor_id, event_type, occurred_at, note)
SELECT i.reservation_id, l.return_by, 'RETURNED', l.returned_at, CONCAT('Returned unit ',a.asset_tag)
FROM loans l JOIN reservation_items i ON i.item_id=l.reservation_item_id JOIN assets a USING (asset_id)
ORDER BY l.loan_id;

INSERT INTO reservation_events (reservation_id, actor_id, event_type, occurred_at, note)
SELECT id, 4+MOD(id,15), 'COMPLETED', TIMESTAMPADD(MINUTE, 65+7*(unit_count-1), starts_at), 'All units returned'
FROM seed_bookings WHERE id <= 35000;

-- Durable examples for the report panels, separate from the demo's three bookable units.
INSERT INTO reservations (reservation_no, user_id, starts_at, ends_at, status, request_key, purpose, created_at)
VALUES ('LL-DEMO-OVERDUE', 3, '2026-10-15 13:00:00', '2026-10-15 15:00:00', 'IN_USE', 'demo-overdue',
        'Field photography exercise', '2026-10-14 14:30:00');
SET @overdue = LAST_INSERT_ID();
INSERT INTO reservation_items (reservation_id, asset_id) VALUES (@overdue,4);
INSERT INTO loans (reservation_item_id, checked_out_at, checkout_by) VALUES (LAST_INSERT_ID(),'2026-10-15 13:05:00',2);
INSERT INTO reservation_events (reservation_id,actor_id,event_type,occurred_at,note) VALUES
    (@overdue,3,'CREATED','2026-10-14 14:30:00','Reservation confirmed'),
    (@overdue,2,'CHECKED_OUT','2026-10-15 13:05:00','All units issued');
INSERT INTO maintenance_tickets (asset_id,opened_by,opened_at,reason)
VALUES (5,2,'2026-10-16 09:15:00','Routine inspection found intermittent input signal');

DROP TEMPORARY TABLE seed_bookings;
COMMIT;
