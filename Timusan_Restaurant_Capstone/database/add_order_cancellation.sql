USE timusan_pos;

ALTER TABLE orders
  ADD COLUMN cancelled_at DATETIME NULL AFTER paid_at,
  ADD COLUMN cancelled_by INT NULL AFTER cancelled_at,
  ADD COLUMN cancel_reason VARCHAR(255) NOT NULL DEFAULT '' AFTER cancelled_by;
