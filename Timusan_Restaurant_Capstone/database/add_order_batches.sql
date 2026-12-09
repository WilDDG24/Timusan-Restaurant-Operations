USE timusan_pos;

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

ALTER TABLE order_items
  ADD COLUMN batch_id INT NULL AFTER order_id,
  ADD INDEX idx_order_items_batch (batch_id),
  ADD CONSTRAINT fk_order_items_batch
    FOREIGN KEY (batch_id) REFERENCES order_batches(id) ON DELETE SET NULL;
