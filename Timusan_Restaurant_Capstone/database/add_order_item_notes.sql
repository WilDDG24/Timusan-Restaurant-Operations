ALTER TABLE order_items
  ADD COLUMN item_note VARCHAR(500) NOT NULL DEFAULT '' AFTER quantity;
