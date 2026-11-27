INSERT INTO users (user_id, account, password_hash, role, account_status) VALUES
    (1, 'student_a', 'fixture', 'STUDENT', 'ACTIVE'),
    (2, 'student_b', 'fixture', 'STUDENT', 'ACTIVE'),
    (3, 'lab_staff', 'fixture', 'STAFF', 'ACTIVE'),
    (4, 'inactive_student', 'fixture', 'STUDENT', 'DISABLED');

INSERT INTO categories (category_id, category_name, description) VALUES (1, 'Media', 'Media lab equipment');
INSERT INTO equipment_models (model_id, category_id, brand, model_name, description) VALUES
    (1, 1, 'LabLink', 'Camera', 'Digital camera'),
    (2, 1, 'LabLink', 'Recorder', 'Portable audio recorder');
INSERT INTO locations (location_id, location_name) VALUES (1, 'Media lab 101, Equipment counter');
INSERT INTO assets (asset_id, asset_tag, model_id, location_id, purchased_on) VALUES
    (1, 'CAM-001', 1, 1, '2025-09-01'),
    (2, 'MIC-001', 2, 1, '2025-09-01'),
    (3, 'CAM-002', 1, 1, '2025-09-01'),
    (4, 'MIC-002', 2, 1, '2025-09-01');
