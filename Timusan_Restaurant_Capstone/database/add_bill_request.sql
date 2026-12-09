USE timusan_pos;

ALTER TABLE orders
  ADD COLUMN bill_requested TINYINT(1) NOT NULL DEFAULT 0 AFTER order_note,
  ADD COLUMN bill_requested_at DATETIME NULL AFTER bill_requested;
