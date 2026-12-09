USE timusan_pos;

ALTER TABLE dining_tables
  ADD COLUMN table_group VARCHAR(50) NOT NULL DEFAULT 'Main dining',
  ADD COLUMN min_capacity TINYINT UNSIGNED NULL,
  ADD COLUMN max_capacity TINYINT UNSIGNED NULL,
  ADD COLUMN parent_table_id INT NULL,
  ADD COLUMN is_bookable TINYINT(1) NOT NULL DEFAULT 1,
  ADD INDEX idx_dining_tables_parent (parent_table_id),
  ADD CONSTRAINT fk_dining_tables_parent
    FOREIGN KEY (parent_table_id) REFERENCES dining_tables(id) ON DELETE SET NULL;

UPDATE dining_tables
SET table_name='R1',table_group='R Tables (max 4)',min_capacity=NULL,max_capacity=4,is_bookable=1
WHERE table_name='Table 1';
UPDATE dining_tables
SET table_name='R2',table_group='R Tables (max 4)',min_capacity=NULL,max_capacity=4,is_bookable=1
WHERE table_name='Table 2';
UPDATE dining_tables
SET table_name='R3',table_group='R Tables (max 4)',min_capacity=NULL,max_capacity=4,is_bookable=1
WHERE table_name='Table 3';
UPDATE dining_tables
SET table_name='R4',table_group='R Tables (max 4)',min_capacity=NULL,max_capacity=4,is_bookable=1
WHERE table_name='Table 4';
UPDATE dining_tables
SET table_name='R5',table_group='R Tables (max 4)',min_capacity=NULL,max_capacity=4,is_bookable=1
WHERE table_name='Table 5';
UPDATE dining_tables
SET table_group='Takeout',min_capacity=NULL,max_capacity=NULL,is_bookable=0
WHERE table_name='Takeout';

INSERT IGNORE INTO dining_tables (table_name,table_group,min_capacity,max_capacity,is_bookable) VALUES
('R1','R Tables (max 4)',NULL,4,1),
('R2','R Tables (max 4)',NULL,4,1),
('R3','R Tables (max 4)',NULL,4,1),
('R4','R Tables (max 4)',NULL,4,1),
('R5','R Tables (max 4)',NULL,4,1),
('R6','R Tables (6-8)',6,8,1),
('R7','R Tables (6-8)',6,8,1),
('R8','R Tables (6-8)',6,8,1),
('R9','R Tables (6-8)',6,8,1),
('CB1','Conference rooms',NULL,21,1),
('CB2','Conference rooms',NULL,21,1),
('A1','A Tables (max 2)',NULL,2,1),
('A2','A Tables (max 2)',NULL,2,1),
('A3','A Tables (max 2)',NULL,2,1),
('A4','A Tables (max 2)',NULL,2,1),
('A5','A Tables (6-9)',6,9,1),
('A6','A Tables (6-9)',6,9,1),
('A7','A Tables (6-9)',6,9,1);

INSERT IGNORE INTO dining_tables (table_name,table_group,min_capacity,max_capacity,parent_table_id,is_bookable)
SELECT CONCAT(parent.table_name,'-',sections.section_number),'Conference rooms',NULL,7,parent.id,1
FROM dining_tables parent
CROSS JOIN (
  SELECT 1 AS section_number
  UNION ALL SELECT 2
  UNION ALL SELECT 3
) sections
WHERE parent.table_name IN ('CB1','CB2');
