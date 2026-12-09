USE timusan_pos;

ALTER TABLE orders
  ADD COLUMN order_note VARCHAR(500) NOT NULL DEFAULT '' AFTER total;
