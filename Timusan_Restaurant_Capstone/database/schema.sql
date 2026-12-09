CREATE DATABASE IF NOT EXISTS timusan_pos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE timusan_pos;

CREATE TABLE IF NOT EXISTS roles (
  id INT AUTO_INCREMENT PRIMARY KEY,
  role_name VARCHAR(30) NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(100) NOT NULL,
  username VARCHAR(50) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role_id INT NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (role_id) REFERENCES roles(id)
);

CREATE TABLE IF NOT EXISTS categories (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS products (
  id INT AUTO_INCREMENT PRIMARY KEY,
  category_id INT NULL,
  name VARCHAR(120) NOT NULL,
  price DECIMAL(10,2) NOT NULL DEFAULT 0,
  is_available TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS dining_tables (
  id INT AUTO_INCREMENT PRIMARY KEY,
  table_name VARCHAR(30) NOT NULL UNIQUE,
  table_group VARCHAR(50) NOT NULL DEFAULT 'Main dining',
  min_capacity TINYINT UNSIGNED NULL,
  max_capacity TINYINT UNSIGNED NULL,
  parent_table_id INT NULL,
  is_bookable TINYINT(1) NOT NULL DEFAULT 1,
  status ENUM('available','occupied') NOT NULL DEFAULT 'available',
  INDEX idx_dining_tables_parent (parent_table_id),
  FOREIGN KEY (parent_table_id) REFERENCES dining_tables(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS ingredients (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL UNIQUE,
  unit VARCHAR(20) NOT NULL,
  current_stock DECIMAL(12,3) NOT NULL DEFAULT 0,
  reorder_level DECIMAL(12,3) NOT NULL DEFAULT 0,
  active TINYINT(1) NOT NULL DEFAULT 1
);

CREATE TABLE IF NOT EXISTS recipes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  product_id INT NOT NULL,
  ingredient_id INT NOT NULL,
  quantity_per_serving DECIMAL(12,4) NOT NULL,
  UNIQUE KEY uq_recipe (product_id, ingredient_id),
  FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
  FOREIGN KEY (ingredient_id) REFERENCES ingredients(id)
);

CREATE TABLE IF NOT EXISTS orders (
  id INT AUTO_INCREMENT PRIMARY KEY,
  table_id INT NULL,
  waiter_id INT NOT NULL,
  status ENUM('open','submitted','paid','cancelled') NOT NULL DEFAULT 'submitted',
  total DECIMAL(10,2) NOT NULL DEFAULT 0,
  order_note VARCHAR(500) NOT NULL DEFAULT '',
  bill_requested TINYINT(1) NOT NULL DEFAULT 0,
  bill_requested_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  paid_at DATETIME NULL,
  cancelled_at DATETIME NULL,
  cancelled_by INT NULL,
  cancel_reason VARCHAR(255) NOT NULL DEFAULT '',
  FOREIGN KEY (table_id) REFERENCES dining_tables(id) ON DELETE SET NULL,
  FOREIGN KEY (waiter_id) REFERENCES users(id)
);

CREATE TABLE IF NOT EXISTS order_batches (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  batch_number INT NOT NULL DEFAULT 1,
  waiter_id INT NOT NULL,
  batch_note VARCHAR(500) NOT NULL DEFAULT '',
  kitchen_printed TINYINT(1) NOT NULL DEFAULT 0,
  kitchen_printed_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_order_batch_num (order_id, batch_number),
  FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
  FOREIGN KEY (waiter_id) REFERENCES users(id)
);

CREATE TABLE IF NOT EXISTS order_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  batch_id INT NULL,
  product_id INT NOT NULL,
  quantity INT NOT NULL,
  item_note VARCHAR(500) NOT NULL DEFAULT '',
  unit_price DECIMAL(10,2) NOT NULL,
  line_total DECIMAL(10,2) NOT NULL,
  INDEX idx_order_items_batch (batch_id),
  FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
  FOREIGN KEY (batch_id) REFERENCES order_batches(id) ON DELETE SET NULL,
  FOREIGN KEY (product_id) REFERENCES products(id)
);

CREATE TABLE IF NOT EXISTS payments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL UNIQUE,
  amount_received DECIMAL(10,2) NOT NULL,
  change_amount DECIMAL(10,2) NOT NULL,
  payment_method ENUM('cash','gcash','card','other') NOT NULL DEFAULT 'cash',
  cashier_id INT NOT NULL,
  paid_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_payments_paid_at (paid_at),
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (cashier_id) REFERENCES users(id)
);

CREATE TABLE IF NOT EXISTS inventory_movements (
  id INT AUTO_INCREMENT PRIMARY KEY,
  ingredient_id INT NOT NULL,
  movement_type ENUM('stock_in','sale_deduction','adjustment','waste','reversal') NOT NULL,
  quantity_change DECIMAL(12,3) NOT NULL,
  reference_text VARCHAR(150) NULL,
  recorded_by INT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (ingredient_id) REFERENCES ingredients(id),
  FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS daily_consumption (
  id INT AUTO_INCREMENT PRIMARY KEY,
  ingredient_id INT NOT NULL,
  consumption_date DATE NOT NULL,
  quantity DECIMAL(12,3) NOT NULL DEFAULT 0,
  source VARCHAR(40) NOT NULL DEFAULT 'paid_order',
  UNIQUE KEY uq_daily_ingredient (ingredient_id, consumption_date),
  FOREIGN KEY (ingredient_id) REFERENCES ingredients(id)
);

CREATE TABLE IF NOT EXISTS ml_predictions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  ingredient_id INT NOT NULL,
  prediction_date DATE NOT NULL,
  predicted_consumption DECIMAL(12,3) NOT NULL,
  predicted_week_consumption DECIMAL(12,3) NOT NULL DEFAULT 0,
  current_stock DECIMAL(12,3) NOT NULL,
  recommended_restock DECIMAL(12,3) NOT NULL,
  recommended_week_restock DECIMAL(12,3) NOT NULL DEFAULT 0,
  restock_by_date DATE NULL,
  learning_stage VARCHAR(80) NULL,
  history_days INT NOT NULL DEFAULT 0,
  model_version VARCHAR(80) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (ingredient_id) REFERENCES ingredients(id)
);

CREATE TABLE IF NOT EXISTS audit_logs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  action VARCHAR(100) NOT NULL,
  details TEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

INSERT IGNORE INTO roles (id, role_name) VALUES
(1,'admin'),(2,'waiter'),(3,'cashier'),(4,'inventory');

INSERT IGNORE INTO categories (name) VALUES
('Signature Starters'),
('Breakfast Comforts'),
('Batangas Classics'),
('Salo-Salo Specials'),
('Rice Plates'),
('Rice'),
('Bundle Meals'),
('Flavors with Our Borders'),
('Buns and Bites'),
('Pizza'),
('Pasta'),
('Cakes and Bakes'),
('Sweet Selections'),
('House Refreshment'),
('Beer, Wine and Spirits');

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
('A7','A Tables (6-9)',6,9,1),
('Takeout','Takeout',NULL,NULL,0);

INSERT IGNORE INTO dining_tables (table_name,table_group,min_capacity,max_capacity,parent_table_id,is_bookable)
SELECT CONCAT(parent.table_name,'-',sections.section_number),'Conference rooms',NULL,7,parent.id,1
FROM dining_tables parent
CROSS JOIN (
  SELECT 1 AS section_number
  UNION ALL SELECT 2
  UNION ALL SELECT 3
) sections
WHERE parent.table_name IN ('CB1','CB2');
