USE timusan_pos;

ALTER TABLE ml_predictions
  ADD COLUMN predicted_week_consumption DECIMAL(12,3) NOT NULL DEFAULT 0 AFTER predicted_consumption,
  ADD COLUMN recommended_week_restock DECIMAL(12,3) NOT NULL DEFAULT 0 AFTER recommended_restock,
  ADD COLUMN restock_by_date DATE NULL AFTER recommended_week_restock,
  ADD COLUMN learning_stage VARCHAR(80) NULL AFTER restock_by_date,
  ADD COLUMN history_days INT NOT NULL DEFAULT 0 AFTER learning_stage;
