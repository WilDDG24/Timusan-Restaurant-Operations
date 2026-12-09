USE timusan_pos;

ALTER TABLE payments
  ADD INDEX idx_payments_paid_at (paid_at);
